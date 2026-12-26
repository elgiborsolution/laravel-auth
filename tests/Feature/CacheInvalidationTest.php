<?php

namespace ElgiborSolution\Authentication\Tests\Feature;

use ElgiborSolution\Authentication\Models\Permission;
use ElgiborSolution\Authentication\Models\Role;
use ElgiborSolution\Authentication\Tests\TestCase;
use ElgiborSolution\Authentication\Tests\TestUser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class CacheInvalidationTest extends TestCase
{
    private function admin(): TestUser
    {
        $role = Role::create(['role_name' => 'admin-'.Str::random(6)]);
        foreach (['System.Roles.Create', 'System.Roles.Edit', 'System.Roles.Delete', 'System.Permissions.Edit'] as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['status' => 1])->id);
        }

        return TestUser::create([
            'name' => 'a', 'email' => Str::random(8).'@example.com', 'password' => 'x',
            'uuid' => (string) Str::uuid(), 'roles_id' => $role->id,
        ]);
    }

    public function test_role_and_permission_writes_keep_unrelated_cache_keys(): void
    {
        $admin = $this->admin();
        $perm = Permission::firstOrCreate(['name' => 'Inventory.Items.Create'], ['status' => 1]);
        Cache::put('app:unrelated', 'keep', 600);

        $this->actingAs($admin, 'api')->postJson('api/roles', ['role_name' => 'R1', 'login_destination' => '/'])->assertSuccessful();
        $role = Role::where('role_name', 'R1')->first();
        $this->actingAs($admin, 'api')->putJson("api/roles/{$role->id}", ['role_name' => 'R2'])->assertSuccessful();
        $this->actingAs($admin, 'api')->putJson("api/roles/status/{$role->id}", ['id' => $role->id, 'is_active' => 0])->assertSuccessful();
        $this->actingAs($admin, 'api')->patchJson("api/permissions/{$perm->id}/toggle-status")->assertSuccessful();
        $this->actingAs($admin, 'api')->deleteJson("api/roles/{$role->id}")->assertSuccessful();

        $this->assertSame('keep', Cache::get('app:unrelated'));
    }

    public function test_cached_lists_reflect_changes_immediately(): void
    {
        $admin = $this->admin();
        $perm = Permission::firstOrCreate(['name' => 'Inventory.Items.Create'], ['status' => 1]);

        // warm caches
        $this->actingAs($admin, 'api')->getJson('api/roles')->assertOk();
        $this->actingAs($admin, 'api')->getJson("api/roles/{$admin->roles_id}")->assertOk();
        $this->actingAs($admin, 'api')->getJson('api/permissions')->assertOk();

        $this->actingAs($admin, 'api')->putJson("api/roles/{$admin->roles_id}", ['role_description' => 'changed'])->assertSuccessful();
        $this->actingAs($admin, 'api')->getJson("api/roles/{$admin->roles_id}")->assertJsonPath('data.role_description', 'changed');
        $this->assertContains('changed', array_column($this->actingAs($admin, 'api')->getJson('api/roles')->json('data'), 'role_description'));

        $this->actingAs($admin, 'api')->patchJson("api/permissions/{$perm->id}/toggle-status")->assertSuccessful();
        $listed = collect($this->actingAs($admin, 'api')->getJson('api/permissions')->json('data'))->firstWhere('id', $perm->id);
        $this->assertEquals(9, $listed['status']);
    }

    public function test_permission_grant_takes_effect_immediately(): void
    {
        $admin = $this->admin();
        $perm = Permission::firstOrCreate(['name' => 'Inventory.Items.Create'], ['status' => 1]);
        $role = Role::create(['role_name' => 'staff']);
        $user = TestUser::create(['name' => 'u', 'email' => 'u@example.com', 'password' => 'x', 'uuid' => (string) Str::uuid(), 'roles_id' => $role->id]);

        $this->assertFalse($user->can('Inventory.Items.Create'));
        $this->actingAs($admin, 'api')->putJson("api/roles/{$role->id}", ['permissions' => [$perm->id]])->assertSuccessful();
        $this->assertTrue($user->fresh()->can('Inventory.Items.Create'));
    }
}
