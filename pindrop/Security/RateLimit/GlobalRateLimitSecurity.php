<?php

declare(strict_types=1);

namespace Simp\Pindrop\Security\RateLimit;

use RuntimeException;
use Simp\Pindrop\Security\GlobalSecurityInterface;
use Simp\Pindrop\Security\Verifier;

final class GlobalRateLimitSecurity implements GlobalSecurityInterface
{
    private ?GlobalSecurityInterface $next;
    private readonly RateLimiter $rateLimiter;

    public function __construct(?GlobalSecurityInterface $next = null)
    {
        $this->next = $next;
        $storageDirectory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . 'pindrop-rate-limits-'
            . hash('sha256', dirname(__DIR__, 3));
        $this->rateLimiter = new RateLimiter($storageDirectory);
    }

    public function executeSecurityCheckRules(Verifier &$verifier): void
    {
        if (PHP_SAPI !== 'cli') {
            $clientIp = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
            if (filter_var($clientIp, FILTER_VALIDATE_IP) === false) {
                throw new RuntimeException('The request does not have a valid REMOTE_ADDR.');
            }

            $result = $this->rateLimiter->consume($clientIp);
            $verifier->security_checks_status[] = $result['allowed']
                ? true
                : [
                    'status' => false,
                    'message' => 'Request rate limit exceeded.',
                    'action' => Verifier::RATE_LIMIT_ACTION,
                    'retry_after' => $result['retry_after'],
                ];
        }

        if ($this->next !== null) {
            $this->next->executeSecurityCheckRules($verifier);
        }
    }

    public function setNext(?GlobalSecurityInterface $next): void
    {
        $this->next = $next;
    }
}
