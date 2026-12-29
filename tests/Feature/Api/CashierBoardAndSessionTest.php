<?php

namespace Tests\Feature\Api;

use App\Enums\Currency;
use App\Enums\SessionStatus;
use App\Events\OrderAcknowledged;
use App\Events\SessionEnded;
use App\Exceptions\SessionAlreadyEndedException;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Restaurant;
use App\Models\TableSession;
use App\Models\User;
use App\Services\SessionLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CashierBoardAndSessionTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function board_derives_states_and_supports_occupancy_filters(): void
    {
        $restaurant = Restaurant::factory()->create();
        [, $token] = $this->cashierTokenFor($restaurant);

        $this->tableFor($restaurant, 'T1');
        $unackedSession = TableSession::factory()->forTable($this->tableFor($restaurant, 'T2'))->create();
        $unackedOrder = $this->createOrderWithLine($unackedSession, 'Latte', 500, 2);
        $ackedSession = TableSession::factory()->forTable($this->tableFor($restaurant, 'T3'))->create();
        $ackedOrder = $this->createOrderWithLine($ackedSession, 'Croissant', 300, 1);
        $ackedOrder->update(['acknowledged_at' => now()]);

        $response = $this->withToken($token)
            ->getJson('/api/v1/cashier/board?occupancy=all')
            ->assertOk()
            ->assertJsonPath('currency', $restaurant->currency->value)
            ->assertJsonCount(3, 'cards');

        [$vacant, $unacked, $acked] = $response->json('cards');

        $this->assertSame(['table_id', 'table_label', 'state'], array_keys($vacant));
        $this->assertSame('vacant', $vacant['state']);

        $this->assertSame('occupied_unacknowledged', $unacked['state']);
        $this->assertSame([
            'session_id' => $unackedSession->id,
            'table_id' => (string) $unackedSession->dining_table_id,
            'table_label' => 'T2',
            'status' => 'open',
            'opened_at' => $unackedSession->opened_at->toIso8601String(),
            'ended_at' => null,
            'currency' => $restaurant->currency->value,
            'session_total_minor' => 1000,
            'order_count' => 1,
            'unacknowledged_order_count' => 1,
            'has_unacknowledged_instructions' => false,
            'item_count' => 2,
            'latest_order_id' => $unackedOrder->id,
            'latest_order_preview' => [['quantity' => 2, 'product_name' => 'Latte']],
        ], $unacked['session']);

        $this->assertSame('occupied_acknowledged', $acked['state']);
        $this->assertSame([
            'session_id' => $ackedSession->id,
            'table_id' => (string) $ackedSession->dining_table_id,
            'table_label' => 'T3',
            'status' => 'open',
            'opened_at' => $ackedSession->opened_at->toIso8601String(),
            'ended_at' => null,
            'currency' => $restaurant->currency->value,
            'session_total_minor' => 300,
            'order_count' => 1,
            'unacknowledged_order_count' => 0,
            'has_unacknowledged_instructions' => false,
            'item_count' => 1,
            'latest_order_id' => $ackedOrder->id,
            'latest_order_preview' => [['quantity' => 1, 'product_name' => 'Croissant']],
        ], $acked['session']);

        $this->withToken($token)
            ->getJson('/api/v1/cashier/board?occupancy=occupied')
            ->assertOk()
            ->assertJsonCount(2, 'cards');

        $this->withToken($token)
            ->getJson('/api/v1/cashier/board?occupancy=vacant')
            ->assertOk()
            ->assertJsonCount(1, 'cards')
            ->assertJsonPath('cards.0.table_label', 'T1');
    }

    #[Test]
    public function board_counts_all_orders_and_previews_two_lines_of_the_newest_one(): void
    {
        $restaurant = Restaurant::factory()->create();
        [, $token] = $this->cashierTokenFor($restaurant);
        $session = TableSession::factory()->forTable($this->tableFor($restaurant, 'T1'))->create();

        // Created first, so the order of creation does not decide the result.
        $newest = $this->createOrderWithLine($session, 'Burger', 1000, 3);
        $this->addLine($newest, 'Fries', 400, 2);
        $this->addLine($newest, 'Cola', 200, 4);
        $older = $this->createOrderWithLine($session, 'Soup', 700, 2);
        $older->update(['submitted_at' => now()->subMinutes(5), 'acknowledged_at' => now()]);

        $this->withToken($token)
            ->getJson('/api/v1/cashier/board')
            ->assertOk()
            ->assertJsonPath('cards.0.session.order_count', 2)
            ->assertJsonPath('cards.0.session.unacknowledged_order_count', 1)
            ->assertJsonPath('cards.0.session.item_count', 11)
            ->assertJsonPath('cards.0.session.session_total_minor', 6000)
            ->assertJsonPath('cards.0.session.latest_order_id', $newest->id)
            ->assertJsonPath('cards.0.session.latest_order_preview', [
                ['quantity' => 3, 'product_name' => 'Burger'],
                ['quantity' => 2, 'product_name' => 'Fries'],
            ]);
    }

    /**
     * @param  array<int, array{0: string|null, 1: bool}>  $orders  Instructions and whether the order is accepted, oldest first
     */
    #[Test]
    #[DataProvider('instructionCases')]
    public function board_and_today_flag_instructions_of_unaccepted_orders(array $orders, bool $expected): void
    {
        $restaurant = Restaurant::factory()->create();
        [, $token] = $this->cashierTokenFor($restaurant);
        $session = TableSession::factory()->forTable($this->tableFor($restaurant, 'T1'))->create();

        foreach ($orders as $index => [$instructions, $isAccepted]) {
            $this->createOrderWithLine($session, 'Tea', 200, 1)->update([
                'instructions' => $instructions,
                'submitted_at' => now()->subMinutes(10 - $index),
                'acknowledged_at' => $isAccepted ? now() : null,
            ]);
        }

        $this->assertInstructionsFlag($token, $expected);
    }

    /**
     * @return array<string, array{0: array<int, array{0: string|null, 1: bool}>, 1: bool}>
     */
    public static function instructionCases(): array
    {
        return [
            'unaccepted with a note' => [[['No nuts', false]], true],
            'unaccepted without a note' => [[[null, false]], false],
            'unaccepted with an empty note' => [[['', false]], false],
            'unaccepted with only whitespace' => [[[" \n\t ", false]], false],
            'note only on an accepted order' => [[['No nuts', true], [null, false]], false],
            'note only on the older unaccepted order' => [[['No nuts', false], [null, false]], true],
        ];
    }

    #[Test]
    public function accepting_clears_the_instructions_flag_but_keeps_the_note(): void
    {
        $restaurant = Restaurant::factory()->create();
        [, $token] = $this->cashierTokenFor($restaurant);
        $session = TableSession::factory()->forTable($this->tableFor($restaurant, 'T1'))->create();
        $this->createOrderWithLine($session, 'Tea', 200, 1)->update(['instructions' => 'No nuts']);
        $this->assertInstructionsFlag($token, true);

        $this->withToken($token)
            ->postJson('/api/v1/cashier/sessions/'.$session->id.'/accept')
            ->assertOk()
            ->assertJsonPath('orders.0.special_instructions', 'No nuts');

        $this->assertInstructionsFlag($token, false);
    }

    #[Test]
    public function a_new_order_after_accepting_changes_the_latest_order_id(): void
    {
        $restaurant = Restaurant::factory()->create();
        [, $token] = $this->cashierTokenFor($restaurant);
        $session = TableSession::factory()->forTable($this->tableFor($restaurant, 'T1'))->create();
        $first = $this->createOrderWithLine($session, 'Tea', 200, 1);

        $this->withToken($token)
            ->postJson('/api/v1/cashier/sessions/'.$session->id.'/accept')
            ->assertOk();
        $this->withToken($token)
            ->getJson('/api/v1/cashier/board')
            ->assertJsonPath('cards.0.session.latest_order_id', $first->id)
            ->assertJsonPath('cards.0.session.unacknowledged_order_count', 0);

        $this->travel(1)->minutes();
        $second = $this->createOrderWithLine($session, 'Cake', 600, 1);

        $this->withToken($token)
            ->getJson('/api/v1/cashier/board')
            ->assertJsonPath('cards.0.state', 'occupied_unacknowledged')
            ->assertJsonPath('cards.0.session.latest_order_id', $second->id)
            ->assertJsonPath('cards.0.session.unacknowledged_order_count', 1);
    }

    #[Test]
    public function orders_from_the_same_second_are_sorted_by_id(): void
    {
        $restaurant = Restaurant::factory()->create();
        [, $token] = $this->cashierTokenFor($restaurant);
        $lowId = '01900000-0000-7000-8000-000000000001';
        $highId = '01900000-0000-7000-8000-000000000002';

        foreach (['T1' => [$lowId, $highId], 'T2' => ['01900000-0000-7000-8000-000000000004', '01900000-0000-7000-8000-000000000003']] as $label => $ids) {
            $session = TableSession::factory()->forTable($this->tableFor($restaurant, $label))->create();
            foreach ($ids as $id) {
                Order::factory()->forSession($session)->create(['id' => $id, 'submitted_at' => '2026-12-25 10:00:00']);
            }
            $sessions[] = $session;
        }

        $this->withToken($token)
            ->getJson('/api/v1/cashier/board')
            ->assertJsonPath('cards.0.session.latest_order_id', $highId)
            ->assertJsonPath('cards.1.session.latest_order_id', '01900000-0000-7000-8000-000000000004');

        $this->withToken($token)
            ->getJson('/api/v1/cashier/sessions/'.$sessions[1]->id)
            ->assertJsonPath('orders.0.id', '01900000-0000-7000-8000-000000000003')
            ->assertJsonPath('orders.1.id', '01900000-0000-7000-8000-000000000004');
    }

    #[Test]
    public function board_sorts_tables_in_natural_order_ignoring_case(): void
    {
        $restaurant = Restaurant::factory()->create();
        [, $token] = $this->cashierTokenFor($restaurant);

        foreach (['T10', 't3', 'T2', 'Bar 1', 'T1'] as $label) {
            $this->tableFor($restaurant, $label);
        }

        $response = $this->withToken($token)->getJson('/api/v1/cashier/board')->assertOk();

        $this->assertSame(['Bar 1', 'T1', 'T2', 't3', 'T10'], $response->json('cards.*.table_label'));
    }

    #[Test]
    public function a_session_without_orders_uses_the_restaurants_currency(): void
    {
        $restaurant = Restaurant::factory()->currency(Currency::Usd)->create();
        [, $token] = $this->cashierTokenFor($restaurant);
        $session = TableSession::factory()->forTable($this->tableFor($restaurant, 'T1'))->create();

        $this->withToken($token)
            ->getJson('/api/v1/cashier/board')
            ->assertJsonPath('cards.0.session.currency', 'USD')
            ->assertJsonPath('cards.0.session.item_count', 0)
            ->assertJsonPath('cards.0.session.latest_order_id', null)
            ->assertJsonPath('cards.0.session.latest_order_preview', []);

        $this->withToken($token)
            ->getJson('/api/v1/cashier/sessions/'.$session->id)
            ->assertJsonPath('currency', 'USD');
    }

    #[Test]
    public function a_session_keeps_the_currency_of_its_order_lines(): void
    {
        $restaurant = Restaurant::factory()->currency(Currency::Usd)->create();
        [, $token] = $this->cashierTokenFor($restaurant);
        $session = TableSession::factory()->forTable($this->tableFor($restaurant, 'T1'))->ended()->create();
        $this->createOrderWithLine($session, 'Tea', 200, 1);
        $restaurant->update(['currency' => Currency::Mvr]);

        $this->withToken($token)
            ->getJson('/api/v1/cashier/sessions')
            ->assertJsonPath('sessions.0.currency', 'USD');
    }

    #[Test]
    public function today_lists_open_sessions_first_then_every_ended_one(): void
    {
        $this->travelTo('2026-12-25 10:00:00');
        $restaurant = Restaurant::factory()->create();
        [, $token] = $this->cashierTokenFor($restaurant);
        $tableOne = $this->tableFor($restaurant, 'T1');
        $tableTwo = $this->tableFor($restaurant, 'T2');

        $endedFirst = TableSession::factory()->forTable($tableOne)->ended()
            ->create(['opened_at' => now()->subHours(4), 'ended_at' => now()->subHours(3)]);
        $endedLast = TableSession::factory()->forTable($tableOne)->ended(true, 1)
            ->create(['opened_at' => now()->subHours(2), 'ended_at' => now()->subHour()]);
        $this->createOrderWithLine($endedLast, 'Espresso', 400, 1);
        $openedFirst = TableSession::factory()->forTable($tableOne)->create(['opened_at' => now()->subMinutes(30)]);
        $openedLast = TableSession::factory()->forTable($tableTwo)->create(['opened_at' => now()->subMinutes(5)]);

        $response = $this->withToken($token)
            ->getJson('/api/v1/cashier/sessions')
            ->assertOk()
            ->assertJsonPath('server_time', '2026-12-25T10:00:00+00:00')
            ->assertJsonPath('sessions.2.status', 'ended')
            ->assertJsonPath('sessions.2.ended_at', '2026-12-25T09:00:00+00:00')
            ->assertJsonPath('sessions.2.unacknowledged_order_count', 1);

        $this->assertSame(
            [$openedLast->id, $openedFirst->id, $endedLast->id, $endedFirst->id],
            $response->json('sessions.*.session_id'),
        );
    }

    #[Test]
    public function today_starts_at_midnight_in_the_restaurants_timezone(): void
    {
        // 00:30 on 26 December in the Maldives (UTC+5). Midnight was 19:00 UTC.
        $this->travelTo('2026-12-25 19:30:00');
        $restaurant = Restaurant::factory()->create(['timezone' => 'Indian/Maldives']);
        [, $token] = $this->cashierTokenFor($restaurant);
        $openedYesterday = ['opened_at' => '2026-12-25 15:00:00'];

        TableSession::factory()->forTable($this->tableFor($restaurant, 'T1'))->ended()
            ->create([...$openedYesterday, 'ended_at' => '2026-12-25 18:59:59']);
        $endedAfterMidnight = TableSession::factory()->forTable($this->tableFor($restaurant, 'T2'))->ended()
            ->create([...$openedYesterday, 'ended_at' => '2026-12-25 19:00:00']);
        $stillOpen = TableSession::factory()->forTable($this->tableFor($restaurant, 'T3'))
            ->create($openedYesterday);

        $response = $this->withToken($token)->getJson('/api/v1/cashier/sessions')->assertOk();

        $this->assertSame([$stillOpen->id, $endedAfterMidnight->id], $response->json('sessions.*.session_id'));
    }

    #[Test]
    public function today_never_shows_another_restaurants_sessions(): void
    {
        $restaurant = Restaurant::factory()->create();
        [, $token] = $this->cashierTokenFor($restaurant);
        $other = Restaurant::factory()->create();
        TableSession::factory()->forTable($this->tableFor($other, 'T1'))->create();
        TableSession::factory()->forTable($this->tableFor($other, 'T2'))->ended()->create();

        $this->withToken($token)
            ->getJson('/api/v1/cashier/sessions')
            ->assertOk()
            ->assertJsonPath('sessions', []);
    }

    #[Test]
    public function a_session_of_a_deleted_table_keeps_its_label(): void
    {
        $restaurant = Restaurant::factory()->create();
        [, $token] = $this->cashierTokenFor($restaurant);
        $table = $this->tableFor($restaurant, 'T1');
        $session = TableSession::factory()->forTable($table)->ended()->create();
        $table->delete();

        $this->withToken($token)->getJson('/api/v1/cashier/board')->assertJsonPath('cards', []);
        $this->withToken($token)
            ->getJson('/api/v1/cashier/sessions')
            ->assertOk()
            ->assertJsonPath('sessions.0.table_id', (string) $table->id)
            ->assertJsonPath('sessions.0.table_label', 'T1');
        $this->withToken($token)
            ->getJson('/api/v1/cashier/sessions/'.$session->id)
            ->assertOk()
            ->assertJsonPath('table_label', 'T1');
        $this->withToken($token)
            ->postJson('/api/v1/cashier/sessions/'.$session->id.'/end')
            ->assertOk()
            ->assertJsonPath('table_label', 'T1');
    }

    #[Test]
    public function query_count_does_not_grow_with_tables_or_sessions(): void
    {
        // Sanctum stores the token's last use once per second, which adds a query.
        $this->freezeTime();
        $restaurant = Restaurant::factory()->create();
        [, $token] = $this->cashierTokenFor($restaurant);

        $addTable = function (string $label) use ($restaurant): void {
            $table = $this->tableFor($restaurant, $label);
            foreach ([TableSession::factory()->forTable($table)->ended()->create(), TableSession::factory()->forTable($table)->create()] as $session) {
                $this->createOrderWithLine($session, 'Tea', 200, 1);
                $this->createOrderWithLine($session, 'Cake', 600, 1);
            }
        };
        $countQueries = function (string $path) use ($token): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->withToken($token)->getJson($path)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $addTable('T1');
        // The first request stores the token's last use.
        $countQueries('/api/v1/cashier/board');
        $board = $countQueries('/api/v1/cashier/board');
        $today = $countQueries('/api/v1/cashier/sessions');

        foreach (['T2', 'T3', 'T4'] as $label) {
            $addTable($label);
        }

        $this->assertSame($board, $countQueries('/api/v1/cashier/board'));
        $this->assertSame($today, $countQueries('/api/v1/cashier/sessions'));
    }

    #[Test]
    public function session_detail_returns_orders_grouped_with_line_snapshots(): void
    {
        $restaurant = Restaurant::factory()->create();
        [, $token] = $this->cashierTokenFor($restaurant);

        $table = DiningTable::factory()->create(['restaurant_id' => $restaurant->id]);
        $session = TableSession::factory()->forTable($table)->create();
        $this->createOrderWithLine($session, 'Burger', 1200, 1);

        $this->withToken($token)
            ->getJson('/api/v1/cashier/sessions/'.$session->id)
            ->assertOk()
            ->assertJsonPath('session_id', $session->id)
            ->assertJsonPath('status', 'open')
            ->assertJsonPath('session_total_minor', 1200)
            ->assertJsonPath('has_unacknowledged_orders', true)
            ->assertJsonCount(1, 'orders')
            ->assertJsonPath('orders.0.lines.0.product_name', 'Burger')
            ->assertJsonPath('orders.0.lines.0.line_total_minor', 1200);
    }

    #[Test]
    public function accept_order_acknowledges_all_unacknowledged_orders(): void
    {
        Event::fake([OrderAcknowledged::class]);

        $restaurant = Restaurant::factory()->create();
        [, $token] = $this->cashierTokenFor($restaurant);

        $table = DiningTable::factory()->create(['restaurant_id' => $restaurant->id]);
        $session = TableSession::factory()->forTable($table)->create();
        $orderOne = $this->createOrderWithLine($session, 'Tea', 200, 1);
        $orderTwo = $this->createOrderWithLine($session, 'Cake', 600, 1);

        $this->withToken($token)
            ->postJson('/api/v1/cashier/sessions/'.$session->id.'/accept')
            ->assertOk()
            ->assertJsonPath('has_unacknowledged_orders', false);

        $this->assertNotNull($orderOne->refresh()->acknowledged_at);
        $this->assertNotNull($orderTwo->refresh()->acknowledged_at);

        Event::assertDispatched(OrderAcknowledged::class);
    }

    #[Test]
    public function accept_order_on_already_ended_session_returns_conflict(): void
    {
        $restaurant = Restaurant::factory()->create();
        [, $token] = $this->cashierTokenFor($restaurant);

        $table = DiningTable::factory()->create(['restaurant_id' => $restaurant->id]);
        $session = TableSession::factory()->forTable($table)->ended()->create();

        $this->withToken($token)
            ->postJson('/api/v1/cashier/sessions/'.$session->id.'/accept')
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'conflict');
    }

    #[Test]
    public function end_session_without_confirm_rejects_when_unacknowledged_orders_remain(): void
    {
        $restaurant = Restaurant::factory()->create();
        [, $token] = $this->cashierTokenFor($restaurant);

        $table = DiningTable::factory()->create(['restaurant_id' => $restaurant->id]);
        $session = TableSession::factory()->forTable($table)->create();
        $this->createOrderWithLine($session, 'Soup', 800, 1);

        $this->withToken($token)
            ->postJson('/api/v1/cashier/sessions/'.$session->id.'/end')
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'conflict');

        $this->assertSame(SessionStatus::Open, $session->refresh()->status);
    }

    #[Test]
    public function end_session_with_confirm_ends_and_records_unacknowledged_signal(): void
    {
        Event::fake([SessionEnded::class]);

        $restaurant = Restaurant::factory()->create();
        [, $token] = $this->cashierTokenFor($restaurant);

        $table = DiningTable::factory()->create(['restaurant_id' => $restaurant->id]);
        $session = TableSession::factory()->forTable($table)->create();
        $this->createOrderWithLine($session, 'Soup', 800, 1);

        $this->withToken($token)
            ->postJson('/api/v1/cashier/sessions/'.$session->id.'/end', ['confirm_unacknowledged' => true])
            ->assertOk()
            ->assertJsonPath('status', 'ended');

        $session->refresh();
        $this->assertSame(SessionStatus::Ended, $session->status);
        $this->assertTrue($session->ended_with_unacknowledged);
        $this->assertSame(1, $session->unacknowledged_count_at_end);

        Event::assertDispatched(SessionEnded::class);
    }

    #[Test]
    public function end_session_with_no_unacknowledged_orders_does_not_require_confirm(): void
    {
        $restaurant = Restaurant::factory()->create();
        [, $token] = $this->cashierTokenFor($restaurant);

        $table = DiningTable::factory()->create(['restaurant_id' => $restaurant->id]);
        $session = TableSession::factory()->forTable($table)->create();
        $order = $this->createOrderWithLine($session, 'Soup', 800, 1);
        $order->update(['acknowledged_at' => now()]);

        $this->withToken($token)
            ->postJson('/api/v1/cashier/sessions/'.$session->id.'/end')
            ->assertOk()
            ->assertJsonPath('status', 'ended');

        $this->assertFalse($session->refresh()->ended_with_unacknowledged);
    }

    #[Test]
    public function ending_an_already_ended_session_is_idempotent(): void
    {
        $restaurant = Restaurant::factory()->create();
        [, $token] = $this->cashierTokenFor($restaurant);

        $table = DiningTable::factory()->create(['restaurant_id' => $restaurant->id]);
        $session = TableSession::factory()->forTable($table)->ended()->create();
        $endedAt = $session->ended_at;

        $this->withToken($token)
            ->postJson('/api/v1/cashier/sessions/'.$session->id.'/end')
            ->assertOk()
            ->assertJsonPath('status', 'ended');

        $this->assertEquals($endedAt, $session->refresh()->ended_at);
    }

    #[Test]
    public function accept_and_end_lock_the_session_before_reading_its_orders(): void
    {
        $lifecycle = app(SessionLifecycleService::class);
        $table = DiningTable::factory()->create();

        foreach ([
            fn (TableSession $session): TableSession => $lifecycle->acceptOrders($session),
            fn (TableSession $session): TableSession => $lifecycle->endSession($session, false),
        ] as $action) {
            $session = TableSession::factory()->forTable($table)->create();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $action($session);
            DB::disableQueryLog();

            $firstQuery = DB::getQueryLog()[0]['query'];
            $this->assertStringContainsString('from "table_sessions"', $firstQuery);
            $this->assertStringEndsWith('for update', $firstQuery);
            $session->delete();
        }
    }

    #[Test]
    public function accept_and_end_notice_a_session_that_ended_after_it_was_loaded(): void
    {
        Event::fake([OrderAcknowledged::class, SessionEnded::class]);

        $lifecycle = app(SessionLifecycleService::class);
        $session = TableSession::factory()->forTable(DiningTable::factory()->create())->create();
        $order = $this->createOrderWithLine($session, 'Soup', 800, 1);
        TableSession::query()->whereKey($session->id)->update([
            'status' => SessionStatus::Ended,
            'ended_at' => '2026-12-25 10:00:00',
        ]);
        $this->assertTrue($session->isOpen());

        $ended = $lifecycle->endSession($session, true);

        $this->assertSame('2026-12-25 10:00:00', $ended->ended_at->toDateTimeString());
        $this->assertFalse($ended->ended_with_unacknowledged);
        Event::assertNotDispatched(SessionEnded::class);

        try {
            $lifecycle->acceptOrders($session);
            $this->fail('Accepted orders on an ended session.');
        } catch (SessionAlreadyEndedException) {
            $this->assertNull($order->refresh()->acknowledged_at);
            Event::assertNotDispatched(OrderAcknowledged::class);
        }
    }

    #[Test]
    public function cross_tenant_session_access_is_hidden(): void
    {
        $restaurantA = Restaurant::factory()->create();
        $restaurantB = Restaurant::factory()->create();
        [, $token] = $this->cashierTokenFor($restaurantA);

        $tableB = DiningTable::factory()->create(['restaurant_id' => $restaurantB->id]);
        $sessionB = TableSession::factory()->forTable($tableB)->create();

        $this->withToken($token)
            ->getJson('/api/v1/cashier/sessions/'.$sessionB->id)
            ->assertNotFound()
            ->assertJsonPath('error.code', 'not_found');
    }

    #[Test]
    public function invalid_or_revoked_token_is_rejected(): void
    {
        $this->withToken('not-a-real-token')
            ->getJson('/api/v1/cashier/board')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'unauthorized');

        // Without an Accept header, Laravel would redirect to a login page.
        $this->withToken('not-a-real-token')
            ->get('/api/v1/cashier/board')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'unauthorized');
    }

    /**
     * @return array{0: User, 1: string}
     */
    private function cashierTokenFor(Restaurant $restaurant): array
    {
        $owner = User::factory()->owner($restaurant)->create([
            'cashier_password' => Hash::make('cashier-password'),
        ]);

        $token = $owner->createToken(User::CASHIER_TOKEN_NAME, [User::CASHIER_TOKEN_ABILITY])->plainTextToken;

        return [$owner, $token];
    }

    private function assertInstructionsFlag(string $token, bool $expected): void
    {
        $this->withToken($token)
            ->getJson('/api/v1/cashier/board')
            ->assertOk()
            ->assertJsonPath('cards.0.session.has_unacknowledged_instructions', $expected);
        $this->withToken($token)
            ->getJson('/api/v1/cashier/sessions')
            ->assertOk()
            ->assertJsonPath('sessions.0.has_unacknowledged_instructions', $expected);
    }

    private function createOrderWithLine(TableSession $session, string $name, int $unitPriceMinor, int $quantity): Order
    {
        $order = Order::factory()->forSession($session)->create();

        $this->addLine($order, $name, $unitPriceMinor, $quantity);

        return $order;
    }

    private function addLine(Order $order, string $name, int $unitPriceMinor, int $quantity): void
    {
        OrderLine::factory()->create([
            'order_id' => $order->id,
            'name' => $name,
            'unit_price_minor' => $unitPriceMinor,
            'currency' => $order->restaurant->currency,
            'quantity' => $quantity,
        ]);
    }

    private function tableFor(Restaurant $restaurant, string $label): DiningTable
    {
        return DiningTable::factory()->create(['restaurant_id' => $restaurant->id, 'label' => $label]);
    }
}
