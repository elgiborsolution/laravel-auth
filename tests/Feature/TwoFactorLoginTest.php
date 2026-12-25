<?php

namespace ElgiborSolution\Authentication\Tests\Feature;

use ElgiborSolution\Authentication\Contracts\TwoFactorProvider;
use ElgiborSolution\Authentication\Events\UserAuthenticated;
use ElgiborSolution\Authentication\Http\Controllers\AuthController;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use ElgiborSolution\Authentication\Tests\TestCase;
use ElgiborSolution\Authentication\Tests\TestUser;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class TwoFactorLoginTest extends TestCase
{
    private FakeTwoFactor $twoFactor;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('authentication.login_throttle', '100,1');
    }

    protected function setUp(): void
    {
        parent::setUp();
        TestUser::$issuedTokens = [];
        $this->twoFactor = new FakeTwoFactor;
        $this->app->instance(TwoFactorProvider::class, $this->twoFactor);
    }

    private function user(bool $twoFactor = false): TestUser
    {
        $user = TestUser::create([
            'name' => 'u',
            'email' => Str::random(8).'@example.com',
            'password' => Hash::make('secret-password'),
            'uuid' => (string) Str::uuid(),
        ]);
        if ($twoFactor) {
            $this->twoFactor->enabledFor[] = $user->id;
        }

        return $user;
    }

    private function login(TestUser $user)
    {
        return $this->postJson('api/login', ['email' => $user->email, 'password' => 'secret-password']);
    }

    private function challenge(TestUser $user): string
    {
        return $this->login($user)->assertOk()->assertJsonPath('two_factor_required', true)->json('challenge');
    }

    private function verify(string $challenge, string $code)
    {
        return $this->postJson('api/login/two-factor', ['challenge' => $challenge, 'code' => $code]);
    }

    public function test_user_without_two_factor_gets_token_as_before(): void
    {
        $user = $this->user();

        $this->login($user)->assertOk()->assertJsonStructure(['token', 'data' => ['user']])->assertJsonMissingPath('two_factor_required');

        $this->assertCount(1, TestUser::$issuedTokens);
        $this->assertNotNull($user->fresh()->last_login_at);
    }

    public function test_user_with_two_factor_gets_challenge_and_no_token(): void
    {
        $user = $this->user(true);

        $res = $this->login($user)->assertOk()
            ->assertJson(['two_factor_required' => true, 'expires_in' => 300, 'method' => 'totp'])
            ->assertJsonMissingPath('token');

        $this->assertSame(64, strlen($res->json('challenge')));
        $this->assertSame([], TestUser::$issuedTokens);
        $this->assertNull($user->fresh()->last_login_at);
        $this->assertGuest();
    }

    public function test_self_generated_method_sends_code(): void
    {
        $this->twoFactor->sends = true;

        $this->login($this->user(true))->assertOk()->assertJson(['method' => 'self', 'channel' => 'email']);
        $this->assertSame(1, $this->twoFactor->sent);
    }

    public function test_correct_code_issues_token(): void
    {
        $user = $this->user(true);

        $this->verify($this->challenge($user), '123456')->assertOk()->assertJsonStructure(['token', 'data' => ['user']]);

        $this->assertSame([['user_id' => $user->id, 'name' => 'Personal Access Token', 'scopes' => []]], TestUser::$issuedTokens);
        $this->assertNotNull($user->fresh()->last_login_at);
    }

    public function test_two_step_login_keeps_central_scope(): void
    {
        config(['authentication.two_step_login.enabled' => true]);
        $user = $this->user(true);

        $this->verify($this->challenge($user), '123456')->assertOk();

        $this->assertSame(['central'], TestUser::$issuedTokens[0]['scopes']);
    }

    public function test_challenge_dies_after_max_wrong_codes(): void
    {
        $challenge = $this->challenge($this->user(true));

        for ($i = 0; $i < 5; $i++) {
            $this->verify($challenge, '000000')->assertStatus(401);
        }
        $this->verify($challenge, '123456')->assertStatus(401);

        $this->assertSame([], TestUser::$issuedTokens);
        $this->assertSame(5, $this->twoFactor->verifyCalls);
    }

    public function test_wrong_challenge_and_wrong_code_look_the_same(): void
    {
        $challenge = $this->challenge($this->user(true));

        $a = $this->verify($challenge, '000000')->assertStatus(401)->json();
        $b = $this->verify(Str::random(64), '123456')->assertStatus(401)->json();

        $this->assertSame($a, $b);
    }

    public function test_expired_challenge_is_rejected(): void
    {
        $challenge = $this->challenge($this->user(true));

        $this->travel(301)->seconds();
        $this->assertTrue(Cache::has(AuthController::challengeKey($challenge)), 'cache entry outlives expires_at');

        $this->verify($challenge, '123456')->assertStatus(401);
        $this->assertSame([], TestUser::$issuedTokens);
    }

    public function test_challenge_is_single_use(): void
    {
        $challenge = $this->challenge($this->user(true));

        $this->verify($challenge, '123456')->assertOk();
        $this->verify($challenge, '123456')->assertStatus(401);

        $this->assertCount(1, TestUser::$issuedTokens);
    }

    public function test_concurrent_success_issues_one_token(): void
    {
        $challenge = $this->challenge($this->user(true));
        // A racing request already passed verification and claimed the challenge.
        Cache::add(AuthController::challengeKey($challenge).':used', true, 60);

        $this->verify($challenge, '123456')->assertStatus(401);
        $this->assertSame([], TestUser::$issuedTokens);
    }

    public function test_attempt_counter_survives_dead_challenge(): void
    {
        $challenge = $this->challenge($this->user(true));
        $key = AuthController::challengeKey($challenge);
        for ($i = 0; $i < 5; $i++) {
            $this->verify($challenge, '000000');
        }

        $this->assertFalse(Cache::has($key));
        $this->assertSame(5, Cache::get($key.':attempts'));
    }

    public function test_verify_route_has_its_own_rate_limit(): void
    {
        config(['authentication.two_factor.max_attempts' => 100]);
        $challenge = $this->challenge($this->user(true));

        for ($i = 0; $i < 10; $i++) {
            $this->verify($challenge, '000000')->assertStatus(401);
        }
        $this->verify($challenge, '123456')->assertStatus(429);
    }

    public function test_login_listeners_run_after_the_code_for_two_factor_users(): void
    {
        config(['authentication.login_extra_fields' => ['tenant_id']]);
        Schema::table('users', fn ($t) => $t->string('tenant_id')->nullable());
        $seen = [];
        Event::listen(UserAuthenticated::class, function ($event) use (&$seen) {
            $seen[] = $event->request->input('tenant_id');

            return 'Account suspended.';
        });
        $user = $this->user(true);
        $user->forceFill(['tenant_id' => 't1'])->save();

        $challenge = $this->postJson('api/login', ['email' => $user->email, 'password' => 'secret-password', 'tenant_id' => 't1'])
            ->assertOk()->json('challenge');
        $this->assertSame([], $seen);

        $this->verify($challenge, '123456')->assertStatus(401)->assertJsonPath('errors.auth.0', 'Account suspended.');
        $this->assertSame(['t1'], $seen);
        $this->assertSame([], TestUser::$issuedTokens);
    }

    public function test_login_listeners_still_run_at_login_without_two_factor(): void
    {
        Event::listen(UserAuthenticated::class, fn () => 'Account suspended.');

        $this->login($this->user())->assertStatus(401);
        $this->assertSame([], TestUser::$issuedTokens);
    }

    public function test_disabled_config_skips_two_factor(): void
    {
        config(['authentication.two_factor.enabled' => false]);

        $this->login($this->user(true))->assertOk()->assertJsonStructure(['token']);
        $this->assertCount(1, TestUser::$issuedTokens);
    }
}

class FakeTwoFactor implements TwoFactorProvider
{
    public array $enabledFor = [];

    public bool $sends = false;

    public int $sent = 0;

    public int $verifyCalls = 0;

    public function isEnabledFor($user): bool
    {
        return in_array($user->getKey(), $this->enabledFor, true);
    }

    public function verify($user, string $code): bool
    {
        $this->verifyCalls++;

        return $code === '123456';
    }

    public function sendCode($user): ?array
    {
        if (! $this->sends) {
            return null;
        }
        $this->sent++;

        return ['channel' => 'email'];
    }
}
