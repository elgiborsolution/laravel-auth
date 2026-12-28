<?php

namespace ElgiborSolution\Authentication\Http\Controllers;

use ElgiborSolution\Authentication\Contracts\TwoFactorProvider;
use ElgiborSolution\Authentication\Events\UserAuthenticated;
use ElgiborSolution\Authentication\Http\Resources\UserResource;
use ElgiborSolution\Authentication\Models\UserActivation;
use Illuminate\Database\QueryException;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rules\Password;
use ElgiborSolution\Authentication\Traits\ApiResponse;
use ElgiborSolution\Support\Http\ApiResponse as Envelope;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    use ApiResponse;

    /**
     * Handle user login and token generation.
     *
     * The identifier field comes from `authentication.login_fields` (default `email`; `username`
     * when configured), and every field in `authentication.login_extra_fields` (e.g. `tenant_id`)
     * is required too. Users with two-factor enabled get a challenge instead of a token; exchange
     * it at `POST /api/login/two-factor` (`authentication.two_factor.uri`). With two-step login on, the token is a central token
     * and `data.tenants` lists the user's tenants.
     *
     * @return JsonResponse
     */
    #[BodyParameter('email', 'Login identifier (default `login_fields`); `username` instead when configured.', required: true, type: 'string', format: 'email')]
    #[Response(200, 'Token issued, or a two-factor challenge when the user has 2FA enabled. Legacy body by default; with ELGIBOR_RESPONSE_ENVELOPE=true the same values sit in the envelope `data` (token inside data).', type: 'array{token: string, data: array{user: array<string, mixed>, tenants?: list<array{id: int|string, name: string}>}}|array{two_factor_required: true, challenge: string, expires_in: int, method: string, channel?: string|null}|array{status: int, message: string, data: array{token: string, user: array<string, mixed>, tenants?: list<array{id: int|string, name: string}>}, errors: null}|array{status: int, message: string, data: array{two_factor_required: true, challenge: string, expires_in: int, method: string, channel?: string|null}, errors: null}')]
    public function login(Request $request)
    {
        $loginFields = config('authentication.login_fields', ['email']);

        // Determine which login field the user is sending
        $loginField = null;
        foreach ($loginFields as $field) {
            if ($request->has($field)) {
                $loginField = $field;
                break;
            }
        }

        // Build validation rules
        $rules = [
            'password' => 'required|string',
        ];

        if (count($loginFields) > 1) {
            // Multiple login fields configured: require at least one
            if ($loginField === null) {
                return $this->errorResponse(
                    [implode('/', $loginFields) => ['One of '.implode(', ', $loginFields).' is required.']],
                    422,
                    'Validation Error'
                );
            }

            // Apply field-specific validation
            if ($loginField === 'email') {
                $rules[$loginField] = 'required|email';
            } else {
                $rules[$loginField] = 'required|string';
            }
        } else {
            // Single login field configured
            $loginField = $loginFields[0];
            if ($loginField === 'email') {
                $rules[$loginField] = 'required|email';
            } else {
                $rules[$loginField] = 'required|string';
            }
        }

        // Merge extra login fields from config (e.g., for multi-tenancy)
        $extraFields = config('authentication.login_extra_fields', []);
        foreach ($extraFields as $field) {
            $rules[$field] = 'required';
        }

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return $this->errorResponse($validator->errors(), 422, 'Validation Error');
        }

        $credentials = $request->only(array_merge([$loginField, 'password'], $extraFields));

        if (! Auth::attempt($credentials)) {
            return $this->errorResponse(['auth' => ['Invalid credentials']], 401, 'Unauthorized');
        }

        $user = Auth::user();

        // Provisioned users stay inactive until activated: refused like a wrong password.
        if ($this->activationPending($user)) {
            Auth::logout();

            return $this->errorResponse(['auth' => ['Invalid credentials']], 401, 'Unauthorized');
        }

        // 2FA users: UserAuthenticated fires at step 2, once the code is verified.
        $twoFactor = $this->twoFactorProvider();
        if ($twoFactor && $twoFactor->isEnabledFor($user)) {
            Auth::logout();

            return $this->startTwoFactorChallenge($twoFactor, $user, $request->only($extraFields));
        }

        return $this->runLoginChecks($user, $request) ?? $this->issueToken($user);
    }

    /**
     * Second login step: exchange a two-factor challenge + code for a token.
     *
     * Always registered; the path is `authentication.two_factor.uri` under `routes.prefix` (default
     * `api/login/two-factor`). Challenges are only issued when two-factor login is enabled
     * (`authentication.two_factor.enabled`, default `auto`: on when a TwoFactorProvider is bound).
     */
    #[Response(200, 'Token issued (same body as a successful `POST /api/login`, legacy or envelope).', type: 'array{token: string, data: array{user: array<string, mixed>, tenants?: list<array{id: int|string, name: string}>}}|array{status: int, message: string, data: array{token: string, user: array<string, mixed>, tenants?: list<array{id: int|string, name: string}>}, errors: null}')]
    public function twoFactorLogin(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'challenge' => 'required|string|max:128',
            'code' => 'required|string|max:64',
        ]);

        if ($validator->fails()) {
            return $this->errorResponse($validator->errors(), 422, 'Validation Error');
        }

        // One message for every failure, so callers can't tell a bad challenge from a bad code.
        $fail = fn () => $this->errorResponse(['code' => ['Invalid or expired verification code.']], 401, 'Unauthorized');

        $key = static::challengeKey($request->input('challenge'));
        $challenge = Cache::get($key);
        $twoFactor = $this->twoFactorProvider();

        if (! is_array($challenge) || $challenge['expires_at'] < now()->getTimestamp() || ! $twoFactor) {
            Cache::forget($key);

            return $fail();
        }

        // The counter outlives the challenge (never deleted here), so a racing
        // request can't restart it; add() guarantees it has a TTL before incrementing.
        $maxAttempts = (int) config('authentication.two_factor.max_attempts', 5);
        Cache::add($key.':attempts', 0, $this->challengeCacheTtl());
        $attempts = Cache::increment($key.':attempts');
        $user = Auth::getProvider()->retrieveById($challenge['user_id']);

        if ($attempts === false || $attempts > $maxAttempts || ! $user) {
            Cache::forget($key);

            return $fail();
        }

        if (! $twoFactor->verify($user, (string) $request->input('code'))) {
            if ($attempts >= $maxAttempts) {
                Cache::forget($key);
            }

            return $fail();
        }

        // Single use, atomically: only the first successful request gets a token.
        if (! Cache::add($key.':used', true, $this->challengeCacheTtl())) {
            return $fail();
        }
        Cache::forget($key);

        // Listeners see the login's extra fields (e.g. tenant_id) as at step 1.
        $request->merge($challenge['extra'] ?? []);
        Auth::setUser($user);

        return $this->runLoginChecks($user, $request) ?? $this->issueToken($user);
    }

    /**
     * Dispatch UserAuthenticated; a listener returning false, a string or an
     * array interrupts the login with that error.
     */
    protected function runLoginChecks($user, Request $request): ?JsonResponse
    {
        foreach (event(new UserAuthenticated($user, $request)) as $response) {
            if ($response === false) {
                Auth::logout();

                return $this->errorResponse(['auth' => ['Login interrupted by custom checks.']], 401, 'Unauthorized');
            } elseif (is_string($response)) {
                Auth::logout();

                return $this->errorResponse(['auth' => [$response]], 401, 'Unauthorized');
            } elseif (is_array($response)) {
                Auth::logout();

                return $this->errorResponse($response, 401, 'Unauthorized');
            }
        }

        return null;
    }

    /**
     * Tenant rule for admin actions on another user: a central admin (own tenant null) reaches every user; a tenant
     * admin reaches users of their own tenant or of a tenant TenantResolver::allows() for them. Tenancy is checked
     * when the users table has the tenant column or the user's tenant attribute (column, accessor or dotted path)
     * has a value; without either, the connection isolates tenants (database per tenant) or there are none.
     * Users linked to tenants only through a pivot table need the app's own policy.
     */
    protected function mayManageUser($admin, $target): bool
    {
        $tenants = app(TenantResolver::class);
        $column = (string) config('elgibor.tenancy.user_attribute', 'tenant_id');
        $targetTenant = $tenants->forUser($target);
        $scoped = $targetTenant !== null
            || ($column !== '' && (str_contains($column, '.') || Schema::hasColumn($target->getTable(), $column)));
        if (! $scoped) {
            return true;
        }

        $adminTenant = $tenants->forUser($admin);

        return $adminTenant === null
            || $targetTenant === $adminTenant
            || ($targetTenant !== null && $tenants->allows($admin, $targetTenant));
    }

    protected function activationPending($user): bool
    {
        try {
            return UserActivation::query()->where('user_id', $user->getAuthIdentifier())->exists();
        } catch (QueryException) {
            return false; // table not migrated yet (3.2 deployed before `migrate`): nothing can be pending
        }
    }

    public static function challengeKey(string $challenge): string
    {
        return 'authentication:2fa:'.hash('sha256', $challenge);
    }

    /** Cache entries live a minute past expires_at, so expires_at is the authoritative check. */
    protected function challengeCacheTtl(): int
    {
        return (int) config('authentication.two_factor.challenge_ttl', 300) + 60;
    }

    /**
     * The bound second factor, or null when two-factor login is off.
     */
    protected function twoFactorProvider(): ?TwoFactorProvider
    {
        $enabled = config('authentication.two_factor.enabled', 'auto');

        if ($enabled === 'auto') {
            return app()->bound(TwoFactorProvider::class) ? app(TwoFactorProvider::class) : null;
        }

        // true without a bound provider fails loudly instead of silently skipping 2FA
        return filter_var($enabled, FILTER_VALIDATE_BOOLEAN) ? app(TwoFactorProvider::class) : null;
    }

    protected function startTwoFactorChallenge(TwoFactorProvider $twoFactor, $user, array $extra): JsonResponse
    {
        try {
            $sent = $twoFactor->sendCode($user);
        } catch (\RuntimeException $e) {
            return $this->errorResponse(['two_factor' => ['Could not send the verification code. Please try again shortly.']], 429, 'Too Many Requests');
        }

        $ttl = (int) config('authentication.two_factor.challenge_ttl', 300);
        $challenge = Str::random(64);
        $key = static::challengeKey($challenge);

        Cache::put($key, ['user_id' => $user->getAuthIdentifier(), 'extra' => $extra, 'expires_at' => now()->getTimestamp() + $ttl], $this->challengeCacheTtl());
        Cache::put($key.':attempts', 0, $this->challengeCacheTtl());

        $body = array_merge([
            'two_factor_required' => true,
            'challenge' => $challenge,
            'expires_in' => $ttl,
            'method' => $sent === null ? 'totp' : 'self',
        ], $sent === null ? [] : ['channel' => $sent['channel'] ?? null]);

        return Envelope::enabled() ? Envelope::success($body) : response()->json($body, 200);
    }

    /**
     * Issue the access token for a fully authenticated user.
     */
    protected function issueToken($user): JsonResponse
    {
        try {
            $user->forceFill(['last_login_at' => now()])->save();
        } catch (\Throwable $e) {
            // Ignore if column does not exist yet or update fails
        }

        $isTwoStep = config('authentication.two_step_login.enabled', false);

        // Use 'central' scope when two-step is enabled so tenantLogin() can verify token origin
        $tokenResult = $isTwoStep
            ? $user->createToken('central-access', ['central'])
            : $user->createToken('Personal Access Token');

        $tokenResult->token->save();

        $userData = $user->toArray();
        unset($userData['id']);

        $responseData = ['user' => $userData];

        // Include accessible tenants in response when two-step is enabled
        if ($isTwoStep && config('authentication.two_step_login.include_tenants_on_login', true)) {
            $tenantRelation = config('authentication.two_step_login.tenant_relation', 'tenants');
            if (method_exists($user, $tenantRelation)) {
                // Qualify columns with table name to avoid ambiguous column error on PostgreSQL
                // (JOIN between tenants and pivot table causes ambiguity on bare 'id'/'name')
                $relatedTable = $user->{$tenantRelation}()->getRelated()->getTable();
                $responseData['tenants'] = $user->{$tenantRelation}()
                    ->get(["{$relatedTable}.id", "{$relatedTable}.name"])
                    ->toArray();
            }
        }

        // Envelope on: the token moves inside data ({token, user, tenants?}); off: top-level token as in 2.x.
        return Envelope::enabled()
            ? Envelope::success(['token' => $tokenResult->accessToken] + $responseData)
            : response()->json([
                'token' => $tokenResult->accessToken,
                'data' => $responseData,
            ], 200);
    }

    /**
     * Handle user logout and revoke token.
     *
     * @return JsonResponse
     */
    public function logout(Request $request)
    {
        $request->user()->token()->revoke();

        return $this->successResponse('Successfully logged out');
    }

    /**
     * Get authenticated user profile.
     *
     * @return JsonResponse
     */
    public function me(Request $request)
    {
        $user = $request->user();

        // Prepare relations to be eager loaded
        $loadRelations = [];

        // Always include custom role and its permissions if they exist
        // Note: the trait provides `role()` relation which we want to eager load
        if (method_exists($user, 'role')) {
            $loadRelations[] = 'role.permissions';
        }

        // Eager load dynamically configured relations
        $loadRelationsFromConfig = config('authentication.load_relations', []);
        foreach ($loadRelationsFromConfig as $relation) {
            $loadRelations[] = $relation;
        }

        // Auto-load tenant relation only when the response is configured to include tenant data
        if (config('authentication.two_step_login.enabled', false) && config('authentication.two_step_login.include_tenant_in_response', true)) {
            $tenantRelation = config('authentication.two_step_login.tenant_relation', 'tenants');
            if (method_exists($user, $tenantRelation) && ! in_array($tenantRelation, $loadRelations)) {
                $loadRelations[] = $tenantRelation;
            }
        }

        if (! empty($loadRelations)) {
            $user->load($loadRelations);
        }

        return $this->successResponse(
            'User information retrieved successfully',
            new UserResource($user)
        );
    }

    /**
     * Handle second-step tenant login (Two-Step Login flow).
     *
     * Only registered when `authentication.two_step_login.enabled` is true; the path is
     * `authentication.two_step_login.tenant_login_uri` under `routes.prefix` (default `api/tenant-login`).
     * Requires a valid central token (scope: central) obtained from POST /api/login.
     * Validates the user has access to the requested tenant, then issues a
     * tenant-scoped token.
     *
     * Request body:
     *   - tenant_id (string, UUID): the tenant the user wants to switch into
     *
     * Response:
     *   {
     *     "token": "<tenant-scoped-token>",
     *     "data": { "tenant": { ... } }
     *   }
     */
    #[Response(200, 'Tenant-scoped token issued (legacy body; envelope: `data` = {token, tenant}).', type: 'array{token: string, data: array{tenant: array<string, mixed>}}|array{status: int, message: string, data: array{token: string, tenant: array<string, mixed>}, errors: null}')]
    public function tenantLogin(Request $request): JsonResponse
    {
        // Gate: only central tokens (scope: central) may reach step 2
        if (! $request->user()->tokenCan('central')) {
            return $this->errorResponse(
                ['token' => ['A central token is required. Please complete step 1 login first.']],
                403,
                'Forbidden'
            );
        }

        $validator = Validator::make($request->all(), [
            'tenant_id' => 'required|string|uuid',
        ]);

        if ($validator->fails()) {
            return $this->errorResponse($validator->errors(), 422, 'Validation Error');
        }

        $user = $request->user();
        $tenantId = $request->input('tenant_id');
        $tenantRelation = config('authentication.two_step_login.tenant_relation', 'tenants');

        // Guard: ensure the relation exists on the User model
        if (! method_exists($user, $tenantRelation)) {
            return $this->errorResponse(
                ['configuration' => ["Relation '{$tenantRelation}' not found on User model. Check 'two_step_login.tenant_relation' config."]],
                500,
                'Configuration Error'
            );
        }

        // Check user actually has access to the requested tenant
        // Qualify 'id' with table name to avoid ambiguous column error on PostgreSQL (JOIN with pivot)
        $relatedTable = $user->{$tenantRelation}()->getRelated()->getTable();
        $tenant = $user->{$tenantRelation}()
            ->where("{$relatedTable}.id", $tenantId)
            ->first();

        if (! $tenant) {
            return $this->errorResponse(
                ['tenant_id' => ['You do not have access to this tenant.']],
                403,
                'Forbidden'
            );
        }

        // Create tenant-scoped token
        // Token name includes tenant_id for traceability/auditing.
        // Scope is generic 'tenant' — Passport 12+ requires scopes pre-registered,
        // so dynamic tenant:{id} scopes are not possible.
        // Actual tenant binding security is already enforced by the pivot check above.
        $tokenResult = $user->createToken(
            "tenant-access:{$tenantId}",
            ['tenant']
        );
        $tokenResult->token->save();

        return Envelope::enabled()
            ? Envelope::success(['token' => $tokenResult->accessToken, 'tenant' => $tenant->toArray()])
            : response()->json([
                'token' => $tokenResult->accessToken,
                'data' => [
                    'tenant' => $tenant->toArray(),
                ],
            ], 200);
    }

    /**
     * Reset the authenticated user's password.
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'current_password' => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ]);

        if ($validator->fails()) {
            return $this->errorResponse($validator->errors(), 422, $validator->errors()->first());
        }

        $user = $request->user();

        // A stolen token alone must not be enough to take over the account.
        if (! Hash::check($request->input('current_password'), $user->password)) {
            return $this->errorResponse(['current_password' => ['The current password is incorrect.']], 422, 'The current password is incorrect.');
        }

        $user->password = Hash::make($request->input('password'));
        $user->password_changed_at = now();
        $user->save();

        return $this->successResponse('Password reset successfully');
    }

    /**
     * Reset another user's password using their UUID.
     *
     * Ability `System.Users.ResetPassword`. A central admin (no own tenant) may reset any user; a tenant admin only
     * users of their own tenant or of a tenant TenantResolver::allows(); others: 404. Password rules:
     * `Password::defaults()`. Side effects: revokes the user's Passport tokens and deletes a pending activation
     * (no UserActivated event: the user did not activate).
     *
     * @param  Request  $request
     * @param  string  $uuid
     * @return JsonResponse
     */
    public function resetOtherUserPassword(Request $request, string $uuid): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
        ]);

        if ($validator->fails()) {
            return $this->errorResponse($validator->errors(), 422, $validator->errors()->first());
        }

        $userModel = config('auth.providers.users.model', \App\Models\User::class);
        $user = $userModel::where('uuid', $uuid)->first();

        if (! $user || ! $this->mayManageUser($request->user(), $user)) {
            return $this->errorResponse(['user' => ['User not found']], 404, 'User Not Found');
        }

        DB::transaction(function () use ($user, $request) {
            $user->password = Hash::make($request->input('password'));
            $user->password_changed_at = now();
            $user->save();
            if (method_exists($user, 'tokens')) {
                $user->tokens()->update(['revoked' => true]); // sessions of whoever held the old password end
            }
            // An admin-set password replaces a pending activation code (if the table is migrated).
            if (Schema::hasTable('user_activations')) {
                UserActivation::query()->where('user_id', $user->getKey())->delete();
            }
        });

        return $this->successResponse('Password reset successfully');
    }
}
