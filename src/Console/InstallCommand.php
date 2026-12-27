<?php

namespace ElgiborSolution\Authentication\Console;

use ElgiborSolution\Support\Console\InstallsPackage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Passport;

class InstallCommand extends Command
{
    use InstallsPackage;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'authentication:install {--force : Overwrite already published files}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Install the Elgibor Authentication package (setup Passport, publish migrations, config auth, and update User model)';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        $this->info('Starting Elgibor Authentication Setup...');

        // Ask for Tenancy
        $isTenancy = $this->confirm('Are you using stancl/tenancy for multi-tenancy?', false);

        // 1. Publish config + migrations (existing files are kept unless --force)
        $this->info('1. Publishing package config and migrations...');
        $this->publishTags(['authentication-config', 'authentication-migrations']);

        // 2. Passport. Rerun-safe: every step is skipped when already done; keys are never overwritten.
        $this->setUpPassport($isTenancy);

        // 3. Update auth.php config
        $this->info('3. Configuring API Guard in config/auth.php...');
        $this->updateAuthConfig();

        // 4. Update User Model
        $this->info('4. Updating User Model with necessary Traits...');
        $this->updateUserModel();

        $this->info('Setup Completed Successfully!');
        $this->permissionsHint('authentication');
        $this->nextSteps([
            'php artisan migrate',
            'php artisan authentication:sync-permissions (creates the permissions listed in config/authentication.php and every package config)',
            'php artisan authentication:sync-menu (stores the menu items of config/authentication.php and every package config)',
        ]);
        
        if ($isTenancy) {
            $this->warn("\n[IMPORTANT] Since you are using stancl/tenancy, you MUST run:");
            $this->warn("php artisan tenants:run passport:client --personal");
            $this->warn("To generate personal access clients for your newly created tenants!\n");
        } else {
            $this->info('You are ready to go.');
        }
        
        return 0;
    }

    /**
     * Passport migrations, keys and (central mode) the personal access client, each only once.
     * Replaces `passport:install`, which republishes migrations and creates a new client on every run.
     */
    protected function setUpPassport(bool $isTenancy): void
    {
        $tenantPath = database_path('migrations/tenant');

        if ($this->publishedMigrationExists('create_oauth_clients_table.php')
            || (glob($tenantPath.'/*create_oauth_clients_table.php') ?: []) !== []) {
            $this->info('2a. Passport migrations already published, skipping.');
        } else {
            $this->info('2a. Publishing Passport config and migrations...');
            Artisan::call('vendor:publish', ['--tag' => 'passport-config'], $this->getOutput());
            Artisan::call('vendor:publish', ['--tag' => 'passport-migrations'], $this->getOutput());

            if ($isTenancy) {
                $this->info('2b. Moving Passport migrations to database/migrations/tenant...');
                File::ensureDirectoryExists($tenantPath, 0755);
                foreach (File::files(database_path('migrations')) as $file) {
                    if (str_contains($file->getFilename(), 'create_oauth_')) {
                        File::move($file->getPathname(), $tenantPath.'/'.$file->getFilename());
                    }
                }
            }
        }

        if (config('passport.private_key') || file_exists(Passport::keyPath('oauth-private.key'))) {
            $this->info('2c. Passport keys already exist, skipping (never overwritten).');
        } else {
            $this->info('2c. Generating Passport keys...');
            Artisan::call('passport:keys', [], $this->getOutput());
        }

        if ($isTenancy) {
            return; // personal access clients live in each tenant database (see the warning below)
        }

        $hasClient = $this->personalAccessClientExists();
        if ($hasClient === true) {
            $this->info('2d. Personal access client already exists, skipping.');
        } elseif ($hasClient === null) {
            $this->warn('2d. oauth_clients table not found: run `php artisan migrate`, then `php artisan passport:client --personal`.');
        } else {
            $this->info('2d. Creating the personal access client...');
            Artisan::call('passport:client', ['--personal' => true, '--name' => config('app.name')], $this->getOutput());
        }
    }

    /** true/false, or null when the clients table is not there yet (not migrated / no database). */
    protected function personalAccessClientExists(): ?bool
    {
        try {
            $table = Passport::client()->getTable();
            if (! Schema::hasTable($table)) {
                return null;
            }

            // Passport 12: personal_access_client flag; Passport 13: grant_types JSON list.
            return Schema::hasColumn($table, 'personal_access_client')
                ? DB::table($table)->where('personal_access_client', true)->where('revoked', false)->exists()
                : DB::table($table)->where('grant_types', 'like', '%personal_access%')->where('revoked', false)->exists();
        } catch (\Throwable) {
            return null;
        }
    }

    protected function updateAuthConfig()
    {
        $authConfigPath = config_path('auth.php');

        if (!File::exists($authConfigPath)) {
            $this->warn('config/auth.php not found. Skipping.');
            return;
        }

        $content = File::get($authConfigPath);

        // Check if api guard already exists
        if (strpos($content, "'api' => [") !== false) {
            $this->info('API guard already configured.');
            return;
        }

        // Inject the api guard block under the web guard
        $search = <<<EOT
    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
EOT;

        $replace = <<<EOT
    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],

        'api' => [
            'driver' => 'passport',
            'provider' => 'users',
        ],
