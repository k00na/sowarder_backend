<?php

use App\Models\User;
use Database\Seeders\DemoRestaurantSeeder;
use Illuminate\Console\Command;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('sowarder:demo-harbor-a1-token', function () {
    $table = DemoRestaurantSeeder::assignHarborGrillA1DemoToken();

    if ($table === null) {
        $this->error('Harbor Grill A1 not found. Seed demo restaurants first: ./vendor/bin/sail artisan db:seed');

        return Command::FAILURE;
    }

    $this->info('Harbor Grill A1 token is test.');
    $this->line('Desktop: http://localhost:5173/test');
    $this->line('Phone:   http://<vite-network-ip>:5173/test');

    return Command::SUCCESS;
})->purpose('Set Harbor Grill A1 QR token to test for local guest-PWA demo');

// The panels have no page for this, and the demo sends no email.
Artisan::command('sowarder:set-panel-password {email}', function (string $email) {
    $user = User::query()->where('email', $email)->first();

    if ($user === null) {
        $this->error("No user with the email {$email}.");

        return Command::FAILURE;
    }

    // Shows whether this is the local database or the demo.
    $this->line('Database host: '.$user->getConnection()->getConfig('host'));

    $password = (string) $this->secret('New panel password, at least 12 characters');

    if (mb_strlen($password) < 12) {
        $this->error('The password is too short. Nothing was changed.');

        return Command::FAILURE;
    }

    if ($password !== $this->secret('Repeat the new password')) {
        $this->error('The passwords differ. Nothing was changed.');

        return Command::FAILURE;
    }

    $user->update(['password' => $password]);
    $this->info("The panel password of {$email} was changed.");

    return Command::SUCCESS;
})->purpose('Change the /admin or /app password of a user. Does not touch the cashier password');
