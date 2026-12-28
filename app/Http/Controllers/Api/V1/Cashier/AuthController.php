<?php

namespace App\Http\Controllers\Api\V1\Cashier;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Cashier\LoginRequest;
use App\Models\User;
use App\Services\CashierAuthService;
use App\Services\DemoQuickLogin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AuthController extends Controller
{
    public function __construct(
        private readonly CashierAuthService $cashierAuth,
        private readonly DemoQuickLogin $demoQuickLogin,
    ) {}

    public function login(LoginRequest $request): JsonResponse
    {
        ['user' => $user, 'token' => $token] = $this->cashierAuth->login(
            $request->string('email')->toString(),
            $request->string('cashier_password')->toString(),
        );

        return $this->tokenResponse($user, $token->plainTextToken);
    }

    public function demoLogin(): JsonResponse
    {
        if (! $this->demoQuickLogin->enabled()) {
            return response()->json([
                'error' => [
                    'code' => 'not_found',
                    'message' => 'Resource not found.',
                ],
            ], Response::HTTP_NOT_FOUND);
        }

        ['user' => $user, 'token' => $token] = $this->cashierAuth->loginDemoOwner(
            $this->demoQuickLogin->cashierEmail(),
        );

        return $this->tokenResponse($user, $token->plainTextToken);
    }

    public function logout(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $this->cashierAuth->logout($user);

        return response()->noContent();
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->loadMissing('restaurant');

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ],
            'restaurant' => [
                'id' => $user->restaurant_id,
                'name' => $user->restaurant?->name,
                'currency' => $user->restaurant?->currency?->value,
                'timezone' => $user->restaurant?->timezone,
                'enabled' => $user->restaurant?->isEnabled(),
            ],
        ]);
    }

    private function tokenResponse(User $user, string $plainTextToken): JsonResponse
    {
        return response()->json([
            'token' => $plainTextToken,
            'token_type' => 'Bearer',
            'restaurant' => [
                'id' => $user->restaurant_id,
                'name' => $user->restaurant?->name,
                'currency' => $user->restaurant?->currency?->value,
                'timezone' => $user->restaurant?->timezone,
            ],
        ]);
    }
}
