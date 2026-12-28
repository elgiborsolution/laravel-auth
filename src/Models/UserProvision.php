<?php

namespace ElgiborSolution\Authentication\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Link between a provisioned user and the domain record it was created for (unique per subject).
 *
 * @property int|string $user_id
 * @property string $subject_type
 * @property string $subject_id
 * @property string $tenant_id
 */
class UserProvision extends Model
{
    protected $table = 'user_provisions';

    protected $guarded = ['id'];

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}
