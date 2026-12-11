<?php

namespace Simp\Pindrop\Security;

use Simp\Pindrop\Security\GlobalSecurityInterface;
use Symfony\Component\Yaml\Yaml;

class GlobalSecurityManager
{
    private array $securities;

    private ?GlobalSecurityInterface $global_security;

    public function __construct()
    {
        $securities_declared = require __DIR__ . "/../../security.php";
        if (!is_array($securities_declared)) {
            $this->securities = [];
        }

        foreach ($securities_declared as $security_class) {
            if (class_exists($security_class) && in_array(GlobalSecurityInterface::class, class_implements($security_class) ?? [])) {
                $this->securities[] = new $security_class();
            }
        }

        // Chain the security classes together
        $this->global_security = null;
        foreach (array_reverse($this->securities) as $security) {
            $security->setNext($this->global_security);
            $this->global_security = $security; 
        }
    }

    public function executeSecurityCheckRules()
    {
        $verifier = new Verifier();
        $verifier->security_checks_status = [];
        if ($this->global_security) {
            $this->global_security->executeSecurityCheckRules($verifier);
        }
        
        foreach ($verifier->security_checks_status as $status) {
            if (isset($status['status']) && $status['status'] === false && isset($status['action']) && $status['action'] === Verifier::RATE_LIMIT_ACTION) {
                http_response_code(429);
                header('Retry-After: ' . max(1, (int)($status['retry_after'] ?? 1)));
                header('Content-Type: text/plain; charset=utf-8');
                echo 'Too Many Requests';
                exit(0);
            }
            elseif (isset($status['status']) && $status['status'] === false && isset($status['action']) && $status['action'] === Verifier::KILL_ACTION) {
                
                http_response_code(403);
                echo "<strong>" . $status['message'] . "</strong>";
                exit(0);
            }
            elseif (isset($status['status']) && $status['status'] === false && isset($status['action']) && $status['action'] === Verifier::SANITIZE_ACTION) {
                // Sanitize the input
                if (isset($status['input'])) {
                    $input = $status['input'];
                    if (isset($status['is_post']) && $status['is_post'] === true && isset($status['value_key']) && isset($status['matches'])) {
                        $key = $status['value_key'];
                        $replacements = array_fill(0, count($status['matches']), '');
                        $sanitized_value = str_replace($status['matches'], $replacements, $input);
                        $_POST[$key] = htmlspecialchars($sanitized_value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                       
                    } elseif (isset($status['is_post']) && $status['is_post'] === false && isset($status['value_key'])) {
                        $key = $status['value_key'];
                        $replacements = array_fill(0, count($status['matches']), '');
                        $sanitized_value = str_replace($status['matches'], $replacements, $input);
                        $_GET[$key] = htmlspecialchars($sanitized_value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    }
                }
            }
            elseif (isset($status['status']) && $status['status'] === false && isset($status['action']) && $status['action'] === Verifier::IGNORE_ACTION) {
                // Ignore the violation and continue
                $securiy_logs = __DIR__ . "/../../.logs/security_logs.log";
                if (!file_exists($securiy_logs)) {
                    file_put_contents($securiy_logs, '');
                }

                $log_content =
                 PHP_EOL.">>>".PHP_EOL
                 . "[" . date('Y-m-d H:i:s') . "] "
                 . PHP_EOL . $status['message'] 
                 . PHP_EOL . Yaml::dump($status) 
                 . "<<<";

                file_put_contents($securiy_logs, $log_content, FILE_APPEND);
                continue;
            }
        }
    }
}