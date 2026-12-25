<?php

namespace Tests\Feature\Auth;

use App\Enums\RestaurantStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CashierAuthTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function cashier_can_login_with_cashier_password(): void
    {
        $owner = User::factory()->create([
            'password' => Hash::make('panel-password'),
            'cashier_password' => Hash::make('cashier-password'),
        ]);

        $response = $this->postJson('/api/v1/cashier/auth/login', [
            'email' => $owner->email,
            'cashier_password' => 'cashier-password',
        ]);

        $response->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('restaurant.id', $owner->restaurant_id)
            ->assertJsonStructure(['token', 'token_type', 'restaurant' => ['id', 'name', 'currency', 'timezone']]);

        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    #[Test]
    public function panel_password_cannot_obtain_cashier_token(): void
    {
        $owner = User::factory()->create([
            'password' => Hash::make('panel-password'),
            'cashier_password' => Hash::make('cashier-password'),
        ]);

        $this->postJson('/api/v1/cashier/auth/login', [
            'email' => $owner->email,
            'cashier_password' => 'panel-password',
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    #[Test]
    public function disabled_restaurant_cannot_login(): void
    {
        $owner = User::factory()->create([
            'cashier_password' => Hash::make('cashier-password'),
        ]);
        $owner->restaurant->update(['status' => RestaurantStatus::Disabled]);

        $this->postJson('/api/v1/cashier/auth/login', [
            'email' => $owner->email,
            'cashier_password' => 'cashier-password',
        ])->assertForbidden()
            ->assertJsonPath('error.code', 'restaurant_disabled');
    }

    #[Test]
    public function me_and_logout_work_and_revocation_blocks_me(): void
    {
        $owner = User::factory()->create([
            'cashier_password' => Hash::make('cashier-password'),
        ]);

        $login = $this->postJson('/api/v1/cashier/auth/login', [
            'email' => $owner->email,
            'cashier_password' => 'cashier-password',
        ])->assertOk();

        $token = $login->json('token');

        $this->withToken($token)
            ->getJson('/api/v1/cashier/auth/me')
            ->assertOk()
            ->assertJsonPath('user.email', $owner->email)
            ->assertJsonPath('restaurant.id', $owner->restaurant_id);

        $this->withToken($token)
            ->postJson('/api/v1/cashier/auth/logout')
            ->assertNoContent();

        $this->assertDatabaseCount('personal_access_tokens', 0);

        $this->withToken($token)
            ->getJson('/api/v1/cashier/auth/me')
            ->assertUnauthorized();
    }

    #[Test]
    public function disabled_restaurant_blocks_existing_cashier_token(): void
    {
        $owner = User::factory()->create([
            'cashier_password' => Hash::make('cashier-password'),
        ]);

        $token = $owner->createToken(User::CASHIER_TOKEN_NAME, [User::CASHIER_TOKEN_ABILITY])->plainTextToken;

        $owner->restaurant->update(['status' => RestaurantStatus::Disabled]);

        $this->withToken($token)
            ->getJson('/api/v1/cashier/auth/me')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'restaurant_disabled');
    }

    #[Test]
    public function the_sixth_login_attempt_in_a_minute_is_rejected(): void
    {
        $owner = User::factory()->create([
            'cashier_password' => Hash::make('cashier-password'),
        ]);
        $attempt = fn (string $email, string $password = 'wrong') => $this->postJson('/api/v1/cashier/auth/login', [
            'email' => $email,
            'cashier_password' => $password,
        ]);

        foreach (range(1, 5) as $ignored) {
            $attempt($owner->email)->assertStatus(422);
        }

        // Changing the case does not reset the limit, and the right password does not pass it.
        $attempt(' '.strtoupper($owner->email))->assertTooManyRequests();
        $attempt($owner->email, 'cashier-password')
            ->assertTooManyRequests()
            ->assertJsonPath('error.code', 'rate_limited')
            ->assertHeader('Retry-After');

        $attempt('someone-else@example.com')->assertStatus(422);

        $this->travel(61)->seconds();
        $attempt($owner->email, 'cashier-password')->assertOk();
    }

    #[Test]
    public function one_address_cannot_try_many_emails(): void
    {
        foreach (range(1, 20) as $number) {
            $this->postJson('/api/v1/cashier/auth/login', [
                'email' => "guess{$number}@example.com",
                'cashier_password' => 'wrong',
            ])->assertStatus(422);
        }

        $this->postJson('/api/v1/cashier/auth/login', [
            'email' => 'guess21@example.com',
            'cashier_password' => 'wrong',
        ])->assertTooManyRequests();
    }

    #[Test]
    public function a_malformed_email_is_a_validation_error(): void
    {
        $this->postJson('/api/v1/cashier/auth/login', [
            'email' => ['not', 'a', 'string'],
            'cashier_password' => 'wrong',
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');
    }

    #[Test]
    public function unknown_api_paths_use_the_error_shape(): void
    {
        $this->getJson('/api/v1/cashier/nothing-here')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'not_found');
    }

    #[Test]
    public function the_admin_panel_still_redirects_to_its_login(): void
    {
        $this->get(route('filament.app.tenant'))
            ->assertRedirect(route('filament.app.auth.login'));
    }
}
