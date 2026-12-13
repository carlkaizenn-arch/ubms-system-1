<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DatabaseInfoPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_administrator_can_view_database_connection_info(): void
    {
        $administrator = $this->userWithRole('administrator');

        $this->actingAs($administrator)->get(route('admin.db-info'))
            ->assertOk()
            ->assertSee('Database connection info')
            ->assertSee('Provider guess')
            ->assertSee('Local')
            ->assertSee('Number of tables')
            ->assertSee('Latency');
    }

    public function test_user_without_user_management_permission_cannot_view_database_connection_info(): void
    {
        $this->actingAs($this->userWithRole('cashier'))
            ->get(route('admin.db-info'))
            ->assertForbidden();
    }

    public function test_unauthenticated_user_is_redirected_from_database_connection_info(): void
    {
        $this->get(route('admin.db-info'))
            ->assertRedirect(route('login'));
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->where('name', $roleName)->firstOrFail());

        return $user;
    }
}
