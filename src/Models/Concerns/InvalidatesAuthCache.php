<?php

namespace ElgiborSolution\Authentication\Models\Concerns;

use ElgiborSolution\Authentication\Support\AuthCache;
use ElgiborSolution\Authentication\Support\InvalidatingBelongsToMany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Bumps AuthCache's version when a role or permission is saved or deleted, or when the role_permissions pivot
 * changes through the relation (attach, detach, sync, toggle, updateExistingPivot), so cached role permission
 * sets and menus follow changes made outside the package's controllers. Raw DB writes still need
 * AuthCache::invalidate(). `saved` fires even when nothing changed: don't save roles/permissions on every request.
 */
trait InvalidatesAuthCache
{
    public static function bootInvalidatesAuthCache(): void
    {
        static::saved(fn () => AuthCache::invalidateNowAndAfterCommit());
        static::deleted(fn () => AuthCache::invalidateNowAndAfterCommit());
    }

    /**
     * @template TRelatedModel of Model
     * @template TDeclaringModel of Model
     *
     * @param  Builder<TRelatedModel>  $query
     * @param  TDeclaringModel  $parent
     * @return InvalidatingBelongsToMany<TRelatedModel, TDeclaringModel>
     */
    protected function newBelongsToMany(Builder $query, Model $parent, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey, $relationName = null)
    {
        return new InvalidatingBelongsToMany($query, $parent, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey, $relationName);
    }
}
