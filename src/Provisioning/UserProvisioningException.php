<?php

namespace ElgiborSolution\Authentication\Provisioning;

use ElgiborSolution\Support\Contracts\ApiException;
use RuntimeException;

class UserProvisioningException extends RuntimeException implements ApiException
{
    private string $errorCode = 'USER_ALREADY_EXISTS';

    public static function userExists(): self
    {
        return new self('A user with this identifier already exists.');
    }

    /** `match` found a user that is active or has another role (pass forceLink to link it anyway). */
    public static function linkRefused(): self
    {
        $e = new self('The existing user cannot be linked: it is active or has another role.');
        $e->errorCode = 'USER_LINK_REFUSED';

        return $e;
    }

    public function status(): int
    {
        return 409;
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
