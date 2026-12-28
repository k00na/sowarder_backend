<?php

namespace App\Services;

use App\Models\User;
use Filament\Facades\Filament;
use Filament\Panel;

class DemoQuickLogin
{
    public function enabled(): bool
    {
        return (bool) config('sowarder.demo_quick_login_enabled', false);
    }

    public function panelUser(?Panel $panel = null): ?User
    {
        if (! $this->enabled()) {
            return null;
        }

        $panel ??= Filament::getCurrentOrDefaultPanel();
        $email = $panel?->getId() === 'admin'
            ? (string) config('sowarder.demo_quick_login_admin_email')
            : (string) config('sowarder.demo_quick_login_owner_email');

        $user = User::query()
            ->with('restaurant')
            ->where('email', $email)
            ->first();

        if ($user === null || $panel === null || ! $user->canAccessPanel($panel)) {
            return null;
        }

        return $user;
    }

    public function cashierEmail(): string
    {
        return (string) config('sowarder.demo_quick_login_owner_email');
    }
}
