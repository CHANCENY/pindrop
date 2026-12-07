<?php

namespace Simp\Pindrop\Security;

interface GlobalSecurityInterface
{
    public function __construct(?GlobalSecurityInterface $next = null);
    public function executeSecurityCheckRules(Verifier &$verifier);

    public function setNext(?GlobalSecurityInterface $next);
}