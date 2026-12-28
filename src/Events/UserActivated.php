<?php

namespace ElgiborSolution\Authentication\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Database\Eloquent\Model;

/** A provisioned user set a password with their activation code. Dispatched after commit. */
class UserActivated implements ShouldDispatchAfterCommit
{
    public function __construct(public Model $user, public ?string $tenant) {}
}
