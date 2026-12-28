<?php

namespace ElgiborSolution\Authentication\Provisioning;

use ElgiborSolution\Authentication\Events\UserProvisioned;
use ElgiborSolution\Authentication\Models\Role;
use ElgiborSolution\Authentication\Models\UserProvision;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Creates (or links) the user account for a domain record, e.g. an approved registration. The user gets no usable
 * password: they activate with a one-time code (ActivationCodes) sent on the given channels.
 */
class UserProvisioner
{
    public function __construct(protected ActivationCodes $codes) {}

    /**
     * Create a user from $attributes (user columns; no `password`), give it the role (by `role_name`; one role per
     * user), and send an activation code. Runs inside the caller's transaction; the notification and
     * UserProvisioned go out after commit.
     *
     * Idempotent per $subject: a subject that already has a user returns it unchanged. When a user with the same
     * identifier (case-insensitive) already exists, it throws UserProvisioningException (409) unless $match names
     * the attribute to link on. Linking only takes a still-pending user with the requested role; an active user or
     * another role needs $forceLink (409 otherwise). A linked user keeps its role, password and activation state.
     * Use $match only for identifiers you have verified (e.g. a confirmed phone number).
     *
     * $attributes cannot set id, roles_id, uuid, the tenant column, is_admin, email_verified_at, two_factor_*,
     * password* or remember_token (InvalidArgumentException): roles and tenant come from their parameters. This
     * denylist covers the package's own privileged columns; columns your app adds (is_active, is_super_admin, ...)
     * are your responsibility: never map them from user-submitted data.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $roles
     * @param  ?list<string>  $channels  default `authentication.activation.channels`
     * @param  ?string  $tenant  default TenantResolver::current()
     */
    public function provision(array $attributes, array $roles = [], ?string $tenant = null, ?Model $subject = null, ?array $channels = null, ?string $match = null, bool $forceLink = false): Model
    {
        static::assertAllowedAttributes($attributes);
        if (count($roles) > 1) {
            throw new InvalidArgumentException('A user has one role (roles_id): pass at most one role name.');
        }
        $channels = ActivationCodes::channels($channels ?? (array) config('authentication.activation.channels', ['mail']));
        $tenant ??= app(TenantResolver::class)->current();

        return DB::transaction(function () use ($attributes, $roles, $tenant, $subject, $channels, $match, $forceLink) {
            $model = $this->userModel();

            if ($subject && $link = $this->linkOf($subject)) {
                return $model::query()->findOrFail($link->user_id);
            }

            $roleId = null;
            if ($roles !== []) {
                $roleId = Role::query()->where('role_name', $roles[0])->value('id')
                    ?? throw new InvalidArgumentException("Role [{$roles[0]}] does not exist.");
            }

            $tenantColumn = $this->tenantColumn($tenant);
            if ($match !== null && ($attributes[$match] ?? null) === null) {
                throw new InvalidArgumentException("The match attribute [{$match}] has no value.");
            }
            // Identifiers with a value only: a null would match every user without one.
            $identifiers = $match !== null ? [$match] : array_values(array_filter(
                (array) config('authentication.login_fields', ['email']),
                fn ($field) => ($attributes[$field] ?? null) !== null,
            ));
            $existing = $identifiers === [] ? null : $model::query()
                ->when($tenantColumn, fn ($q) => $q->where($tenantColumn, $tenant))
                ->where(function ($q) use ($identifiers, $attributes) {
                    foreach ($identifiers as $field) {
                        // shortcut: lower() skips a plain index on the column; fine for a rare write path.
                        is_string($attributes[$field])
                            ? $q->orWhereRaw('lower('.$q->getGrammar()->wrap($field).') = ?', [mb_strtolower($attributes[$field])])
                            : $q->orWhere($field, $attributes[$field]);
                    }
                })
                ->first();

            if ($existing && $match === null) {
                throw UserProvisioningException::userExists();
            }

            if ($existing) {
                $sameRole = ($existing->getAttribute('roles_id') === null ? null : (int) $existing->getAttribute('roles_id')) === ($roleId === null ? null : (int) $roleId);
                if (! $forceLink && (! $sameRole || ! ActivationCodes::isPending($existing))) {
                    throw UserProvisioningException::linkRefused();
                }
                $user = $existing;
            } else {
                $user = new $model;
                // Defaults win over $attributes (privileged keys are refused above anyway).
                $user->forceFill(array_filter([
                    'uuid' => (string) Str::uuid(),
                    'password' => Hash::make(Str::random(64)), // unusable until activation
                    'roles_id' => $roleId,
                    $tenantColumn => $tenant,
                ], fn ($v, $k) => $v !== null && $k !== '', ARRAY_FILTER_USE_BOTH) + $attributes);
                try {
                    $user->save();
                } catch (UniqueConstraintViolationException) {
                    throw UserProvisioningException::userExists(); // e.g. an email unique across tenants
                }
                $this->codes->issue($user, $channels, $tenant);
            }

            if ($subject) {
                UserProvision::query()->create([
                    'user_id' => $user->getKey(),
                    'subject_type' => $subject->getMorphClass(),
                    'subject_id' => (string) $subject->getKey(),
                    'tenant_id' => (string) $tenant,
                ]);
            }

            event(new UserProvisioned($user, $subject, $tenant, ! $existing));

            return $user;
        });
    }

