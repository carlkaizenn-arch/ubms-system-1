<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserAdministrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_administrator_can_create_a_user_and_assign_a_role(): void
    {
        $administrator = $this->userWithRole('administrator');
        $cashierRole = Role::query()->where('name', 'cashier')->firstOrFail();

        $this->actingAs($administrator)->post(route('admin.users.store'), [
            'name' => 'Jamie Rivera',
            'email' => 'jamie.rivera@example.test',
            'password' => 'secure-password-123',
            'password_confirmation' => 'secure-password-123',
            'role_ids' => [$cashierRole->id],
        ])->assertRedirect(route('admin.users.index'));

        $createdUser = User::query()->where('email', 'jamie.rivera@example.test')->firstOrFail();

        $this->assertTrue(Hash::check('secure-password-123', $createdUser->password));
        $this->assertTrue($createdUser->hasRole('cashier'));
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'admin.user_created',
            'subject_id' => $createdUser->id,
        ]);
    }

    public function test_administrator_can_update_another_account_and_disable_it(): void
    {
        $administrator = $this->userWithRole('administrator');
        $user = User::factory()->create();
        $hrRole = Role::query()->where('name', 'hr_staff')->firstOrFail();
        $user->roles()->attach($hrRole);

        $this->actingAs($administrator)->put(route('admin.users.update', $user), [
            'name' => 'Updated Account',
            'email' => 'updated.account@example.test',
            'is_active' => false,
            'role_ids' => [$hrRole->id],
        ])->assertRedirect(route('admin.users.index'));

        $updatedUser = $user->fresh();
        $this->assertSame('Updated Account', $updatedUser->name);
        $this->assertSame('updated.account@example.test', $updatedUser->email);
        $this->assertFalse($updatedUser->is_active);
        $this->assertTrue($updatedUser->hasRole('hr_staff'));
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'admin.user_updated',
            'subject_id' => $user->id,
        ]);
    }

    public function test_administrator_cannot_assign_a_technician_login_role(): void
    {
        $administrator = $this->userWithRole('administrator');
        $user = User::factory()->create();
        $cashierRole = Role::query()->where('name', 'cashier')->firstOrFail();
        $technicianRole = Role::query()->create([
            'name' => 'technician',
            'label' => 'Technician',
            'is_system' => false,
        ]);
        $user->roles()->attach($cashierRole);

        $this->actingAs($administrator)
            ->from(route('admin.users.index'))
            ->put(route('admin.users.update', $user), [
                'name' => $user->name,
                'email' => $user->email,
                'is_active' => true,
                'role_ids' => [$technicianRole->id],
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasErrors([
                'role_ids' => 'Technicians are employee positions and cannot be assigned as login roles.',
            ]);

        $this->assertTrue($user->fresh()->hasRole('cashier'));
        $this->assertFalse($user->fresh()->hasRole('technician'));
    }

    public function test_user_administration_offers_the_supported_operational_roles(): void
    {
        $administrator = $this->userWithRole('administrator');

        $this->actingAs($administrator)->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee('Admin')
            ->assertSee('HR')
            ->assertSee('Cashier')
            ->assertSee('Inventory / Warehouse')
            ->assertSee('Procurement officer')
            ->assertSee('Finance')
            ->assertSee('Manager')
            ->assertDontSee('Technician');
    }

    public function test_user_without_user_management_permission_cannot_manage_accounts(): void
    {
        $this->actingAs($this->userWithRole('cashier'))
            ->get(route('admin.users.index'))
            ->assertForbidden();
    }

    public function test_account_management_page_escapes_account_names(): void
    {
        $administrator = $this->userWithRole('administrator');
        User::factory()->create(['name' => '<script>alert(1)</script>']);

        $this->actingAs($administrator)->get(route('admin.users.index'))
            ->assertOk()
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_user_creation_rejects_a_weak_password(): void
    {
        $administrator = $this->userWithRole('administrator');
        $cashierRole = Role::query()->where('name', 'cashier')->firstOrFail();

        $this->actingAs($administrator)
            ->from(route('admin.users.index'))
            ->post(route('admin.users.store'), [
                'name' => 'Jamie Rivera',
                'email' => 'jamie.rivera@example.test',
                'password' => 'short',
                'password_confirmation' => 'short',
                'role_ids' => [$cashierRole->id],
            ])
            ->assertSessionHasErrors([
                'password' => 'The password field must be at least 12 characters.',
            ]);

        $this->assertDatabaseMissing('users', ['email' => 'jamie.rivera@example.test']);
    }

    public function test_user_manager_cannot_disable_the_last_active_administrator(): void
    {
        $administrator = $this->userWithRole('administrator');
        $userManagerRole = Role::query()->create([
            'name' => 'user_manager',
            'label' => 'User Manager',
            'is_system' => false,
        ]);
        $userManagerRole->permissions()->attach(
            Permission::query()->where('name', 'users.manage')->firstOrFail(),
        );
        $userManager = User::factory()->create();
        $userManager->roles()->attach($userManagerRole);
        $cashierRole = Role::query()->where('name', 'cashier')->firstOrFail();

        $this->actingAs($userManager)->put(route('admin.users.update', $administrator), [
            'name' => $administrator->name,
            'email' => $administrator->email,
            'is_active' => false,
            'role_ids' => [$cashierRole->id],
        ])->assertForbidden();

        $this->assertTrue($administrator->fresh()->is_active);
        $this->assertTrue($administrator->fresh()->hasRole('administrator'));
        $this->assertDatabaseMissing('activity_logs', [
            'action' => 'admin.user_updated',
            'subject_id' => $administrator->id,
        ]);
    }

    public function test_administrator_cannot_deactivate_their_own_account(): void
    {
        $administrator = $this->userWithRole('administrator');

        $this->actingAs($administrator)->put(route('admin.users.update', $administrator), [
            'name' => $administrator->name,
            'email' => $administrator->email,
            'is_active' => false,
            'role_ids' => [$administrator->roles()->firstOrFail()->id],
        ])->assertForbidden();

        $this->assertTrue($administrator->fresh()->is_active);
    }

    public function test_deactivating_a_user_removes_their_database_sessions(): void
    {
        config(['session.driver' => 'database']);

        $administrator = $this->userWithRole('administrator');
        $cashier = $this->userWithRole('cashier');
        $cashierRole = Role::query()->where('name', 'cashier')->firstOrFail();
        $sessionId = 'inactive-user-session';

        DB::table(config('session.table'))->insert([
            'id' => $sessionId,
            'user_id' => $cashier->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'payload' => '',
            'last_activity' => time(),
        ]);

        $this->actingAs($administrator)->put(route('admin.users.update', $cashier), [
            'name' => $cashier->name,
            'email' => $cashier->email,
            'is_active' => false,
            'role_ids' => [$cashierRole->id],
        ])->assertRedirect(route('admin.users.index'));

        $this->assertDatabaseMissing(config('session.table'), ['id' => $sessionId]);
        $this->assertFalse($cashier->fresh()->is_active);
    }

    public function test_administrator_cannot_remove_their_own_administrator_role(): void
    {
        $administrator = $this->userWithRole('administrator');
        $cashierRole = Role::query()->where('name', 'cashier')->firstOrFail();

        $this->actingAs($administrator)->put(route('admin.users.update', $administrator), [
            'name' => $administrator->name,
            'email' => $administrator->email,
            'is_active' => true,
            'role_ids' => [$cashierRole->id],
        ])->assertForbidden();

        $this->assertTrue($administrator->fresh()->hasRole('administrator'));
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->where('name', $roleName)->firstOrFail());

        return $user;
    }
}
