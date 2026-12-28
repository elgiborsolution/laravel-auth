<?php

namespace ElgiborSolution\Authentication\Provisioning;

use ElgiborSolution\Authentication\Events\UserProvisioned;
use ElgiborSolution\Authentication\Models\Role;
use ElgiborSolution\Authentication\Models\UserProvision;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use Illuminate\Database\Eloquent\Model;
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
     * identifier already exists, it throws UserProvisioningException (409) unless $match names the attribute to
     * link on; a linked existing user keeps its role, password and activation state.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $roles
     * @param  ?list<string>  $channels  default `authentication.activation.channels`
     * @param  ?string  $tenant  default TenantResolver::current()
     */
    public function provision(array $attributes, array $roles = [], ?string $tenant = null, ?Model $subject = null, ?array $channels = null, ?string $match = null): Model
    {
        if (array_key_exists('password', $attributes)) {
            throw new InvalidArgumentException('Provisioned users get no password: they set one on activation.');
        }
        if (count($roles) > 1) {
            throw new InvalidArgumentException('A user has one role (roles_id): pass at most one role name.');
        }
        $channels = ActivationCodes::channels($channels ?? (array) config('authentication.activation.channels', ['mail']));
        $tenant ??= app(TenantResolver::class)->current();

        return DB::transaction(function () use ($attributes, $roles, $tenant, $subject, $channels, $match) {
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
                        $q->orWhere($field, $attributes[$field]);
                    }
                })
                ->first();

            if ($existing && $match === null) {
                throw UserProvisioningException::userExists();
            }

            if ($existing) {
                $user = $existing;
            } else {
                $user = new $model;
                $user->forceFill($attributes + array_filter([
                    'uuid' => (string) Str::uuid(),
                    'password' => Hash::make(Str::random(64)), // unusable until activation
                    'roles_id' => $roleId,
                    $tenantColumn => $tenant,
                ], fn ($v, $k) => $v !== null && $k !== '', ARRAY_FILTER_USE_BOTH))->save();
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
        foreach (array_diff_key($spec, array_flip(['roles', 'activation_channels', 'match'])) as $column => $source) {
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
        );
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
