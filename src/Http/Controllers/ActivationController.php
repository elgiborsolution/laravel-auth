<?php

namespace ElgiborSolution\Authentication\Http\Controllers;

use Dedoc\Scramble\Attributes\BodyParameter;
use ElgiborSolution\Authentication\Models\UserActivation;
use ElgiborSolution\Authentication\Provisioning\ActivationCodes;
use ElgiborSolution\Authentication\Traits\ApiResponse;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;


class ActivationController extends Controller
{
    use ApiResponse;

    public function __construct(protected ActivationCodes $codes) {}

    /**
     * Activate a provisioned account: check the one-time code and set the password.
     *
     * The user is identified like `POST /api/login`: one of `authentication.login_fields` (default `email`) plus
     * every `authentication.login_extra_fields` (e.g. `tenant_id`). Password rules: `Password::defaults()` and
     * `password_confirmation`. Every refusal (unknown user, wrong / expired / used code, locked) returns the same
     * 401. Rate-limited per identifier and per IP (limiter `authentication-activation`).
     */
    #[BodyParameter('email', 'Identifier (default `login_fields`); `username` instead when configured.', required: true, type: 'string')]
    public function activate(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->identifierRules() + [
            'code' => 'required|string|max:64',
            'password' => ['required', 'string', 'max:255', 'confirmed', Password::defaults()],
        ]);
        if ($validator->fails()) {
            return $this->errorResponse($validator->errors(), 422, 'Validation Error');
        }

        $user = $this->findUser($request);
        try {
            $tenant = app(TenantResolver::class)->current($request);
        } catch (AuthorizationException) {
            $user = null;
            $tenant = null;
        }

        if (! $user || ! $this->codes->activate($user, (string) $request->input('code'), (string) $request->input('password'), $tenant)) {
            return $this->errorResponse(['code' => ['Invalid or expired activation code.']], 401, 'Unauthorized');
        }

        return $this->successResponse('Account activated. You can now sign in.');
    }

    /**
     * Send a new activation code to a pending account, on the channels chosen at provisioning.
     *
     * Same identifier fields as `POST /api/activate`. Always the same 200 response, whether or not the account
     * exists or is pending; nothing is sent while the activation is locked. A resend keeps the attempt counter. Rate-limited per identifier and per IP
     * (limiter `authentication-activation-resend`).
     */
    #[BodyParameter('email', 'Identifier (default `login_fields`); `username` instead when configured.', required: true, type: 'string')]
    public function resend(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->identifierRules());
        if ($validator->fails()) {
            return $this->errorResponse($validator->errors(), 422, 'Validation Error');
        }

        try {
            $tenant = app(TenantResolver::class)->current($request);
        } catch (AuthorizationException) {
            return $this->resent();
        }

        // After the response is sent (terminating callbacks run on every HTTP kernel, legacy included; nothing is
        // queued), so neither the body nor the timing tells pending accounts from others.
        $done = false;
        app()->terminating(function () use ($request, $tenant, &$done) {
            if ($done) {
                return; // the app keeps terminating callbacks; a long-lived app may terminate again
            }
            $done = true;
            $user = $this->findUser($request);
            $row = $user ? UserActivation::query()->where('user_id', $user->getKey())->first() : null;
            if ($user && $row && ($tenant === null || $row->tenant_id === $tenant)) {
                $this->codes->resend($user);
            }
        });

        return $this->resent();
    }

    protected function resent(): JsonResponse
    {
        return $this->successResponse('If the account is pending activation, a new code has been sent.');
    }

    /**
     * Send a new activation code to another user (admin). Resets the attempt counter and clears a lock.
     *
     * Ability `authentication.permissions.users_resend_activation` (default `System.Users.ResendActivation`).
     * Only users provisioned in the admin's current tenant (TenantResolver); others, unknown or already active
     * users: 404.
     */
    public function resendFor(Request $request, string $uuid): JsonResponse
    {
        $model = config('auth.providers.users.model', 'App\Models\User');
        $user = $model::query()->where('uuid', $uuid)->first();
        $row = $user ? UserActivation::query()->where('user_id', $user->getKey())->first() : null;

        if (! $row || $row->tenant_id !== (string) app(TenantResolver::class)->current($request)) {
            return $this->errorResponse(['user' => ['No pending activation for this user.']], 404, 'Not Found');
        }

        $this->codes->resend($user, force: true);

        return $this->successResponse('Activation code sent.');
    }

    /** @return array<string, mixed> */
    protected function identifierRules(): array
    {
        $fields = (array) config('authentication.login_fields', ['email']);
        $rules = [];
        foreach ($fields as $field) {
            $others = array_diff($fields, [$field]);
            $rules[$field] = [$others === [] ? 'required' : 'required_without_all:'.implode(',', $others), 'string', 'max:255'];
        }
        foreach ((array) config('authentication.login_extra_fields', []) as $field) {
            $rules[$field] = 'required|string|max:255';
        }

        return $rules;
    }

    /**
     * The identifier as findUser() uses it: the first filled `login_fields` entry plus every `login_extra_fields`.
     *
     * @return array<string, string> empty when no login field is filled
     */
    public static function identifier(Request $request): array
    {
        $criteria = [];
        foreach ((array) config('authentication.login_fields', ['email']) as $field) {
            if ($request->filled($field) && is_scalar($request->input($field))) {
                $criteria[$field] = (string) $request->input($field);
                break;
            }
        }
        if ($criteria === []) {
            return [];
        }
        foreach ((array) config('authentication.login_extra_fields', []) as $field) {
            $value = $request->input($field);
            $criteria[$field] = is_scalar($value) ? (string) $value : '';
        }

        return $criteria;
    }

    /** Rate-limiter key for the identifier: same fields as findUser(), trimmed and lowercased. */
    public static function identifierKey(Request $request): string
    {
        return hash('sha256', (string) json_encode(array_map(fn ($v) => mb_strtolower(trim($v)), static::identifier($request))));
    }

    /** Exactly one user matching the identifier (+ extra fields); an ambiguous match is no match. */
    protected function findUser(Request $request): ?Model
    {
        $criteria = static::identifier($request);
        if ($criteria === []) {
            return null;
        }

        $model = config('auth.providers.users.model', 'App\Models\User');
        $users = $model::query()->where($criteria)->limit(2)->get();

        return $users->count() === 1 ? $users->first() : null;
    }
}
