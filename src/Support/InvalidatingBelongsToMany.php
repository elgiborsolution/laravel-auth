<?php

namespace ElgiborSolution\Authentication\Support;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * BelongsToMany that bumps AuthCache's version after every pivot write (sync and toggle go through these).
 *
 * @template TRelatedModel of \Illuminate\Database\Eloquent\Model
 * @template TDeclaringModel of \Illuminate\Database\Eloquent\Model
 *
 * @extends BelongsToMany<TRelatedModel, TDeclaringModel, \Illuminate\Database\Eloquent\Relations\Pivot, 'pivot'>
 */
class InvalidatingBelongsToMany extends BelongsToMany
{
    public function attach($ids, array $attributes = [], $touch = true)
    {
        parent::attach($ids, $attributes, $touch);
        AuthCache::invalidateNowAndAfterCommit();
    }

    public function detach($ids = null, $touch = true)
    {
        $result = parent::detach($ids, $touch);
        AuthCache::invalidateNowAndAfterCommit();

        return $result;
    }

    public function updateExistingPivot($id, array $attributes, $touch = true)
    {
        $result = parent::updateExistingPivot($id, $attributes, $touch);
        AuthCache::invalidateNowAndAfterCommit();

        return $result;
    }
}
