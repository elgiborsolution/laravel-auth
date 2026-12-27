<?php

namespace ElgiborSolution\Authentication\Menu;

use ElgiborSolution\Authentication\Contracts\MenuBadge;
use ElgiborSolution\Authentication\Models\Permission;

/**
 * Validation shared by authentication:sync-menu (config items) and the admin API (custom links, overrides).
 */
class MenuDefinition
{
    public const KEY_PATTERN = '/^[a-z0-9][a-z0-9_-]*(\.[a-z0-9_-]+)*$/';

    public const CONTEXTS = ['global', 'tenant', 'all'];

    public const LABEL_MAX = 100;

    /**
     * A relative path ("/inventory/items") or an absolute https URL. Everything else is refused
     * (javascript:, data:, http:, protocol-relative "//host", backslashes, whitespace/control characters).
     */
    public static function isSafeUrl(mixed $url): bool
    {
        if (! is_string($url) || $url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return false;
        }

        if (str_starts_with($url, '/')) {
            return ! str_starts_with($url, '//');
        }

        if (! str_starts_with(strtolower($url), 'https://')) {
            return false;
        }
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '';
    }

    /** @return list<string>|null normalized "any of" list, null when the value is invalid */
    public static function permissions(mixed $value): ?array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }
        $list = is_string($value) ? [$value] : $value;
        if (! is_array($list) || ! array_is_list($list)) {
            return null;
        }
        foreach ($list as $name) {
            if (! is_string($name) || ! Permission::isValidName($name)) {
                return null;
            }
        }

        return array_values(array_unique($list));
    }

    /**
     * Validate one config item and turn it into menu_items attributes.
     *
     * @param  array<mixed>  $item
     * @return array{0: array<string, mixed>|null, 1: list<string>} [attributes or null, errors]
     */
    public static function fromConfig(array $item): array
    {
        $errors = [];
        $key = $item['key'] ?? null;
        if (! is_string($key) || strlen($key) > 191 || ! preg_match(self::KEY_PATTERN, $key)) {
            $errors[] = 'key must be lowercase dotted (e.g. inventory.documents)';
        }
        $label = $item['label'] ?? null;
        if (! is_string($label) || trim($label) === '' || mb_strlen($label) > self::LABEL_MAX) {
            $errors[] = 'label must be plain text, 1-'.self::LABEL_MAX.' characters';
        }
        foreach (['icon' => 100, 'route' => 191] as $field => $max) {
            if (isset($item[$field]) && (! is_string($item[$field]) || mb_strlen($item[$field]) > $max)) {
                $errors[] = "{$field} must be a string of at most {$max} characters";
            }
        }
        if (isset($item['url']) && ! self::isSafeUrl($item['url'])) {
            $errors[] = 'url must be a relative path starting with / or an https:// URL';
        }
        if (isset($item['url'], $item['route'])) {
            $errors[] = 'give route or url, not both';
        }
        $parent = $item['parent'] ?? null;
        if ($parent !== null && (! is_string($parent) || ! preg_match(self::KEY_PATTERN, $parent) || $parent === $key)) {
            $errors[] = 'parent must be another item key';
        }
        if (isset($item['order']) && ! is_int($item['order'])) {
            $errors[] = 'order must be an integer';
        }
        $permission = self::permissions($item['permission'] ?? null);
        if ($permission === null) {
            $errors[] = 'permission must be a Module.Resource.Action name or a list of them (any of)';
        }
        $context = $item['context'] ?? 'all';
        if (! in_array($context, self::CONTEXTS, true)) {
            $errors[] = 'context must be global, tenant or all';
        }
        $badge = $item['badge'] ?? null;
        if ($badge !== null && (! is_string($badge) || ! is_a($badge, MenuBadge::class, true))) {
            $errors[] = 'badge must be a class implementing '.MenuBadge::class;
        }

        if ($errors !== []) {
            return [null, $errors];
        }

        return [[
            'key' => $key,
            'label' => $label,
            'icon' => $item['icon'] ?? null,
            'route' => $item['route'] ?? null,
            'url' => $item['url'] ?? null,
            'parent_key' => $parent,
            'order' => $item['order'] ?? 0,
            'permission' => $permission,
            'context' => $context,
            'badge' => $badge,
        ], []];
    }
}
