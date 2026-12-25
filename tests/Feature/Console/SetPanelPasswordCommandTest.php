<?php

namespace Tests\Feature\Console;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SetPanelPasswordCommandTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_PASSWORD = 'a-new-panel-password';

    #[Test]
    public function it_changes_only_the_panel_password(): void
    {
        $user = User::factory()->create(['password' => 'old-password', 'cashier_password' => 'old-cashier']);

        $this->ask($user->email, self::NEW_PASSWORD, self::NEW_PASSWORD)->assertSuccessful();

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->refresh()->password));
        $this->assertTrue(Hash::check('old-cashier', $user->cashier_password));
    }

    #[Test]
    public function it_keeps_the_password_when_the_repetition_differs(): void
    {
        $user = User::factory()->create(['password' => 'old-password']);

        $this->ask($user->email, self::NEW_PASSWORD, 'something-different')->assertFailed();

        $this->assertTrue(Hash::check('old-password', $user->refresh()->password));
    }

    #[Test]
    public function it_refuses_a_short_password_and_an_unknown_email(): void
    {
        $user = User::factory()->create(['password' => 'old-password']);

        $this->artisan('sowarder:set-panel-password', ['email' => $user->email])
            ->expectsQuestion('New panel password, at least 12 characters', 'short')
            ->assertFailed();
        $this->artisan('sowarder:set-panel-password', ['email' => 'nobody@example.com'])->assertFailed();

        $this->assertTrue(Hash::check('old-password', $user->refresh()->password));
    }

    private function ask(string $email, string $password, string $repeated): mixed
    {
        return $this->artisan('sowarder:set-panel-password', ['email' => $email])
            ->expectsQuestion('New panel password, at least 12 characters', $password)
            ->expectsQuestion('Repeat the new password', $repeated);
    }
}
