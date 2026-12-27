<?php

namespace ElgiborSolution\Authentication\Console;

use ElgiborSolution\Authentication\Menu\MenuDefinition;
use ElgiborSolution\Authentication\Models\MenuItem;
use ElgiborSolution\Authentication\Support\AuthCache;
use ElgiborSolution\Authentication\Support\ConfigDiscovery;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyncMenuCommand extends Command
{
    protected $signature = 'authentication:sync-menu
                            {--dry-run : List what would change, write nothing}';

    protected $description = 'Store the menu items of config(\'authentication.menu\') and every package\'s `<config>.menu` as base menu rows';

    /** Columns owned by config; `hidden` (set by System.Menus.Manage) and tenant rows are never touched. */
    private const SYNCED = ['label', 'icon', 'route', 'url', 'parent_key', 'order', 'permission', 'context', 'badge'];

    public function handle(): int
    {
        $items = $this->collect();
        if ($items === null) {
            return self::FAILURE;
        }

        $existing = MenuItem::whereNull('tenant_id')->get()->keyBy('key');
        $conflicts = $existing->filter(fn (MenuItem $row) => $row->source !== MenuItem::SOURCE_CONFIG && isset($items[$row->key]))->keys()->all();
        if ($conflicts !== []) {
            $this->error('Config menu keys already used by global custom links (rename one): '.implode(', ', $conflicts));

            return self::FAILURE;
        }

        $parents = array_map(fn ($item) => $item['parent_key'], $items)
            + $existing->filter(fn (MenuItem $row) => $row->source !== MenuItem::SOURCE_CONFIG)->map(fn (MenuItem $row) => $row->parent_key)->all();
        $maxDepth = MenuDefinition::maxDepth();
        $tooDeep = [];
        foreach ($items as $key => $item) {
            if ($item['parent_key'] !== null && ! array_key_exists($item['parent_key'], $parents)) {
                $this->warn("Menu item '{$key}': parent '{$item['parent_key']}' does not exist; it is shown at the top level.");
            }
            $seen = [];
            for ($k = $key; $k !== null && array_key_exists($k, $parents) && ! isset($seen[$k]); $k = $parents[$k]) {
                $seen[$k] = true;
            }
            if ($k !== null && isset($seen[$k])) {
                $this->warn("Menu item '{$key}': its parent chain loops; it is not shown.");
            } elseif (count($seen) > $maxDepth) {
                $tooDeep[] = $key;
            }
        }
        if ($tooDeep !== []) {
            $this->error("Menu items nested deeper than menu_max_depth ({$maxDepth}): ".implode(', ', $tooDeep));

            return self::FAILURE;
        }

        $create = array_diff_key($items, $existing->all());
        $update = [];
        foreach ($items as $key => $item) {
            $row = $existing->get($key);
            if ($row && $this->differs($row, $item)) {
                $update[$key] = $item;
            }
        }
        $delete = $existing->filter(fn (MenuItem $row) => $row->source === MenuItem::SOURCE_CONFIG && ! isset($items[$row->key]))->keys()->all();
        // Tenant overrides of removed items go with them (an override without its base has no permission).
        $orphans = $delete === [] ? 0 : MenuItem::whereNotNull('tenant_id')->where('source', MenuItem::SOURCE_OVERRIDE)->whereIn('key', $delete)->count();

        if ($create !== [] && ($shadowed = MenuItem::whereNotNull('tenant_id')->where('source', MenuItem::SOURCE_CUSTOM)->whereIn('key', array_keys($create))->distinct()->pluck('key')->all()) !== []) {
            $this->warn('New menu keys also used by tenant custom links (those links are hidden behind the config item; rename them): '.implode(', ', $shadowed));
        }

        if ($this->option('dry-run')) {
            foreach (array_keys($create) as $key) {
                $this->line("Would create: {$key}");
            }
            foreach (array_keys($update) as $key) {
                $this->line("Would update: {$key}");
            }
            foreach ($delete as $key) {
                $this->line("Would delete: {$key}");
            }
            $this->info(sprintf('Menu items in config: %d, would create %d, update %d, delete %d and %d tenant overrides (dry run, nothing written).', count($items), count($create), count($update), count($delete), $orphans));

            return self::SUCCESS;
        }

        DB::transaction(function () use ($create, $update, $delete, $existing) {
            foreach ($create as $key => $item) {
                MenuItem::create($item + ['key' => $key, 'tenant_id' => null, 'source' => MenuItem::SOURCE_CONFIG]);
            }
            foreach ($update as $key => $item) {
                $existing[$key]->update($item);
            }
            if ($delete !== []) {
                MenuItem::whereNull('tenant_id')->where('source', MenuItem::SOURCE_CONFIG)->whereIn('key', $delete)->delete();
                MenuItem::whereNotNull('tenant_id')->where('source', MenuItem::SOURCE_OVERRIDE)->whereIn('key', $delete)->delete();
            }
        });

        if ($create !== [] || $update !== [] || $delete !== []) {
            AuthCache::invalidate();
        }

        $this->info(sprintf('Menu items in config: %d, created %d, updated %d, deleted %d and %d tenant overrides.', count($items), count($create), count($update), count($delete), $orphans));

        return self::SUCCESS;
    }

    /**
     * authentication.menu (invalid items fail the command) plus, with menu_discovery, every other config's
     * `menu` list (invalid items are skipped with a warning). Duplicate keys fail.
     *
     * @return array<string, array<string, mixed>>|null
     */
    private function collect(): ?array
    {
        $sources = ['authentication' => (array) config('authentication.menu', [])];
        if (config('authentication.menu_discovery', true)) {
            $sources += ConfigDiscovery::sections('menu');
        }

        $items = [];
        $from = [];
        $failed = false;
        foreach ($sources as $configKey => $list) {
            foreach ($list as $i => $item) {
                [$attributes, $errors] = is_array($item) ? MenuDefinition::fromConfig($item) : [null, ['must be an array']];
                if ($attributes === null) {
                    $message = "{$configKey}.menu[{$i}]: ".implode('; ', $errors);
                    $configKey === 'authentication' ? $this->error($message) : $this->warn("Skipped {$message}");
                    $failed = $failed || $configKey === 'authentication';

                    continue;
                }
                $key = $attributes['key'];
                if (isset($items[$key])) {
                    $this->error("Menu key '{$key}' is declared by both {$from[$key]}.menu and {$configKey}.menu.");
                    $failed = true;

                    continue;
                }
                unset($attributes['key']);
                $items[$key] = $attributes;
                $from[$key] = $configKey;
            }
        }

        return $failed ? null : $items;
    }

    /** @param  array<string, mixed>  $item */
    private function differs(MenuItem $row, array $item): bool
    {
        foreach (self::SYNCED as $column) {
            if ($row->getAttribute($column) != $item[$column]) {
                return true;
            }
        }

        return $row->source !== MenuItem::SOURCE_CONFIG;
    }
}
