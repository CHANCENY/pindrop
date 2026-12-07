<?php

declare(strict_types=1);

namespace Simp\Core;

use Simp\Multiform\lib\Helper;
use Simp\Pindrop\Database\DatabaseService;
use Simp\Pindrop\Services\EnvServiceProvider;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

class Installer
{
    protected array $envExample = [];

    protected array $envChanges = [];

    protected EnvServiceProvider $env_service;

    protected bool $hasExistingEnvFile;

    public function __construct()
    {
        $this->hasExistingEnvFile = is_file(__DIR__ . '/../.env');

        $envFile = __DIR__ . "/../.env.example";

        if (file_exists($envFile)) {

            $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

            foreach ($lines as $line) {
                $line = trim($line);
                // Skip comments
                if (str_starts_with($line, '#')) {
                    continue;
                }

                // Parse KEY=VALUE format
                if (strpos($line, '=') !== false) {
                    [$key, $value] = explode('=', $line, 2);
                    $this->envExample[trim($key)] = $this->decodeExampleValue(trim($value));
                }
            }

        }

        $this->env_service = EnvServiceProvider::getInstance($this->envExample);
    }

    public function addVariable(string $var, string|int|float|bool|null $value)
    {
        $this->envChanges[strtoupper($var)] = $value === null ? '' : (string) $value;
    }

    public function getRoot(): string
    {
        return realpath(__DIR__ . "/../");
    }

    private function decodeExampleValue(string $value): string
    {
        if (strlen($value) < 2) {
            return $value;
        }

        $quote = $value[0];
        if (($quote !== '"' && $quote !== "'") || $value[strlen($value) - 1] !== $quote) {
            return $value;
        }

        if ($quote === '"') {
            $decoded = json_decode($value, true);
            if (is_string($decoded)) {
                return $decoded;
            }
        }

        return substr($value, 1, -1);
    }

    public function writeRealEnvFile(): void
    {
        $envFile = __DIR__ . '/../.env';
        $all = array_merge($this->envExample, $this->env_service->all(), $this->envChanges);
        ksort($all, SORT_STRING);
        $lines = [];
        foreach ($all as $name => $value) {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $name)) {
                throw new \RuntimeException(sprintf('Invalid environment variable name "%s".', $name));
            }

