<?php

namespace ElgiborSolution\Authentication\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A pending activation (the row is deleted when the user activates). code_hash is a keyed hash, never the code.
 *
 * @property int $attempts
 * @property ?string $code_hash
 * @property ?\Illuminate\Support\Carbon $expires_at
 * @property ?\Illuminate\Support\Carbon $locked_until
 * @property list<string> $channels
 * @property string $tenant_id
 */
class UserActivation extends Model
{
    protected $table = 'user_activations';

    protected $guarded = ['id'];

    protected $hidden = ['code_hash'];

    protected $casts = [
        'expires_at' => 'datetime',
        'locked_until' => 'datetime',
        'channels' => 'array',
        'attempts' => 'integer',
    ];

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }
}
