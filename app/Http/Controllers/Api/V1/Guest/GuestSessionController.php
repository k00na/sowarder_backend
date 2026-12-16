<?php

namespace App\Http\Controllers\Api\V1\Guest;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderLine;
use App\Services\DiningTableTokenResolver;
use App\Services\TableSessionResolver;
use Illuminate\Http\JsonResponse;

class GuestSessionController extends Controller
{
    public function __construct(
        private readonly DiningTableTokenResolver $tokenResolver,
        private readonly TableSessionResolver $sessionResolver,
    ) {}

    public function show(string $tableToken): JsonResponse
    {
        $table = $this->tokenResolver->resolve($tableToken);
        $restaurant = $table->restaurant;

        $currentSession = $this->sessionResolver->currentOpen($table);

        if ($currentSession === null) {
            return response()->json([
                'session_id' => null,
                'currency' => $restaurant->currency->value,
                'total_minor' => 0,
                'item_count' => 0,
                'orders' => [],
            ])->header('Cache-Control', 'no-store');
        }

        $currentSession->loadMissing('orders.lines');
        $orders = $currentSession->orders->sortBy('submitted_at')->values();

        return response()->json([
            'session_id' => $currentSession->id,
            'currency' => $restaurant->currency->value,
            'total_minor' => $currentSession->totalMinor(),
            'item_count' => $currentSession->itemCount(),
            'orders' => $orders->map(fn (Order $order): array => [
                'order_reference' => $order->order_reference,
                'created_at' => ($order->submitted_at ?? $order->created_at)?->toIso8601String(),
                'total_minor' => $order->lines->sum(fn (OrderLine $line): int => $line->lineTotalMinor()),
                'special_instructions' => $order->instructions,
                'lines' => $order->lines->map(fn (OrderLine $line): array => [
                    'product_name' => $line->name,
                    'quantity' => $line->quantity,
                    'unit_price_minor' => $line->unit_price_minor,
                    'line_total_minor' => $line->lineTotalMinor(),
                ])->all(),
            ])->all(),
        ])->header('Cache-Control', 'no-store');
    }
}
