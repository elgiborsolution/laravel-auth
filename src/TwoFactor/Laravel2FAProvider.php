<?php

namespace ElgiborSolution\Authentication\TwoFactor;

use ElgiborSolution\Authentication\Contracts\TwoFactorProvider;
use ESolution\Laravel2FA\Models\TwoFASetting;
use ESolution\Laravel2FA\Services\TwoFAService;

/** Default provider: elgibor-solution/laravel-2fa (purpose 'login'). */
class Laravel2FAProvider implements TwoFactorProvider
{
    public function __construct(protected TwoFAService $service) {}

    public function isEnabledFor($user): bool
    {
        return $this->service->isEnabled($user->getKey());
    }

    public function verify($user, string $code): bool
    {
        return $this->service->validate($user->getKey(), $code, 'login');
    }

    public function sendCode($user): ?array
    {
        $method = TwoFASetting::where('user_id', (string) $user->getKey())->value('method');
        if ($method !== 'self') {
            return null;
        }

        // Send only to a destination on file, on the first enabled channel that has one.
        foreach (array_filter(config('2fa.channels', ['email' => true])) as $channel => $on) {
            $attribute = config("2fa.destinations.$channel");
            $destination = $attribute ? $user->{$attribute} : null;
            if (is_string($destination) && $destination !== '') {
                $this->service->createSelfGenerated($user->getKey(), $channel, $destination, 'login');

                return ['channel' => $channel];
            }
        }

        throw new \RuntimeException('No two-factor destination on file for this account.');
    }
}
