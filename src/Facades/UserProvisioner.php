<?php

namespace ElgiborSolution\Authentication\Facades;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;

/**
 * @method static Model provision(array $attributes, array $roles = [], ?string $tenant = null, ?Model $subject = null, ?array $channels = null, ?string $match = null, bool $forceLink = false)
 * @method static Model provisionFor(Model $subject, array $spec, ?string $tenant = null)
 * @method static bool isPending(Model $user)
 * @method static Model|null userFor(Model $subject)
 *
 * @see \ElgiborSolution\Authentication\Provisioning\UserProvisioner
 */
class UserProvisioner extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \ElgiborSolution\Authentication\Provisioning\UserProvisioner::class;
    }
}
