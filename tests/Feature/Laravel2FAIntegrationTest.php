<?php

namespace ElgiborSolution\Authentication\Tests\Feature;

use ElgiborSolution\Authentication\Tests\TestCase;
use ElgiborSolution\Authentication\Tests\TestUser;
use ESolution\Laravel2FA\Helpers\Base32;
use ESolution\Laravel2FA\Helpers\TOTP;
use ESolution\Laravel2FA\Laravel2FAServiceProvider;
use ESolution\Laravel2FA\Models\TwoFASetting;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Default binding: the real elgibor-solution/laravel-2fa (require-dev). */
class Laravel2FAIntegrationTest extends TestCase
{
    private array $sentMessages = [];

    protected function getPackageProviders($app)
    {
        return [...parent::getPackageProviders($app), Laravel2FAServiceProvider::class];
    }

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('authentication.login_throttle', '100,1');
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function defineDatabaseMigrations()
    {
        parent::defineDatabaseMigrations();
        $this->artisan('migrate', ['--path' => realpath(__DIR__.'/../../vendor/elgibor-solution/laravel-2fa/database/migrations'), '--realpath' => true])->run();
    }

    private function user(array $setting): TestUser
    {
        $user = TestUser::create([
            'name' => 'u',
            'email' => Str::random(8).'@example.com',
            'password' => Hash::make('secret-password'),
            'uuid' => (string) Str::uuid(),
        ]);
        TwoFASetting::create(['user_id' => (string) $user->id, 'enabled' => true] + $setting);

        return $user;
    }

    private function challenge(TestUser $user)
    {
        return $this->postJson('api/login', ['email' => $user->email, 'password' => 'secret-password'])
            ->assertOk()->assertJsonPath('two_factor_required', true);
    }

    public function test_self_generated_code_sent_to_email_on_file(): void
    {
        TestUser::$issuedTokens = [];
        $this->app->instance('2fa.sender.email', function ($to, $message, $context) {
            $this->sentMessages[] = compact('to', 'context');
        });
        $user = $this->user(['method' => 'self']);

        $challenge = $this->challenge($user)->assertJson(['method' => 'self', 'channel' => 'email'])->json('challenge');

        $this->assertSame($user->email, $this->sentMessages[0]['to']);
        $this->assertSame('login', $this->sentMessages[0]['context']['purpose']);

        $this->postJson('api/login/two-factor', ['challenge' => $challenge, 'code' => 'nope'])->assertStatus(401);
        $this->postJson('api/login/two-factor', ['challenge' => $challenge, 'code' => $this->sentMessages[0]['context']['code']])
            ->assertOk()->assertJsonStructure(['token']);
        $this->assertCount(1, TestUser::$issuedTokens);
    }

    public function test_totp_code(): void
    {
        $secret = Base32::randomSecret(20);
        $user = $this->user(['method' => 'totp', 'totp_secret' => $secret]);

        $challenge = $this->challenge($user)->assertJson(['method' => 'totp'])->json('challenge');

        $this->postJson('api/login/two-factor', ['challenge' => $challenge, 'code' => TOTP::now($secret)])
            ->assertOk()->assertJsonStructure(['token']);
    }

    public function test_laravel_2fa_lock_holds_across_new_logins(): void
    {
        $secret = Base32::randomSecret(20);
        $user = $this->user(['method' => 'totp', 'totp_secret' => $secret]);

        $challenge = $this->challenge($user)->json('challenge');
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('api/login/two-factor', ['challenge' => $challenge, 'code' => '000000'])->assertStatus(401);
        }

        // Fresh challenge, correct code: still refused while the user is locked.
        $challenge = $this->challenge($user)->json('challenge');
        $this->postJson('api/login/two-factor', ['challenge' => $challenge, 'code' => TOTP::now($secret)])->assertStatus(401);
        $this->assertNotNull(TwoFASetting::where('user_id', (string) $user->id)->value('locked_until'));
    }

    public function test_user_without_2fa_is_not_challenged(): void
    {
        $user = TestUser::create(['name' => 'u', 'email' => 'plain@example.com', 'password' => Hash::make('secret-password'), 'uuid' => (string) Str::uuid()]);

        $this->postJson('api/login', ['email' => $user->email, 'password' => 'secret-password'])
            ->assertOk()->assertJsonStructure(['token']);
    }
}