EOT;
        // Some systems might have a different default auth.php spacing
        if (strpos($content, $search) !== false) {
            $content = str_replace($search, $replace, $content);
            File::put($authConfigPath, $content);
            $this->info('API guard successfully added.');
        } else {
            // Alternative search if spacing differs
            $this->warn('Could not auto-inject api guard. Please manually add the api guard in config/auth.php.');
        }
    }

    protected function updateUserModel()
    {
        $userModelPath = app_path('Models/User.php');

        if (!File::exists($userModelPath)) {
            $this->warn('app/Models/User.php not found. Skipping.');
            return;
        }

        $content = File::get($userModelPath);
        $updated = false;

        // Inject HasApiTokens import
        if (strpos($content, 'Laravel\Passport\HasApiTokens') === false) {
            $content = str_replace(
                "use Illuminate\Foundation\Auth\User as Authenticatable;",
                "use Illuminate\Foundation\Auth\User as Authenticatable;\nuse Laravel\Passport\HasApiTokens;",
                $content
            );
            $updated = true;
        }

        // Inject HasCustomRole import
        if (strpos($content, 'ElgiborSolution\Authentication\Traits\HasCustomRole') === false) {
            // Replace the previous string if we just injected it, otherwise replace Authenticatable
            if (strpos($content, "use Laravel\Passport\HasApiTokens;") !== false) {
                $content = str_replace(
                    "use Laravel\Passport\HasApiTokens;",
                    "use Laravel\Passport\HasApiTokens;\nuse ElgiborSolution\Authentication\Traits\HasCustomRole;",
                    $content
                );
            } else {
                $content = str_replace(
                    "use Illuminate\Foundation\Auth\User as Authenticatable;",
                    "use Illuminate\Foundation\Auth\User as Authenticatable;\nuse ElgiborSolution\Authentication\Traits\HasCustomRole;",
                    $content
                );
            }
            $updated = true;
        }

        // Inject HasApiTokens and HasCustomRole traits into the class
        if (strpos($content, 'use HasApiTokens, HasCustomRole') === false && strpos($content, 'use HasFactory') !== false) {
            $content = preg_replace(
                '/use HasFactory(.*);/',
                'use HasApiTokens, HasCustomRole, HasFactory$1;',
                $content
            );
            $updated = true;
        }

        if ($updated) {
            File::put($userModelPath, $content);
            $this->info('User model updated with HasApiTokens and HasCustomRole.');
        } else {
            $this->info('User model already has the required traits.');
        }
    }
}
