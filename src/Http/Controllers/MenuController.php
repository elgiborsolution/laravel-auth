<?php

namespace ElgiborSolution\Authentication\Http\Controllers;

use ElgiborSolution\Authentication\Contracts\MenuResolver;
use ElgiborSolution\Authentication\Menu\MenuDefinition;
use ElgiborSolution\Authentication\Models\MenuItem;
use ElgiborSolution\Authentication\Support\AuthCache;
use ElgiborSolution\Authentication\Traits\ApiResponse;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * GET me/menu (the signed-in user's tree) and the menu admin API. Showing or hiding an item is navigation,
 * not authorization: every route the menu points to must still check its own permission.
 */
class MenuController extends Controller
{
    use ApiResponse;

    /** Fields a tenant may change on a base item (its override). Permission, route, url and context stay. */
    private const OVERRIDE_FIELDS = ['label', 'icon', 'order', 'parent_key', 'hidden'];

    /**
     * The signed-in user's menu tree.
     *
     * Filtered server-side by the user's role permissions and the current tenant (overrides and custom links
     * applied). Supports `If-None-Match`: an unchanged menu answers `304 Not Modified` without a body.
     */
    #[Response(200, 'The tree (envelope on: same `data`, plus `errors: null`).', type: 'array{status: int, message: string, data: list<array{key: string, label: string, icon: string|null, route: string|null, url: string|null, badge: int|string|null, children: list<array<string, mixed>>}>, errors?: null}')]
    #[Response(304, 'Not modified: the menu still matches the `If-None-Match` ETag (empty body).')]
    public function me(Request $request): JsonResponse
    {
        $tenant = app(TenantResolver::class)->current($request);
        $tree = app(MenuResolver::class)->tree($request->user(), $tenant);

        $response = $this->successResponse('Menu retrieved successfully', $tree);
        $response->setEtag(sha1((string) $response->getContent()));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-cache');
        $response->isNotModified($request);

        return $response;
    }

    /**
     * Menu rows for editing: base rows plus the current tenant's overrides and custom links.
     */
    #[Response(200, 'Rows (envelope on: plus `errors: null`).', type: 'array{status: int, message: string, data: list<array{id: int, key: string, tenant_id: string|null, source: string, label: string|null, icon: string|null, route: string|null, url: string|null, parent_key: string|null, order: int|null, permission: list<string>|null, context: string, badge: string|null, hidden: bool}>, errors?: null}')]
    public function index(Request $request): JsonResponse
    {
        $tenant = app(TenantResolver::class)->current($request);

        $rows = MenuItem::query()
            ->where(fn ($q) => $tenant === null ? $q->whereNull('tenant_id') : $q->whereNull('tenant_id')->orWhere('tenant_id', $tenant))
            ->orderByRaw('tenant_id is not null')->orderBy('parent_key')->orderBy('order')->orderBy('key')
            ->get();

        return $this->successResponse('Menu items retrieved successfully', $rows);
    }

    /**
     * Create a custom link, or a tenant override of a base item.
     *
     * `scope=base` (permission System.Menus.Manage) adds a global custom link. `scope=tenant` (System.Menus.Edit)
     * acts in the current tenant: with the `key` of a base item it saves that tenant's override (label, icon,
     * order, parent_key, hidden only; `parent_key: null` = move to the top level), otherwise it adds a custom link.
     */
    #[BodyParameter('scope', '`base` (System.Menus.Manage) or `tenant` (System.Menus.Edit, current tenant).', required: true, type: 'string')]
    #[BodyParameter('key', 'Lowercase dotted key. A base item key with scope=tenant saves an override; omit for a generated custom key.', type: 'string')]
    #[BodyParameter('label', 'Plain text, max 100 (required for new links; on an override: the tenant\'s label).', type: 'string')]
    #[BodyParameter('icon', 'Icon name.', type: 'string')]
    #[BodyParameter('order', 'Sort order among siblings (ascending).', type: 'int')]
    #[BodyParameter('parent_key', 'Key of the parent item (on an override: null = top level).', type: 'string')]
    #[BodyParameter('hidden', 'Hide the item.', type: 'bool')]
    #[BodyParameter('url', 'Custom links only: `/relative/path` or `https://` URL.', type: 'string')]
    #[BodyParameter('route', 'Custom links only: route name (letters, digits, _ . -; max 191).', type: 'string')]
    #[BodyParameter('permission', 'Custom links only: Module.Resource.Action, or a list (any of).', type: 'string|list<string>')]
    #[BodyParameter('context', 'Base custom links only: global, tenant or all.', type: 'string')]
    #[Response(201, 'Created (an existing override is updated: 200).', type: 'array{status: int, message: string, data: array{id: int, key: string, tenant_id: string|null, source: string, label: string|null, icon: string|null, route: string|null, url: string|null, parent_key: string|null, order: int|null, permission: list<string>|null, context: string, badge: string|null, hidden: bool}, errors?: null}')]
    #[Response(200, 'Existing override updated.', type: 'array{status: int, message: string, data: array{id: int, key: string, tenant_id: string|null, source: string, label: string|null, icon: string|null, route: string|null, url: string|null, parent_key: string|null, order: int|null, permission: list<string>|null, context: string, badge: string|null, hidden: bool}, errors?: null}')]
    public function store(Request $request): JsonResponse
    {
        $scope = $request->input('scope');
        if (! in_array($scope, ['base', 'tenant'], true)) {
            return $this->errorResponse(['scope' => ['The scope must be base or tenant.']], 422, 'Validation Error');
        }
        $tenant = $this->authorizeScope($request, $scope === 'base' ? null : 'tenant');

        $key = $request->input('key');
        $base = is_string($key) ? MenuItem::whereNull('tenant_id')->where('key', $key)->first() : null;

        if ($scope === 'tenant' && $base) {
            $data = $this->validated($request, override: true);
            if ($data instanceof JsonResponse) {
                return $data;
            }
            if (array_key_exists('parent_key', $data) && ($problem = $this->treeProblem($tenant, $base->key, $data['parent_key'], true))) {
                return $problem;
            }
            try {
                $row = MenuItem::updateOrCreate(['tenant_id' => $tenant, 'key' => $base->key], $data + ['source' => MenuItem::SOURCE_OVERRIDE, 'context' => $base->context]);
            } catch (UniqueConstraintViolationException) {
                return $this->errorResponse(['key' => ['The key is already taken.']], 422, 'Validation Error');
            }
            AuthCache::invalidate();

            return $this->successResponse('Menu override saved successfully', $row->fresh(), $row->wasRecentlyCreated ? 201 : 200);
        }

        if ($base || ($scope === 'tenant' && is_string($key) && MenuItem::where('tenant_id', $tenant)->where('key', $key)->exists())) {
            return $this->errorResponse(['key' => ['The key is already taken.']], 422, 'Validation Error');
        }

        $data = $this->validated($request, override: false, base: $scope === 'base');
        if ($data instanceof JsonResponse) {
            return $data;
        }
        $max = (int) config('authentication.menu_max_custom_links', 200);
        if (MenuItem::where('tenant_scope', (string) $tenant)->where('source', MenuItem::SOURCE_CUSTOM)->count() >= $max) {
            return $this->errorResponse(['menu' => ["At most {$max} custom links."]], 422, 'Validation Error');
        }
        $key = is_string($key) ? $key : 'custom.'.Str::lower((string) Str::ulid());
        if ($problem = $this->treeProblem($tenant, $key, $data['parent_key'] ?? null)) {
            return $problem;
        }
        try {
            $row = MenuItem::create($data + ['key' => $key, 'tenant_id' => $tenant, 'source' => MenuItem::SOURCE_CUSTOM]);
        } catch (UniqueConstraintViolationException) {
            return $this->errorResponse(['key' => ['The key is already taken.']], 422, 'Validation Error');
        }
        AuthCache::invalidate();

        return $this->successResponse('Menu item created successfully', $row->fresh(), 201);
    }

    /**
     * Update a menu row.
     *
     * Base rows need System.Menus.Manage (config items: only `hidden`; change the rest in config and run
     * `authentication:sync-menu`). Tenant rows need System.Menus.Edit and must belong to the current tenant.
     */
    #[BodyParameter('label', 'Plain text, max 100 (required for new links; on an override: the tenant\'s label).', type: 'string')]
    #[BodyParameter('icon', 'Icon name.', type: 'string')]
    #[BodyParameter('order', 'Sort order among siblings (ascending).', type: 'int')]
    #[BodyParameter('parent_key', 'Key of the parent item (on an override: null = top level).', type: 'string')]
    #[BodyParameter('hidden', 'Hide the item.', type: 'bool')]
    #[BodyParameter('url', 'Custom links only: `/relative/path` or `https://` URL.', type: 'string')]
    #[BodyParameter('route', 'Custom links only: route name (letters, digits, _ . -; max 191).', type: 'string')]
    #[BodyParameter('permission', 'Custom links only: Module.Resource.Action, or a list (any of).', type: 'string|list<string>')]
    #[BodyParameter('context', 'Base custom links only: global, tenant or all.', type: 'string')]
    #[Response(200, 'Updated row.', type: 'array{status: int, message: string, data: array{id: int, key: string, tenant_id: string|null, source: string, label: string|null, icon: string|null, route: string|null, url: string|null, parent_key: string|null, order: int|null, permission: list<string>|null, context: string, badge: string|null, hidden: bool}, errors?: null}')]
    public function update(Request $request, string $id): JsonResponse
    {
        $row = $this->findRow($request, $id);
        if (! $row) {
            return $this->errorResponse(['menu' => ['Menu item not found.']], 404, 'Menu item not found.');
        }

        // An override stays an override, even when its base item is gone: it can never gain a url or permission.
        $isOverride = $row->source === MenuItem::SOURCE_OVERRIDE;
        $configBase = $row->isBase() && $row->source === MenuItem::SOURCE_CONFIG;

        if ($configBase && $request->except('hidden') !== []) {
            return $this->errorResponse(['menu' => ['Config items are changed in config (then authentication:sync-menu); only hidden can be set here.']], 422, 'Validation Error');
        }

        $data = $this->validated($request, override: $isOverride || $configBase, base: $row->isBase(), partial: true, only: $configBase ? ['hidden'] : null);
        if ($data instanceof JsonResponse) {
            return $data;
        }
        if (array_key_exists('parent_key', $data) && ($problem = $this->treeProblem($row->tenant_id, $row->key, $data['parent_key'], $isOverride))) {
            return $problem;
        }
        $row->update($data);
        AuthCache::invalidate();

        return $this->successResponse('Menu item updated successfully', $row->fresh());
    }

    /**
     * Delete a custom link or a tenant override.
     *
     * Deleting an override makes the tenant fall back to the base item. Config items are removed from config
     * instead (then `authentication:sync-menu`).
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $row = $this->findRow($request, $id);
        if (! $row) {
            return $this->errorResponse(['menu' => ['Menu item not found.']], 404, 'Menu item not found.');
        }
        if ($row->isBase() && $row->source === MenuItem::SOURCE_CONFIG) {
            return $this->errorResponse(['menu' => ['Config items are removed from config (then authentication:sync-menu).']], 422, 'Validation Error');
        }

        DB::transaction(function () use ($row) {
            if ($row->isBase()) { // a removed global link takes the tenants' overrides of it along
                MenuItem::whereNotNull('tenant_id')->where('key', $row->key)->where('source', MenuItem::SOURCE_OVERRIDE)->delete();
            }
            $row->delete();
        });
        AuthCache::invalidate();

        return $this->successResponse('Menu item deleted successfully', null);
    }

    /**
     * Base rows: System.Menus.Manage. Tenant rows: System.Menus.Edit and the current tenant (403 without one).
     * Another tenant's row is not found (404), whatever the caller's permissions.
     */
    private function findRow(Request $request, string $id): ?MenuItem
    {
        $row = ctype_digit($id) ? MenuItem::find((int) $id) : null;
        if (! $row) {
            return null;
        }
        $tenant = app(TenantResolver::class)->current($request);
        if (! $row->isBase() && $row->tenant_id !== $tenant) {
            return null;
        }
        $this->authorizeScope($request, $row->isBase() ? null : 'tenant');

        return $row;
    }

    /**
     * 422 when giving $key the parent $parent would create a cycle or nest deeper than menu_max_depth in the
     * scope's effective tree (base rows plus, for a tenant, its overrides and custom links).
     */
    private function treeProblem(?string $tenant, string $key, ?string $parent, bool $override = false): ?JsonResponse
    {
        $rows = MenuItem::query()
            ->where(fn ($q) => $tenant === null ? $q->whereNull('tenant_id') : $q->whereNull('tenant_id')->orWhere('tenant_id', $tenant))
            ->orderByRaw('tenant_id is not null')
            ->get(['key', 'tenant_id', 'source', 'parent_key']);
        $parents = [];
        foreach ($rows as $row) {
            if ($row->tenant_id === null) {
                $parents[$row->key] = $row->parent_key;
            } elseif ($row->source === MenuItem::SOURCE_OVERRIDE) {
                if (array_key_exists($row->key, $parents) && $row->parent_key !== null) {
                    $parents[$row->key] = $row->parent_key === '' ? null : $row->parent_key;
                }
            } elseif (! array_key_exists($row->key, $parents)) {
                $parents[$row->key] = $row->parent_key;
            }
        }
        if (! ($override && $parent === null)) { // an override's null parent_key = keep the base parent
            $parents[$key] = $parent === '' ? null : $parent;
        }

        $problem = MenuDefinition::treeProblem($parents, MenuDefinition::maxDepth(), $key);
        if ($problem === null) {
            return null;
        }

        return $this->errorResponse(['parent_key' => [$problem[0] === 'cycle'
            ? 'The parent would create a cycle.'
            : 'The menu would be nested deeper than '.MenuDefinition::maxDepth().' levels.']], 422, 'Validation Error');
    }

    private function authorizeScope(Request $request, ?string $scope): ?string
    {
        if ($scope === null) {
            Gate::authorize((string) config('authentication.permissions.menus_manage', 'System.Menus.Manage'));

            return null;
        }

        Gate::authorize((string) config('authentication.permissions.menus_edit', 'System.Menus.Edit'));
        $tenant = app(TenantResolver::class)->current($request);
        if ($tenant === null) {
            abort(403, 'Tenant menu edits need a tenant.');
        }

        return $tenant;
    }

    /**
     * @param  list<string>|null  $only
     * @return array<string, mixed>|JsonResponse
     */
    private function validated(Request $request, bool $override, bool $base = false, bool $partial = false, ?array $only = null): array|JsonResponse
    {
        $sometimes = $partial ? 'sometimes' : 'nullable';
        $rules = [
            'label' => [$override || $partial ? 'sometimes' : 'required', $override ? 'nullable' : 'filled', 'string', 'max:'.MenuDefinition::LABEL_MAX],
            'icon' => [$sometimes, 'nullable', 'string', 'max:100'],
            'order' => [$sometimes, 'nullable', 'integer', 'between:-100000,100000'],
            'parent_key' => [$sometimes, 'nullable', 'string', 'max:191', 'regex:'.MenuDefinition::KEY_PATTERN],
            'hidden' => [$sometimes, 'boolean'],
        ];
        if ($override) {
            // Overrides never change what an item requires or where it points (no privilege games): refuse the
            // field when it is sent at all, even empty (Laravel's `prohibited` lets [] and null through).
            $sent = array_intersect(['permission', 'route', 'url', 'context', 'badge'], array_keys($request->all()));
            if ($sent !== []) {
                return $this->errorResponse(array_fill_keys(array_values($sent), ['This field cannot be changed on an override of a base menu item.']), 422, 'Validation Error');
            }
        } else {
            $rules += [
                'key' => [$partial ? 'prohibited' : 'nullable', 'string', 'max:191', 'regex:'.MenuDefinition::KEY_PATTERN],
                'route' => [$sometimes, 'nullable', 'string', 'regex:'.MenuDefinition::ROUTE_PATTERN],
                'url' => [$sometimes, 'nullable', 'string', 'max:2048', function ($attribute, $value, $fail) {
                    if ($value !== null && ! MenuDefinition::isSafeUrl($value)) {
                        $fail('The url must be a relative path starting with / or an https:// URL.');
                    }
                }],
                'permission' => [$sometimes, function ($attribute, $value, $fail) {
                    if (MenuDefinition::permissions($value) === null) {
                        $fail('The permission must be a Module.Resource.Action name or a list of them.');
                    }
                }],
                'context' => $base ? [$sometimes, Rule::in(MenuDefinition::CONTEXTS)] : ['prohibited'],
                'badge' => ['prohibited'], // badges come from config only (a class name)
            ];
        }
        if ($only !== null) {
            $rules = array_intersect_key($rules, array_flip($only));
        }

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return $this->errorResponse($validator->errors(), 422, 'Validation Error');
        }

        $data = $validator->validated();
        unset($data['key']);
        if (array_key_exists('permission', $data)) {
            $data['permission'] = MenuDefinition::permissions($data['permission']);
        }
        if (! $partial && ! $override && ! array_key_exists('order', $data)) {
            $data['order'] = 0;
        }
        if ($override && array_key_exists('parent_key', $data) && $data['parent_key'] === null) {
            $data['parent_key'] = ''; // explicit null on an override = top level (absent = keep the base parent)
        }

        return array_intersect_key($data, array_flip($override ? self::OVERRIDE_FIELDS : array_merge(self::OVERRIDE_FIELDS, ['route', 'url', 'permission', 'context'])));
    }
}
