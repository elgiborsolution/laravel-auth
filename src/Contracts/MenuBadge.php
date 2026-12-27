<?php

namespace ElgiborSolution\Authentication\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Badge value of a menu item (e.g. pending approvals), named by class in the item's `badge` config field.
 * Resolved from the container on every GET me/menu (after the cached tree), so keep it cheap or cache it.
 */
interface MenuBadge
{
    /** null = no badge. */
    public function value(Authenticatable $user, ?string $tenant): int|string|null;
}
