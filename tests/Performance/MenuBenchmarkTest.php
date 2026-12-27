<?php

namespace ElgiborSolution\Authentication\Tests\Performance;

use ElgiborSolution\Authentication\Contracts\MenuResolver;
use ElgiborSolution\Authentication\Models\Permission;
use ElgiborSolution\Authentication\Models\Role;
use ElgiborSolution\Authentication\Support\AuthCache;
use ElgiborSolution\Authentication\Tests\TestCase;
use ElgiborSolution\Authentication\Tests\TestUser;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;

/**
 * GET me/menu with 300 items (30 groups x 8 links + 30 top-level links; the user holds the permissions of half the groups).
 * Run: vendor/bin/phpunit --group performance  (excluded from the default run). Prints p50/p95 in ms.
 */
#[Group('performance')]
class MenuBenchmarkTest extends TestCase
{
    private const RUNS = 300;

    public function test_menu_p50_p95_with_300_items(): void
    {
        Schema::table('users', fn ($t) => $t->string('tenant_id', 64)->nullable());
        $items = [];
        $granted = [];
        for ($g = 1; $g <= 30; $g++) {
            $items[] = ['key' => "group{$g}", 'label' => "Group {$g}", 'icon' => 'folder', 'order' => $g];
            for ($i = 1; $i <= 8; $i++) {
                $permission = "Module{$g}.Resource".(($i % 5) + 1).'.View';
                $items[] = ['key' => "group{$g}.item{$i}", 'label' => "Item {$g}.{$i}", 'parent' => "group{$g}",
                    'url' => "/m{$g}/i{$i}", 'order' => $i, 'permission' => $permission, 'context' => $i === 8 ? 'global' : 'all'];
                if ($g % 2 === 0) {
                    $granted[$permission] = true;
                }
            }
        }
        $items = array_merge($items, array_map(fn ($n) => ['key' => "extra{$n}", 'label' => "Extra {$n}", 'url' => "/x/{$n}", 'order' => 100 + $n], range(1, 30)));
        $this->assertCount(300, $items);
        config(['authentication.menu' => $items]);
        $this->artisan('authentication:sync-menu')->assertSuccessful();

        $role = Role::create(['role_name' => 'bench']);
        foreach (array_keys($granted) as $name) {
            $role->permissions()->attach(Permission::create(['name' => $name, 'status' => 1])->id);
        }
        $user = TestUser::create(['name' => 'b', 'email' => 'b@example.com', 'password' => Hash::make('x'), 'roles_id' => $role->id, 'tenant_id' => 't1']);
        $this->actingAs($user, 'api');

        $measure = function (bool $cold, bool $http) use ($user): array {
            $times = [];
            for ($i = 0; $i < self::RUNS; $i++) {
                if ($cold) {
                    AuthCache::invalidate();
                }
                $start = hrtime(true);
                $http ? $this->getJson('api/me/menu')->assertOk() : app(MenuResolver::class)->tree($user, 't1');
                $times[] = (hrtime(true) - $start) / 1e6;
            }
            sort($times);

            return [$times[(int) (self::RUNS * 0.5)], $times[(int) (self::RUNS * 0.95)]];
        };

        gc_disable(); // one long process with 1200 requests: GC pauses would be a bench artifact (FPM starts each request fresh)
        $measure(false, true); // warm up opcache/autoload
        $results = [
            'resolver warm' => $measure(false, false),
            'resolver cold' => $measure(true, false),
            'HTTP warm' => $measure(false, true),
            'HTTP cold' => $measure(true, true),
        ];
        fwrite(STDOUT, "\nGET me/menu, 300 items (".PHP_VERSION.', '.config("database.connections.testing.driver")." DB, array cache):\n");
        foreach ($results as $name => [$p50, $p95]) {
            fwrite(STDOUT, sprintf("  %-14s p50 %6.2f ms   p95 %6.2f ms\n", $name, $p50, $p95));
        }
        $this->assertLessThan(50, $results['resolver warm'][1]);
    }
}
