<?php

namespace App\Exceptions;

use RuntimeException;

class CognitoException extends RuntimeException
{
    public function __construct(public readonly string $awsType, string $message, public readonly ?string $field = null)
    {
        parent::__construct($message);
    }
}
