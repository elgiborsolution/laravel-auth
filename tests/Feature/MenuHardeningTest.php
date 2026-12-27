<?php

namespace ElgiborSolution\Authentication\Tests\Feature;

use ElgiborSolution\Authentication\Contracts\MenuBadge;
use ElgiborSolution\Authentication\Menu\MenuDefinition;
use ElgiborSolution\Authentication\Models\MenuItem;
use ElgiborSolution\Authentication\Models\Permission;
use ElgiborSolution\Authentication\Models\Role;
use ElgiborSolution\Authentication\Tests\TestCase;
use ElgiborSolution\Authentication\Tests\TestUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** Regression tests from the 3.1 review (visibility, orphans, stale caches, depth, cycles, routes, URLs). */
#[Group('database')]
class MenuHardeningTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('users', fn ($t) => $t->string('tenant_id', 64)->nullable());
    }

    private function user(array $permissions = [], ?string $tenant = 't1'): TestUser
    {
        $role = Role::create(['role_name' => 'r-'.Str::random(8)]);
        foreach ($permissions as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['status' => 1])->id);
        }

        return TestUser::create(['name' => 'u', 'email' => Str::random(10).'@example.com', 'password' => Hash::make('x'),
            'uuid' => (string) Str::uuid(), 'roles_id' => $role->id, 'tenant_id' => $tenant]);
    }

    private function keys(array $tree, string $prefix = ''): array
    {
        $out = [];
        foreach ($tree as $node) {
            $out[] = $prefix.$node['key'];
            array_push($out, ...$this->keys($node['children'], $prefix.$node['key'].'>'));
        }

        return $out;
    }

    private function menu(TestUser $user): array
    {
        return $this->keys($this->actingAs($user, 'api')->getJson('api/me/menu')->assertOk()->json('data'));
    }

    private function sync(array $items): void
    {
        config(['authentication.menu' => $items]);
        $this->artisan('authentication:sync-menu')->assertSuccessful();
    }

    public function test_tenant_reparent_never_widens_visibility(): void
    {
        $this->sync([
            ['key' => 'admin', 'label' => 'Admin', 'permission' => 'System.Admin.View', 'url' => '/admin'],
            ['key' => 'admin.audit', 'label' => 'Audit', 'parent' => 'admin', 'url' => '/admin/audit'],
        ]);
        $plain = $this->user();
        $admin = $this->user(['System.Admin.View']);
        $this->assertSame([], $this->menu($plain));

        $this->actingAs($this->user(['System.Menus.Edit']), 'api')
            ->postJson('api/menus', ['scope' => 'tenant', 'key' => 'admin.audit', 'parent_key' => null])->assertStatus(201);

        $this->assertSame([], $this->menu($plain), 'moved to the top level, still gated by the config parent');
        $this->assertSame(['admin', 'admin.audit'], $this->menu($admin));
    }

    public function test_tenant_reparent_keeps_the_config_parents_hidden_flag_and_context(): void
    {
        $this->sync([
            ['key' => 'ops', 'label' => 'Ops', 'url' => '/ops'],
            ['key' => 'ops.x', 'label' => 'X', 'parent' => 'ops', 'url' => '/ops/x'],
            ['key' => 'central', 'label' => 'Central', 'url' => '/central', 'context' => 'global'],
            ['key' => 'central.y', 'label' => 'Y', 'parent' => 'central', 'url' => '/central/y'],
            ['key' => 'open', 'label' => 'Open', 'url' => '/open'],
        ]);
        $this->actingAs($this->user(['System.Menus.Manage']), 'api')
            ->patchJson('api/menus/'.MenuItem::whereNull('tenant_id')->where('key', 'ops')->value('id'), ['hidden' => true])->assertOk();
        $editor = $this->user(['System.Menus.Edit']);
        foreach (['ops.x', 'central.y'] as $key) {
            $this->actingAs($editor, 'api')->postJson('api/menus', ['scope' => 'tenant', 'key' => $key, 'parent_key' => null])->assertStatus(201);
        }

        $this->assertSame(['open'], $this->menu($this->user()), 'hidden / global-only config parents still apply after the move');
        $this->assertSame(['central', 'central>central.y', 'open'], $this->menu($this->user([], null)), 'central context keeps the global item');
    }

    public function test_sync_removes_orphaned_overrides_and_resolver_ignores_them(): void
    {
        $this->sync([
            ['key' => 'secret', 'label' => 'Secret', 'permission' => 'Secret.Area.View', 'url' => '/s'],
            ['key' => 'pub', 'label' => 'Pub', 'url' => '/p'],
        ]);
        $editor = $this->user(['System.Menus.Edit']);
        $this->actingAs($editor, 'api')->postJson('api/menus', ['scope' => 'tenant', 'key' => 'secret', 'label' => 'Rahasia'])->assertStatus(201);
        $this->assertSame('override', MenuItem::where('tenant_id', 't1')->value('source'));

        config(['authentication.menu' => [['key' => 'pub', 'label' => 'Pub', 'url' => '/p']]]);
        $this->artisan('authentication:sync-menu')->expectsOutputToContain('deleted 1 and 1 tenant overrides')->assertSuccessful();
        $this->assertSame(0, MenuItem::where('tenant_id', 't1')->count());

        // An orphan written some other way is never shown and never becomes an editable custom link.
        $orphan = MenuItem::create(['tenant_id' => 't1', 'key' => 'ghost', 'source' => 'override', 'label' => 'Ghost', 'url' => '/g']);
        $this->assertSame(['pub'], $this->menu($this->user()));
        $this->actingAs($editor, 'api')->patchJson("api/menus/{$orphan->id}", ['url' => 'https://example.com/'])->assertStatus(422);
        $this->actingAs($editor, 'api')->patchJson("api/menus/{$orphan->id}", ['permission' => null])->assertStatus(422);
    }

    public function test_deleting_a_global_custom_link_deletes_its_overrides(): void
    {
        $link = MenuItem::create(['tenant_id' => null, 'key' => 'wiki', 'source' => 'custom', 'label' => 'Wiki', 'url' => '/wiki']);
        $this->actingAs($this->user(['System.Menus.Edit']), 'api')->postJson('api/menus', ['scope' => 'tenant', 'key' => 'wiki', 'label' => 'W'])->assertStatus(201);

        $this->actingAs($this->user(['System.Menus.Manage']), 'api')->deleteJson("api/menus/{$link->id}")->assertOk();
        $this->assertSame(0, MenuItem::count());
    }

    public function test_out_of_band_role_and_permission_changes_refresh_the_menu(): void
    {
        $this->sync([['key' => 'x', 'label' => 'X', 'url' => '/x', 'permission' => 'Mod.Res.View']]);
        $user = $this->user();
        $role = Role::find($user->roles_id);
        $this->assertSame([], $this->menu($user));

        $permission = Permission::firstOrCreate(['name' => 'Mod.Res.View'], ['status' => 1]);
        $role->permissions()->attach($permission->id);
        $this->assertSame(['x'], $this->menu($user), 'pivot attach');

        $permission->update(['status' => 9]);
        $this->assertSame([], $this->menu($user), 'permission saved inactive');
        $permission->update(['status' => 1]);
        $this->assertSame(['x'], $this->menu($user));

        $role->update(['is_active' => false]);
        $this->assertSame([], $this->menu($user), 'role saved inactive');
        $role->update(['is_active' => true]);
        $this->assertSame(['x'], $this->menu($user));

        $role->permissions()->detach();
        $this->assertSame([], $this->menu($user), 'detach all');
        $role->permissions()->sync([$permission->id]);
        $this->assertSame(['x'], $this->menu($user), 'sync');
    }

    public function test_user_role_change_and_permission_toggle_refresh_the_menu(): void
    {
        $this->sync([['key' => 'x', 'label' => 'X', 'url' => '/x', 'permission' => 'Mod.Res.View']]);
        $user = $this->user();
        $other = $this->user(['Mod.Res.View']);
        $this->assertSame([], $this->menu($user));

        $user->update(['roles_id' => $other->roles_id]);
        $this->assertSame(['x'], $this->menu($user->fresh()));

        $id = Permission::where('name', 'Mod.Res.View')->value('id');
        $this->actingAs($this->user(['System.Permissions.Edit']), 'api')->patchJson("api/permissions/{$id}/toggle-status")->assertSuccessful();
        $this->assertSame([], $this->menu($user->fresh()));
    }

    public function test_menu_follows_override_writes_and_sync(): void
    {
        $this->sync([['key' => 'a', 'label' => 'A', 'url' => '/a'], ['key' => 'b', 'label' => 'B', 'url' => '/b', 'permission' => 'Mod.Res.View']]);
        $user = $this->user();
        $this->assertSame(['a'], $this->menu($user));

        $this->actingAs($this->user(['System.Menus.Edit']), 'api')->postJson('api/menus', ['scope' => 'tenant', 'key' => 'a', 'hidden' => true])->assertStatus(201);
        $this->assertSame([], $this->menu($user));

        $this->sync([['key' => 'a', 'label' => 'A', 'url' => '/a'], ['key' => 'b', 'label' => 'B', 'url' => '/b']]);
        $this->assertSame(['b'], $this->menu($user));
    }

    public function test_route_must_be_a_route_name(): void
    {
        $editor = $this->user(['System.Menus.Edit']);
        foreach (['javascript:alert(document.cookie)', 'https://example.com', '/x', 'a b', str_repeat('a', 192)] as $route) {
            $this->actingAs($editor, 'api')->postJson('api/menus', ['scope' => 'tenant', 'label' => 'x', 'route' => $route])->assertStatus(422);
        }
        $this->actingAs($editor, 'api')->postJson('api/menus', ['scope' => 'tenant', 'label' => 'x', 'route' => 'inventory.items-index_2'])->assertStatus(201);

        config(['authentication.menu' => [['key' => 'r', 'label' => 'R', 'route' => 'javascript:alert(1)']]]);
        $this->artisan('authentication:sync-menu')->assertFailed();
    }

    public function test_depth_is_capped_on_write_sync_and_read(): void
    {
        $editor = $this->user(['System.Menus.Edit']);
        $this->actingAs($editor, 'api');
        $prev = null;
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('api/menus', array_filter(['scope' => 'tenant', 'key' => "c{$i}", 'label' => "C{$i}", 'url' => "/c{$i}", 'parent_key' => $prev]))->assertStatus(201);
            $prev = "c{$i}";
        }
        $this->postJson('api/menus', ['scope' => 'tenant', 'key' => 'c5', 'label' => 'C5', 'url' => '/c5', 'parent_key' => 'c4'])
            ->assertStatus(422)->assertJsonPath('errors.parent_key.0', 'The menu would be nested deeper than 5 levels.');
        // Moving a subtree under another item counts the subtree's own depth.
        $this->postJson('api/menus', ['scope' => 'tenant', 'key' => 'd0', 'label' => 'D0', 'url' => '/d0'])->assertStatus(201);
        $this->patchJson('api/menus/'.MenuItem::where('key', 'c0')->value('id'), ['parent_key' => 'd0'])->assertStatus(422);

        // Rows written around the API: a 260-deep chain still answers 200, cut at menu_max_depth.
        for ($i = 0; $i < 260; $i++) {
            DB::table('menu_items')->insert(['key' => "z{$i}", 'tenant_id' => 't1', 'tenant_scope' => 't1', 'source' => 'custom', 'label' => "Z{$i}", 'url' => "/z{$i}", 'parent_key' => $i ? 'z'.($i - 1) : null, 'context' => 'all', 'hidden' => false]);
        }
        $keys = array_filter($this->menu($this->user()), fn ($k) => str_starts_with($k, 'z0'));
        $this->assertSame(5, max(array_map(fn ($k) => substr_count($k, '>') + 1, $keys)));

        $items = [];
        for ($i = 0; $i < 6; $i++) {
            $items[] = ['key' => "n{$i}", 'label' => "N{$i}", 'url' => "/n{$i}", 'parent' => $i ? 'n'.($i - 1) : null];
        }
        config(['authentication.menu' => $items]);
        $this->artisan('authentication:sync-menu')->expectsOutputToContain('deeper than menu_max_depth')->assertFailed();
        config(['authentication.menu_max_depth' => 6]);
        $this->artisan('authentication:sync-menu')->assertSuccessful();
    }

    public function test_cycles_are_refused_on_write_and_warned_in_sync(): void
    {
        config(['authentication.menu' => [
            ['key' => 'a', 'label' => 'A', 'url' => '/a'],
            ['key' => 'a.b', 'label' => 'B', 'parent' => 'a', 'url' => '/b'],
            ['key' => 'c', 'label' => 'C', 'url' => '/c', 'parent' => 'd'],
            ['key' => 'd', 'label' => 'D', 'url' => '/d', 'parent' => 'c'],
        ]]);
        $this->artisan('authentication:sync-menu')->expectsOutputToContain("'c': its parent chain loops")->assertSuccessful();

        $editor = $this->user(['System.Menus.Edit']);
        $this->actingAs($editor, 'api')->postJson('api/menus', ['scope' => 'tenant', 'key' => 'a', 'parent_key' => 'a.b'])
            ->assertStatus(422)->assertJsonPath('errors.parent_key.0', 'The parent would create a cycle.');
        $this->actingAs($editor, 'api')->postJson('api/menus', ['scope' => 'tenant', 'key' => 'selfy', 'label' => 'S', 'url' => '/s', 'parent_key' => 'selfy'])->assertStatus(422);
        // The config cycle elsewhere does not block unrelated writes.
        $this->actingAs($editor, 'api')->postJson('api/menus', ['scope' => 'tenant', 'key' => 'a.b', 'label' => 'Bee'])->assertStatus(201);
        $this->assertSame(['a', 'a>a.b'], $this->menu($this->user()));
    }

    public function test_custom_links_per_tenant_are_capped(): void
    {
        config(['authentication.menu_max_custom_links' => 2]);
        $editor = $this->user(['System.Menus.Edit']);
        $this->actingAs($editor, 'api');
        $this->postJson('api/menus', ['scope' => 'tenant', 'label' => 'A', 'url' => '/a'])->assertStatus(201);
        $this->postJson('api/menus', ['scope' => 'tenant', 'label' => 'B', 'url' => '/b'])->assertStatus(201);
        $this->postJson('api/menus', ['scope' => 'tenant', 'label' => 'C', 'url' => '/c'])->assertStatus(422);
        $this->actingAs($this->user(['System.Menus.Edit'], 't2'), 'api')->postJson('api/menus', ['scope' => 'tenant', 'label' => 'A', 'url' => '/a'])->assertStatus(201);
    }

    public function test_base_keys_are_unique_and_a_racing_create_is_a_422(): void
    {
        MenuItem::create(['tenant_id' => null, 'key' => 'k', 'source' => 'custom', 'label' => 'K', 'url' => '/k']);
        try {
            MenuItem::create(['tenant_id' => null, 'key' => 'k', 'source' => 'custom', 'label' => 'K2', 'url' => '/k']);
            $this->fail('duplicate base key stored');
        } catch (UniqueConstraintViolationException) {
            $this->assertSame(1, MenuItem::where('key', 'k')->count());
        }

        // Another request stores the same key between the controller's check and its insert.
        MenuItem::creating(function (MenuItem $item) {
            if ($item->key === 'race' && ! DB::table('menu_items')->where('key', 'race')->exists()) {
                DB::table('menu_items')->insert(['key' => 'race', 'tenant_id' => 't1', 'tenant_scope' => 't1', 'source' => 'custom', 'label' => 'R', 'url' => '/r', 'context' => 'all', 'hidden' => false]);
            }
        });
        $this->actingAs($this->user(['System.Menus.Edit']), 'api')
            ->postJson('api/menus', ['scope' => 'tenant', 'key' => 'race', 'label' => 'R', 'url' => '/r'])->assertStatus(422);
    }

    public function test_sync_warns_when_a_new_key_shadows_a_tenant_custom_link(): void
    {
        MenuItem::create(['tenant_id' => 't1', 'key' => 'reports', 'source' => 'custom', 'label' => 'Mine', 'url' => '/mine']);
        config(['authentication.menu' => [['key' => 'reports', 'label' => 'Reports', 'url' => '/reports']]]);
        $this->artisan('authentication:sync-menu')->expectsOutputToContain('also used by tenant custom links')->assertSuccessful();

        $tree = $this->actingAs($this->user(), 'api')->getJson('api/me/menu')->json('data');
        $this->assertSame([['reports', '/reports']], array_map(fn ($n) => [$n['key'], $n['url']], $tree));
    }

    public static function rejectedUrls(): array
    {
        return array_map(fn ($u) => [$u], [
            "/x\u{2028}", "/x\u{00A0}", "/x\u{200B}", 'https://evil.example@good.example', 'https://javascript:alert(1)@x',
            '%6Aavascript:alert(1)', 'https:/evil.example', "\u{FF0F}\u{FF0F}evil.example", "/x\xff",
        ]);
    }

    #[DataProvider('rejectedUrls')]
    public function test_more_unsafe_urls_are_rejected(string $url): void
    {
        $this->assertFalse(MenuDefinition::isSafeUrl($url));
    }

    public function test_https_host_allow_list(): void
    {
        $this->assertTrue(MenuDefinition::isSafeUrl('https://anything.example/x'), 'null = any https host');
        config(['authentication.menu_url_hosts' => ['Docs.Example.com']]);
        $this->assertTrue(MenuDefinition::isSafeUrl('https://docs.example.com/x'));
        $this->assertFalse(MenuDefinition::isSafeUrl('https://other.example/x'));
        $this->assertTrue(MenuDefinition::isSafeUrl('/relative'));
        $this->actingAs($this->user(['System.Menus.Edit']), 'api')
            ->postJson('api/menus', ['scope' => 'tenant', 'label' => 'x', 'url' => 'https://other.example/'])->assertStatus(422);
    }

    public function test_a_failing_badge_is_null_and_reported(): void
    {
        Exceptions::fake();
        $this->sync([['key' => 'x', 'label' => 'X', 'url' => '/x', 'badge' => ThrowingBadge::class]]);

        $this->actingAs($this->user(), 'api')->getJson('api/me/menu')->assertOk()->assertJsonPath('data.0.badge', null);
        Exceptions::assertReported(\RuntimeException::class);
    }

    public function test_index_marks_overrides(): void
    {
        $this->sync([['key' => 'x', 'label' => 'X', 'url' => '/x']]);
        $user = $this->user(['System.Menus.Edit', 'System.Menus.View']);
        $this->actingAs($user, 'api')->postJson('api/menus', ['scope' => 'tenant', 'key' => 'x', 'label' => 'Y'])->assertStatus(201)->assertJsonPath('data.source', 'override');

        $rows = $this->actingAs($user, 'api')->getJson('api/menus')->assertOk()->json('data');
        $this->assertSame([[null, 'config'], ['t1', 'override']], array_map(fn ($r) => [$r['tenant_id'], $r['source']], $rows));
        $this->assertArrayNotHasKey('tenant_scope', $rows[0]);
    }
}

class ThrowingBadge implements MenuBadge
{
    public function value(Authenticatable $user, ?string $tenant): int|string|null
    {
        throw new \RuntimeException('badge backend down');
    }
}
