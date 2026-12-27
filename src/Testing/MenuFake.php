<?php

namespace ElgiborSolution\Authentication\Testing;

use ElgiborSolution\Authentication\Contracts\MenuResolver;
use Illuminate\Contracts\Auth\Authenticatable;
use LogicException;
use PHPUnit\Framework\Assert;

/**
 * Test double for the menu: returns a fixed tree and records who asked.
 *
 *   $menu = MenuFake::fake([['key' => 'home', 'label' => 'Home', ...]]);
 *   $this->getJson('/api/me/menu')->assertOk();
 *   $menu->assertResolvedFor($user, 'tenant-1');
 */
class MenuFake implements MenuResolver
{
    /** @var list<array{user: mixed, tenant: ?string}> */
    public array $calls = [];

    /** @param  list<array<string, mixed>>  $tree */
    public function __construct(public array $tree = [])
    {
        if (! app()->environment('testing')) {
            throw new LogicException('MenuFake is for tests only (APP_ENV=testing).');
        }
    }

    /** @param  list<array<string, mixed>>  $tree */
    public static function fake(array $tree = []): self
    {
        $fake = new self($tree);
        app()->instance(MenuResolver::class, $fake);

        return $fake;
    }

    public function tree(Authenticatable $user, ?string $tenant): array
    {
        $this->calls[] = ['user' => $user->getAuthIdentifier(), 'tenant' => $tenant];

        return $this->tree;
    }

    public function assertResolvedFor(Authenticatable $user, ?string $tenant = null): void
    {
        Assert::assertContains(['user' => $user->getAuthIdentifier(), 'tenant' => $tenant], $this->calls, 'The menu was not resolved for this user and tenant.');
    }

    public function assertNotResolved(): void
    {
        Assert::assertSame([], $this->calls, 'The menu was resolved.');
    }
}
