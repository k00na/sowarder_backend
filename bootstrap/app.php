<?php

use App\Exceptions\DomainException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Render (and any TLS-terminating reverse proxy) sets X-Forwarded-*.
        // Without this, Filament login cookies/CSRF treat the request as http
        // and bounce the user back to the login form.
        $middleware->trustProxies(at: '*');

        // The API has no login page to redirect to. Without this, a request
        // without `Accept: application/json` fails with a 500 instead of a 401.
        $middleware->redirectGuestsTo(
            fn (Request $request): ?string => $request->is('api/*') ? null : route('login'),
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );

        $exceptions->render(function (DomainException $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json($exception->toErrorArray(), $exception->status);
            }
        });

        $exceptions->render(function (ValidationException $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'error' => [
                        'code' => 'validation_failed',
                        'message' => $exception->getMessage(),
                        'details' => $exception->errors(),
                    ],
                ], $exception->status);
            }
        });

        $exceptions->render(function (TooManyRequestsHttpException $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'error' => [
                        'code' => 'rate_limited',
                        'message' => $exception->getMessage() ?: 'Too many requests.',
                    ],
                ], Response::HTTP_TOO_MANY_REQUESTS, $exception->getHeaders());
            }
        });

        $exceptions->render(function (AuthenticationException $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'error' => [
                        'code' => 'unauthorized',
                        'message' => $exception->getMessage(),
                    ],
                ], Response::HTTP_UNAUTHORIZED);
            }
        });

        // Laravel turns authorization and missing-model errors into these.
        $exceptions->render(function (HttpExceptionInterface $exception, Request $request) {
            [$code, $message] = match ($exception->getStatusCode()) {
                Response::HTTP_UNAUTHORIZED => ['unauthorized', 'Unauthenticated.'],
                Response::HTTP_FORBIDDEN => ['forbidden', 'This action is not allowed.'],
                Response::HTTP_NOT_FOUND => ['not_found', 'Resource not found.'],
                default => [null, null],
            };

            if ($code !== null && $request->is('api/*')) {
                return response()->json([
                    'error' => ['code' => $code, 'message' => $message],
                ], $exception->getStatusCode(), $exception->getHeaders());
            }
        });
    })->create();
