<?php

namespace ElgiborSolution\Authentication\Menu;

use ElgiborSolution\Authentication\Contracts\MenuBadge;
use ElgiborSolution\Authentication\Contracts\MenuResolver;
use ElgiborSolution\Authentication\Models\MenuItem;
use ElgiborSolution\Authentication\Support\AuthCache;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Builds the menu tree from menu_items (base rows + the tenant's overrides and custom links), filtered by the
 * user's role permissions (a config item also needs one permission of each config ancestor) and the tenant context.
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
            ->get(['key', 'tenant_id', 'source', 'label', 'icon', 'route', 'url', 'parent_key', 'order', 'permission', 'context', 'badge', 'hidden']);

        $items = [];
        foreach ($rows as $row) {
            if ($row->tenant_id === null) {
                $items[$row->key] = (array) $row;
            }
        }
        // A base item inherits every base ancestor's permission, hidden flag and context, so moving it never
        // widens access.
        $contexts = $tenant === null ? ['global', 'all'] : ['tenant', 'all'];
        $requires = [];
        $blocked = [];
        foreach ($items as $key => $item) {
            [$requires[$key], $blocked[$key]] = $this->ancestorRules($key, $items, $contexts);
        }
        foreach ($rows as $row) {
            if ($row->tenant_id === null) {
                continue;
            }
            if ($row->source === MenuItem::SOURCE_OVERRIDE || isset($items[$row->key])) {
                if ($row->source !== MenuItem::SOURCE_OVERRIDE || ! isset($items[$row->key])) {
                    continue; // orphaned override (base removed) or a custom link shadowed by a newer base key
                }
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
                $requires[$row->key] = [$this->decode($row->permission)];
            }
        }

        $allowed = array_flip($permissions);
        $children = [];
        foreach ($items as $key => $item) {
            $visible = ! $item['hidden'] && ! ($blocked[$key] ?? false) && in_array($item['context'], $contexts, true);
            foreach ($requires[$key] as $anyOf) {
                $visible = $visible && ($anyOf === [] || array_intersect_key(array_flip($anyOf), $allowed) !== []);
            }
            $parent = $item['parent_key'];
            // Children of a hidden/forbidden parent disappear with it; an unknown parent puts the item at the root.
            $children[$parent !== null && isset($items[$parent]) ? $parent : ''][] = $visible ? $key : null;
        }

        $seen = [];
        $maxDepth = MenuDefinition::maxDepth();
        $node = function (string $key, int $depth) use (&$node, &$seen, $items, $children, $maxDepth): ?array {
            if (isset($seen[$key]) || $depth > $maxDepth) {
                return null; // parent cycle, or deeper than menu_max_depth
            }
            $seen[$key] = true;
            $item = $items[$key];
            $kids = $this->nodes($children[$key] ?? [], $items, $node, $depth + 1);
            if ($kids === [] && $item['route'] === null && $item['url'] === null) {
                return null; // empty group
            }

            return ['key' => $key, 'label' => (string) $item['label'], 'icon' => $item['icon'], 'route' => $item['route'],
                'url' => $item['url'], 'badge' => $item['badge'], 'children' => $kids];
        };

        return $this->nodes($children[''] ?? [], $items, $node, 1);
    }

    /**
     * Permission "any of" lists of a base item and each of its base ancestors, and whether a base ancestor is
     * hidden or outside the current context (cycle-safe).
     *
     * @param  array<string, array<string, mixed>>  $items
     * @param  list<string>  $contexts
     * @return array{0: list<list<string>>, 1: bool}
     */
    private function ancestorRules(string $key, array $items, array $contexts): array
    {
        $lists = [];
        $blocked = false;
        $seen = [];
        for ($k = $key; $k !== null && isset($items[$k]) && ! isset($seen[$k]); $k = $items[$k]['parent_key']) {
            $seen[$k] = true;
            $lists[] = $this->decode($items[$k]['permission']);
            if ($k !== $key) {
                $blocked = $blocked || (bool) $items[$k]['hidden'] || ! in_array($items[$k]['context'], $contexts, true);
            }
        }

        return [$lists, $blocked];
    }

    /** @return list<string> */
    private function decode(mixed $permission): array
    {
        return is_string($permission) ? array_values(array_filter((array) json_decode($permission, true), 'is_string')) : [];
    }

    /**
     * @param  list<string|null>  $keys
     * @param  array<string, array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function nodes(array $keys, array $items, \Closure $node, int $depth): array
    {
        $keys = array_values(array_filter($keys, fn ($k) => $k !== null));
        usort($keys, fn ($a, $b) => [(int) $items[$a]['order'], $a] <=> [(int) $items[$b]['order'], $b]);

        return array_values(array_filter(array_map(fn ($k) => $node($k, $depth), $keys)));
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @return list<array<string, mixed>>
     */
    protected function resolveBadges(array $nodes, Authenticatable $user, ?string $tenant): array
    {
        foreach ($nodes as $i => $node) {
            $class = $node['badge'];
            $value = null;
            if (is_string($class) && is_a($class, MenuBadge::class, true)) {
                try {
                    $value = app($class)->value($user, $tenant);
                } catch (\Throwable $e) {
                    report($e); // a failing badge must not break the menu
                }
            }
            $nodes[$i]['badge'] = $value;
            $nodes[$i]['children'] = $this->resolveBadges($node['children'], $user, $tenant);
        }

        return $nodes;
    }

    private function ttl(): int
    {
        return (int) config('authentication.menu_cache_ttl', 3600);
    }
}
