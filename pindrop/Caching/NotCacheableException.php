<?php

namespace Simp\Pindrop\Caching;

use Throwable;

class NotCacheableException extends \Exception
{
  
    public function __construct(string $message = "", int $code = 0, Throwable|null $previous = null)
    {
        return parent::__construct($message, $code, $previous);
    }
}