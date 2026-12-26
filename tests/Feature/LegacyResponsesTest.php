<?php

namespace ElgiborSolution\Authentication\Tests\Feature;

use ElgiborSolution\Authentication\Contracts\TwoFactorProvider;
use ElgiborSolution\Authentication\Events\UserAuthenticated;
use ElgiborSolution\Authentication\Models\Permission;
use ElgiborSolution\Authentication\Models\Role;
use ElgiborSolution\Authentication\Tests\TestCase;
use ElgiborSolution\Authentication\Tests\TestUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * Golden responses of every endpoint, recorded from v2.2.1 (before the envelope existed).
 * Frontends parse these bodies (login above all): with the envelope off the package must answer
 * byte-identically (status + raw body). Re-record only on purpose:
 * RECORD_LEGACY=1 vendor/bin/phpunit --filter LegacyResponsesTest
 */
class LegacyResponsesTest extends TestCase
{
    public const FIXTURE = __DIR__.'/../Fixtures/legacy/responses.json';

    private GoldenTwoFactor $twoFactor;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        // Route-shaping config is read at boot.
        $app['config']->set('authentication.login_throttle', '1000,1');
        $app['config']->set('authentication.two_step_login.enabled', true);
        $app['config']->set('auth.providers.users.model', GoldenUser::class);
        $app['config']->set('app.debug', false);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $n = 0;
        Str::createUuidsUsing(function () use (&$n) {
            return Uuid::fromString(sprintf('00000000-0000-4000-8000-%012d', ++$n));
        });
        $r = 0;
        Str::createRandomStringsUsing(function (int $length) use (&$r) {
            return str_pad((string) ++$r, $length, 'c', STR_PAD_LEFT);
        });
        Carbon::setTestNow('2026-12-01 10:00:00');
        TestUser::$issuedTokens = [];

        $this->twoFactor = new GoldenTwoFactor;
        $this->app->instance(TwoFactorProvider::class, $this->twoFactor);