            $value = (string) $value;
            if (preg_match('/[\r\n\0]/', $value)) {
                throw new \RuntimeException(sprintf('Environment variable "%s" contains an invalid line break.', $name));
            }
            $encodedValue = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($encodedValue === false) {
                throw new \RuntimeException(sprintf('Unable to encode environment variable "%s".', $name));
            }
            $lines[] = $name . '=' . $encodedValue;
        }

        $temporaryFile = tempnam(dirname($envFile), '.env.');
        if ($temporaryFile === false) {
            throw new \RuntimeException('Unable to create a temporary environment file.');
        }

        try {
            $written = file_put_contents($temporaryFile, implode(PHP_EOL, $lines) . PHP_EOL, LOCK_EX);
            if ($written === false) {
                throw new \RuntimeException('Unable to write the environment file.');
            }

            if (file_exists($envFile)) {
                $permissions = fileperms($envFile);
                if ($permissions === false || !chmod($temporaryFile, $permissions & 0777)) {
                    throw new \RuntimeException('Unable to preserve environment file permissions.');
                }
            } elseif (!chmod($temporaryFile, 0600)) {
                throw new \RuntimeException('Unable to secure the new environment file.');
            }

            if (!rename($temporaryFile, $envFile)) {
                throw new \RuntimeException('Unable to replace the environment file.');
            }
        } finally {
            if (file_exists($temporaryFile)) {
                unlink($temporaryFile);
            }
        }
    }

    public function multiStepInstallerForm(Request $request)
    {

        $formWizard = Helper::createForm(
            [
                'type' => 'multi-step',
                'store' => new Store(),
                'styles' => 'plain',
                'method' => 'post',
                'class' => 'installer-wizard',
            ],
            [
              'database_settings' => [
                'title' => 'Database Configurations',
                'icon' => 'fa fa-store',
                'fields' => [
                    'db_host' => [
                        'type' => 'text',
                        'name' => 'DB_HOST',
                        'label' => 'Database Host',
                        'value' => $this->env_service->get('DB_HOST', ''),
                        'required' => true
                    ],
                    'db_username' => [
                        'type' => 'text',
                        'name' => 'DB_USERNAME',
                        'label' => 'Database User',
                        'value' => $this->env_service->get('DB_USERNAME', ''),
                        'required' => true
                    ],
                    'db_database' => [
                        'type' => 'text',
                        'name' => 'DB_DATABASE',
                        'label' => 'Database Name',
                        'value' => $this->env_service->get('DB_DATABASE', ''),
                        'required' => true
                    ],
                    'db_password' => [
                        'type' => 'password',
                        'name' => 'DB_PASSWORD',
                        'label' => 'Database Password',
                        'html_id' => 'db-password-id',
                    ],
                   
                    'db_port' => [
                        'type' => 'number',
                        'name' => 'DB_PORT',
                        'label'=> 'Database Access Port',
                        'value' => $this->env_service->get('DB_PORT', 3306)
                    ]
                ]
              ],
              'site_settings' => [
                'title' => 'Site Configurations',
                'icon' => 'fa fa-app',
                'fields' => [
                    'app_env' =>[
                        'type' => 'select',
                        'name' => 'APP_ENV',
                        'label' => 'App environment',
                        'list' => [
                            'development' => 'Development',
                            'production' => 'Production'
                        ],
                        'value' => $this->env_service->get('APP_ENV', 'development'),
                    ],
                    'root_path' => [
                        'type' => 'text',
                        'name' => 'ROOT',
                        'label' => 'Root Path',
                        'value' => $this->getRoot(),
                        'readonly' => true,
                        'required' => true
                    ],
                    'log_enabled' =>[
                        'type' => 'select',
                        'name' => 'LOG_ENABLED',
                        'label' => 'Log Enabled',
                        'list' => ['true' => 'Yes', 'false' => 'No'],
                        'value' => $this->booleanStringOption('LOG_ENABLED', true),
                    ],
                    'log_driver' => [
                        'type' => 'select',
                        'name' => 'LOG_DRIVER',
                        'label' => 'Log Driver',
                        'value' => $this->env_service->get('LOG_DRIVER', 'null'),
                        'list'  => [
                            'null' => 'None',
                            'file' => 'File Logger',
                            'database' => 'Database Logger'
                        ]
                    ],
                    'log_file' => [
                        'type' => 'text',
                        'name' => 'LOG_FILE',
                        'label' => 'Log File',
                        'attributes' => [
                            'title' => 'file where to save log messages'
                        ],
                        'value' => $this->env_service->get('LOG_FILE', '[ROOT]/.logs/reports.log'),
                    ],
                    'app_name' => [
                        'type' => 'text',
                        'label' => 'App Name',
                        'name' => 'APP_NAME',
                        'value' => $this->env_service->get('APP_NAME')
                    ],
                    'admin_email' => [
                        'type' => 'email',
                        'name' => 'ADMIN_EMAIL',
                        'label' => 'App Email',
                        'value' => $this->env_service->get("ADMIN_EMAIL"),
                    ],
                    'sidebar_off' => [
                        'type' => 'select',
                        'name' => 'SIDEBAR_OFF',
                        'label'=> 'Hide the admin sidebar',
                        'list' => [
                            '1' => 'Yes',
                            '0' => 'No'
                        ],
                        'value' => $this->booleanOption('SIDEBAR_OFF', false),

                    ],
                    'mobile' => [
                        'type' => 'select',
                        'name' => 'MOBILE',
                        'label' => 'App will be used as mobile app',
                        'list' => [
                            '0' => 'No',
                            '1' => 'Yes',
                        ],
                        'value' => $this->booleanOption('MOBILE', false)
                    ],
                    'api_support' => [
                        'type' => 'select',
                        'name' => 'API_SUPPORT',
                        'label' => 'Enable API support for this application',
                        'list' => [
                            '0' => 'No',
                            '1' => 'Yes'
                        ],
                        'value' => $this->booleanOption('API_SUPPORT', false),
                    ]
                ]
              ],
              'mail_settings' => [
                'title' => 'Mail Settings',
                'icon' => 'fa fa-envelope',
                'fields' => [
                    'smtp_host' => [
                        'type' => 'text',
                        'name' => 'SMTP_HOST',
                        'label' => 'SMTP Host',
                        'value' => $this->env_service->get('SMTP_HOST', ''),
                    ],
                    'smtp_user' => [
                        'type' => 'text',
                        'name' => 'SMTP_USER',
                        'label'=> 'SMTP User',
                        'value' => $this->env_service->get('SMTP_USER', ''),
                    ],
                    'smtp_pass' => [
                        'type' => 'password',
                        'name' => 'SMTP_PASS',
                        'label' => 'SMTP Password',
                    ],
                    'smtp_secure' => [
                        'type' => 'select',
                        'name' => 'SMTP_SECURE',
                        'label' => 'SMTP Security',
                        'list' => [
                            'ssl' => 'SSL',
                            'tls' => 'TLS'
                        ],
                        'value' => $this->env_service->get('SMTP_SECURE', 'ssl')
                    ],
                    'smtp_port' => [
                        'type' => 'number',
                        'name' => 'SMTP_PORT',
                        'label' => 'SMTP Port',
                        'value' => $this->env_service->get('SMTP_PORT', 465)
                    ],
                    'mail_from_email' => [
                        'type' => 'email',
                        'name' => 'MAIL_FROM_EMAIL',
                        'label' => 'From email address',
                        'value' => $this->env_service->get('MAIL_FROM_EMAIL', '[SMTP_USER]')
                    ],
                    'email_copy_keep'=> [
                        'type' => 'select',
                        'name' => 'EMAIL_KEEP_COPY',
                        'label' => 'Save a local copy of outgoing email',
                        'list' => ['true' => 'Yes', 'false' => 'No'],
                        'value' => $this->booleanStringOption('EMAIL_KEEP_COPY', false),
                    ],
                    'email_only_local' => [
                        'type' => 'select',
                        'name' => 'EMAIL_ONLY_LOCAL',
                        'label' => 'Save email locally without sending it',
                        'list' => ['true' => 'Yes', 'false' => 'No'],
                        'value' => $this->booleanStringOption('EMAIL_ONLY_LOCAL', false),
                    ],
                ],
              ],
              'cache_settings' => [
                'title' => 'Cache configuration related to DI and Twig',
                'icon' => '',
                'fields' => [
                    'cache_dir' => [
                        'type' => 'text',
                        'name' => 'CACHE_DIR',
                        'label' => 'Override default cache dir of [ROOT]/var/cache',
                        'value' => $this->env_service->get('CACHE_DIR', '[ROOT]/var/cache')
                    ],
                    'twig_cache' => [
                        'type' => 'select',
                        'name' => 'TWIG_CACHE',
                        'label' => 'force-enable even in development or force-disable even in production',
                        'list' => [
                            1 => 'force-enable even in development',
                            2 => 'force-disable even in production',
                            0 => 'Let system decide base on environment.'
                        ],
                        'value' => $this->twigCacheOption()
                    ],
                    'twig_cache_path' => [
                        'type' => 'text',
                        'name' => 'TWIG_CACHE_PATH',
                        'label' => 'Override the default path of [ROOT]/var/cache/twig',
                        'value' => $this->env_service->get('TWIG_CACHE_PATH', '[ROOT]/var/cache/twig')
                    ]
                ]
              ],
              'security_settings' => [
                'title' => 'Security Configurations',
                'icon' => 'fa fa-lock',
                'fields' => [
                    'debug' => [
                        'type' => 'select',
                        'name' => 'DEBUG',
                        'label' => 'Allow debug mode',
                        'list' => [
                            'true' => 'Yes',
                            'false' => 'No'
                        ],
                        'value' => $this->booleanStringOption('DEBUG', false),
                    ],
                    'CSRF_TOKEN_SECRET' => [
                        'type'=>'text',
                        'name'=> 'CSRF_TOKEN_SECRET',
                        'label' => 'CSRF TOKEN SERCET. give random 32 character string here',
                    ],
                    'DB_PERMISSION_GUARD' => [
                        'type' => 'select',
                        'name' => 'DB_PERMISSION_GUARD',
                        'label' => 'Enable strict database permission checks',
                        'list' => ['true' => 'Enabled', 'false' => 'Disabled'],
                        'value' => $this->booleanStringOption('DB_PERMISSION_GUARD', true),
                    ],
                    'DB_ALLOWED_NONE_ADMIN_CORE_TABLES_READ' => [
                        'type' => 'select',
                        'name' => 'DB_ALLOWED_NONE_ADMIN_CORE_TABLES_READ',
                        'label' => 'Allow non-administrator users to read core database tables',
                        'list' => ['1' => 'Yes', '0' => 'No'],
                        'value' => $this->booleanOption('DB_ALLOWED_NONE_ADMIN_CORE_TABLES_READ', false)
                    ]
                ]
              ],
            ]
        );

        return $formWizard;

    }

    private function booleanOption(string $key, bool $default): string
    {
        $value = $this->env_service->get($key, $default ? 'true' : 'false');
        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return ($parsed ?? $default) ? '1' : '0';
    }

    private function booleanStringOption(string $key, bool $default): string
    {
        return $this->booleanOption($key, $default) === '1' ? 'true' : 'false';
    }

    private function twigCacheOption(): string
    {
        $value = $this->env_service->get('TWIG_CACHE', '');
        if ($value === '') {
            return '0';
        }

        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($parsed === null) {
            return '0';
        }

        return $parsed ? '1' : '2';
    }

    private function parseBoolean(mixed $value): bool
    {
        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($parsed === null) {
            throw new \InvalidArgumentException('Invalid boolean installer value.');
        }

        return $parsed;
    }

    public function processWizard(array $data): bool
    {
        foreach ($data as $name => $value) {
            if (!is_string($name) || (!is_scalar($value) && $value !== null)) {
                throw new \InvalidArgumentException('Installer values must be named scalar values.');
            }
        }

        $data['ROOT'] = $this->getRoot();

        $booleanKeys = [
            'DB_ALLOWED_NONE_ADMIN_CORE_TABLES_READ',
            'SIDEBAR_OFF',
            'MOBILE',
            'API_SUPPORT',
        ];
        $stringBooleanKeys = [
            'DB_PERMISSION_GUARD',
            'EMAIL_ONLY_LOCAL',
            'EMAIL_KEEP_COPY',
            'LOG_ENABLED',
            'DEBUG',
        ];

        foreach ($booleanKeys as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = $this->parseBoolean($data[$key]) ? '1' : '0';
            }
        }

        foreach ($stringBooleanKeys as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = $this->parseBoolean($data[$key]) ? 'true' : 'false';
            }
        }

        $twigCache = (string) ($data['TWIG_CACHE'] ?? '0');
        if (!in_array($twigCache, ['0', '1', '2'], true)) {
            throw new \InvalidArgumentException('Invalid Twig cache installer value.');
        }
        if ($twigCache === '0') {
            $data['TWIG_CACHE'] = '';
        }
        elseif ($twigCache === '2') {
            $data['TWIG_CACHE'] = 'false';
        }
        elseif ($twigCache === '1') {
            $data['TWIG_CACHE'] = 'true';
        }

        foreach (['DB_PASSWORD', 'SMTP_PASS'] as $sensitiveKey) {
            if (($data[$sensitiveKey] ?? '') === '' && $this->env_service->get($sensitiveKey, '') !== '') {
                unset($data[$sensitiveKey]);
            }
        }

        if (
            ($data['CSRF_TOKEN_SECRET'] ?? '') === ''
            && (!$this->hasExistingEnvFile || $this->env_service->get('CSRF_TOKEN_SECRET', '') === '')
        ) {
            $data['CSRF_TOKEN_SECRET'] = bin2hex(random_bytes(16));
        } elseif (($data['CSRF_TOKEN_SECRET'] ?? '') === '') {
            unset($data['CSRF_TOKEN_SECRET']);
        }

        foreach ($data as $name => $value) {
            $this->addVariable($name, $value);
        }

        $this->writeRealEnvFile();

        try{
            
            /**
             * @var DatabaseService
             */
            $database = getAppContainer()->get('database');
            return true;
        }catch(Throwable $e){
            error_log('[Installer] Unable to initialize the database service: ' . $e->getMessage());
            return false;
        }
    }
}