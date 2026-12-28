<?php

namespace App\Providers;

use App\Filament\Auth\Login;
use App\Models\DiningTable;
use App\Models\TableSession;
use App\Models\User;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Route::bind('diningTable', function (string $value): DiningTable {
            $query = DiningTable::query()->whereKey($value);

            /** @var User|null $user */
            $user = auth('sanctum')->user() ?? auth()->user();

            if ($user !== null && ! $user->isPlatformSuperAdmin()) {
                $query->where('restaurant_id', $user->restaurant_id);
            }

            return $query->firstOrFail();
        });

        Route::bind('tableSession', function (string $value): TableSession {
            $query = TableSession::query()->whereKey($value);

            /** @var User|null $user */
            $user = auth('sanctum')->user() ?? auth()->user();

            if ($user !== null && ! $user->isPlatformSuperAdmin()) {
                $query->where('restaurant_id', $user->restaurant_id);
            }

            return $query->firstOrFail();
        });

        $this->configureGuestRateLimiters();
        $this->configureCashierRateLimiters();

        FilamentView::registerRenderHook(
            PanelsRenderHook::SIMPLE_PAGE_END,
            fn (): string => view('filament.demo-quick-login')->render(),
            scopes: Login::class,
        );
    }

    /**
     * ~10 order submits/minute per table token, ~30/minute per IP; a lighter
     * per-IP limit on menu reads to discourage scraping without blocking
     * normal guest browsing.
     */
    private function configureGuestRateLimiters(): void
    {
        RateLimiter::for('guest-order', function (Request $request): array {
            return [
                Limit::perMinute(10)->by('guest-order-table:'.$request->route('table_token')),
                Limit::perMinute(30)->by('guest-order-ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('guest-menu', function (Request $request): Limit {
            return Limit::perMinute(60)->by('guest-menu-ip:'.$request->ip());
        });
    }

    /**
     * Slows password guessing from one address. There is no limit by email
     * alone, because that would let anyone lock a restaurant out.
     */
    private function configureCashierRateLimiters(): void
    {
        RateLimiter::for('cashier-login', function (Request $request): array {
            // Runs before validation, so the email can be missing or not a string.
            $email = $request->input('email');
            $email = is_string($email) ? Str::lower(trim($email)) : '';

            return [
                Limit::perMinute(5)->by('cashier-login-email-ip:'.$email.'|'.$request->ip()),
                Limit::perMinute(20)->by('cashier-login-ip:'.$request->ip()),
            ];
        });
    }
}