        Schema::create('tenants', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->timestamps();
        });
        Schema::create('tenant_user', function ($t) {
            $t->unsignedBigInteger('user_id');
            $t->uuid('tenant_id');
        });

        Event::listen(UserAuthenticated::class, function (UserAuthenticated $event) {
            return match ($event->user->email) {
                'blocked@example.com' => 'Account blocked',
                'boom@example.com' => throw new \RuntimeException('listener failed'),
                default => null,
            };
        });
    }

    protected function tearDown(): void
    {
        Str::createUuidsNormally();
        Str::createRandomStringsNormally();
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_off_mode_answers_byte_identically_to_the_legacy_release(): void
    {
        $actual = $this->scenario();

        if (env('RECORD_LEGACY')) {
            // The fixture is the v2 contract: never overwrite it in CI, and never let a recording run pass.
            $this->assertEmpty(env('CI'), 'RECORD_LEGACY must not be set in CI');
            @mkdir(dirname(self::FIXTURE), 0777, true);
            file_put_contents(self::FIXTURE, json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
            $this->markTestIncomplete('Recorded '.self::FIXTURE.'; review the diff, then rerun without RECORD_LEGACY.');
        }

        $expected = json_decode(file_get_contents(self::FIXTURE), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(array_keys($expected), array_keys($actual), 'same cases');
        foreach ($expected as $case => $response) {
            $this->assertSame($response, $actual[$case], "legacy response changed: {$case}");
        }
    }

    /**
     * Same scenario with ELGIBOR_RESPONSE_ENVELOPE on: every response is the legacy one converted by the
     * design's mechanical rule (login: data = {token, user, tenants?}; trait bodies gain errors: null;
     * paginators -> data + meta; errors -> message + field errors).
     */
    public function test_on_mode_converts_every_legacy_response_by_the_mechanical_rule(): void
    {
        config(['elgibor.responses.envelope' => true]);
        $legacy = json_decode(file_get_contents(self::FIXTURE), true, flags: JSON_THROW_ON_ERROR);

        $actual = $this->scenario();
        $this->assertSame(array_keys($legacy), array_keys($actual), 'same cases');
        foreach ($actual as $case => $response) {
            $this->assertSame($legacy[$case]['status'], $response['status'], "status unchanged: {$case}");
            $this->assertSame(self::envelopeOf($legacy[$case]), json_decode($response['body'], true), "envelope: {$case}");
        }
    }

    public function test_on_mode_keeps_host_routes_unchanged(): void
    {
        config(['elgibor.responses.envelope' => true]);
        Route::middleware(['api', 'auth:api'])->get('host/me', fn () => ['ok' => true]);

        $this->getJson('host/me')->assertStatus(401)->assertExactJson(['message' => 'Unauthenticated.']);
    }

    /** @param  array{status: int, body: string}  $legacy */
    public static function envelopeOf(array $legacy): array
    {
        $status = $legacy['status'];
        $old = json_decode($legacy['body'], true);
        $reason = Response::$statusTexts[$status];

        if ($status < 300) {
            return match (true) {
                // Login / two-factor / tenant login: the token moves inside data.
                isset($old['token']) => ['status' => $status, 'message' => $reason, 'data' => ['token' => $old['token']] + $old['data'], 'errors' => null],
                isset($old['two_factor_required']) => ['status' => $status, 'message' => $reason, 'data' => $old, 'errors' => null],
                isset($old['data']['current_page'], $old['data']['total']) => ['status' => $status, 'message' => $old['message'], 'data' => $old['data']['data'], 'errors' => null,
                    'meta' => ['current_page' => $old['data']['current_page'], 'per_page' => $old['data']['per_page'], 'total' => $old['data']['total'], 'last_page' => $old['data']['last_page']]],
                array_keys($old) === ['status', 'message', 'data'] => $old + ['errors' => null],
            };
        }

        $errors = $old['errors'] ?? null;
        $message = match (true) {
            $status >= 500 && ! isset($old['status']) => 'Server error.', // unhandled exception, debug off
            $status === 401 && array_keys($old) === ['message'] => 'Unauthenticated.',
            // errorResponse('Role not found', 404): the old "errors" string is the message.
            is_string($errors) => $old['message'] ?? $errors,
            default => $old['message'] ?? $reason,
        };

        return ['status' => $status, 'message' => $message, 'data' => null, 'errors' => is_string($errors) ? null : $errors];
    }

    /**
     * Calls every endpoint (success and error shapes) in a fixed order with fixed ids, clock and randomness.
     *
     * @return array<string, array{status: int, body: string}>
     */
    protected function scenario(): array
    {
        $out = [];
        $rec = function (string $case, TestResponse $r) use (&$out): TestResponse {
            $out[$case] = ['status' => $r->getStatusCode(), 'body' => (string) $r->getContent()];

            return $r;
        };

        $view = Permission::create(['name' => 'System.Users.View', 'status' => 1]);
        $perms = collect(['System.Users.ResetPassword', 'System.Roles.Create', 'System.Roles.Edit', 'System.Roles.Delete', 'System.Permissions.Edit'])
            ->map(fn ($name) => Permission::create(['name' => $name, 'status' => 1])->id)->push($view->id);
        $adminRole = Role::create(['role_name' => 'Admin', 'role_description' => 'All', 'can_delete' => false]);
        $adminRole->permissions()->sync($perms->all());
        $plainRole = Role::create(['role_name' => 'Staff']);

        $user = fn (string $email, ?int $role = null) => GoldenUser::create([
            'name' => Str::before($email, '@'), 'email' => $email, 'password' => Hash::make('secret-password'),
            'uuid' => (string) Str::uuid(), 'roles_id' => $role,
        ]);
        $admin = $user('admin@example.com', $adminRole->id);
        $staff = $user('staff@example.com', $plainRole->id);
        $user('blocked@example.com');
        $user('boom@example.com');
        $totp = $user('totp@example.com');
        $mail = $user('mail@example.com');
        $failing = $user('failing@example.com');
        $this->twoFactor->enabledFor = [$totp->id, $mail->id, $failing->id];
        $this->twoFactor->sends = [$mail->id];
        $this->twoFactor->failsToSend = [$failing->id];

        $tenant = GoldenTenant::create(['id' => (string) Str::uuid(), 'name' => 'Branch A']);
        $otherTenant = GoldenTenant::create(['id' => (string) Str::uuid(), 'name' => 'Branch B']);
        $admin->tenants()->attach($tenant->id);

        $login = fn (string $email, string $password = 'secret-password') => $this->postJson('api/login', ['email' => $email, 'password' => $password]);

        // Unauthenticated
        $rec('me_401', $this->getJson('api/me'));
        $rec('roles_index_401', $this->getJson('api/roles'));

        // Login (two-step login on: central token + tenants)
        $rec('login_422_validation', $this->postJson('api/login', ['email' => 'not-an-email']));
        $rec('login_401_invalid', $login('admin@example.com', 'wrong'));
        $rec('login_200', $login('admin@example.com'));
        $rec('login_200_no_tenants', $login('staff@example.com'));
        $rec('login_401_interrupted', $login('blocked@example.com'));
        $rec('login_500_listener_exception', $login('boom@example.com'));
        config(['authentication.login_fields' => ['email', 'username']]);
        $rec('login_422_identifier_missing', $this->postJson('api/login', ['password' => 'x']));
        config(['authentication.login_fields' => ['email']]);

        // Two-factor login
        $rec('login_200_challenge_totp', $challenge = $login('totp@example.com'));
        $rec('login_200_challenge_channel', $login('mail@example.com'));
        $rec('login_429_send_failed', $login('failing@example.com'));
        $code = $challenge->json('challenge') ?? $challenge->json('data.challenge'); // off / on shape
        $rec('two_factor_422', $this->postJson('api/login/two-factor', []));
        $rec('two_factor_401', $this->postJson('api/login/two-factor', ['challenge' => $code, 'code' => '000000']));
        $rec('two_factor_200', $this->postJson('api/login/two-factor', ['challenge' => $code, 'code' => '123456']));

        // Tenant login (step 2)
        $admin->tokenScopes = [];
        $this->actingAs($admin, 'api');
        $rec('tenant_login_403_central_required', $this->postJson('api/tenant-login', ['tenant_id' => $tenant->id]));
        $admin->tokenScopes = ['central'];
        $rec('tenant_login_422', $this->postJson('api/tenant-login', ['tenant_id' => 'nope']));
        $rec('tenant_login_403_no_access', $this->postJson('api/tenant-login', ['tenant_id' => $otherTenant->id]));
        $rec('tenant_login_200', $this->postJson('api/tenant-login', ['tenant_id' => $tenant->id]));
        config(['authentication.two_step_login.tenant_relation' => 'missingRelation']);
        $rec('tenant_login_500_misconfigured', $this->postJson('api/tenant-login', ['tenant_id' => $tenant->id]));
        config(['authentication.two_step_login.tenant_relation' => 'tenants']);

        // Profile + own password
        $rec('me_200', $this->getJson('api/me'));
        $rec('reset_password_422_validation', $this->postJson('api/reset-password', []));
        $rec('reset_password_422_wrong_current', $this->postJson('api/reset-password', ['current_password' => 'wrong', 'password' => 'new-password', 'password_confirmation' => 'new-password']));
        $rec('reset_password_200', $this->postJson('api/reset-password', ['current_password' => 'secret-password', 'password' => 'new-password', 'password_confirmation' => 'new-password']));

        // Administration of other users
        $rec('reset_other_403', $this->actingAs($staff, 'api')->postJson("api/user/{$admin->uuid}/reset-password", ['password' => 'x2345678', 'password_confirmation' => 'x2345678']));
        $this->actingAs($admin, 'api');
        $rec('reset_other_422', $this->postJson("api/user/{$staff->uuid}/reset-password", []));
        $rec('reset_other_404', $this->postJson('api/user/missing/reset-password', ['password' => 'x2345678', 'password_confirmation' => 'x2345678']));
        $rec('reset_other_200', $this->postJson("api/user/{$staff->uuid}/reset-password", ['password' => 'x2345678', 'password_confirmation' => 'x2345678']));
        $rec('password_status_404', $this->getJson('api/user/password-status/missing'));
        $rec('password_status_200', $this->getJson("api/user/password-status/{$staff->uuid}"));

        // Roles
        $rec('roles_index_200', $this->getJson('api/roles'));
        $rec('roles_index_200_paginated', $this->getJson('api/roles?page=1&per_page=1'));
        $rec('roles_show_200', $this->getJson("api/roles/{$adminRole->id}"));
        $rec('roles_show_404', $this->getJson('api/roles/999'));
        $rec('roles_store_403', $this->actingAs($staff, 'api')->postJson('api/roles', ['role_name' => 'X']));
        $this->actingAs($admin, 'api');
        $rec('roles_store_422', $this->postJson('api/roles', []));
        $created = $rec('roles_store_201', $this->postJson('api/roles', ['role_name' => 'Auditor', 'permissions' => [$view->id]]))->json('data.id');
        $rec('roles_update_200', $this->putJson("api/roles/{$created}", ['role_description' => 'Reads']));
        $rec('roles_update_404', $this->patchJson('api/roles/999', ['role_description' => 'x']));
        $rec('roles_update_422', $this->putJson("api/roles/{$created}", ['context' => 'nope']));
        $rec('roles_status_200', $this->putJson("api/roles/status/{$created}", ['is_active' => false]));
        $rec('roles_status_404', $this->putJson('api/roles/status/999', ['is_active' => true]));
        $rec('roles_destroy_403_protected', $this->deleteJson("api/roles/{$adminRole->id}"));
        $rec('roles_destroy_200', $this->deleteJson("api/roles/{$created}"));
        $rec('roles_destroy_404', $this->deleteJson("api/roles/{$created}"));

        // Permissions
        $rec('permissions_index_200', $this->getJson('api/permissions?context=global'));
        $rec('permissions_index_200_paginated', $this->getJson('api/permissions?page=2&per_page=2'));
        $rec('permissions_toggle_200', $this->patchJson("api/permissions/{$view->id}/toggle-status"));
        $rec('permissions_toggle_404', $this->patchJson('api/permissions/999/toggle-status'));

        // Logout last (revokes the token)
        $rec('logout_200', $this->postJson('api/logout'));

        return $out;
    }
}

class GoldenUser extends TestUser
{
    protected $hidden = ['password', 'remember_token'];

    /** Scopes of the "current token" (stands in for Passport's tokenCan()). */
    public array $tokenScopes = ['central'];

    public function tenants()
    {
        return $this->belongsToMany(GoldenTenant::class, 'tenant_user', 'user_id', 'tenant_id');
    }

    public function tokenCan(string $scope): bool
    {
        return in_array($scope, $this->tokenScopes, true);
    }

    public function token()
    {
        return new class
        {
            public string $name = 'central-access';

            public function revoke(): void {}
        };
    }
}

class GoldenTenant extends Model
{
    protected $table = 'tenants';

    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';
}

class GoldenTwoFactor implements TwoFactorProvider
{
    public array $enabledFor = [];

    public array $sends = [];

    public array $failsToSend = [];

    public function isEnabledFor($user): bool
    {
        return in_array($user->getKey(), $this->enabledFor, true);
    }

    public function verify($user, string $code): bool
    {
        return $code === '123456';
    }

    public function sendCode($user): ?array
    {
        if (in_array($user->getKey(), $this->failsToSend, true)) {
            throw new \RuntimeException('provider down');
        }

        return in_array($user->getKey(), $this->sends, true) ? ['channel' => 'email'] : null;
    }
}
