<?php

namespace ElgiborSolution\Authentication\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Database\Eloquent\Model;

/** A user was created ($created) or an existing one linked for $subject. Dispatched after commit. */
class UserProvisioned implements ShouldDispatchAfterCommit
{
    public function __construct(
        public Model $user,
        public ?Model $subject,
        public ?string $tenant,
        public bool $created,
    ) {}
}
