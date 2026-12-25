<?php

namespace ElgiborSolution\Authentication\Tests\Feature;

use ElgiborSolution\Authentication\Models\Permission;
use ElgiborSolution\Authentication\Models\Role;
use ElgiborSolution\Authentication\Tests\TestCase;
use ElgiborSolution\Authentication\Tests\TestUser;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AdminAuthorizationTest extends TestCase
{
    private function user(array $permissions = []): TestUser
    {
        $role = Role::create(['role_name' => 'r-'.Str::random(6)]);
        foreach ($permissions as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['status' => 1])->id);
        }

        return TestUser::create([
            'name' => 'u',
            'email' => Str::random(8).'@example.com',
            'password' => Hash::make('old-password'),
            'uuid' => (string) Str::uuid(),
            'roles_id' => $role->id,
        ]);
    }

    public function test_plain_user_cannot_reset_another_users_password(): void
    {
        $victim = $this->user();

        $this->actingAs($this->user(), 'api')
            ->postJson("api/user/{$victim->uuid}/reset-password", ['password' => 'hacked123', 'password_confirmation' => 'hacked123'])
            ->assertForbidden();

        $this->assertTrue(Hash::check('old-password', $victim->fresh()->password));
    }

    public function test_user_admin_can_reset_another_users_password(): void
    {
        $victim = $this->user();

        $this->actingAs($this->user(['System.Users.ResetPassword']), 'api')
            ->postJson("api/user/{$victim->uuid}/reset-password", ['password' => 'newpass123', 'password_confirmation' => 'newpass123'])
            ->assertOk();

        $this->assertTrue(Hash::check('newpass123', $victim->fresh()->password));
    }

    public function test_plain_user_cannot_read_password_status(): void
    {
        $this->actingAs($this->user(), 'api')
            ->getJson('api/user/password-status/'.$this->user()->uuid)
            ->assertForbidden();
    }

    public function test_plain_user_cannot_manage_roles_but_can_list_them(): void
    {
        $user = $this->user();

        $this->actingAs($user, 'api')->postJson('api/roles', ['role_name' => 'Admin2'])->assertForbidden();
        $this->actingAs($user, 'api')->putJson("api/roles/{$user->roles_id}", ['role_name' => 'x'])->assertForbidden();
        $this->actingAs($user, 'api')->deleteJson("api/roles/{$user->roles_id}")->assertForbidden();
        $this->actingAs($user, 'api')->patchJson('api/permissions/1/toggle-status')->assertForbidden();
        $this->actingAs($user, 'api')->getJson('api/roles')->assertOk();
    }

    public function test_inactive_role_or_permission_grants_nothing(): void
    {
        $victim = $this->user();
        $body = ['password' => 'hacked123', 'password_confirmation' => 'hacked123'];

        $admin = $this->user(['System.Users.ResetPassword']);
        $admin->role->update(['is_active' => false]);
        $this->actingAs($admin, 'api')->postJson("api/user/{$victim->uuid}/reset-password", $body)->assertForbidden();

        $admin2 = $this->user(['System.Users.ResetPassword']);
        Permission::where('name', 'System.Users.ResetPassword')->update(['status' => 9]);
        $this->actingAs($admin2, 'api')->postJson("api/user/{$victim->uuid}/reset-password", $body)->assertForbidden();
    }

    public function test_permissions_are_granular(): void
    {
        $creator = $this->user(['System.Roles.Create']);

        $this->actingAs($creator, 'api')->deleteJson("api/roles/{$creator->roles_id}")->assertForbidden();
        $this->actingAs($creator, 'api')->getJson('api/user/password-status/'.$creator->uuid)->assertForbidden();
    }

    public function test_any_three_segment_ability_resolves_through_roles(): void
    {
        $user = $this->user(['Inventory.Items.Create']);

        $this->assertTrue($user->can('Inventory.Items.Create'));
        $this->assertFalse($user->can('Inventory.Items.Delete'));
        $this->assertFalse($this->user()->can('Inventory.Items.Create'));
    }

    public function test_sync_permissions_command(): void
    {
        $this->artisan('authentication:sync-permissions', ['names' => ['Inventory.Items.Create']])->assertSuccessful();
        $this->assertTrue(Permission::where('name', 'System.Users.ResetPassword')->exists());
        $this->assertTrue(Permission::where('name', 'Inventory.Items.Create')->exists());

        $this->artisan('authentication:sync-permissions', ['names' => ['items.create']])->assertFailed();
        $this->assertFalse(Permission::where('name', 'items.create')->exists());
    }

    public function test_role_admin_can_create_role(): void
    {
        $this->actingAs($this->user(['System.Roles.Create']), 'api')
            ->postJson('api/roles', ['role_name' => 'Manager', 'login_destination' => '/'])
            ->assertSuccessful();
    }

    public function test_app_can_grant_through_own_gate(): void
    {
        \Illuminate\Support\Facades\Gate::define('System.Roles.Create', fn () => true);

        $this->actingAs($this->user(), 'api')
            ->postJson('api/roles', ['role_name' => 'ViaGate', 'login_destination' => '/'])
            ->assertSuccessful();
    }

    public function test_own_password_change_requires_current_password(): void
    {
        $user = $this->user();
        $body = ['password' => 'brandnew1', 'password_confirmation' => 'brandnew1'];

        $this->actingAs($user, 'api')->postJson('api/reset-password', $body)->assertStatus(422);
        $this->actingAs($user, 'api')->postJson('api/reset-password', $body + ['current_password' => 'wrong'])->assertStatus(422);
        $this->assertTrue(Hash::check('old-password', $user->fresh()->password));

        $this->actingAs($user, 'api')->postJson('api/reset-password', $body + ['current_password' => 'old-password'])->assertOk();
        $this->assertTrue(Hash::check('brandnew1', $user->fresh()->password));
    }

    public function test_login_is_rate_limited(): void
    {
        $user = $this->user();

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('api/login', ['email' => $user->email, 'password' => 'bad'])->assertStatus(401);
        }

        $this->postJson('api/login', ['email' => $user->email, 'password' => 'bad'])->assertStatus(429);
    }
}
