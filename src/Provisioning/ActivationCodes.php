<?php

namespace ElgiborSolution\Authentication\Provisioning;

use ElgiborSolution\Authentication\Events\UserActivated;
use ElgiborSolution\Authentication\Models\UserActivation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Contracts\Queue\ShouldQueue;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use SensitiveParameter;

/**
 * One-time activation codes: numeric, stored as HMAC-SHA256 (APP_KEY, bound to the user id), single use, expiring,
 * attempt-limited: `max_attempts` wrong codes per activation in total lock it until provisioning or an admin issues a
 * new code (public resends keep the counter). The plaintext only exists in memory and in the notification sent to the user.
 */
class ActivationCodes
{
    /** Create or replace the user's pending activation and send the code after commit. */
    public function issue(Model $user, array $channels, ?string $tenant): void
    {
        $channels = static::channels($channels);

        DB::transaction(function () use ($user, $channels, $tenant) {
            $row = UserActivation::query()->firstOrNew(['user_id' => $user->getKey()]);
            $row->forceFill(['tenant_id' => (string) $tenant, 'channels' => $channels]);
            $this->renew($user, $row, reset: true);
        });
    }

    /**
     * New code for a pending activation. Refused (false) when nothing is pending or, unless $force (admin), while
     * locked. Only $force resets the attempt counter and the lock; a public resend keeps them, so resending never
     * buys extra guesses.
     */
    public function resend(Model $user, bool $force = false): bool
    {
        return DB::transaction(function () use ($user, $force) {
            $row = UserActivation::query()->where('user_id', $user->getKey())->lockForUpdate()->first();
            if (! $row || (! $force && $row->isLocked())) {
                return false;
            }
            $this->renew($user, $row, reset: $force);

            return true;
        });
    }

    /**
     * Check the code and, when it matches, set the password and consume the activation. Every refusal returns
     * false (unknown, wrong, expired, locked, other tenant); a wrong code counts an attempt.
     */
    public function activate(Model $user, #[SensitiveParameter] string $code, #[SensitiveParameter] string $password, ?string $tenant = null): bool
    {
        $activated = DB::transaction(function () use ($user, $code, $password, $tenant) {
            $row = UserActivation::query()->where('user_id', $user->getKey())->lockForUpdate()->first();
            if (! $row || ($tenant !== null && $row->tenant_id !== $tenant) || $row->isLocked()
                || $row->code_hash === null || $row->expires_at === null || $row->expires_at->isPast()) {
                return null;
            }

            if (! hash_equals($row->code_hash, $this->hash($user, $code))) {
                $row->attempts++;
                if ($row->attempts >= max(1, (int) config('authentication.activation.max_attempts', 5))) {
                    // Burn the code and lock: only provisioning or an admin resend issues a new one.
                    $row->forceFill(['code_hash' => null, 'locked_at' => now()]);
                }
                $row->save();

                return null;
            }

            $row->delete();
            $user->forceFill(['password' => Hash::make($password), 'password_changed_at' => now()])->save();
            if (method_exists($user, 'tokens')) {
                $user->tokens()->update(['revoked' => true]); // Passport: nothing issued before activation survives
            }

            return $row;
        });

        if ($activated) {
            event(new UserActivated($user, $activated->tenant_id === '' ? null : $activated->tenant_id));
        }

        return $activated !== null;
    }

    public static function isPending(Model $user): bool
    {
        return UserActivation::query()->where('user_id', $user->getKey())->exists();
    }

    /** @return list<string> */
    public static function channels(array $channels): array
    {
        foreach ($channels as $channel) {
            if (! is_string($channel) || trim($channel) === '') {
                throw new InvalidArgumentException('Activation channels must be non-empty strings.');
            }
        }

        return array_values($channels);
    }

    protected function renew(Model $user, UserActivation $row, bool $reset): void
    {
        $class = (string) config('authentication.activation.notification', \ElgiborSolution\Authentication\Notifications\ActivationCodeNotification::class);
        if (is_subclass_of($class, ShouldQueue::class)) {
            throw new LogicException('The activation notification must not be queued: the code would be stored in the queue payload.');
        }

        $length = min(12, max(6, (int) config('authentication.activation.code_length', 6)));
        $code = str_pad((string) random_int(0, 10 ** $length - 1), $length, '0', STR_PAD_LEFT);
        $expiresAt = now()->addMinutes((int) config('authentication.activation.ttl', 1440));

        $row->forceFill(['code_hash' => $this->hash($user, $code), 'expires_at' => $expiresAt]
            + ($reset ? ['attempts' => 0, 'locked_at' => null] : []))->save();

        $channels = $row->channels;
        $tenant = $row->tenant_id === '' ? null : $row->tenant_id;
        DB::afterCommit(function () use ($user, $class, $code, $expiresAt, $channels, $tenant) {
            try {
                Notification::send($user, new $class($code, $expiresAt, $channels, $tenant));
            } catch (\Throwable $e) {
                // The user exists; an admin can resend. Only the class is reported: channel errors may quote the message.
                report(new RuntimeException('Activation code delivery failed ('.$e::class.').'));
            }
        });
    }

    protected function hash(Model $user, #[SensitiveParameter] string $code): string
    {
        $key = (string) config('app.key');
        if ($key === '') {
            throw new RuntimeException('Activation codes need an application key (APP_KEY).');
        }

        return hash_hmac('sha256', $user->getKey().'|'.$code, $key);
    }
}
