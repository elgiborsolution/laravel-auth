<?php

namespace ElgiborSolution\Authentication\Tests\Feature;

use ElgiborSolution\Authentication\Models\Permission;
use ElgiborSolution\Authentication\Tests\TestCase;

class SyncPermissionsDiscoveryTest extends TestCase
{
    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('fakepkg.permissions', ['items_create' => 'FakePkg.Items.Create', 'FakePkg.Items.Delete']);
    }

    private function names(): array
    {
        return Permission::orderBy('name')->pluck('name')->all();
    }

    public function test_syncs_permissions_of_other_package_configs(): void
    {
        $this->artisan('authentication:sync-permissions')->assertSuccessful();

        $this->assertContains('FakePkg.Items.Create', $this->names());
        $this->assertContains('FakePkg.Items.Delete', $this->names());
        $this->assertContains('System.Users.ResetPassword', $this->names());
    }

    public function test_invalid_discovered_names_are_skipped_with_a_warning(): void
    {
        config(['fakepkg.permissions' => ['FakePkg.Items.Create', 'items.delete', 'Fake.Pkg.Items.Edit']]);
        // non-string leaves are ignored silently
        config(['otherpkg.permissions' => ['flag' => true, 'n' => 3, 'none' => null]]);

        $this->artisan('authentication:sync-permissions')
            ->expectsOutputToContain("Skipped fakepkg.permissions entry 'items.delete'")
            ->expectsOutputToContain("Skipped fakepkg.permissions entry 'Fake.Pkg.Items.Edit'")
            ->assertSuccessful();

        $this->assertContains('FakePkg.Items.Create', $this->names());
        $this->assertNotContains('items.delete', $this->names());
    }

    public function test_nested_permission_maps_are_flattened(): void
    {
        // laravel-accounting shape: resource => [action => name]
        config(['accounting.permissions' => [
            'categories' => ['view' => 'Accounting.Categories.View', 'create' => 'Accounting.Categories.Create'],
            'journals' => ['post' => 'Accounting.Journals.Post', 'deep' => ['reverse' => 'Accounting.Journals.Reverse']],
            'accounts' => ['bad' => 'accounting.accounts.view'],
        ]]);

        $this->artisan('authentication:sync-permissions')
            ->expectsOutputToContain("Skipped accounting.permissions entry 'accounting.accounts.view'")
            ->assertSuccessful();

        foreach (['Accounting.Categories.View', 'Accounting.Categories.Create', 'Accounting.Journals.Post', 'Accounting.Journals.Reverse'] as $name) {
            $this->assertContains($name, $this->names());
        }
        $this->assertNotContains('accounting.accounts.view', $this->names());
    }

    public function test_discovery_disabled_syncs_only_auth_permissions(): void
    {
        config(['authentication.permission_discovery' => false]);

        $this->artisan('authentication:sync-permissions')->assertSuccessful();

        $this->assertEqualsCanonicalizing(array_values(config('authentication.permissions')), $this->names());
    }

    public function test_dry_run_creates_nothing(): void
    {
        $this->artisan('authentication:sync-permissions', ['names' => ['Extra.Things.View'], '--dry-run' => true])
            ->expectsOutputToContain('Would create: FakePkg.Items.Create')
            ->expectsOutputToContain('Would create: Extra.Things.View')
            ->assertSuccessful();

        $this->assertSame(0, Permission::count());
    }

    public function test_rerun_is_idempotent(): void
    {
        $this->artisan('authentication:sync-permissions')->assertSuccessful();
        $count = Permission::count();

        $this->artisan('authentication:sync-permissions')
            ->expectsOutputToContain('created: 0.')
            ->assertSuccessful();

        $this->assertSame($count, Permission::count());
        $this->assertSame(count(array_unique($this->names())), $count);
    }
}
