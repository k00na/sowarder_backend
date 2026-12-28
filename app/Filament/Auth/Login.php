<?php

namespace App\Filament\Auth;

use App\Services\DemoQuickLogin;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Illuminate\Contracts\Support\Htmlable;

class Login extends BaseLogin
{
    public function getSubheading(): string|Htmlable|null
    {
        if (filled($this->userUndertakingMultiFactorAuthentication)) {
            return parent::getSubheading();
        }

        if (filament()->getId() === 'admin') {
            return 'Platform admin';
        }

        return null;
    }

    public function demoQuickLogin(): ?LoginResponse
    {
        $user = app(DemoQuickLogin::class)->panelUser();

        if ($user === null) {
            return null;
        }

        try {
            $this->rateLimit(5);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return null;
        }

        Filament::auth()->login($user, remember: true);
        session()->regenerate();

        return app(LoginResponse::class);
    }
}
