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

    protected EnvServiceProvider $env_service;

    public function __construct()
    {

        $envFile = __DIR__ . "/../.env.example";

        if (file_exists($envFile)) {

            $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

            foreach ($lines as $line) {
                // Skip comments
                if (str_starts_with($line, '#')) {
                    continue;
                }

                // Parse KEY=VALUE format
                if (strpos($line, '=') !== false) {
                    [$key, $value] = explode('=', $line, 2);
                    $this->envExample[trim($key)] = trim($value);
                }
            }

        }

        $this->env_service = EnvServiceProvider::getInstance($this->envExample);
        $this->env_service->reset();
    }

    public function addVariable(string $var, string|int|float|bool|null $value)
    {
        $this->envExample[strtoupper($var)] = $value;
    }

    public function getRoot(): string
    {
        return realpath(__DIR__ . "/../");
    }

    public function writeRealEnvFile()
    {
        natsort($this->envExample);
        $this->env_service = $this->env_service->getInstance($this->envExample);
        $all = $this->env_service->all();

        $tmp_file = __DIR__ . "/../env1";
        touch($tmp_file);
        foreach ($all as $name => $value) {
            $line = trim("$name=$value") . PHP_EOL;
            file_put_contents($tmp_file, $line, FILE_APPEND);
        }

        rename($tmp_file, __DIR__ . "/../.env");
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
                        'name' => 'db_host',
                        'label' => 'Database Host',
                        'required' => true
                    ],
                    'db_username' => [
                        'type' => 'text',
                        'name' => 'db_username',
                        'label' => 'Database User',
                        'required' => true
                    ],
                    'db_database' => [
                        'type' => 'text',
                        'name' => 'db_database',
                        'label' => 'Database Name',
                        'required' => true
                    ],
                    'db_password' => [
                        'type' => 'password',
                        'name' => 'db_password',
                        'label' => 'Database Password',
                        'html_id' => 'db-password-id',
                        'required' => true
                    ],
                   
                    'db_port' => [
                        'type' => 'number',
                        'name' => 'db_port',
                        'label'=> 'Database Access Port',
                        'value' => 3306
                    ]
                ]
              ],
              'site_settings' => [
                'title' => 'Site Configurations',
                'icon' => 'fa fa-app',
                'fields' => [
                    'app_env' =>[
                        'type' => 'select',
                        'name' => 'app_env',
                        'label' => 'App enviroment',
                        'list' => [
                            'development' => 'Development',
                            'production' => 'Production'
                        ],
                        'value' => 'development',
                    ],
                    'root_path' => [
                        'type' => 'text',
                        'name' => 'root_path',
                        'label' => 'Root Path',
                        'value' => $this->getRoot(),
                        'disabled' => true,
                        'required' => true
                    ],
                    'log_enabled' =>[
                        'type' => 'checkbox',
                        'name' => 'log_enabled',
                        'label' => 'Log Enabled',
                        'value' => 1,
                    ],
                    'log_driver' => [
                        'type' => 'select',
                        'name' => 'log_driver',
                        'label' => 'Log Driver',
                        'value' => 'null',
                        'list'  => [
                            'null' => 'None',
                            'file' => 'File Logger',
                            'database' => 'Database Logger'
                        ]
                    ],
                    'log_file' => [
                        'type' => 'text',
                        'name' => 'log_file',
                        'label' => 'Log File',
                        'attributes' => [
                            'title' => 'file where to save log messages'
                        ],
                        'value' => '[ROOT]/.logs/reports.log',
                    ],
                    'app_name' => [
                        'type' => 'text',
                        'label' => 'App Name',
                        'name' => 'app_name',
                        'value' => $this->env_service->get('APP_NAME')
                    ],
                    'admin_email' => [
                        'type' => 'email',
                        'name' => 'admin_email',
                        'label' => 'App Email',
                        'value' => $this->env_service->get("ADMIN_EMAIL"),
                    ],
                    'sidebar_off' => [
                        'type' => 'select',
                        'name' => 'sidebar_off',
                        'label'=> 'Show admin sidebar or not',
                        'list' => [
                            1 => 'Yes',
                            0 => 'No'
                        ],
                        'value' => 2,

                    ],
                    'mobile' => [
                        'type' => 'select',
                        'name' => 'mobile',
                        'label' => 'App will be used as mobile app',
                        'list' => [
                            0 => 'No',
                            1 => 'Yes',
                        ],
                        'value' => 2
                    ],
                    'api_support' => [
                        'type' => 'select',
                        'name' => 'api_support',
                        'label' => 'Are you going to use this app for api building.',
                        'list' => [
                            0 => 'No',
                            1 => 'Yes'
                        ],
                        'value' => 1,
                    ]
                ]
              ],
              'mail_settings' => [
                'smtp_host' => [
                    'type' => 'text',
                    'name' => 'smtp_host',
                    'label' => 'Smtp Host'
                ],
                'smtp_user' => [
                    'type' => 'text',
                    'name' => 'smtp_user',
                    'label'=> 'Smtp User',
                ],
                'smtp_pass' => [
                    'type' => 'password',
                    'name' => 'smtp_password',
                    'label' => 'Smtp Password',
                ],
                'smtp_secure' => [
                    'type' => 'select',
                    'name' => 'smtp_secure',
                    'label' => 'Smtp Secure',
                    'list' => [
                        'ssl' => 'SSL',
                        'tls' => 'TLS'
                    ],
                    'value' => 'ssl'
                ],
                'smtp_port' => [
                    'type' => 'number',
                    'name' => 'smtp_port',
                    'label' => 'Smtp Port',
                    'value' => 465
                ],
                'mail_from_email' => [
                    'type' => 'text',
                    'name' => 'mail_from_email',
                    'label' => "where to show email is from (most case is smtp user [SMTP_USER])",
                    'value' => '[SMTP_USER]'
                ],
                'email_copy_keep'=> [
                    'type' => 'checkbox',
                    'name' => 'email_copy_keep',
                    'label' => 'For Development purposes if you dont have smtp server settings',
                    'value' => 1,
                ],
                'email_only_local' => [
                    'type' => 'checkbox',
                    'name' => 'email_only_local',
                    'label' => 'For development only set to yes if smtp server is configured but you dont want email being send',
                    'value' => 1,
                ],
              ],
              'cache_settings' => [
                'title' => 'Cache configuration related to DI and Twig',
                'icon' => '',
                'fields' => [
                    'cache_dir' => [
                        'type' => 'text',
                        'name' => 'cache_dir',
                        'label' => 'Override default cache dir of [ROOT]/var/cache',
                        'value' => '[ROOT]/var/cache'
                    ],
                    'twig_cache' => [
                        'type' => 'select',
                        'name' => 'twig_cache',
                        'label' => 'force-enable even in development or force-disable even in production',
                        'list' => [
                            1 => 'force-enable even in development',
                            2 => 'force-disable even in production',
                            0 => 'Let system decide base on environment.'
                        ],
                        'value' => 0
                    ],
                    'twig_cache_path' => [
                        'type' => 'text',
                        'name' => 'twig_cache_path',
                        'label' => 'Override the default path of [ROOT]/cache/twig',
                        'value' => '[ROOT]/cache/twig'
                    ]
                ]
              ],
              'security_settings' => [
                'title' => 'Security Configurations',
                'icon' => 'fa fa-lock',
                'fields' => [
                    'debug' => [
                        'type' => 'select',
                        'name' => 'debug',
                        'label' => 'Allow debug mode',
                        'list' => [
                            0=> 'No',
                            1=> 'Yes'
                        ],
                        'value' => 0,
                    ],
                    'CSRF_TOKEN_SECRET' => [
                        'type'=>'text',
                        'name'=> 'CSRF_TOKEN_SECRET',
                        'label' => 'CSRF TOKEN SERCET. give random 32 character string here',
                    ],
                    'DB_PERMISSION_GUARD' => [
                        'type' => 'checkbox',
                        'name' => 'DB_PERMISSION_GUARD',
                        'label' => 'Disable full access to datbase table by strictly checking db permissions',
                        'value' => 1,
                    ],
                    'DB_ALLOWED_NONE_ADMIN_CORE_TABLES_READ' => [
                        'type' => 'checkbox',
                        'name' => 'DB_ALLOWED_NONE_ADMIN_CORE_TABLES_READ',
                        'label' => 'Allow any user of any user role to access core tables. (this is important if you doing want 
                         to have denied access to users to important core tables',
                        'value' => 1
                    ]
                ]
              ],
            ]
        );

        return $formWizard;

    }

    public function processWizard(array $data) {
        $boolean_keys = [
            'DB_ALLOWED_NONE_ADMIN_CORE_TABLES_READ',
            'DB_PERMISSION_GUARD',
            'email_only_local',
            'email_copy_keep',
            'log_enabled',
            'sidebar_off',
            'mobile',
            'api_support',
            'debug',
        ];

        $processed = [];

        foreach ($data as $k=>$v) {
            if (in_array($k, $boolean_keys)) {
                $processed[$k] = boolval($v) === true ? "TRUE" : "FALSE";
            }
        }

        foreach ($boolean_keys as $v) {
            if (isset($data[$v])) {
                unset($data[$v]);
            }
        }

        $twig_cache = (int) $data['twig_cache'] ?? 0;
        if ($twig_cache === 0) {
            unset($data['twig_cache']);
        }
        elseif ($twig_cache === 2) {
            $data['twig_cache'] = "FALSE";
        }
        elseif ($twig_cache === 1) {
            $data['twig_cache'] = "TRUE";
        }

        if (empty($data['CSRF_TOKEN_SECRET'])) {
            $data['CSRF_TOKEN_SECRET'] = "X80OCLQQD2LXUEPWS49LH2AWZ67EHPNV";
        }

        $all = [...$data, ...$processed];
        
        foreach($all as $n=>$val) {
            $this->addVariable($n, $val);
        }

        $this->writeRealEnvFile();

        try{
            
            /**
             * @var DatabaseService
             */
            $database = getAppContainer()->get('database');
            return true;
        }catch(Throwable $e){
            return false;
        }
    }
}