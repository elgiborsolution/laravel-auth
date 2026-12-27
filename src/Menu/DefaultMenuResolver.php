<?php

namespace ElgiborSolution\Authentication\Menu;

use ElgiborSolution\Authentication\Contracts\MenuBadge;
use ElgiborSolution\Authentication\Contracts\MenuResolver;
use ElgiborSolution\Authentication\Support\AuthCache;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Builds the menu tree from menu_items (base rows + the tenant's overrides and custom links), filtered by the
 * user's role permissions and the tenant context.
 *
 * Speed: the tree is cached per (tenant, sorted permission set) under AuthCache's version, which every menu
 * write, authentication:sync-menu and role/permission change bumps. Cold build = 2 queries (permission names
 * of the user's role, menu rows); warm = 0. Badges are resolved per call, after the cache.
 */
class DefaultMenuResolver implements MenuResolver
{
    public function tree(Authenticatable $user, ?string $tenant): array
    {
        $permissions = $this->permissionSet($user);
        $key = AuthCache::key('menu:'.sha1(($tenant === null ? "\0central" : 't:'.$tenant).'|'.implode(',', $permissions)));

        $tree = Cache::remember($key, $this->ttl(), fn () => $this->build($tenant, $permissions));

        return $this->resolveBadges($tree, $user, $tenant);
    }

    /**
     * Active permission names of the user's active role, sorted. Users without a role (no `roles_id`) have none.
     *
     * @return list<string>
     */
    protected function permissionSet(Authenticatable $user): array
    {
        $roleId = method_exists($user, 'getAttribute') ? $user->getAttribute('roles_id') : null;
        if ($roleId === null) {
            return [];
        }

        return Cache::remember(AuthCache::key("menu_permissions:{$roleId}"), $this->ttl(), function () use ($roleId) {
            $names = DB::table('role_permissions')
                ->join('permissions', 'permissions.id', '=', 'role_permissions.permissions_id')
                ->join('roles', 'roles.id', '=', 'role_permissions.roles_id')
                ->where('role_permissions.roles_id', $roleId)
                ->where('permissions.status', 1)
                ->where(fn ($q) => $q->where('roles.is_active', true)->orWhereNull('roles.is_active'))
                ->pluck('permissions.name')
                ->unique()->sort()->values()->all();

            return array_map('strval', $names);
        });
    }

    /**
     * @param  list<string>  $permissions
     * @return list<array<string, mixed>>
     */
    protected function build(?string $tenant, array $permissions): array
    {
        $rows = DB::table('menu_items')
            ->where(fn ($q) => $tenant === null ? $q->whereNull('tenant_id') : $q->whereNull('tenant_id')->orWhere('tenant_id', $tenant))
            ->get(['key', 'tenant_id', 'label', 'icon', 'route', 'url', 'parent_key', 'order', 'permission', 'context', 'badge', 'hidden']);

        $items = [];
        foreach ($rows as $row) {
            if ($row->tenant_id === null) {
                $items[$row->key] = (array) $row;
            }
        }
        foreach ($rows as $row) {
            if ($row->tenant_id === null) {
                continue;
            }
            if (isset($items[$row->key])) {
                // Tenant override: display fields only. Permission, route, url, context and badge stay the base row's.
                $base = &$items[$row->key];
                $base['label'] = $row->label ?? $base['label'];
                $base['icon'] = $row->icon ?? $base['icon'];
                $base['order'] = $row->order ?? $base['order'];
                $base['parent_key'] = $row->parent_key === null ? $base['parent_key'] : ($row->parent_key === '' ? null : $row->parent_key);
                $base['hidden'] = (bool) $base['hidden'] || (bool) $row->hidden;
                unset($base);
            } else {
                $items[$row->key] = ['context' => 'all', 'badge' => null] + (array) $row;
            }
        }

        $allowed = array_flip($permissions);
        $contexts = $tenant === null ? ['global', 'all'] : ['tenant', 'all'];
        $children = [];
        foreach ($items as $key => $item) {
            $required = is_string($item['permission']) ? (array) json_decode($item['permission'], true) : [];
            $visible = ! $item['hidden'] && in_array($item['context'], $contexts, true)
                && ($required === [] || array_intersect_key(array_flip($required), $allowed) !== []);
            $parent = $item['parent_key'];
            // Children of a hidden/forbidden parent disappear with it; an unknown parent puts the item at the root.
            $children[$parent !== null && isset($items[$parent]) ? $parent : ''][] = $visible ? $key : null;
        }

        $seen = [];
        $node = function (string $key) use (&$node, &$seen, $items, $children): ?array {
            if (isset($seen[$key])) {
                return null; // parent cycle
            }
            $seen[$key] = true;
            $item = $items[$key];
            $kids = $this->nodes($children[$key] ?? [], $items, $node);
            if ($kids === [] && $item['route'] === null && $item['url'] === null) {
                return null; // empty group
            }

            return ['key' => $key, 'label' => (string) $item['label'], 'icon' => $item['icon'], 'route' => $item['route'],
                'url' => $item['url'], 'badge' => $item['badge'], 'children' => $kids];
        };

        return $this->nodes($children[''] ?? [], $items, $node);
    }

    /**
     * @param  list<string|null>  $keys
     * @param  array<string, array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function nodes(array $keys, array $items, \Closure $node): array
    {
        $keys = array_values(array_filter($keys, fn ($k) => $k !== null));
        usort($keys, fn ($a, $b) => [(int) $items[$a]['order'], $a] <=> [(int) $items[$b]['order'], $b]);

        return array_values(array_filter(array_map($node, $keys)));
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @return list<array<string, mixed>>
     */
    protected function resolveBadges(array $nodes, Authenticatable $user, ?string $tenant): array
    {
        foreach ($nodes as $i => $node) {
            $class = $node['badge'];
            $nodes[$i]['badge'] = is_string($class) && is_a($class, MenuBadge::class, true)
                ? app($class)->value($user, $tenant)
                : null;
            $nodes[$i]['children'] = $this->resolveBadges($node['children'], $user, $tenant);
        }

        return $nodes;
    }

    private function ttl(): int
    {
        return (int) config('authentication.menu_cache_ttl', 3600);
    }
}
