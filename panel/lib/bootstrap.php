<?php
/**
 * Bootstrap — loaded by index.php on every request before routing.
 * Sets up config, error handling, secure sessions, and pulls in helpers.
 */

define('APP_ROOT', dirname(__DIR__));
define('DATA_DIR', APP_ROOT . '/data');
// Seconds a rotated-away session ID stays valid for in-flight requests.
const SESSION_ROTATION_GRACE = 60;

$config = require APP_ROOT . '/config.php';

// Runtime overrides written by the Settings page (panel_name, session_timeout).
$__overrides = @json_decode((string) @file_get_contents(DATA_DIR . '/settings.json'), true);
if (is_array($__overrides)) {
    $config = array_merge($config, $__overrides);
}

if (!empty($config['debug'])) {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
} else {
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
    ini_set('display_errors', '0');
}
ini_set('log_errors', '1');
ini_set('error_log', DATA_DIR . '/php-errors.log');

// Ensure the data dir exists and is writable (setup + audit log live here).
if (!is_dir(DATA_DIR)) {
    @mkdir(DATA_DIR, 0700, true);
}
if (PHP_SAPI !== 'cli' && is_file(DATA_DIR . '/maintenance')) {
    http_response_code(503);
    header('Retry-After: 30');
    header('Cache-Control: no-store');
    exit('Nebula Panel is applying a validated update. Retry shortly.');
}

// Baseline browser protections for every dynamic response.
$cspNonce = base64_encode(random_bytes(18));
define('CSP_NONCE', $cspNonce);
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
header('Cross-Origin-Opener-Policy: same-origin');
header('Cross-Origin-Resource-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-{$cspNonce}'; style-src 'self' 'unsafe-inline'; font-src 'self'; img-src 'self' data:; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'; object-src 'none'");
header('Cache-Control: no-store');

// --- Secure session ---------------------------------------------------------
// Scope the cookie to the panel's URL path. Avoid filesystem dirname(), whose
// separator is OS-dependent and can produce an invalid `\/` cookie path.
$scriptPath = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/'));
$lastSlash = strrpos($scriptPath, '/');
$scriptDir = $lastSlash === false ? '' : substr($scriptPath, 0, $lastSlash);
$cookiePath = $scriptDir === '' ? '/' : rtrim($scriptDir, '/') . '/';
$remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
$trustProxy = in_array($remote, (array) ($config['trusted_proxies'] ?? []), true);
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
      || (($_SERVER['SERVER_PORT'] ?? null) == 443)
      || ($trustProxy && strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
if ($https) { header('Strict-Transport-Security: max-age=31536000'); }
define('REQUEST_HTTPS', $https);
$loopback = in_array($remote, ['127.0.0.1', '::1'], true);
if (!empty($config['force_https']) && !$https && !$loopback) {
    http_response_code(426);
    header('Upgrade: TLS/1.2, HTTP/1.1');
    exit('HTTPS is required. Configure a certificate, or use an SSH port-forward to loopback for first-run setup.');
}

session_name('nebula_sess');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
// Debian and Ubuntu disable PHP's session clean-up in favour of a cron job that
// only covers the default folder, so the panel's own one grew without bound.
ini_set('session.gc_probability', '1');
ini_set('session.gc_divisor', '200');
ini_set('session.gc_maxlifetime', (string) (max((int) ($config['session_timeout'] ?? 1800), (int) ($config['session_absolute_timeout'] ?? 43200)) + 600));
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => $cookiePath,
    'httponly' => true,
    'secure'   => $https,
    'samesite' => 'Strict',
]);
// Scripts (bearer tokens) and deploy webhooks carry no cookie: a session would
// only leave one more file behind for every call.
$requestedRoute = is_string($_GET['r'] ?? null) ? $_GET['r'] : '';
if ($requestedRoute === 'deploy-hook'
    || (str_starts_with($requestedRoute, 'api/') && preg_match('/^Bearer\s/i', (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '')))) {
    $_SESSION = [];
} else {
    session_start();
}

require APP_ROOT . '/lib/helpers.php';
require APP_ROOT . '/lib/auth.php';
require APP_ROOT . '/lib/sys.php';
require APP_ROOT . '/lib/modules.php';
require APP_ROOT . '/lib/mod_sessions.php';

// Account changes take effect immediately for every active session.
if (!empty($_SESSION['uid'])) {
    refresh_session_identity();
}

// Enforce idle timeout for logged-in sessions.
if (!empty($_SESSION['uid'])) {
    $timeout = (int) ($config['session_timeout'] ?? 1800);
    $absolute = max($timeout, (int) ($config['session_absolute_timeout'] ?? 43200));
    $created = (int) ($_SESSION['created_at'] ?? time());
    $obsoleteAt = (int) ($_SESSION['obsolete_at'] ?? 0);
    if ($obsoleteAt > 0 && time() - $obsoleteAt > SESSION_ROTATION_GRACE) {
        // A rotated-away ID used after its grace window. Drop it server-side
        // only: logout_user() would also expire the browser cookie, which by
        // now holds the replacement ID and must keep working.
        $_SESSION = [];
        session_destroy();
    } elseif ((isset($_SESSION['last_seen']) && (time() - $_SESSION['last_seen']) > $timeout)
        || time() - $created > $absolute) {
        logout_user();
    } else {
        $_SESSION['created_at'] = $created;
        $rotate = max(300, (int) ($config['session_rotate_interval'] ?? 900));
        if ($obsoleteAt === 0 && time() - (int) ($_SESSION['rotated_at'] ?? $created) >= $rotate) {
            // Requests issued concurrently with this one (metrics polling,
            // page actions) still carry the old cookie. Deleting the old
            // session outright would log them out, so keep it readable for a
            // short grace window, marked obsolete, instead.
            $_SESSION['obsolete_at'] = time();
            session_regenerate_id(false);
            unset($_SESSION['obsolete_at']);
            $_SESSION['rotated_at'] = time();
        }
        // Automatic polling (live metrics, auto-refreshing logs) is not
        // activity: counting it would keep an unattended tab signed in forever.
        if (($_SERVER['HTTP_X_NEBULA_BACKGROUND'] ?? '') !== '1') {
            $_SESSION['last_seen'] = time();
        }
        // Signed out from another device (Account → Active sessions).
        if (!session_registry_check()) {
            logout_user();
        }
    }
}
