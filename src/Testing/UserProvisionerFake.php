<?php

namespace ElgiborSolution\Authentication\Testing;

use ElgiborSolution\Authentication\Provisioning\ActivationCodes;
use ElgiborSolution\Authentication\Provisioning\UserProvisioner;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use PHPUnit\Framework\Assert;

/**
 * Test double for UserProvisioner: records calls and returns an unsaved user; no rows, codes or notifications.
 *
 *   $fake = UserProvisionerFake::fake();
 *   // ... approve the registration ...
 *   $fake->assertProvisionedFor($registration);
 *   $fake->assertProvisioned(fn (array $call) => $call['roles'] === ['Salesman']);
 */
class UserProvisionerFake extends UserProvisioner
{
    /** @var list<array{attributes: array<string, mixed>, roles: list<string>, tenant: ?string, subject: ?Model, channels: ?list<string>, match: ?string, forceLink: bool}> */
    public array $calls = [];

    public function __construct()
    {
        if (! app()->environment('testing')) {
            throw new LogicException('UserProvisionerFake is for tests only (APP_ENV=testing).');
        }
        parent::__construct(new ActivationCodes);
    }

    public static function fake(): self
    {
        $fake = new self;
        app()->instance(UserProvisioner::class, $fake);
        \ElgiborSolution\Authentication\Facades\UserProvisioner::clearResolvedInstance(UserProvisioner::class);

        return $fake;
    }

    public function provision(array $attributes, array $roles = [], ?string $tenant = null, ?Model $subject = null, ?array $channels = null, ?string $match = null, bool $forceLink = false): Model
    {
        static::assertAllowedAttributes($attributes);
        $this->calls[] = compact('attributes', 'roles', 'tenant', 'subject', 'channels', 'match', 'forceLink');

        return (new ($this->userModel()))->forceFill($attributes);
    }

    public function isPending(Model $user): bool
    {
        return false;
    }

    public function userFor(Model $subject): ?Model
    {
        return null;
    }

    /** @param  ?callable(array): bool  $callback */
    public function assertProvisioned(?callable $callback = null): void
    {
        Assert::assertNotEmpty(array_filter($this->calls, $callback ?? fn () => true), 'No matching user was provisioned.');
    }

    public function assertProvisionedFor(Model $subject): void
    {
        $this->assertProvisioned(fn (array $call) => $call['subject']?->is($subject) ?? false);
    }

    public function assertNothingProvisioned(): void
    {
        Assert::assertSame([], $this->calls, 'A user was provisioned.');
    }
}
