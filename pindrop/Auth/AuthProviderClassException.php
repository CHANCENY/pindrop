<?php

namespace Simp\Pindrop\Auth;

use Throwable;

class AuthProviderClassException extends \Exception
{
    public function __construct(string $message = "", int $code = 0, Throwable|null $previous = null)
    {
        return parent::__construct($message, 3000, $previous);
    }
}
