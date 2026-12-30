<?php

namespace App\Exceptions;

use RuntimeException;

final class SsoAuthenticationException extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $status = 401)
    {
        parent::__construct($reason);
    }
}
