<?php

namespace App\Http\Controllers\Api\V1\Guest;

use App\Http\Controllers\Controller;
use App\Services\DiningTableTokenResolver;
use App\Services\SessionLifecycleService;
use App\Services\TableSessionResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class GuestDemoResetController extends Controller
{
    public function __construct(
        private readonly DiningTableTokenResolver $tokenResolver,
        private readonly TableSessionResolver $sessionResolver,
        private readonly SessionLifecycleService $lifecycle,
    ) {}

    public function store(string $tableToken): Response|JsonResponse
    {
        $enabled = (bool) config('sowarder.demo_reset_enabled', false);
        $allowedToken = (string) config('sowarder.demo_reset_token', '');

        if (! $enabled || $allowedToken === '' || ! hash_equals($allowedToken, $tableToken)) {
            return response()->json([
                'error' => [
                    'code' => 'not_found',
                    'message' => 'Resource not found.',
                ],
            ], Response::HTTP_NOT_FOUND);
        }

        $table = $this->tokenResolver->resolve($tableToken);
        $currentSession = $this->sessionResolver->currentOpen($table);

        if ($currentSession !== null) {
            $this->lifecycle->endSession($currentSession, confirmUnacknowledged: true);
        }

        return response()->noContent();
    }
}
