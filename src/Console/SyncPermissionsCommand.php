<?php

namespace ElgiborSolution\Authentication\Console;

use ElgiborSolution\Authentication\Models\Permission;
use Illuminate\Console\Command;

class SyncPermissionsCommand extends Command
{
    protected $signature = 'authentication:sync-permissions
                            {names?* : Extra permission names (Module.Resource.Action)}
                            {--context=global : Context for newly created permissions}
                            {--dry-run : List the permissions that would be created, create nothing}';

    protected $description = 'Create missing permissions: this package\'s, every installed package\'s `<config>.permissions`, plus any names given';

    public function handle(): int
    {
        $names = array_merge(
            array_values((array) config('authentication.permissions', [])),
            (array) $this->argument('names')
        );

        $invalid = array_filter($names, fn ($n) => ! is_string($n) || ! Permission::isValidName($n));
        if ($invalid) {
            $this->error('Invalid permission name(s), expected Module.Resource.Action (e.g. System.Users.Edit): '.implode(', ', $invalid));

            return self::FAILURE;
        }

        if (config('authentication.permission_discovery', true)) {
            $names = array_merge($names, $this->discover());
        }

        $names = array_values(array_unique($names));
        $existing = Permission::whereIn('name', $names)->pluck('name')->all();
        $missing = array_values(array_diff($names, $existing));

        if ($this->option('dry-run')) {
            foreach ($missing as $name) {
                $this->line("Would create: {$name}");
            }
            $this->info('Permissions checked: '.count($names).', would create: '.count($missing).' (dry run, nothing written).');

            return self::SUCCESS;
        }

        $created = 0;
        foreach ($missing as $name) {
            $permission = Permission::firstOrCreate(['name' => $name], ['status' => 1, 'context' => $this->option('context')]);
            $created += (int) $permission->wasRecentlyCreated;
        }

        $this->info('Permissions checked: '.count($names).", created: {$created}.");

        return self::SUCCESS;
    }

    /**
     * Valid names from every top-level config whose `permissions` key is a list
     * (or map) of strings. Configs whose `permissions` holds anything else are
     * not this convention and are ignored; invalid strings are warned and skipped.
     */
    protected function discover(): array
    {
        $found = [];
        foreach (config()->all() as $key => $section) {
            $list = is_array($section) ? ($section['permissions'] ?? null) : null;
            if ($key === 'authentication' || ! is_array($list) || $list === []
                || array_filter($list, fn ($n) => ! is_string($n))) {
                continue;
            }

            foreach ($list as $name) {
                if (Permission::isValidName($name)) {
                    $found[] = $name;
                } else {
                    $this->warn("Skipped {$key}.permissions entry '{$name}': expected Module.Resource.Action.");
                }
            }
        }

        return $found;
    }
}
