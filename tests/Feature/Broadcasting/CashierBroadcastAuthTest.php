<?php

namespace Tests\Feature\Broadcasting;

use App\Broadcasting\RestaurantChannel;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CashierBroadcastAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Tests default to the `null` broadcaster, which skips real channel
        // authorization. Switch to the actual `reverb` (Pusher-protocol)
        // connection so `RestaurantChannel::join()` genuinely runs — the
        // auth signature is computed locally, no network call is made.
        // `routes/channels.php` registered its pattern on the boot-time
        // `null` driver instance, so re-register it on the freshly resolved
        // `reverb` driver too.
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
        ]);
        Broadcast::channel('restaurant.{restaurantId}', RestaurantChannel::class);
    }

    #[Test]
    public function cashier_can_authorize_onto_own_restaurant_channel(): void
    {
        $restaurant = Restaurant::factory()->create();
        $owner = User::factory()->owner($restaurant)->create([
            'cashier_password' => Hash::make('cashier-password'),
        ]);
        $token = $owner->createToken(User::CASHIER_TOKEN_NAME, [User::CASHIER_TOKEN_ABILITY])->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/v1/cashier/broadcasting/auth', [
                'channel_name' => 'private-restaurant.'.$restaurant->id,
                'socket_id' => '1234.5678',
            ])
            ->assertOk()
            ->assertJsonStructure(['auth'])
            ->assertJsonPath('auth', fn (string $auth): bool => str_starts_with($auth, 'test-key:'));
    }

    #[Test]
    public function cashier_cannot_authorize_onto_another_restaurants_channel(): void
    {
        $restaurantA = Restaurant::factory()->create();
        $restaurantB = Restaurant::factory()->create();
        $owner = User::factory()->owner($restaurantA)->create([
            'cashier_password' => Hash::make('cashier-password'),
        ]);
        $token = $owner->createToken(User::CASHIER_TOKEN_NAME, [User::CASHIER_TOKEN_ABILITY])->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/v1/cashier/broadcasting/auth', [
                'channel_name' => 'private-restaurant.'.$restaurantB->id,
                'socket_id' => '1234.5678',
            ])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'forbidden');
    }

    #[Test]
    public function guest_cannot_authorize_onto_any_restaurant_channel(): void
    {
        $restaurant = Restaurant::factory()->create();

        $this->postJson('/api/v1/cashier/broadcasting/auth', [
            'channel_name' => 'private-restaurant.'.$restaurant->id,
            'socket_id' => '1234.5678',
        ])->assertUnauthorized()
            ->assertJsonPath('error.code', 'unauthorized');
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  list<string>  $invalidFields
     */
    #[Test]
    #[DataProvider('invalidBodies')]
    public function invalid_input_is_a_validation_error(array $body, array $invalidFields): void
    {
        $owner = User::factory()->owner(Restaurant::factory()->create())->create();
        $token = $owner->createToken(User::CASHIER_TOKEN_NAME, [User::CASHIER_TOKEN_ABILITY])->plainTextToken;

        $response = $this->withToken($token)
            ->postJson('/api/v1/cashier/broadcasting/auth', $body)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed');

        $this->assertSame($invalidFields, array_keys($response->json('error.details')));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: list<string>}>
     */
    public static function invalidBodies(): array
    {
        return [
            'missing fields' => [[], ['socket_id', 'channel_name']],
            'malformed socket ID' => [['socket_id' => 'abc', 'channel_name' => 'private-restaurant.1'], ['socket_id']],
            'channel without a restaurant ID' => [['socket_id' => '1.2', 'channel_name' => 'private-restaurant.abc'], ['channel_name']],
            'public channel' => [['socket_id' => '1.2', 'channel_name' => 'restaurant.1'], ['channel_name']],
        ];
    }
}
