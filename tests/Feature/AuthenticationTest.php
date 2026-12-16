<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_sign_in_for_the_dashboard(): void
    {
        $this->get(route('dashboard'))->assertRedirect(route('login'));
    }

    public function test_sign_in_page_has_security_headers_and_disallows_storage(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_password_reset_notification_uses_the_configured_public_url(): void
    {
        config(['app.url' => 'https://ubms.example.test']);
        Notification::fake();
        $user = User::factory()->create();

        $this->post(route('password.email'), ['email' => $user->email])
            ->assertSessionHas('status');

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user): bool {
            $mail = $notification->toMail($user);
            $expected = 'https://ubms.example.test'.route('password.reset', [
                'token' => $notification->token,
                'email' => $user->email,
            ], false);

            return $mail->actionUrl === $expected;
        });
    }

    public function test_password_reset_requests_have_an_ip_limit_separate_from_sign_in(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->post(route('password.email'), ['email' => $user->email])
                ->assertRedirect();
        }

        $this->post(route('password.email'), ['email' => $user->email])->assertTooManyRequests();
        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect();
        $this->assertAuthenticatedAs($user);
    }

    public function test_production_password_reset_does_not_send_tokens_to_the_log_mailer(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        config(['mail.default' => 'log']);
        Notification::fake();
        $user = User::factory()->create();

        $this->withSession(['_token' => 'test-csrf-token'])
            ->post(route('password.email'), ['email' => $user->email, '_token' => 'test-csrf-token'])
            ->assertSessionHas('status');

        Notification::assertNothingSent();
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
    }

    public function test_guest_and_authenticated_layouts_use_the_current_stylesheet_version(): void
    {
        $stylesheetUrl = asset('css/ubms.css').'?v='.filemtime(public_path('css/ubms.css'));

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('href="'.$stylesheetUrl.'"', false);

        $user = $this->userWithDashboardPermission();

        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('href="'.$stylesheetUrl.'"', false);
    }

    public function test_active_user_can_sign_in_and_sign_out(): void
    {
        $user = $this->userWithDashboardPermission();

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
        $this->get(route('dashboard'))->assertOk()->assertSee('Welcome back')->assertDontSee('Sales activity');

        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_inactive_user_cannot_sign_in(): void
    {
        $user = User::factory()->create(['is_active' => false]);

        $this->from(route('login'))->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_user_without_dashboard_permission_is_forbidden(): void
    {
        $user = User::factory()->create();
        $role = Role::query()->create([
            'name' => 'restricted',
            'label' => 'Restricted',
        ]);
        $user->roles()->attach($role);

        $response = $this->actingAs($user)->get(route('dashboard'));
        $response->assertForbidden();
    }

    public function test_cashier_role_cannot_access_payroll_permissions(): void
    {
        $this->seed(RolePermissionSeeder::class);

        $cashier = Role::query()->with('permissions')->where('name', 'cashier')->firstOrFail();
        $permissionNames = $cashier->permissions->pluck('name');

        $this->assertTrue($permissionNames->contains('sales.create'));
        $this->assertFalse($permissionNames->contains('payroll.view'));
        $this->assertFalse($permissionNames->contains('payroll.manage'));
    }

    public function test_repeated_permission_checks_load_role_permissions_once(): void
    {
        $user = $this->userWithDashboardPermission();
        $user->unsetRelation('roles');
        DB::connection()->enableQueryLog();
        DB::connection()->flushQueryLog();

        $this->assertTrue($user->hasPermission('dashboard.view'));
        $this->assertFalse($user->hasPermission('inventory.view'));
        $this->assertFalse($user->hasPermission('reports.view'));
        $this->assertFalse($user->hasPermission('permission.not-configured'));

        $this->assertCount(2, DB::connection()->getQueryLog());
    }

    private function userWithDashboardPermission(): User
    {
        $permission = Permission::query()->create([
            'name' => 'dashboard.view',
            'module' => 'dashboard',
            'label' => 'View dashboard',
        ]);
        $role = Role::query()->create([
            'name' => 'administrator',
            'label' => 'Administrator',
        ]);
        $role->permissions()->attach($permission);

        $user = User::factory()->create();
        $user->roles()->attach($role);

        return $user;
    }
}
