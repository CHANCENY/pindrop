<?php

namespace Simp\Pindrop\Security;

class Verifier
{
    const KILL_ACTION = "kill";
    const RATE_LIMIT_ACTION = "rate_limit";
    const SANITIZE_ACTION = "sanitize";
    const IGNORE_ACTION = "ignore";
    
    /**
     * Any false value in this array will read to immendiately exit.
     * @var array
     */
    public array $security_checks_status = [];

    public function isPass(): void
    {
        if (in_array(false, $this->security_checks_status)) {
            echo "<strong>Hello</strong>";
            exit(0);
        }
    }
}