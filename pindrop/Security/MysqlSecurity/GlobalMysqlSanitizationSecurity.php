<?php

namespace Simp\Pindrop\Security\MysqlSecurity;


use Simp\Pindrop\Security\GlobalSecurityInterface;
use Simp\Pindrop\Security\Verifier;
use Symfony\Component\Yaml\Yaml;

/**
 * This is global security checks that can kill http request if validation fails.
 */
class GlobalMysqlSanitizationSecurity implements GlobalSecurityInterface
{
    protected ?GlobalSecurityInterface $next;
    public function __construct(?GlobalSecurityInterface $next = null)
    {
        $this->next = $next;
    }

    public function executeSecurityCheckRules(Verifier &$verifier)
    {
        $mysql_security_rules = __DIR__ . "/../../../security/mysql_security.yml";
        if (!file_exists($mysql_security_rules)) {
            $verifier->security_checks_status[] = true;
            return;
        }

        $rules = Yaml::parseFile($mysql_security_rules);

        // severity - high means kill the request, medium means sanitize inputs it, low means ignore it
        $rules = $rules['rules'] ?? [];
        foreach ($rules as $rule) {
            if (isset($rule['severity']) && isset($rule['pattern'])) {
                $result = $this->checkRule($rule);
                $verifier->security_checks_status[] = $result;
            }
        }
        
        if ($this->next) {
            $this->next->executeSecurityCheckRules($verifier);
        }
    }

    public function setNext(?GlobalSecurityInterface $next)
    {
        $this->next = $next;
    }

    private function checkRule(array $rule)
    {
        $pattern = $rule['pattern'] ?? null;
        if (empty($pattern)) {
            return [
                'status' => false,
                'message' => 'Invalid security rule configuration.',
                'rule' => $rule,
                'severity' => 'high',
                'action' => Verifier::KILL_ACTION
            ];
        }

        $inputs = $_POST;
        foreach ($inputs as $i => $input) {
            $matches = null;
            if (\is_string($input) && \preg_match($pattern, $input, $matches)) {
                if ($rule['severity'] === 'high') {
                    return [
                        'status' => false,
                        'message' => 'Request blocked due to security rule violation.',
                        'rule' => $rule,
                        'input' => $input,
                        'matches' => $matches,
                        'severity' => 'high',
                        'action' => Verifier::KILL_ACTION,
                        'uri' => $_SERVER['REQUEST_URI'] ?? null,
                    ];
                }
                if ($rule['severity'] === 'medium') {
                    $value = htmlspecialchars($input, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    $_POST[$i] = $value;
                    return [
                        'status' => false,
                        'message' => 'Request sanitized due to security rule violation.',
                        'rule' => $rule,
                        'input' => $input,
                        'matches' => $matches,
                        'severity' => 'medium',
                        'action' => Verifier::SANITIZE_ACTION,
                        'is_post' => true,
                        'value_key' => $i,
                        'uri' => $_SERVER['REQUEST_URI'] ?? null,
                    ];
                }
                if ($rule['severity'] === 'low') {
                    return [
                        'status' => false,
                        'message' => 'Request failed security rule check but ignored due to low severity.',
                        'rule' => $rule,
                        'input' => $input,
                        'matches' => $matches,
                        'severity' => 'low',
                        'action' => Verifier::IGNORE_ACTION,
                        'uri' => $_SERVER['REQUEST_URI'] ?? null,
                    ];
                }
            }
        }

        $inputs = $_GET;
        foreach ($inputs as $i => $input) {
            $matches = null;
            if (\is_string($input) && \preg_match($pattern, $input, $matches)) {
                if ($rule['severity'] === 'high') {
                    return [
                        'status' => false,
                        'message' => 'Request blocked due to security rule violation.',
                        'rule' => $rule,
                        'input' => $input,
                        'matches' => $matches,
                        'severity' => 'high',
                        'action' => Verifier::KILL_ACTION,
                        'uri' => $_SERVER['REQUEST_URI'] ?? null,
                    ];
                }
                if ($rule['severity'] === 'medium') {
                    return [
                        'status' => false,
                        'message' => 'Request sanitized due to security rule violation.',
                        'rule' => $rule,
                        'input' => $input,
                        'matches' => $matches,
                        'severity' => 'medium',
                        'action' => Verifier::SANITIZE_ACTION,
                        'is_post' => false,
                        'value_key' => $i,
                        'uri' => $_SERVER['REQUEST_URI'] ?? null,
                    ];
                }
                if ($rule['severity'] === 'low') {
                    return [
                        'status' => false,
                        'message' => 'Request failed security rule check but ignored due to low severity.',
                        'rule' => $rule,
                        'input' => $input,
                        'matches' => $matches,
                        'severity' => 'low',
                        'action' => Verifier::IGNORE_ACTION,
                        'uri' => $_SERVER['REQUEST_URI'] ?? null,
                    ];
                }
            }
        }

        return [
            'status' => true,
            'message' => 'Request passed security rule check.',
            'rule' => $rule,
            'severity' => $rule['severity'] ?? 'low',
            'action' => Verifier::IGNORE_ACTION
        ];
    }
}