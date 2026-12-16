<?php

namespace Tests\Feature\Api;

use App\Enums\Currency;
use App\Enums\RestaurantStatus;
use App\Enums\SessionStatus;
use App\Models\DiningTable;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\TableSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class GuestSessionTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function session_returns_zeroed_empty_bill_for_a_vacant_table(): void
    {
        $restaurant = Restaurant::factory()->create(['currency' => Currency::Mvr]);
        $table = DiningTable::factory()->create(['restaurant_id' => $restaurant->id]);

        $response = $this->getJson("/api/v1/guest/tables/{$table->token}/session");

        $response->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson([
                'session_id' => null,
                'currency' => 'MVR',
                'total_minor' => 0,
                'item_count' => 0,
                'orders' => [],
            ]);
    }

    #[Test]
    public function session_returns_multi_order_shared_bill_without_kitchen_status_fields(): void
    {
        $restaurant = Restaurant::factory()->create(['currency' => Currency::Mvr]);
        $table = DiningTable::factory()->create(['restaurant_id' => $restaurant->id]);
        $calamari = Product::factory()->forRestaurant($restaurant)->create([
            'name' => 'Crispy Calamari',
            'price_minor' => 16500,
        ]);
        $juice = Product::factory()->forRestaurant($restaurant)->create([
            'name' => 'Mango Juice',
            'price_minor' => 7500,
        ]);

        $first = $this->postJson("/api/v1/guest/tables/{$table->token}/orders", [
            'idempotency_key' => (string) Str::uuid(),
            'expected_session_id' => null,
            'special_instructions' => 'Extra lemon',
            'lines' => [
                ['product_id' => $calamari->id, 'quantity' => 2],
            ],
        ])->assertCreated();

        $second = $this->postJson("/api/v1/guest/tables/{$table->token}/orders", [
            'idempotency_key' => (string) Str::uuid(),
            'expected_session_id' => $first->json('session_id'),
            'special_instructions' => null,
            'lines' => [
                ['product_id' => $juice->id, 'quantity' => 1],
            ],
        ])->assertCreated();

        $response = $this->getJson("/api/v1/guest/tables/{$table->token}/session");

        $response->assertOk()
            ->assertJsonPath('session_id', $first->json('session_id'))
            ->assertJsonPath('currency', 'MVR')
            ->assertJsonPath('total_minor', 40500)
            ->assertJsonPath('item_count', 3)
            ->assertJsonCount(2, 'orders')
            ->assertJsonPath('orders.0.order_reference', $first->json('order_reference'))
            ->assertJsonPath('orders.0.total_minor', 33000)
            ->assertJsonPath('orders.0.special_instructions', 'Extra lemon')
            ->assertJsonPath('orders.0.lines.0', [
                'product_name' => 'Crispy Calamari',
                'quantity' => 2,
                'unit_price_minor' => 16500,
                'line_total_minor' => 33000,
            ])
            ->assertJsonPath('orders.1.order_reference', $second->json('order_reference'))
            ->assertJsonPath('orders.1.total_minor', 7500)
            ->assertJsonPath('orders.1.special_instructions', null)
            ->assertJsonPath('orders.1.lines.0', [
                'product_name' => 'Mango Juice',
                'quantity' => 1,
                'unit_price_minor' => 7500,
                'line_total_minor' => 7500,
            ]);

        $this->assertArrayNotHasKey('acknowledged_at', $response->json('orders.0'));
        $this->assertArrayNotHasKey('status', $response->json('orders.0'));

        // Menu also exposes the item count for the top-right bill pill.
        $this->getJson("/api/v1/guest/tables/{$table->token}/menu")
            ->assertOk()
            ->assertJsonPath('current_session_total_minor', 40500)
            ->assertJsonPath('current_session_item_count', 3);
    }

    #[Test]
    public function session_ignores_ended_sessions(): void
    {
        $table = DiningTable::factory()->create();
        $product = Product::factory()->forRestaurant($table->restaurant)->create(['price_minor' => 12000]);

        $this->postJson("/api/v1/guest/tables/{$table->token}/orders", [
            'idempotency_key' => (string) Str::uuid(),
            'expected_session_id' => null,
            'special_instructions' => null,
            'lines' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertCreated();

        TableSession::query()->update([
            'status' => SessionStatus::Ended,
            'ended_at' => now(),
        ]);

        $this->getJson("/api/v1/guest/tables/{$table->token}/session")
            ->assertOk()
            ->assertJsonPath('session_id', null)
            ->assertJsonPath('total_minor', 0)
            ->assertJsonPath('item_count', 0)
            ->assertJsonCount(0, 'orders');

        $this->getJson("/api/v1/guest/tables/{$table->token}/menu")
            ->assertOk()
            ->assertJsonPath('current_session_item_count', 0);
    }

    #[Test]
    public function session_rejects_invalid_token_and_disabled_restaurant(): void
    {
        $this->getJson('/api/v1/guest/tables/nonexistent-token-000000000000/session')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'not_found');

        $restaurant = Restaurant::factory()->disabled()->create();
        $table = DiningTable::factory()->create(['restaurant_id' => $restaurant->id]);

        $this->getJson("/api/v1/guest/tables/{$table->token}/session")
            ->assertForbidden()
            ->assertJsonPath('error.code', 'restaurant_disabled');
    }

    #[Test]
    public function demo_reset_is_hidden_when_disabled(): void
    {
        config(['sowarder.demo_reset_enabled' => false, 'sowarder.demo_reset_token' => 'test']);

        $table = DiningTable::factory()->create(['token' => 'test']);

        $this->postJson("/api/v1/guest/tables/{$table->token}/demo-reset")
            ->assertNotFound()
            ->assertJsonPath('error.code', 'not_found');
    }

    #[Test]
    public function demo_reset_rejects_non_demo_tokens_even_when_enabled(): void
    {
        config(['sowarder.demo_reset_enabled' => true, 'sowarder.demo_reset_token' => 'test']);

        $table = DiningTable::factory()->create(['token' => 'not-the-demo-token']);

        $this->postJson("/api/v1/guest/tables/{$table->token}/demo-reset")
            ->assertNotFound()
            ->assertJsonPath('error.code', 'not_found');
    }

    #[Test]
    public function demo_reset_ends_open_session_with_unacknowledged_orders_and_is_idempotent(): void
    {
        config(['sowarder.demo_reset_enabled' => true, 'sowarder.demo_reset_token' => 'test']);

        $restaurant = Restaurant::factory()->create(['currency' => Currency::Mvr]);
        $table = DiningTable::factory()->create([
            'restaurant_id' => $restaurant->id,
            'token' => 'test',
        ]);
        $product = Product::factory()->forRestaurant($restaurant)->create(['price_minor' => 16500]);

        $this->postJson('/api/v1/guest/tables/test/orders', [
            'idempotency_key' => (string) Str::uuid(),
            'expected_session_id' => null,
            'special_instructions' => null,
            'lines' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertCreated();

        $this->postJson('/api/v1/guest/tables/test/demo-reset')
            ->assertNoContent();

        $this->getJson('/api/v1/guest/tables/test/menu')
            ->assertOk()
            ->assertJsonPath('current_session_id', null)
            ->assertJsonPath('current_session_total_minor', null)
            ->assertJsonPath('current_session_item_count', 0);

        $this->getJson('/api/v1/guest/tables/test/session')
            ->assertOk()
            ->assertJsonPath('session_id', null)
            ->assertJsonPath('total_minor', 0)
            ->assertJsonCount(0, 'orders');

        // Calling again on an already-vacant table is idempotent.
        $this->postJson('/api/v1/guest/tables/test/demo-reset')
            ->assertNoContent();
    }

    #[Test]
    public function demo_reset_rejects_disabled_restaurant(): void
    {
        config(['sowarder.demo_reset_enabled' => true, 'sowarder.demo_reset_token' => 'test']);

        $restaurant = Restaurant::factory()->create(['status' => RestaurantStatus::Disabled]);
        DiningTable::factory()->create([
            'restaurant_id' => $restaurant->id,
            'token' => 'test',
        ]);

        $this->postJson('/api/v1/guest/tables/test/demo-reset')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'restaurant_disabled');
    }
}
