<?php

namespace App\Services;

use App\Enums\SessionStatus;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Restaurant;
use App\Models\TableSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class CashierBoardService
{
    private const PREVIEW_LINE_LIMIT = 2;

    /**
     * Table-grid board: one card per table, with its open session if it has one.
     *
     * @return array<int, array<string, mixed>>
     */
    public function board(Restaurant $restaurant, string $occupancy): array
    {
        $cards = DiningTable::query()
            ->where('restaurant_id', $restaurant->id)
            ->with(['openSession.orders.lines'])
            ->orderBy('id')
            ->get()
            // PostgreSQL would sort T10 before T2.
            ->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)
            ->map(fn (DiningTable $table): array => $this->buildCard($table, $restaurant));

        return $this->filterByOccupancy($cards, $occupancy)->values()->all();
    }

    /**
     * Every open session, plus every session that ended today in the
     * restaurant's timezone. Open sessions first (newest opened first), then
     * ended ones (latest ended first).
     *
     * @return array<int, array<string, mixed>>
     */
    public function todaySessions(Restaurant $restaurant): array
    {
        $startOfDay = now($restaurant->timezone)->startOfDay()->utc();

        [$open, $ended] = TableSession::query()
            ->where('restaurant_id', $restaurant->id)
            ->where(fn (Builder $query): Builder => $query
                ->where('status', SessionStatus::Open)
                ->orWhere('ended_at', '>=', $startOfDay))
            ->with(['diningTable', 'orders.lines'])
            ->get()
            ->partition(fn (TableSession $session): bool => $session->isOpen());

        return $open->sortBy([['opened_at', 'desc'], ['id', 'desc']])
            ->concat($ended->sortBy([['ended_at', 'desc'], ['id', 'desc']]))
            ->map(fn (TableSession $session): array => $this->sessionSummary($session, $session->diningTable, $restaurant))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function sessionDetail(TableSession $session): array
    {
        $session->loadMissing(['restaurant', 'diningTable', 'orders.lines']);

        $orders = $this->oldestFirst($session->orders);

        return [
            'session_id' => $session->id,
            'table_label' => $session->diningTable->label,
            'status' => $session->status->value,
            'opened_at' => $session->opened_at?->toIso8601String(),
            'ended_at' => $session->ended_at?->toIso8601String(),
            'ended_with_unacknowledged' => $session->ended_with_unacknowledged,
            'unacknowledged_count_at_end' => $session->unacknowledged_count_at_end,
            'currency' => $this->resolveCurrency($orders, $session->restaurant),
            'session_total_minor' => $session->totalMinor(),
            'has_unacknowledged_orders' => $this->hasUnacknowledged($orders),
            'orders' => $orders->map(fn (Order $order): array => $this->orderPayload($order))->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildCard(DiningTable $table, Restaurant $restaurant): array
    {
        $session = $table->openSession;

        $card = [
            'table_id' => (string) $table->id,
            'table_label' => $table->label,
            'state' => $this->deriveState($session),
        ];

        if ($session !== null) {
            $card['session'] = $this->sessionSummary($session, $table, $restaurant);
        }

        return $card;
    }

    /**
     * Shared by the board and Today's Sessions, so clients map it once.
     * Callers must eager-load `orders.lines`.
     *
     * @return array<string, mixed>
     */
    private function sessionSummary(TableSession $session, DiningTable $table, Restaurant $restaurant): array
    {
        $orders = $this->oldestFirst($session->orders);
        $latestOrder = $orders->last();

        return [
            'session_id' => $session->id,
            'table_id' => (string) $table->id,
            'table_label' => $table->label,
            'status' => $session->status->value,
            'opened_at' => $session->opened_at->toIso8601String(),
            'ended_at' => $session->ended_at?->toIso8601String(),
            'currency' => $this->resolveCurrency($orders, $restaurant),
            'session_total_minor' => $session->totalMinor(),
            'order_count' => $orders->count(),
            'unacknowledged_order_count' => $orders->reject(fn (Order $order): bool => $order->isAcknowledged())->count(),
            'has_unacknowledged_instructions' => $this->hasUnacknowledgedInstructions($orders),
            'item_count' => $session->itemCount(),
            'latest_order_id' => $latestOrder?->id,
            'latest_order_preview' => $latestOrder === null ? [] : $this->linePreview($latestOrder),
        ];
    }

    private function deriveState(?TableSession $liveSession): string
    {
        if ($liveSession === null) {
            return 'vacant';
        }

        return $this->hasUnacknowledged($liveSession->orders)
            ? 'occupied_unacknowledged'
            : 'occupied_acknowledged';
    }

    /**
     * @param  Collection<int, Order>  $orders
     */
    private function hasUnacknowledged(Collection $orders): bool
    {
        return $orders->contains(fn (Order $order): bool => ! $order->isAcknowledged());
    }

    /**
     * Whitespace-only instructions do not count.
     *
     * @param  Collection<int, Order>  $orders
     */
    private function hasUnacknowledgedInstructions(Collection $orders): bool
    {
        return $orders->contains(fn (Order $order): bool => ! $order->isAcknowledged()
            && Str::trim((string) $order->instructions) !== '');
    }

    /**
     * `submitted_at` stores whole seconds, so `id` (a time-ordered UUID)
     * breaks ties.
     *
     * @param  Collection<int, Order>  $orders
     * @return Collection<int, Order>
     */
    private function oldestFirst(Collection $orders): Collection
    {
        return $orders->sortBy([['submitted_at', 'asc'], ['id', 'asc']])->values();
    }

    /**
     * @return array<int, array{quantity: int, product_name: string}>
     */
    private function linePreview(Order $order): array
    {
        return $order->lines
            ->sortBy('id')
            ->take(self::PREVIEW_LINE_LIMIT)
            ->map(fn (OrderLine $line): array => [
                'quantity' => $line->quantity,
                'product_name' => $line->name,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function orderPayload(Order $order): array
    {
        return [
            'id' => $order->id,
            'order_reference' => $order->order_reference,
            'submitted_at' => $order->submitted_at?->toIso8601String(),
            'acknowledged_at' => $order->acknowledged_at?->toIso8601String(),
            'special_instructions' => $order->instructions,
            'total_minor' => $order->lines->sum(fn (OrderLine $line): int => $line->lineTotalMinor()),
            'lines' => $order->lines->sortBy('id')->values()->map(fn (OrderLine $line): array => [
                'quantity' => $line->quantity,
                'product_name' => $line->name,
                'unit_price_minor' => $line->unit_price_minor,
                'currency' => $line->currency->value,
                'line_total_minor' => $line->lineTotalMinor(),
            ])->all(),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $cards
     * @return Collection<int, array<string, mixed>>
     */
    private function filterByOccupancy(Collection $cards, string $occupancy): Collection
    {
        return match ($occupancy) {
            'occupied' => $cards->reject(fn (array $card): bool => $card['state'] === 'vacant'),
            'vacant' => $cards->filter(fn (array $card): bool => $card['state'] === 'vacant'),
            default => $cards,
        };
    }

    /**
     * @param  Collection<int, Order>  $orders
     */
    private function resolveCurrency(Collection $orders, Restaurant $restaurant): string
    {
        $line = $orders->flatMap(fn (Order $order): Collection => $order->lines)->first();

        return ($line?->currency ?? $restaurant->currency)->value;
    }
}
