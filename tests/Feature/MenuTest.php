<?php

namespace ElgiborSolution\Authentication\Tests\Feature;

use ElgiborSolution\Authentication\Contracts\MenuBadge;
use ElgiborSolution\Authentication\Models\MenuItem;
use ElgiborSolution\Authentication\Models\Permission;
use ElgiborSolution\Authentication\Models\Role;
use ElgiborSolution\Authentication\Testing\MenuFake;
use ElgiborSolution\Authentication\Tests\TestCase;
use ElgiborSolution\Authentication\Tests\TestUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[Group('database')]
class MenuTest extends TestCase
{
    private const ITEMS = [
        ['key' => 'dashboard', 'label' => 'Dashboard', 'url' => '/', 'order' => 1],
        ['key' => 'inventory', 'label' => 'Inventory', 'icon' => 'box', 'order' => 2],
        ['key' => 'inventory.items', 'label' => 'Items', 'parent' => 'inventory', 'route' => 'items.index', 'permission' => 'Inventory.Items.View', 'order' => 2],
        ['key' => 'inventory.documents', 'label' => 'Documents', 'parent' => 'inventory', 'route' => 'documents.index', 'permission' => ['Inventory.Documents.View', 'Inventory.Documents.Post'], 'order' => 1],
        ['key' => 'admin', 'label' => 'Admin', 'order' => 9],
        ['key' => 'admin.tenants', 'label' => 'Tenants', 'parent' => 'admin', 'url' => '/admin/tenants', 'context' => 'global', 'permission' => 'System.Tenants.View'],
        ['key' => 'admin.roles', 'label' => 'Roles', 'parent' => 'admin', 'url' => '/admin/roles', 'context' => 'tenant', 'permission' => 'System.Roles.Edit'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('users', fn ($t) => $t->string('tenant_id', 64)->nullable());
        config(['authentication.menu' => self::ITEMS]);
        $this->artisan('authentication:sync-menu')->assertSuccessful();
    }

    private function user(array $permissions = [], ?string $tenant = 't1'): TestUser
    {
        $role = Role::create(['role_name' => 'r-'.Str::random(8)]);
        foreach ($permissions as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['status' => 1])->id);
        }

