<?php
declare(strict_types=1);

require_once __DIR__. "/../vendor/autoload.php";

use DI\Container;
use Simp\Pindrop\Services\ServiceProvider;


// ---------------------------------------------------------------------------
// Session scaling — database-backed sessions
// ---------------------------------------------------------------------------
// We must start the session BEFORE the DI container is built, so we do a
// minimal .env parse here (just the DB_* keys) and wire up our custom
// SessionHandlerInterface.  Everything downstream ($_SESSION, session_id(),
// SessionStorage) keeps working exactly as before — only the storage backend
// changes from the local filesystem to MySQL.
// ---------------------------------------------------------------------------

// Minimal .env parse — only what we need before the autoloader is available.
// The full parse (with variable interpolation) runs again inside
// EnvServiceProvider after the autoloader loads; there is no conflict.
if (file_exists(__DIR__ . '/../.env.example')) {
    foreach (file(__DIR__ . '/../.env.example', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $_line) {
        if (str_starts_with(trim($_line), '#') || !str_contains($_line, '=')) {
            continue;
        }
        [$_k, $_v] = explode('=', $_line, 2);
        $_k = trim($_k);
        $_v = trim($_v, " \t\n\r\0\x0B\"'");
        if (getenv($_k) === false) {   // don't overwrite real env vars
            putenv("{$_k}={$_v}");
            $_ENV[$_k] = $_v;
        }
    }
    unset($_line, $_k, $_v);
}

// Now the autoloader is ready — register the DB session handler.
//
// IMPORTANT: $_sessionHandler must NOT be unset.
// PHP holds a reference internally, but prematurely destroying the variable
// can trigger GC in some PHP builds, leaving a dead object by shutdown.
//
// session_set_save_handler($handler, true) auto-registers session_write_close
// but we pass FALSE and use a closure instead — this keeps the handler object
// alive in the closure scope so write() still has a valid $this at shutdown.
try {
    $_sessionHandler = \Simp\Pindrop\Session\DatabaseSessionHandler::createFromEnv();
    session_set_save_handler($_sessionHandler, false);
    register_shutdown_function(static function () use ($_sessionHandler): void {
        // @ suppresses the E_WARNING that Whoops converts to ErrorException.
        // The real error is already logged inside DatabaseSessionHandler::write().
        @session_write_close();
    });
    
} catch (\Throwable $_sessionException) {
    error_log('[Pindrop] DatabaseSessionHandler unavailable, falling back to file sessions: '
        . $_sessionException->getMessage());
    unset($_sessionException);
    
}

// For API requests that require a session, we extract the raw hash from the X-Session-Cookie header.
$headers = apache_request_headers();

// Account for cases where browsers lowercase custom headers
$customSessionHeader = $headers['X-Session-Cookie'] ?? $headers['x-session-cookie'] ?? null;

if ($customSessionHeader) {
    // Extract just the alphanumeric hash string from "session_id=XXXX" or "PHPSESSID=XXXX"
    if (preg_match('/(?:session_id|PHPSESSID)=([a-zA-Z0-9,-]+)/', $customSessionHeader, $matches)) {
        $cleanSessionId = $matches[1];

        // Explicitly set the cookie superglobal and target session ID using the clean hash
        $_COOKIE[session_name()] = $cleanSessionId;
        session_id($cleanSessionId); 
    }
}

session_start();

/**
 * Bootstrap Application
 * 
 * Initializes the application, starts the DI container, loads services,
 * and registers routes for request handling.
 */

// Load environment variables
if (file_exists(__DIR__ . '/../.env.example')) {
    $lines = file(__DIR__ . '/../.env.example', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (strpos($line, '#') === 0) {
            continue;
        }
        
        if (strpos($line, '=') !== false) {
            list($key, $value) = explode('=', $line, 2);
            putenv(trim($key) . '=' . trim($value));
            $_ENV[trim($key)] = trim($value);
            $_SERVER[trim($key)] = trim($value);
        }
    }
}

// Set error reporting based on environment
$environment = getenv('APP_ENV') ?: 'development';
$debug = getenv('DEBUG') ?: 'true';
$debug = (bool)$debug;

if ($environment === 'production') {
    ini_set('display_errors', '0');
}
else {
    ini_set('display_errors', 1);
    ini_set('display_startup_errors', 1);
    error_reporting(E_ALL);
}

// Set timezone and charset
date_default_timezone_set(getenv('TIMEZONE') ?: 'UTC');
ini_set('default_charset', 'UTF-8');

// Initialize service provider
$serviceProvider = new ServiceProvider();

// Start DI container and load all services
$container = $serviceProvider->buildContainer();

/**
 * Get the application container
 * 
 * @return Container
 */
function getAppContainer(): Container
{
    global $container;
    return $container;
}