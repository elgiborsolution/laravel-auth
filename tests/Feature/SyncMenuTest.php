<?php

namespace ElgiborSolution\Authentication\Tests\Feature;

use ElgiborSolution\Authentication\Models\MenuItem;
use ElgiborSolution\Authentication\Support\AuthCache;
use ElgiborSolution\Authentication\Tests\TestCase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Group;

#[Group('database')]
class SyncMenuTest extends TestCase
{
    private function base(string $key): ?MenuItem
    {
        return MenuItem::whereNull('tenant_id')->where('key', $key)->first();
    }

    public function test_upserts_config_items_and_removes_dropped_ones_without_touching_tenant_rows(): void
    {
        config(['authentication.menu' => [
            ['key' => 'sales', 'label' => 'Sales', 'order' => 1],
            ['key' => 'sales.orders', 'label' => 'Orders', 'parent' => 'sales', 'route' => 'orders.index', 'permission' => 'Sales.Orders.View'],
            ['key' => 'old', 'label' => 'Old', 'url' => '/old'],
        ]]);
        $this->artisan('authentication:sync-menu')->expectsOutputToContain('created 3')->assertSuccessful();
        $this->assertSame(['Sales.Orders.View'], $this->base('sales.orders')->permission);

        MenuItem::create(['tenant_id' => 't1', 'key' => 'sales.orders', 'source' => 'override', 'label' => 'Pesanan']);
        MenuItem::create(['tenant_id' => 't1', 'key' => 'custom.a', 'source' => 'custom', 'label' => 'Mine', 'url' => '/mine']);
        MenuItem::create(['tenant_id' => null, 'key' => 'custom.global', 'source' => 'custom', 'label' => 'Global', 'url' => '/g']);
        $this->base('sales')->update(['hidden' => true]); // set by System.Menus.Manage

        config(['authentication.menu' => [
            ['key' => 'sales', 'label' => 'Sales & CRM', 'order' => 1],
            ['key' => 'sales.orders', 'label' => 'Orders', 'parent' => 'sales', 'route' => 'orders.index', 'permission' => ['Sales.Orders.View', 'Sales.Orders.Edit']],
        ]]);
        $version = Cache::get(AuthCache::VERSION_KEY);
        $this->artisan('authentication:sync-menu')->expectsOutputToContain('created 0, updated 2, deleted 1')->assertSuccessful();

        $this->assertSame('Sales & CRM', $this->base('sales')->label);
        $this->assertTrue($this->base('sales')->hidden, 'hidden survives a sync');
        $this->assertSame(['Sales.Orders.View', 'Sales.Orders.Edit'], $this->base('sales.orders')->permission);
        $this->assertNull($this->base('old'));
        $this->assertNotNull($this->base('custom.global'), 'global custom links are not config items');
        $this->assertSame('Pesanan', MenuItem::where('tenant_id', 't1')->where('key', 'sales.orders')->value('label'));
        $this->assertTrue(MenuItem::where('tenant_id', 't1')->where('key', 'custom.a')->exists());
        $this->assertNotSame($version, Cache::get(AuthCache::VERSION_KEY), 'menu version bumped');

        $version = Cache::get(AuthCache::VERSION_KEY);
        $this->artisan('authentication:sync-menu')->expectsOutputToContain('created 0, updated 0, deleted 0')->assertSuccessful();
        $this->assertSame($version, Cache::get(AuthCache::VERSION_KEY), 'no change, no bump');
    }

    public function test_dry_run_writes_nothing(): void
    {
        config(['authentication.menu' => [['key' => 'a', 'label' => 'A', 'url' => '/a']]]);
        $this->artisan('authentication:sync-menu', ['--dry-run' => true])
            ->expectsOutputToContain('Would create: a')
            ->expectsOutputToContain('dry run, nothing written')
            ->assertSuccessful();

        $this->assertSame(0, MenuItem::count());
    }

