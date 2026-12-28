<?php

namespace ElgiborSolution\Authentication\Tests\Feature;

use ElgiborSolution\Authentication\Events\UserActivated;
use ElgiborSolution\Authentication\Events\UserProvisioned;
use ElgiborSolution\Authentication\Facades\UserProvisioner;
use ElgiborSolution\Authentication\Models\Permission;
use ElgiborSolution\Authentication\Models\Role;
use ElgiborSolution\Authentication\Models\UserActivation;
use ElgiborSolution\Authentication\Models\UserProvision;
use ElgiborSolution\Authentication\Notifications\ActivationCodeNotification;
use ElgiborSolution\Authentication\Provisioning\UserProvisioningException;
use ElgiborSolution\Authentication\Tests\TestCase;
use ElgiborSolution\Authentication\Tests\TestUser;
use ElgiborSolution\Authentication\Testing\UserProvisionerFake;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;

#[Group('database')]
class UserProvisioningTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('salesmen', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('phone');
            $t->string('email')->nullable();
            $t->string('tenant_id', 64)->default('');
        });
        Role::create(['role_name' => 'Salesman']);
        config(['authentication.two_factor.enabled' => false]);
        Notification::fake();
    }

    private function salesman(array $attributes = []): Salesman
    {
        return Salesman::create($attributes + ['name' => 'Budi', 'phone' => '0811'.random_int(100000, 999999), 'email' => Str::random(8).'@example.com']);
    }

    private function provision(?Salesman $subject = null, array $attributes = [], array $channels = ['mail', 'whatsapp']): TestUser
    {
        $subject ??= $this->salesman();

        return UserProvisioner::provision(
            $attributes + ['name' => $subject->name, 'email' => $subject->email, 'phone_number' => $subject->phone],
            roles: ['Salesman'],
            subject: $subject,
            channels: $channels,
        );
    }

    /** The code from the last activation notification sent to $user. */
    private function codeFor(TestUser $user): string
    {
        $code = null;
        Notification::assertSentTo($user, ActivationCodeNotification::class, function ($n) use (&$code) {
            $code = $n->code;

            return true;
        });

        return $code;
    }

    private function activate(TestUser $user, string $code, string $password = 'Secret-pass-123', array $extra = [])
    {
        return $this->postJson('api/activate', $extra + ['email' => $user->email, 'code' => $code, 'password' => $password, 'password_confirmation' => $password]);
    }

    private function admin(array $permissions, ?string $tenant = null): TestUser
    {
        $role = Role::create(['role_name' => 'admin-'.Str::random(6)]);
        foreach ($permissions as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['status' => 1])->id);
        }

        return TestUser::create(array_filter([
            'name' => 'admin', 'email' => Str::random(8).'@example.com', 'password' => Hash::make('x'),
            'uuid' => (string) Str::uuid(), 'roles_id' => $role->id, 'tenant_id' => $tenant,
        ], fn ($v) => $v !== null));
    }

    private function addTenantColumns(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('tenant_id', 64)->nullable();
            $t->string('username')->nullable();
        });
    }

    // --- provisioning ---------------------------------------------------------------------------------------------

    public function test_provision_creates_an_inactive_user_with_role_link_code_and_event(): void
    {
        Event::fake([UserProvisioned::class]);
        $subject = $this->salesman();
        $user = $this->provision($subject);

        $this->assertTrue($user->exists);
        $this->assertSame(Role::where('role_name', 'Salesman')->value('id'), (int) $user->roles_id);
        $this->assertNotNull($user->uuid);
        $this->assertTrue(UserProvisioner::isPending($user));
        $this->assertDatabaseHas('user_provisions', ['user_id' => $user->id, 'subject_type' => $subject->getMorphClass(), 'subject_id' => (string) $subject->id]);
        Event::assertDispatched(UserProvisioned::class, fn ($e) => $e->user->is($user) && $e->subject->is($subject) && $e->created === true);

        Notification::assertSentTo($user, ActivationCodeNotification::class, fn ($n, $channels) => $channels === ['mail', 'whatsapp']);
        $code = $this->codeFor($user);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        // Stored hashed only: nothing in the row equals or contains the code.
        $row = (array) DB::table('user_activations')->where('user_id', $user->id)->first();
        foreach ($row as $value) {
            $this->assertStringNotContainsString($code, (string) $value);
        }
        $this->assertSame(64, strlen($row['code_hash']));

        // The random password is unknown, and login is refused like a wrong password.
        $this->postJson('api/login', ['email' => $user->email, 'password' => ''])->assertStatus(422);
        $user->forceFill(['password' => Hash::make('guess')])->save();
        $this->postJson('api/login', ['email' => $user->email, 'password' => 'guess'])->assertStatus(401)->assertJsonPath('errors.auth.0', 'Invalid credentials');
    }

    public function test_provision_is_idempotent_per_subject(): void
    {
        Event::fake([UserProvisioned::class]);
        $subject = $this->salesman();
        $first = $this->provision($subject);
        $second = $this->provision($subject);

        $this->assertTrue($first->is($second));
        $this->assertSame(1, TestUser::count());
        $this->assertSame(1, UserProvision::count());
        Notification::assertSentToTimes($first, ActivationCodeNotification::class, 1);
        Event::assertDispatchedTimes(UserProvisioned::class, 1);
    }

    public function test_provision_joins_the_callers_transaction(): void
    {
        Event::fake([UserProvisioned::class]);
        try {
            DB::transaction(function () {
                $this->provision();
                throw new \RuntimeException('approval failed');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, TestUser::count());
        $this->assertSame(0, UserActivation::count());
        Notification::assertNothingSent();
        Event::assertNotDispatched(UserProvisioned::class);
    }

    public function test_existing_user_conflicts_unless_match_links_it_without_changes(): void
    {
        Event::fake([UserProvisioned::class]);
        $existing = TestUser::create(['name' => 'Old', 'email' => 'old@example.com', 'password' => Hash::make('keep-me'), 'uuid' => (string) Str::uuid()]);
        $subject = $this->salesman(['email' => 'old@example.com']);

        try {
            $this->provision($subject);
            $this->fail('expected a conflict');
        } catch (UserProvisioningException $e) {
            $this->assertSame(409, $e->status());
            $this->assertSame('USER_ALREADY_EXISTS', $e->errorCode());
        }

        $linked = UserProvisioner::provision(['name' => 'Budi', 'email' => 'old@example.com'], roles: ['Salesman'], subject: $subject, match: 'email', forceLink: true); // active user, other role: explicit opt-in

        $this->assertTrue($linked->is($existing));
        $this->assertNull($linked->fresh()->roles_id); // roles, password and activation untouched
        $this->assertTrue(Hash::check('keep-me', $linked->fresh()->password));
        $this->assertFalse(UserProvisioner::isPending($linked));
        Notification::assertNothingSent();
        Event::assertDispatched(UserProvisioned::class, fn ($e) => $e->created === false);
    }

    public function test_provision_for_maps_the_module_spec_block(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->string('username')->nullable());
        $subject = $this->salesman(['phone' => '081234567890', 'email' => 'budi@example.com']);

        $user = UserProvisioner::provisionFor($subject, [
            'username' => 'phone', 'name' => 'name', 'email' => 'email', 'phone_number' => 'nickname',
            'roles' => ['Salesman'], 'activation_channels' => ['whatsapp', 'esolution-email'],
        ]);

        $this->assertSame('081234567890', $user->username);
        $this->assertSame('Budi', $user->name);
        $this->assertSame('budi@example.com', $user->email);
        $this->assertNull($user->fresh()->phone_number); // empty subject values are skipped
        $this->assertTrue(UserProvisioner::userFor($subject)->is($user));
        Notification::assertSentTo($user, ActivationCodeNotification::class, fn ($n, $channels) => $channels === ['whatsapp', 'esolution-email']);
    }

    public function test_invalid_provision_input_is_rejected(): void
    {
        Role::create(['role_name' => 'Other']);
        foreach ([
            fn () => UserProvisioner::provision(['name' => 'a', 'email' => 'a@example.com'], roles: ['Salesman', 'Other']),
            fn () => UserProvisioner::provision(['name' => 'a', 'email' => 'a@example.com'], roles: ['Missing']),
            fn () => UserProvisioner::provision(['name' => 'a', 'email' => 'a@example.com', 'password' => 'x']),
            fn () => UserProvisioner::provision(['name' => 'a', 'email' => 'a@example.com'], channels: ['']),
        ] as $call) {
            try {
                $call();
                $this->fail('expected InvalidArgumentException');
            } catch (\InvalidArgumentException) {
            }
        }
        $this->assertSame(0, TestUser::count());
    }

    // --- activation -----------------------------------------------------------------------------------------------

    public function test_activation_sets_the_password_consumes_the_code_and_fires_the_event(): void
    {
        Event::fake([UserActivated::class]);
        $user = $this->provision();
        $code = $this->codeFor($user);

        $this->activate($user, $code, 'short')->assertStatus(422)->assertJsonValidationErrors('password', 'errors');
        $this->activate($user, $code)->assertOk();

        $this->assertTrue(Hash::check('Secret-pass-123', $user->fresh()->password));
        $this->assertNotNull($user->fresh()->password_changed_at);
        $this->assertFalse(UserProvisioner::isPending($user));
        Event::assertDispatched(UserActivated::class, fn ($e) => $e->user->is($user));

        // Single use.
        $this->activate($user, $code, 'Another-pass-456')->assertStatus(401);
        $this->assertTrue(Hash::check('Secret-pass-123', $user->fresh()->password));

        $this->postJson('api/login', ['email' => $user->email, 'password' => 'Secret-pass-123'])->assertOk();
    }

    public function test_unknown_user_wrong_code_and_expired_code_get_the_same_response(): void
    {
        $user = $this->provision();
        $code = $this->codeFor($user);

        $unknown = $this->postJson('api/activate', ['email' => 'nobody@example.com', 'code' => $code, 'password' => 'Secret-pass-123', 'password_confirmation' => 'Secret-pass-123']);
        $wrong = $this->activate($user, $code === '000000' ? '111111' : '000000');
        $this->travel(config('authentication.activation.ttl') + 1)->minutes();
        $expired = $this->activate($user, $code);

        foreach ([$unknown, $wrong, $expired] as $response) {
            $response->assertStatus(401);
            $this->assertSame($unknown->json(), $response->json());
        }
        $this->assertTrue(UserProvisioner::isPending($user));
    }

    public function test_brute_force_locks_the_account_and_discards_the_code(): void
    {
        config(['authentication.activation.max_attempts' => 3]);
        $user = $this->provision();
        $code = $this->codeFor($user);
        $wrong = $code === '000000' ? '111111' : '000000';

        foreach (range(1, 3) as $i) {
            $this->activate($user, $wrong)->assertStatus(401);
        }
        $this->activate($user, $code)->assertStatus(401); // even the right code: locked, code discarded
        $this->assertNull(UserActivation::where('user_id', $user->id)->value('code_hash'));

        // Resend does nothing while locked (same response).
        $this->postJson('api/activate/resend', ['email' => $user->email])->assertOk();
        Notification::assertSentToTimes($user, ActivationCodeNotification::class, 1);

        // No time-based unlock: only provisioning or an admin resend issues a new code.
        $this->travel(1)->days();
        $this->postJson('api/activate/resend', ['email' => $user->email])->assertOk();
        Notification::assertSentToTimes($user, ActivationCodeNotification::class, 1);
    }

    public function test_resend_replaces_the_code_and_never_reveals_whether_the_user_exists(): void
    {
        $user = $this->provision();
        $old = $this->codeFor($user);
        $active = $this->admin([]);

        $pending = $this->postJson('api/activate/resend', ['email' => $user->email])->assertOk();
        $this->assertSame($pending->json(), $this->postJson('api/activate/resend', ['email' => 'nobody@example.com'])->assertOk()->json());
        $this->assertSame($pending->json(), $this->postJson('api/activate/resend', ['email' => $active->email])->assertOk()->json());
        Notification::assertSentToTimes($active, ActivationCodeNotification::class, 0);

        $codes = [];
        Notification::assertSentTo($user, ActivationCodeNotification::class, function ($n, $channels) use (&$codes) {
            $codes[] = $n->code;

            return $channels === ['mail', 'whatsapp']; // channels kept from provisioning
        });
        $this->assertCount(2, $codes);
        $new = $codes[1];
        if ($new !== $old) {
            $this->activate($user, $old)->assertStatus(401);
        }
        $this->activate($user, $new)->assertOk();
    }

    public function test_activate_and_resend_are_rate_limited_per_identifier(): void
    {
        $user = $this->provision();
        foreach (range(1, 10) as $i) {
            $this->activate($user, '123456', 'x')->assertStatus(422);
        }
        $this->activate($user, '123456', 'x')->assertStatus(429);

        foreach (range(1, 3) as $i) {
            $this->postJson('api/activate/resend', ['email' => $user->email])->assertOk();
        }
        $this->postJson('api/activate/resend', ['email' => $user->email])->assertStatus(429);
    }

    public function test_the_code_is_never_logged_or_stored_in_the_database_notification(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function ($e) use (&$logged) {
            $logged[] = $e->message.json_encode($e->context);
        });
        $user = $this->provision();
        $code = $this->codeFor($user);
        $this->activate($user, '999999' === $code ? '888888' : '999999');
        $this->activate($user, $code)->assertOk();

        foreach ($logged as $line) {
            $this->assertStringNotContainsString($code, $line);
        }
        $notification = new ActivationCodeNotification($code, now()->addHour(), ['database']);
        $this->assertStringNotContainsString($code, json_encode($notification->toArray($user)));
        $this->assertStringContainsString($code, $notification->toMail($user)->render());
    }

    public function test_activation_query_count_is_constant(): void
    {
        $user = $this->provision();
        $code = $this->codeFor($user);
        DB::enableQueryLog();
        $this->activate($user, $code)->assertOk();
        // user lookup, locked activation row, delete row, update user (+ transaction statements are not logged)
        $this->assertLessThanOrEqual(4, count(DB::getQueryLog()));
    }

    // --- tenancy --------------------------------------------------------------------------------------------------

    public function test_a_code_only_activates_its_own_tenants_user(): void
    {
        $this->addTenantColumns();
        config(['authentication.login_fields' => ['username'], 'authentication.login_extra_fields' => ['tenant_id']]);
        $a = UserProvisioner::provision(['name' => 'A', 'username' => 'budi', 'email' => 'a@example.com'], tenant: 'tenant-a', channels: ['mail']);
        $b = UserProvisioner::provision(['name' => 'B', 'username' => 'budi', 'email' => 'b@example.com'], tenant: 'tenant-b', channels: ['mail']);
        $this->assertSame('tenant-a', $a->tenant_id);
        $codeA = $this->codeFor($a);
        $body = ['username' => 'budi', 'code' => $codeA, 'password' => 'Secret-pass-123', 'password_confirmation' => 'Secret-pass-123'];

        if ($codeA !== $this->codeFor($b)) {
            $this->postJson('api/activate', $body + ['tenant_id' => 'tenant-b'])->assertStatus(401);
        }
        // Ambiguous identifier (no tenant field configured): refused, never picks one.
        config(['authentication.login_extra_fields' => []]);
        $this->postJson('api/activate', $body)->assertStatus(401);

        // A request acting in another tenant (trusted tenant attribute) cannot use tenant A's code.
        config(['authentication.login_extra_fields' => ['tenant_id']]);
        $this->app['router']->pushMiddlewareToGroup('api', TrustTenantHeader::class);
        $this->withHeader('X-Test-Tenant', 'tenant-b')->postJson('api/activate', $body + ['tenant_id' => 'tenant-a'])->assertStatus(401);

        $this->withHeader('X-Test-Tenant', 'tenant-a')->postJson('api/activate', $body + ['tenant_id' => 'tenant-a'])->assertOk();
        $this->assertFalse(UserProvisioner::isPending($a));
        $this->assertTrue(UserProvisioner::isPending($b));
    }

    public function test_admin_resend_needs_the_permission_and_stays_in_the_admins_tenant(): void
    {
        $this->addTenantColumns();
        config(['authentication.activation.max_attempts' => 1]);
        $user = UserProvisioner::provision(['name' => 'A', 'email' => 'a@example.com'], tenant: 'tenant-a', channels: ['mail']);
        $this->activate($user, '!!')->assertStatus(401); // locked

        $this->actingAs($this->admin([], 'tenant-a'), 'api')->postJson("api/user/{$user->uuid}/activation/resend")->assertForbidden();
        $this->actingAs($this->admin(['System.Users.ResendActivation'], 'tenant-b'), 'api')->postJson("api/user/{$user->uuid}/activation/resend")->assertNotFound();
        $this->actingAs($this->admin(['System.Users.ResendActivation'], 'tenant-a'), 'api')->postJson('api/user/'.Str::uuid().'/activation/resend')->assertNotFound();
        Notification::assertSentToTimes($user, ActivationCodeNotification::class, 1);

        // Same tenant: a new code, lockout cleared.
        $this->actingAs($this->admin(['System.Users.ResendActivation'], 'tenant-a'), 'api')->postJson("api/user/{$user->uuid}/activation/resend")->assertOk();
        $codes = [];
        Notification::assertSentTo($user, ActivationCodeNotification::class, function ($n) use (&$codes) {
            $codes[] = $n->code;

            return true;
        });
        auth()->forgetGuards();
        $this->withHeader('X-Test-Tenant', '')->postJson('api/activate', ['email' => 'a@example.com', 'code' => $codes[1], 'password' => 'Secret-pass-123', 'password_confirmation' => 'Secret-pass-123'])->assertOk();
    }

    public function test_resend_permission_is_synced(): void
    {
        $this->artisan('authentication:sync-permissions')->assertSuccessful();
        $this->assertDatabaseHas('permissions', ['name' => 'System.Users.ResendActivation']);
    }

    // --- fake -----------------------------------------------------------------------------------------------------

    public function test_fake_records_provisioning_without_touching_the_database(): void
    {
        $fake = UserProvisionerFake::fake();
        $subject = $this->salesman();

        $user = UserProvisioner::provisionFor($subject, ['name' => 'name', 'email' => 'email', 'roles' => ['Salesman'], 'activation_channels' => ['whatsapp']]);

        $this->assertSame('Budi', $user->name);
        $this->assertSame(0, TestUser::count());
        $fake->assertProvisionedFor($subject);
        $fake->assertProvisioned(fn (array $call) => $call['roles'] === ['Salesman'] && $call['channels'] === ['whatsapp']);
        Notification::assertNothingSent();

        $this->expectException(\PHPUnit\Framework\AssertionFailedError::class);
        UserProvisionerFake::fake()->assertProvisionedFor($subject);
    }
}

class Salesman extends Model
{
    protected $table = 'salesmen';

    protected $guarded = [];

    public $timestamps = false;
}

/** Test stand-in for an app's service-auth middleware: names the request's tenant. */
class TrustTenantHeader
{
    public function handle($request, \Closure $next)
    {
        if ($request->hasHeader('X-Test-Tenant') && $request->header('X-Test-Tenant') !== '') {
            $request->attributes->set(\ElgiborSolution\Support\Tenancy\DefaultTenantResolver::TRUSTED_ATTRIBUTE, $request->header('X-Test-Tenant'));
        }

        return $next($request);
    }
}