        return TestUser::create([
            'name' => 'u', 'email' => Str::random(10).'@example.com', 'password' => Hash::make('x'),
            'uuid' => (string) Str::uuid(), 'roles_id' => $role->id, 'tenant_id' => $tenant,
        ]);
    }

    /** @return list<string> keys of the tree, depth-first ("parent>child") */
    private function keys(array $tree, string $prefix = ''): array
    {
        $out = [];
        foreach ($tree as $node) {
            $out[] = $prefix.$node['key'];
            array_push($out, ...$this->keys($node['children'], $prefix.$node['key'].'>'));
        }

        return $out;
    }

    private function menu(?TestUser $user = null, array $headers = []): array
    {
        $res = $this->actingAs($user ?? $this->user(), 'api')->getJson('api/me/menu', $headers)->assertOk();

        return $this->keys($res->json('data'));
    }

    public function test_tree_is_filtered_by_permissions_context_and_ordered(): void
    {
        $this->assertSame(['dashboard'], $this->menu($this->user([])), 'groups without visible children are dropped');

        $user = $this->user(['Inventory.Items.View', 'Inventory.Documents.Post', 'System.Roles.Edit', 'System.Tenants.View']);
        $this->assertSame(
            ['dashboard', 'inventory', 'inventory>inventory.documents', 'inventory>inventory.items', 'admin', 'admin>admin.roles'],
            $this->menu($user),
            'any-of permissions, order, tenant context only inside a tenant'
        );

        $central = $this->user(['System.Tenants.View', 'System.Roles.Edit'], tenant: null);
        $this->assertSame(['dashboard', 'admin', 'admin>admin.tenants'], $this->menu($central), 'global context only without a tenant');
    }

    public function test_node_shape(): void
    {
        $res = $this->actingAs($this->user(['Inventory.Items.View']), 'api')->getJson('api/me/menu')->assertOk();

        $this->assertSame(
            ['key' => 'inventory.items', 'label' => 'Items', 'icon' => null, 'route' => 'items.index', 'url' => null, 'badge' => null, 'children' => []],
            $res->json('data.1.children.0')
        );
        $this->assertSame('Menu retrieved successfully', $res->json('message'));
    }

    public function test_query_counts_cold_and_warm(): void
    {
        $user = $this->user(['Inventory.Items.View']);
        $other = $this->user(['Inventory.Items.View']); // created first: role writes bump the cache version
        $this->actingAs($user, 'api');
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $this->getJson('api/me/menu')->assertOk();
        $this->assertLessThanOrEqual(2, $queries, 'cold: permission set + menu rows');

        $queries = 0;
        $this->getJson('api/me/menu')->assertOk();
        $this->getJson('api/me/menu', ['If-None-Match' => '"x"'])->assertOk();
        $this->assertSame(0, $queries, 'warm');

        // Another role with the same permission set in the same tenant shares the cached tree (only the role lookup runs).
        $this->actingAs($other, 'api');
        $queries = 0;
        $this->getJson('api/me/menu')->assertOk();
        $this->assertLessThanOrEqual(1, $queries);
    }

    public function test_etag_answers_304_until_the_menu_or_permissions_change(): void
    {
        $user = $this->user(['Inventory.Items.View']);
        $first = $this->actingAs($user, 'api')->getJson('api/me/menu')->assertOk();
        $etag = $first->headers->get('ETag');
        $this->assertNotEmpty($etag);
        $this->assertStringContainsString('private', (string) $first->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-cache', (string) $first->headers->get('Cache-Control'));

        $this->getJson('api/me/menu', ['If-None-Match' => $etag])->assertStatus(304)->assertContent('');
        $this->getJson('api/me/menu', ['If-None-Match' => '"other"'])->assertOk();

        // Role permission change through the package API bumps the version.
        $admin = $this->user(['System.Roles.Edit']);
        $docs = Permission::firstOrCreate(['name' => 'Inventory.Documents.View'], ['status' => 1]);
        $items = Permission::where('name', 'Inventory.Items.View')->first();
        $this->actingAs($admin, 'api')->putJson("api/roles/{$user->roles_id}", ['permissions' => [$items->id, $docs->id]])->assertOk();

        $changed = $this->actingAs($user, 'api')->getJson('api/me/menu', ['If-None-Match' => $etag])->assertOk();
        $this->assertNotSame($etag, $changed->headers->get('ETag'));
        $this->assertContains('inventory>inventory.documents', $this->keys($changed->json('data')));
    }

    public function test_etag_differs_between_envelope_modes(): void
    {
        $user = $this->user();
        $off = $this->actingAs($user, 'api')->getJson('api/me/menu')->headers->get('ETag');
        config(['elgibor.responses.envelope' => true]);
        $on = $this->getJson('api/me/menu', ['If-None-Match' => $off])->assertOk();

        $this->assertNotSame($off, $on->headers->get('ETag'));
        $this->assertNull($on->json('errors'));
        $this->assertSame('dashboard', $on->json('data.0.key'));
    }

    public function test_tenant_override_renames_hides_reorders_and_reparents_only_in_that_tenant(): void
    {
        $editor = $this->user(['System.Menus.Edit', 'Inventory.Items.View', 'Inventory.Documents.View'], 't1');
        $this->actingAs($editor, 'api');

        $this->postJson('api/menus', ['scope' => 'tenant', 'key' => 'inventory.items', 'label' => 'Barang', 'order' => 0])->assertStatus(201);
        $this->postJson('api/menus', ['scope' => 'tenant', 'key' => 'inventory.documents', 'parent_key' => null])->assertStatus(201);
        $this->postJson('api/menus', ['scope' => 'tenant', 'key' => 'dashboard', 'hidden' => true])->assertStatus(201);

        $tree = $this->getJson('api/me/menu')->assertOk()->json('data');
        $this->assertSame(['inventory.documents', 'inventory', 'inventory>inventory.items'], $this->keys($tree), 'documents moved to the top level (order 1 < 2)');
        $this->assertSame('Barang', $tree[1]['children'][0]['label']);

        $other = $this->user(['Inventory.Items.View', 'Inventory.Documents.View'], 't2');
        $this->assertSame(['dashboard', 'inventory', 'inventory>inventory.documents', 'inventory>inventory.items'], $this->menu($other));
    }

    public function test_tenant_can_add_custom_links_with_safe_urls(): void
    {
        $editor = $this->user(['System.Menus.Edit'], 't1');
        $this->actingAs($editor, 'api');

        $id = $this->postJson('api/menus', ['scope' => 'tenant', 'label' => 'Helpdesk', 'url' => 'https://help.example.com/t1', 'order' => 5])
            ->assertStatus(201)->assertJsonPath('data.source', 'custom')->assertJsonPath('data.tenant_id', 't1')->json('data.id');

        $this->assertContains('custom.', array_map(fn ($k) => substr($k, 0, 7), $this->menu($editor)));
        $this->assertNotContains('custom.', array_map(fn ($k) => substr($k, 0, 7), $this->menu($this->user([], 't2'))));

        $this->actingAs($editor, 'api')->patchJson("api/menus/{$id}", ['label' => 'Support'])->assertOk()->assertJsonPath('data.label', 'Support');
        $this->deleteJson("api/menus/{$id}")->assertOk();
        $this->assertDatabaseMissing('menu_items', ['id' => $id]);
    }

    public static function unsafeUrls(): array
    {
        return [
            'javascript' => ['javascript:alert(1)'],
            'javascript mixed case' => ['JaVaScRiPt:alert(1)'],
            'data' => ['data:text/html;base64,PHNjcmlwdD4='],
            'http' => ['http://example.com'],
            'protocol relative' => ['//evil.example.com'],
            'backslash' => ['/\\evil.example.com'],
            'space' => ['/a b'],
            'tab' => ["/a\tb"],
            'newline' => ["/x\njavascript:alert(1)"],
            'https without host' => ['https:///path'],
            'relative without slash' => ['admin/users'],
            'vbscript' => ['vbscript:msgbox(1)'],
        ];
    }

    #[DataProvider('unsafeUrls')]
    public function test_unsafe_urls_are_rejected(string $url): void
    {
        $this->actingAs($this->user(['System.Menus.Manage']), 'api')
            ->postJson('api/menus', ['scope' => 'base', 'label' => 'X', 'url' => $url])
            ->assertStatus(422)->assertJsonValidationErrors('url');

        config(['authentication.menu' => [['key' => 'bad', 'label' => 'Bad', 'url' => $url]]]);
        $this->artisan('authentication:sync-menu')->assertFailed();
        $this->assertDatabaseMissing('menu_items', ['key' => 'bad']);
    }

    public function test_safe_urls_are_accepted(): void
    {
        $this->actingAs($this->user(['System.Menus.Manage']), 'api');
        foreach (['/', '/inventory/items?tab=open#top', 'https://docs.example.com/x'] as $url) {
            $this->postJson('api/menus', ['scope' => 'base', 'label' => 'X', 'url' => $url])->assertStatus(201)->assertJsonPath('data.url', $url);
        }
    }

    public function test_labels_are_plain_text_of_at_most_100_characters_stored_as_is(): void
    {
        $this->actingAs($this->user(['System.Menus.Manage']), 'api');
        $this->postJson('api/menus', ['scope' => 'base', 'label' => str_repeat('a', 101), 'url' => '/x'])->assertStatus(422)->assertJsonValidationErrors('label');

        $html = '<b>Sales</b> & "Co"';
        $this->postJson('api/menus', ['scope' => 'base', 'label' => $html, 'url' => '/x'])->assertStatus(201)->assertJsonPath('data.label', $html);
    }

    public function test_a_tenant_override_cannot_change_the_required_permission(): void
    {
        $editor = $this->user(['System.Menus.Edit'], 't1');
        $this->actingAs($editor, 'api');

        foreach (['permission' => [], 'route' => 'home', 'url' => '/elsewhere', 'context' => 'all'] as $field => $value) {
            $this->postJson('api/menus', ['scope' => 'tenant', 'key' => 'inventory.items', 'label' => 'Mine', $field => $value])
                ->assertStatus(422)->assertJsonValidationErrors($field);
        }

        $id = $this->postJson('api/menus', ['scope' => 'tenant', 'key' => 'inventory.items', 'label' => 'Mine'])->assertStatus(201)->json('data.id');
        $this->patchJson("api/menus/{$id}", ['permission' => null])->assertStatus(422)->assertJsonValidationErrors('permission');

        // Even a row written around the API cannot loosen it: the base row's permission always applies.
        MenuItem::whereKey($id)->update(['permission' => json_encode([]), 'url' => '/elsewhere', 'context' => 'all']);
        $this->assertNotContains('inventory>inventory.items', $this->menu($editor));
        $this->assertContains('inventory>inventory.items', $this->menu($this->user(['Inventory.Items.View'], 't1')));
        $this->assertSame('Mine', $this->actingAs($this->user(['Inventory.Items.View'], 't1'), 'api')->getJson('api/me/menu')->json('data.1.children.0.label'));
    }

    public function test_cross_tenant_access_is_refused(): void
    {
        $t2Editor = $this->user(['System.Menus.Edit'], 't2');
        $t2Row = $this->actingAs($t2Editor, 'api')->postJson('api/menus', ['scope' => 'tenant', 'label' => 'T2 only', 'url' => '/t2'])->json('data.id');

        $t1Editor = $this->user(['System.Menus.Edit', 'System.Menus.View', 'System.Menus.Manage'], 't1');
        $this->actingAs($t1Editor, 'api');
        $this->patchJson("api/menus/{$t2Row}", ['label' => 'hijack'])->assertNotFound();
        $this->deleteJson("api/menus/{$t2Row}")->assertNotFound();
        $this->assertNotContains($t2Row, array_column($this->getJson('api/menus')->assertOk()->json('data'), 'id'));

        // Naming another tenant explicitly is refused by the TenantResolver.
        $this->getJson('api/me/menu', ['X-Tenant' => 't2'])->assertForbidden();
        $this->postJson('api/menus', ['scope' => 'tenant', 'label' => 'x', 'url' => '/x'], ['X-Tenant' => 't2'])->assertForbidden();
        $this->getJson('api/menus', ['X-Tenant' => 't2'])->assertForbidden();

        $this->assertSame('T2 only', MenuItem::find($t2Row)->label);
    }

    public function test_write_permissions_by_scope(): void
    {
        $base = MenuItem::whereNull('tenant_id')->where('key', 'dashboard')->first();

        $viewer = $this->user(['System.Menus.View'], 't1');
        $this->actingAs($viewer, 'api')->getJson('api/menus')->assertOk();
        $this->postJson('api/menus', ['scope' => 'tenant', 'label' => 'x', 'url' => '/x'])->assertForbidden();

        $editor = $this->user(['System.Menus.Edit'], 't1');
        $this->actingAs($editor, 'api')->getJson('api/menus')->assertForbidden();
        $this->postJson('api/menus', ['scope' => 'base', 'label' => 'x', 'url' => '/x'])->assertForbidden();
        $this->patchJson("api/menus/{$base->id}", ['hidden' => true])->assertForbidden();

        $central = $this->user(['System.Menus.Edit'], null);
        $this->actingAs($central, 'api')->postJson('api/menus', ['scope' => 'tenant', 'label' => 'x', 'url' => '/x'])->assertForbidden();

        $manager = $this->user(['System.Menus.Manage'], null);
        $this->actingAs($manager, 'api');
        $this->patchJson("api/menus/{$base->id}", ['label' => 'Home'])->assertStatus(422);
        $this->patchJson("api/menus/{$base->id}", ['hidden' => true])->assertOk();
        $this->deleteJson("api/menus/{$base->id}")->assertStatus(422);
        $this->assertSame([], $this->menu($this->user([], 't1')), 'base hidden: hidden for every tenant');
    }

    public function test_custom_key_collisions_are_refused(): void
    {
        $this->actingAs($this->user(['System.Menus.Manage']), 'api')
            ->postJson('api/menus', ['scope' => 'base', 'key' => 'dashboard', 'label' => 'x', 'url' => '/x'])
            ->assertStatus(422)->assertJsonValidationErrors('key');
    }

    public function test_badges_come_from_a_class_and_are_resolved_per_request(): void
    {
        GoldenBadge::$value = 3;
        config(['authentication.menu' => array_merge(self::ITEMS, [['key' => 'approvals', 'label' => 'Approvals', 'url' => '/approvals', 'badge' => GoldenBadge::class]])]);
        $this->artisan('authentication:sync-menu')->assertSuccessful();
        $user = $this->user();

        $badge = fn () => collect($this->actingAs($user, 'api')->getJson('api/me/menu')->json('data'))->firstWhere('key', 'approvals')['badge'];
        $this->assertSame(3, $badge());
        GoldenBadge::$value = 4;
        $this->assertSame(4, $badge());
        $this->assertNull(collect($this->getJson('api/me/menu')->json('data'))->firstWhere('key', 'dashboard')['badge']);

        config(['authentication.menu' => [['key' => 'x', 'label' => 'X', 'url' => '/x', 'badge' => \stdClass::class]]]);
        $this->artisan('authentication:sync-menu')->assertFailed();
    }

    public function test_menu_fake(): void
    {
        $fake = MenuFake::fake([['key' => 'fake', 'label' => 'Fake', 'icon' => null, 'route' => null, 'url' => '/f', 'badge' => null, 'children' => []]]);
        $user = $this->user();

        $this->actingAs($user, 'api')->getJson('api/me/menu')->assertOk()->assertJsonPath('data.0.key', 'fake');
        $fake->assertResolvedFor($user, 't1');
    }
}

class GoldenBadge implements MenuBadge
{
    public static int|string|null $value = null;

    public function value(Authenticatable $user, ?string $tenant): int|string|null
    {
        return static::$value;
    }
}