    public function test_discovers_other_configs_and_skips_their_invalid_items(): void
    {
        config([
            'authentication.menu' => [['key' => 'home', 'label' => 'Home', 'url' => '/']],
            'inventory.menu' => [
                ['key' => 'inventory.items', 'label' => 'Items', 'route' => 'items.index', 'permission' => 'Inventory.Items.View'],
                ['key' => 'inventory.bad', 'label' => 'Bad', 'url' => 'javascript:alert(1)'],
                ['key' => 'inventory.perm', 'label' => 'Perm', 'url' => '/p', 'permission' => 'not-a-permission'],
            ],
            'approval-flow.menu' => 'not a list',
        ]);

        $this->artisan('authentication:sync-menu')
            ->expectsOutputToContain('Skipped inventory.menu[1]')
            ->expectsOutputToContain('Skipped inventory.menu[2]')
            ->assertSuccessful();
        $this->assertEqualsCanonicalizing(['home', 'inventory.items'], MenuItem::pluck('key')->all());

        config(['authentication.menu_discovery' => false]);
        $this->artisan('authentication:sync-menu')->assertSuccessful();
        $this->assertSame(['home'], MenuItem::pluck('key')->all());
    }

    public function test_duplicate_keys_and_invalid_own_items_fail(): void
    {
        config([
            'authentication.menu' => [['key' => 'shared', 'label' => 'A', 'url' => '/a']],
            'inventory.menu' => [['key' => 'shared', 'label' => 'B', 'url' => '/b']],
        ]);
        $this->artisan('authentication:sync-menu')->expectsOutputToContain("declared by both authentication.menu and inventory.menu")->assertFailed();

        config(['inventory.menu' => [], 'authentication.menu' => [['key' => 'Bad Key', 'label' => 'A']]]);
        $this->artisan('authentication:sync-menu')->assertFailed();

        config(['authentication.menu' => [['key' => 'both', 'label' => 'A', 'url' => '/a', 'route' => 'a']]]);
        $this->artisan('authentication:sync-menu')->assertFailed();
        $this->assertSame(0, MenuItem::count());
    }

    public function test_config_key_taken_by_a_global_custom_link_fails(): void
    {
        MenuItem::create(['tenant_id' => null, 'key' => 'reports', 'source' => 'custom', 'label' => 'Reports', 'url' => '/r']);
        config(['authentication.menu' => [['key' => 'reports', 'label' => 'Reports', 'url' => '/reports']]]);

        $this->artisan('authentication:sync-menu')->expectsOutputToContain('already used by global custom links')->assertFailed();
    }

    public function test_menu_permissions_are_synced_by_sync_permissions(): void
    {
        $this->artisan('authentication:sync-permissions', ['--dry-run' => true])
            ->expectsOutputToContain('Would create: System.Menus.View')
            ->expectsOutputToContain('Would create: System.Menus.Edit')
            ->expectsOutputToContain('Would create: System.Menus.Manage')
            ->assertSuccessful();
    }

    public function test_config_published_before_3_1_gets_the_menu_permission_keys(): void
    {
        config(['authentication.permissions' => ['roles_edit' => 'Custom.Roles.Edit']]);

        (new \ElgiborSolution\Authentication\Providers\AuthenticationServiceProvider($this->app))->register();

        $this->assertSame('Custom.Roles.Edit', config('authentication.permissions.roles_edit'));
        $this->assertSame('System.Menus.View', config('authentication.permissions.menus_view'));
        $this->assertSame('System.Menus.Manage', config('authentication.permissions.menus_manage'));
        $this->assertNull(config('authentication.permissions.users_view'), 'a key the app removed stays removed');

        // A 3.1 config that dropped one menu ability on purpose is left alone.
        config(['authentication.permissions' => ['menus_view' => 'System.Menus.View']]);
        (new \ElgiborSolution\Authentication\Providers\AuthenticationServiceProvider($this->app))->register();
        $this->assertNull(config('authentication.permissions.menus_edit'));
    }
}
