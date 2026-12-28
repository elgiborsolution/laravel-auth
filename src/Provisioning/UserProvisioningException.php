<?php

namespace ElgiborSolution\Authentication\Provisioning;

use ElgiborSolution\Support\Contracts\ApiException;
use RuntimeException;

class UserProvisioningException extends RuntimeException implements ApiException
{
    public static function userExists(): self
    {
        return new self('A user with this identifier already exists.');
    }

    public function status(): int
    {
        return 409;
    }

    public function errorCode(): string
    {
        return 'USER_ALREADY_EXISTS';
    }
}
