<?php

namespace ElgiborSolution\Authentication\Contracts;

/**
 * Second login factor. Bind your own implementation to replace the default
 * (an adapter over elgibor-solution/laravel-2fa when that package is installed).
 */
interface TwoFactorProvider
{
    /** Whether this user must pass a second factor before a token is issued. */
    public function isEnabledFor($user): bool;

    /** Check a code the user submitted. */
    public function verify($user, string $code): bool;

    /**
     * Send a one-time code when the method needs one (e.g. email/SMS).
     * Return null when nothing is sent (authenticator app), otherwise
     * details safe to show the client, e.g. ['channel' => 'email'].
     *
     * @throws \RuntimeException when the code cannot be sent
     */
    public function sendCode($user): ?array;
}
