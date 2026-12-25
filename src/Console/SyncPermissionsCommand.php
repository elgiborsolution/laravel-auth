<?php

namespace ElgiborSolution\Authentication\Console;

use ElgiborSolution\Authentication\Models\Permission;
use Illuminate\Console\Command;

class SyncPermissionsCommand extends Command
{
    protected $signature = 'authentication:sync-permissions
                            {names?* : Extra permission names (Module.Resource.Action)}
                            {--context=global : Context for newly created permissions}';

    protected $description = 'Create missing permissions: this package\'s admin permissions plus any names given';

    public function handle(): int
    {
        $names = array_values(array_unique(array_merge(
            array_values((array) config('authentication.permissions', [])),
            (array) $this->argument('names')
        )));

        $invalid = array_filter($names, fn ($n) => ! is_string($n) || ! Permission::isValidName($n));
        if ($invalid) {
            $this->error('Invalid permission name(s), expected Module.Resource.Action (e.g. System.Users.Edit): '.implode(', ', $invalid));

            return self::FAILURE;
        }

        $created = 0;
        foreach ($names as $name) {
            $permission = Permission::firstOrCreate(['name' => $name], ['status' => 1, 'context' => $this->option('context')]);
            $created += (int) $permission->wasRecentlyCreated;
        }

        $this->info("Permissions checked: ".count($names).", created: {$created}.");

        return self::SUCCESS;
    }
}
