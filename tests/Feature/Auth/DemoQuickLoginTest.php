<?php

namespace Tests\Feature\Auth;

use App\Enums\RestaurantStatus;
use App\Filament\Auth\Login;
use App\Models\Restaurant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DemoQuickLoginTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function cashier_demo_login_is_hidden_when_disabled(): void
    {
        config(['sowarder.demo_quick_login_enabled' => false]);
        $this->makeHarborGrillOwner();

        $this->postJson('/api/v1/cashier/auth/demo-login')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'not_found');
    }

    #[Test]
    public function cashier_demo_login_issues_a_token_for_harbor_grill(): void
    {
        config([
            'sowarder.demo_quick_login_enabled' => true,
            'sowarder.demo_quick_login_owner_email' => 'owner@harbor-grill.test',
        ]);
        $owner = $this->makeHarborGrillOwner();

        $this->postJson('/api/v1/cashier/auth/demo-login')
            ->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('restaurant.id', $owner->restaurant_id)
            ->assertJsonStructure(['token', 'token_type', 'restaurant' => ['id', 'name', 'currency', 'timezone']]);
    }

    #[Test]
    public function cashier_demo_login_rejects_a_disabled_restaurant(): void
    {
        config([
            'sowarder.demo_quick_login_enabled' => true,
            'sowarder.demo_quick_login_owner_email' => 'owner@harbor-grill.test',
        ]);
        $owner = $this->makeHarborGrillOwner();
        $owner->restaurant->update(['status' => RestaurantStatus::Disabled]);

        $this->postJson('/api/v1/cashier/auth/demo-login')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'restaurant_disabled');
    }

    #[Test]
    public function admin_login_page_includes_the_five_click_hook_when_enabled(): void
    {
        config(['sowarder.demo_quick_login_enabled' => true]);

        $this->get('/admin/login')
            ->assertOk()
            ->assertSee('sowarder-demo-quick-login', false);
    }

    #[Test]
    public function admin_login_page_hides_the_five_click_hook_when_disabled(): void
    {
        config(['sowarder.demo_quick_login_enabled' => false]);

        $this->get('/admin/login')
            ->assertOk()
            ->assertDontSee('sowarder-demo-quick-login', false);
    }

    #[Test]
    public function five_click_login_signs_the_super_admin_into_the_admin_panel(): void
    {
        config([
            'sowarder.demo_quick_login_enabled' => true,
            'sowarder.demo_quick_login_admin_email' => 'superadmin@sowarder.test',
        ]);
        $admin = User::factory()->platformSuperAdmin()->create([
            'email' => 'superadmin@sowarder.test',
        ]);

        Filament::setCurrentPanel('admin');

        Livewire::test(Login::class)
            ->call('demoQuickLogin')
            ->assertRedirect();

        $this->assertAuthenticatedAs($admin);
    }

    #[Test]
    public function five_click_login_signs_the_harbor_grill_owner_into_the_owner_panel(): void
    {
        config([
            'sowarder.demo_quick_login_enabled' => true,
            'sowarder.demo_quick_login_owner_email' => 'owner@harbor-grill.test',
        ]);
        $owner = $this->makeHarborGrillOwner();

        Filament::setCurrentPanel('app');

        Livewire::test(Login::class)
            ->call('demoQuickLogin')
            ->assertRedirect();

        $this->assertAuthenticatedAs($owner);
    }

    #[Test]
    public function five_click_login_does_nothing_when_disabled(): void
    {
        config(['sowarder.demo_quick_login_enabled' => false]);
        User::factory()->platformSuperAdmin()->create([
            'email' => 'superadmin@sowarder.test',
        ]);

        Filament::setCurrentPanel('admin');

        Livewire::test(Login::class)
            ->call('demoQuickLogin')
            ->assertNoRedirect();

        $this->assertGuest();
    }

    private function makeHarborGrillOwner(): User
    {
        $restaurant = Restaurant::factory()->create([
            'name' => 'Harbor Grill',
            'slug' => 'harbor-grill',
        ]);

        return User::factory()->owner($restaurant)->create([
            'email' => 'owner@harbor-grill.test',
        ]);
    }
}