    /**
     * The module spec's `on_approved.provision_user` block: `{user column: subject attribute, ..., roles: [...],
     * activation_channels: [...], match?: column}`, e.g. `{username: phone, name: name, email: email,
     * roles: [Salesman], activation_channels: [whatsapp, esolution-email]}`. Empty subject values are skipped.
     * Tenant default: the subject's non-empty `tenant_id`, else TenantResolver::current().
     *
     * @param  array<string, mixed>  $spec
     */
    public function provisionFor(Model $subject, array $spec, ?string $tenant = null): Model
    {
        $attributes = [];
        foreach (array_diff_key($spec, array_flip(['roles', 'activation_channels', 'match', 'force_link'])) as $column => $source) {
            $value = $subject->getAttribute((string) $source);
            if ($value !== null && $value !== '') {
                $attributes[$column] = $value;
            }
        }
        $subjectTenant = $subject->getAttribute('tenant_id');

        return $this->provision(
            $attributes,
            roles: array_values((array) ($spec['roles'] ?? [])),
            tenant: $tenant ?? (is_scalar($subjectTenant) && $subjectTenant !== '' ? (string) $subjectTenant : null),
            subject: $subject,
            channels: isset($spec['activation_channels']) ? array_values((array) $spec['activation_channels']) : null,
            match: isset($spec['match']) ? (string) $spec['match'] : null,
            forceLink: (bool) ($spec['force_link'] ?? false),
        );
    }

    /** @param  array<string, mixed>  $attributes */
    protected static function assertAllowedAttributes(array $attributes): void
    {
        $tenantColumn = strtolower((string) config('elgibor.tenancy.user_attribute', 'tenant_id'));
        foreach (array_keys($attributes) as $key) {
            $key = strtolower((string) $key);
            if (in_array($key, ['id', 'roles_id', 'uuid', 'is_admin', 'email_verified_at', 'remember_token', $tenantColumn], true)
                || str_starts_with($key, 'password') || str_starts_with($key, 'two_factor_')) {
                throw new InvalidArgumentException("[{$key}] cannot be set when provisioning: roles, tenant and password have their own flow.");
            }
        }
    }

    /** True while the user has not activated yet. */
    public function isPending(Model $user): bool
    {
        return ActivationCodes::isPending($user);
    }

    /** The user provisioned for $subject, if any. */
    public function userFor(Model $subject): ?Model
    {
        $link = $this->linkOf($subject);

        return $link ? $this->userModel()::query()->find($link->user_id) : null;
    }

    protected function linkOf(Model $subject): ?UserProvision
    {
        return UserProvision::query()
            ->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', (string) $subject->getKey())
            ->first();
    }

    /** @return class-string<Model> */
    protected function userModel(): string
    {
        return config('auth.providers.users.model', 'App\Models\User');
    }

    /** The users column holding the tenant (elgibor.tenancy.user_attribute) when set and present, else ''. */
    protected function tenantColumn(?string $tenant): string
    {
        $column = (string) config('elgibor.tenancy.user_attribute', 'tenant_id');
        if ($tenant === null || $column === '' || str_contains($column, '.')) {
            return '';
        }

        return Schema::hasColumn((new ($this->userModel()))->getTable(), $column) ? $column : '';
    }
}
