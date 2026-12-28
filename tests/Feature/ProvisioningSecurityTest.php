<?php

namespace ElgiborSolution\Authentication\Tests\Feature;

use ElgiborSolution\Authentication\Facades\UserProvisioner;
use ElgiborSolution\Authentication\Models\Permission;
use ElgiborSolution\Authentication\Models\Role;
use ElgiborSolution\Authentication\Models\UserActivation;
use ElgiborSolution\Authentication\Notifications\ActivationCodeNotification;
use ElgiborSolution\Authentication\Provisioning\UserProvisioningException;
use ElgiborSolution\Authentication\Tests\TestCase;
use ElgiborSolution\Authentication\Tests\TestUser;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;

/** Regressions from the 3.2 security review (PoCs in the review, inverted). */
#[Group('database')]
class ProvisioningSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Role::create(['role_name' => 'Salesman']);
        config(['authentication.two_factor.enabled' => false]);
        Notification::fake();
    }

    private function wrong(int $i): string
    {
        return (string) (900000 + $i);
    }

    private function activate(string $email, string $code)
    {
        return $this->postJson('api/activate', ['email' => $email, 'code' => $code, 'password' => 'Secret-pass-123', 'password_confirmation' => 'Secret-pass-123']);
    }

    private function sent(TestUser $user): int
    {
        return Notification::sent($user, ActivationCodeNotification::class)->count();
    }

    private function lastCode(TestUser $user): string
    {
        return Notification::sent($user, ActivationCodeNotification::class)->last()->code;
    }

    private function admin(array $permissions, ?string $tenant): TestUser
    {
        $role = Role::create(['role_name' => 'admin-'.Str::random(6)]);
        foreach ($permissions as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['status' => 1])->id);
        }

        return TestUser::create(['name' => 'a', 'email' => Str::random(8).'@x.com', 'password' => Hash::make('x'), 'uuid' => (string) Str::uuid(), 'roles_id' => $role->id, 'tenant_id' => $tenant]);
    }

    private function tenantColumn(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->string('tenant_id', 64)->nullable());
    }

    // B1 -----------------------------------------------------------------------------------------------------------

    public function test_public_resend_never_resets_attempts_and_lock_holds_until_an_admin_resends(): void
    {
        $this->tenantColumn();
        $user = UserProvisioner::provision(['name' => 'V', 'email' => 'v@example.com'], channels: ['mail']);
        $guesses = 0;
        for ($cycle = 0; $cycle < 3; $cycle++) {
            foreach (range(1, 4) as $i) {
                if ($this->wrong($guesses) === $this->lastCode($user)) {
                    $guesses++;
                }
                $this->activate('v@example.com', $this->wrong($guesses++))->assertStatus(401);
            }
            $this->postJson('api/activate/resend', ['email' => 'v@example.com'])->assertOk();
            $this->travel(61)->seconds();
        }

        $row = UserActivation::where('user_id', $user->id)->first();
        $this->assertTrue($row->isLocked());
        $this->assertNull($row->code_hash);
        $this->assertSame(5, $row->attempts); // the 6th+ guesses never reach a code

        // Time alone does not unlock; public resend sends nothing while locked.
        $this->travel(2)->days();
        $sent = $this->sent($user);
        $this->postJson('api/activate/resend', ['email' => 'v@example.com'])->assertOk();
        $this->assertSame($sent, $this->sent($user));
        $this->activate('v@example.com', $this->lastCode($user))->assertStatus(401);

        // Admin resend recovers it.
        $this->actingAs($this->admin(['System.Users.ResendActivation'], null), 'api')->postJson("api/user/{$user->uuid}/activation/resend")->assertOk();
        auth()->forgetGuards();
        $this->activate('v@example.com', $this->lastCode($user))->assertOk();
    }

    public function test_junk_second_login_field_does_not_dodge_the_identifier_limit(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->string('username')->nullable());
        config(['authentication.login_fields' => ['email', 'username']]);
        $user = UserProvisioner::provision(['name' => 'V', 'email' => 'v@example.com'], channels: ['mail']);

        foreach (range(1, 3) as $i) {
            $this->postJson('api/activate/resend', ['email' => 'v@example.com', 'username' => 'junk'.$i])->assertOk();
        }
        $this->postJson('api/activate/resend', ['email' => 'v@example.com', 'username' => 'junk4'])->assertStatus(429);
        $this->assertLessThanOrEqual(4, $this->sent($user));

        foreach (range(1, 10) as $i) {
            $this->postJson('api/activate', ['email' => 'v@example.com', 'username' => 'j'.$i, 'code' => '1', 'password' => 'x'])->assertStatus(422);
        }
        $this->postJson('api/activate', ['email' => 'v@example.com', 'username' => 'j11', 'code' => '1', 'password' => 'x'])->assertStatus(429);
    }

    public function test_case_and_whitespace_variants_do_not_dodge_the_identifier_limit(): void
    {
        UserProvisioner::provision(['name' => 'V', 'email' => 'v@example.com'], channels: ['mail']);
        foreach (['v@example.com', 'V@example.com', 'v@EXAMPLE.com'] as $email) {
            $this->postJson('api/activate/resend', ['email' => $email])->assertOk();
        }
        $this->postJson('api/activate/resend', ['email' => ' V@Example.COM '])->assertStatus(429);
    }

    // S1 -----------------------------------------------------------------------------------------------------------

    public function test_admin_password_reset_stays_in_the_admins_tenant_and_clears_a_pending_activation(): void
    {
        $this->tenantColumn();
        $attacker = $this->admin(['System.Users.ResetPassword'], 'tenant-a');
        $victim = TestUser::create(['name' => 'b', 'email' => 'b@x.com', 'password' => Hash::make('x'), 'uuid' => (string) Str::uuid(), 'tenant_id' => 'tenant-b']);

        $this->actingAs($attacker, 'api')->postJson("api/user/{$victim->uuid}/reset-password", ['password' => 'owned-1234', 'password_confirmation' => 'owned-1234'])->assertNotFound();
        $this->assertTrue(Hash::check('x', $victim->fresh()->password));

        $pending = UserProvisioner::provision(['name' => 'P', 'email' => 'p@x.com'], tenant: 'tenant-a', channels: ['mail']);
        $this->actingAs($attacker, 'api')->postJson("api/user/{$pending->uuid}/reset-password", ['password' => 'short', 'password_confirmation' => 'short'])->assertStatus(422);
        $this->actingAs($attacker, 'api')->postJson("api/user/{$pending->uuid}/reset-password", ['password' => 'new-pass-123', 'password_confirmation' => 'new-pass-123'])->assertOk();
        $this->assertTrue(Hash::check('new-pass-123', $pending->fresh()->password));
        $this->assertFalse(UserProvisioner::isPending($pending));
    }

    public function test_central_admin_resets_any_tenant_admin_only_own_or_allowed_tenants(): void
    {
        $this->tenantColumn();
        $target = TestUser::create(['name' => 'b', 'email' => 'b@x.com', 'password' => Hash::make('x'), 'uuid' => (string) Str::uuid(), 'tenant_id' => 'tenant-b']);
        $reset = fn (TestUser $admin, string $password) => $this->actingAs($admin, 'api')
            ->postJson("api/user/{$target->uuid}/reset-password", ['password' => $password, 'password_confirmation' => $password]);

        $reset($this->admin(['System.Users.ResetPassword'], 'tenant-a'), 'tenant-a-1234')->assertNotFound();
        $this->assertTrue(Hash::check('x', $target->fresh()->password));

        $reset($this->admin(['System.Users.ResetPassword'], null), 'central-1234')->assertOk();
        $this->assertTrue(Hash::check('central-1234', $target->fresh()->password));

        $multi = $this->admin(['System.Users.ResetPassword'], 'tenant-a');
        \Illuminate\Support\Facades\Gate::define('elgibor.tenant-access', fn ($user, string $tenant) => $user->is($multi) && in_array($tenant, ['tenant-a', 'tenant-b'], true));
        $reset($multi, 'allowed-1234')->assertOk();
        $this->assertTrue(Hash::check('allowed-1234', $target->fresh()->password));

        // A tenant admin cannot reach a central (tenant-less) user.
        $central = $this->admin([], null);
        $this->actingAs($this->admin(['System.Users.ResetPassword'], 'tenant-a'), 'api')
            ->postJson("api/user/{$central->uuid}/reset-password", ['password' => 'p-12345678', 'password_confirmation' => 'p-12345678'])->assertNotFound();
    }

    public function test_reset_password_scopes_a_tenant_from_an_accessor(): void
    {
        config(['auth.providers.users.model' => AccessorTenantUser::class]);
        $role = Role::create(['role_name' => 'acc-admin']);
        $role->permissions()->attach(Permission::firstOrCreate(['name' => 'System.Users.ResetPassword'], ['status' => 1])->id);
        $admin = AccessorTenantUser::create(['name' => 'a', 'email' => 'a@x.com', 'password' => Hash::make('x'), 'uuid' => (string) Str::uuid(), 'roles_id' => $role->id, 'phone_number' => 'tenant-a']);
        $target = AccessorTenantUser::create(['name' => 'b', 'email' => 'b@x.com', 'password' => Hash::make('x'), 'uuid' => (string) Str::uuid(), 'phone_number' => 'tenant-b']);

        $this->actingAs($admin, 'api')->postJson("api/user/{$target->uuid}/reset-password", ['password' => 'owned-1234', 'password_confirmation' => 'owned-1234'])->assertNotFound();
        $this->assertTrue(Hash::check('x', $target->fresh()->password));
    }

    public function test_public_resend_sends_after_the_response_on_terminate(): void
    {
        $user = UserProvisioner::provision(['name' => 'V', 'email' => 'v@example.com'], channels: ['mail']);
        $controller = $this->app->make(\ElgiborSolution\Authentication\Http\Controllers\ActivationController::class);

        $response = $controller->resend(\Illuminate\Http\Request::create('/api/activate/resend', 'POST', ['email' => 'v@example.com']));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, $this->sent($user)); // nothing yet: only the provisioning code

        $this->app->terminate();
        $this->assertSame(2, $this->sent($user));

        // Through the HTTP kernel (terminate runs after the response).
        $this->postJson('api/activate/resend', ['email' => 'v@example.com'])->assertOk();
        $this->assertSame(3, $this->sent($user));
    }

    // S2 -----------------------------------------------------------------------------------------------------------

    public function test_privileged_attributes_are_rejected(): void
    {
        $this->tenantColumn();
        $admin = Role::create(['role_name' => 'Admin']);
        foreach (['id' => 99, 'roles_id' => $admin->id, 'tenant_id' => 'other', 'uuid' => 'u', 'is_admin' => true, 'email_verified_at' => now(),
            'two_factor_secret' => 's', 'Password_Hash' => 'x', 'PASSWORD' => 'x', 'remember_token' => 't', 'Remember_Token' => 't'] as $key => $value) {
            try {
                UserProvisioner::provision(['name' => 'V', 'email' => 'v@example.com', $key => $value], roles: ['Salesman'], tenant: 'mine', channels: ['mail']);
                $this->fail("{$key} must be rejected");
            } catch (\InvalidArgumentException) {
            }
        }
        $this->assertSame(0, TestUser::count());
    }

    // S3 -----------------------------------------------------------------------------------------------------------

    public function test_match_refuses_active_users_and_other_roles_without_opt_in(): void
    {
        $adminRole = Role::create(['role_name' => 'Admin']);
        $active = TestUser::create(['name' => 'Boss', 'email' => 'boss@x.com', 'password' => Hash::make('x'), 'uuid' => (string) Str::uuid(), 'roles_id' => $adminRole->id]);
        $other = UserProvisioner::provision(['name' => 'P', 'email' => 'p@x.com'], channels: ['mail']); // pending, no role

        foreach (['boss@x.com', 'p@x.com'] as $email) {
            try {
                UserProvisioner::provision(['name' => 'X', 'email' => $email], roles: ['Salesman'], subject: $active, match: 'email');
                $this->fail('expected 409');
            } catch (UserProvisioningException $e) {
                $this->assertSame(409, $e->status());
            }
        }
        $this->assertSame(0, \ElgiborSolution\Authentication\Models\UserProvision::count());

        $same = UserProvisioner::provision(['name' => 'X', 'email' => 'p@x.com'], subject: $active, match: 'email'); // pending, same (no) role
        $this->assertTrue($same->is($other));
    }

    // N3 -----------------------------------------------------------------------------------------------------------

    public function test_a_queued_notification_class_is_refused(): void
    {
        config(['authentication.activation.notification' => QueuedActivationNotification::class]);
        $this->expectException(\LogicException::class);
        UserProvisioner::provision(['name' => 'V', 'email' => 'v@example.com'], channels: ['mail']);
    }

    public function test_a_delivery_error_is_reported_without_the_message(): void
    {
        Exceptions::fake();
        config(['authentication.activation.notification' => LeakyActivationNotification::class]);
        $user = UserProvisioner::provision(['name' => 'V', 'email' => 'v@example.com'], channels: ['mail']);

        $this->assertTrue(UserProvisioner::isPending($user));
        Exceptions::assertReported(fn (\RuntimeException $e) => ! str_contains($e->getMessage(), 'code is') && $e->getPrevious() === null);
    }

    // N5 -----------------------------------------------------------------------------------------------------------

    public function test_existing_user_lookup_is_case_insensitive_and_global_unique_violations_are_409(): void
    {
        $this->tenantColumn();
        TestUser::create(['name' => 'O', 'email' => 'Old@Example.com', 'password' => Hash::make('x'), 'uuid' => (string) Str::uuid(), 'tenant_id' => 'tenant-a']);

        foreach (['tenant-a' => 'old@example.com', 'tenant-b' => 'Old@Example.com'] as $tenant => $email) {
            try {
                UserProvisioner::provision(['name' => 'V', 'email' => $email], tenant: $tenant, channels: ['mail']);
                $this->fail("expected 409 for {$tenant}");
            } catch (UserProvisioningException $e) {
                $this->assertSame('USER_ALREADY_EXISTS', $e->errorCode());
            }
        }
        $this->assertSame(1, TestUser::count());
    }
}

/** Tenant from an accessor, no tenant column. */
class AccessorTenantUser extends TestUser
{
    public function getTenantIdAttribute(): ?string
    {
        return $this->attributes['phone_number'] ?? null;
    }
}

class QueuedActivationNotification extends ActivationCodeNotification implements ShouldQueue
{
}

class LeakyActivationNotification extends ActivationCodeNotification
{
    public function via(object $notifiable): array
    {
        throw new \RuntimeException('Gateway rejected: '.$this->text());
    }
}
