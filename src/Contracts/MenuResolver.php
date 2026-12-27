<?php

namespace ElgiborSolution\Authentication\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The menu tree a user sees in a tenant (null = central). Bound to Menu\DefaultMenuResolver;
 * Testing\MenuFake replaces it in tests.
 */
interface MenuResolver
{
    /**
     * @return list<array{key: string, label: string, icon: ?string, route: ?string, url: ?string, badge: int|string|null, children: list<array<string, mixed>>}>
     */
    public function tree(Authenticatable $user, ?string $tenant): array;
}
