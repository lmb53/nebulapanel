<?php
/**
 * Small helpers: URL building, escaping, JSON, CSRF, redirects.
 */

/** Base URL of the installed panel, e.g. /a1b2c3d4e5f6 */
function base_url(): string
{
    static $base = null;
    if ($base === null) {
        $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
        $base = $dir === '' ? '' : $dir;
    }
    return $base;
}

/** Build an in-app URL, e.g. url('services') => /a1b2c3d4e5f6/?r=services */
function url(string $route = 'dashboard', array $params = []): string
{
    $params = array_merge(['r' => $route], $params);
    return base_url() . '/?' . http_build_query($params);
}

/**
 * Port the bundled web apps (phpMyAdmin, webmail) are published on, or 0
 * while they still share the panel's origin (a helper that has not applied
 * the security baseline yet). The root helper writes the file.
 */
function webapps_port(): int
{
    static $port = null;
    if ($port === null) {
        $file = defined('WEBAPPS_PORT_FILE') ? WEBAPPS_PORT_FILE : '/etc/nebula-panel/webapps-port';
        $raw = trim((string) @file_get_contents($file));
        $port = preg_match('/^[0-9]{2,5}$/', $raw) && (int) $raw <= 65535 ? (int) $raw : 0;
    }
    return $port;
}

/**
 * Absolute URL of a bundled web-app path (e.g. "/dbadmin-1a2b3c4d/") on the
 * web apps' own origin: same host name as the panel, separate port. Keeping
 * them off the panel's origin means script running in one of them can never
 * read panel pages or act with the panel session.
 */
function webapps_url(string $path): string
{
    $path = '/' . ltrim($path, '/');
    $port = webapps_port();
    if ($port === 0) { return $path; }
    $host = (string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost');
    $host = preg_match('/^\[[0-9A-Fa-f:.]+\]/', $host, $m) ? $m[0] : (string) preg_replace('/:\d+$/', '', $host);
    if (!preg_match('/^(\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9.-]+)$/', $host)) { $host = 'localhost'; }
    return 'https://' . $host . ':' . $port . $path;
}

/** Build a URL to a static asset. */
function asset(string $path): string
{
    $path = ltrim($path, '/');
    $file = APP_ROOT . '/assets/' . $path;
    return base_url() . '/assets/' . $path . (is_file($file) ? '?v=' . (int) filemtime($file) : '');
}

/**
 * The Nebula brand glyph (ringed planet + spark) drawn in currentColor so it
 * sits on the accent .logo-mark tile. Each call gets its own mask id.
 */
function brand_mark_svg(): string
{
    static $n = 0;
    $id = 'nbMask' . (++$n);
    return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">'
        . '<defs><mask id="' . $id . '"><rect width="24" height="24" fill="#fff"/>'
        . '<path d="M1.5 13A10.5 2.8 0 0 0 22.5 13" transform="rotate(-22 12 13)" fill="none" stroke="#000" stroke-width="3.4"/></mask></defs>'
        . '<circle cx="12" cy="13" r="5.8" fill="currentColor" stroke="none" mask="url(#' . $id . ')"/>'
        . '<ellipse cx="12" cy="13" rx="10.5" ry="2.8" transform="rotate(-22 12 13)" fill="none" stroke="currentColor" stroke-width="1.6"/>'
        . '<path d="M19.5 1.2l.75 2.05 2.05.75-2.05.75-.75 2.05-.75-2.05-2.05-.75 2.05-.75z" fill="currentColor" stroke="none"/>'
        . '</svg>';
}

/** <link> tags for the browser tab icon and home-screen icon. */
function favicon_tags(): string
{
    return '<link rel="icon" type="image/svg+xml" href="' . e(asset('favicon.svg')) . '">'
        . '<link rel="alternate icon" type="image/png" sizes="32x32" href="' . e(asset('favicon-32.png')) . '">'
        . '<link rel="apple-touch-icon" href="' . e(asset('apple-touch-icon.png')) . '">';
}

function csp_nonce(): string
{
    return defined('CSP_NONCE') ? CSP_NONCE : '';
}

/**
 * Blocking <head> snippet that applies the stored light/dark preference before
 * the browser paints. Without it the dark defaults in :root render first and
 * light-mode users see a dark flash until app.js runs at the end of <body>.
 * Must be emitted before the stylesheet link so the class is on <html> for the
 * first style resolution.
 */
function theme_boot_script(): string
{
    // A saved choice wins; otherwise follow the operating system preference.
    return '<script nonce="' . e(csp_nonce()) . '">(function(){try{var t=localStorage.getItem("nebula-theme");'
        . 'if(t==="light"||(!t&&window.matchMedia&&matchMedia("(prefers-color-scheme: light)").matches))'
        . '{document.documentElement.classList.add("light");}}catch(e){}})();</script>';
}

/**
 * HTML-escape. Invalid UTF-8 (e.g. a Latin-1 file name) is substituted rather
 * than collapsing the whole string to '' as plain ENT_QUOTES would.
 */
function e($s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Validate an ASCII DNS name label-by-label (IDNA must be supplied as A-labels). */
function domain_name_ok(string $domain, bool $requireDot = true, bool $allowWildcard = false): bool
{
    $domain = rtrim($domain, '.');
    if ($allowWildcard && str_starts_with($domain, '*.')) $domain = substr($domain, 2);
    if ($domain === '' || strlen($domain) > 253 || str_contains($domain, '..')) return false;
    if ($requireDot && !str_contains($domain, '.')) return false;
    foreach (explode('.', $domain) as $label) {
        if (strlen($label) < 1 || strlen($label) > 63
            || !preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?$/', $label)) {
            return false;
        }
    }
    return true;
}

/**
 * Key for sealing secrets at rest (TOTP seeds). It lives in
 * /etc/nebula-panel, outside data/, so a copy of the data directory (a
 * backup, a misplaced download) does not carry usable second factors.
 */
function panel_secret_key(): ?string
{
    static $key = false;
    if ($key === false) {
        $file = defined('PANEL_KEY_FILE') ? PANEL_KEY_FILE : '/etc/nebula-panel/panel.key';
        $raw = trim((string) @file_get_contents($file));
        $key = preg_match('/^[a-f0-9]{64}$/', $raw) ? hex2bin($raw) : null;
    }
    return $key;
}

/** Encrypt a short secret for storage; returns it unchanged when no key is installed. */
function secret_seal(string $plain): string
{
    $key = panel_secret_key();
    if ($key === null || $plain === '' || !function_exists('sodium_crypto_secretbox')) {
        return $plain;
    }
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return 'enc:v1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $key));
}

/** Decrypt a value written by secret_seal(); plaintext values pass through. */
function secret_open(string $value): string
{
    if (!str_starts_with($value, 'enc:v1:')) {
        return $value;
    }
    $key = panel_secret_key();
    $raw = base64_decode(substr($value, 7), true);
    if ($key === null || $raw === false || !function_exists('sodium_crypto_secretbox_open')
        || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
        return '';
    }
    $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
        substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key);
    return $plain === false ? '' : $plain;
}

/** True inside a background job worker (bin/job.php). */
function in_job(): bool
{
    return defined('NEBULA_JOB');
}

/** Append one event to the running job's log; a "result" event is also kept as the job outcome. */
function job_log_event(array $event): void
{
    if (!in_job()) { return; }
    if (($event['type'] ?? '') === 'result') {
        if (isset($GLOBALS['NEBULA_JOB_RESULT'])) { return; } // first result wins
        $GLOBALS['NEBULA_JOB_RESULT'] = (array) ($event['result'] ?? []);
    }
    @file_put_contents(DATA_DIR . '/jobs/' . NEBULA_JOB . '.log',
        json_encode($event, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n", FILE_APPEND | LOCK_EX);
}

/** Send a JSON response and stop. */
function json_out($data, int $code = 200): void
{
    if (in_job()) {
        // A job's outcome is its first result; plain JSON replies become one.
        $result = is_array($data) ? $data : ['ok' => false, 'error' => 'Unexpected response.'];
        if (!isset($result['ok'])) { $result['ok'] = $code < 400; }
        job_log_event(['type' => 'result', 'result' => $result]);
        exit;
    }
    if ($code === 400 && is_array($data)) {
        $message = strtolower((string) ($data['error'] ?? ''));
        if (!empty($data['conflict'])) $code = 409;
        elseif (str_contains($message,'not found')) $code = 404;
        elseif (str_contains($message,'not installed') || str_contains($message,'not available')
            || str_contains($message,'helper required') || str_contains($message,'unavailable')) $code = 503;
        elseif (preg_match('/^(invalid|enter |must |unknown action|unsupported)/',$message)) $code = 422;
        elseif (str_contains($message,'too many')) $code = 429;
    }
    if ($code >= 400 && is_array($data) && isset($data['error'])) {
        $names = [400=>'bad_request',401=>'unauthorized',403=>'forbidden',404=>'not_found',
            405=>'method_not_allowed',409=>'conflict',413=>'payload_too_large',
            415=>'unsupported_media_type',419=>'csrf_failed',422=>'validation_failed',
            429=>'rate_limited',500=>'internal_error',503=>'unavailable'];
        $data += [
            'code'=>$names[$code] ?? 'request_failed',
            'message'=>(string)$data['error'],
            'request_id'=>request_id(),
        ];
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** Begin a newline-delimited JSON response that proxies must not buffer. */
function stream_json_start(): void
{
    if (in_job()) { return; }
    // Keep going if the browser goes away: stopping a backup, restore or
    // install half way is what damages data. (Long actions normally run as
    // background jobs; this covers direct API streaming clients.)
    ignore_user_abort(true);
    @set_time_limit(900);
    @ini_set('zlib.output_compression', '0');
    header('Content-Type: application/x-ndjson; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('X-Accel-Buffering: no');
    while (ob_get_level() > 0) { @ob_end_flush(); }
}

/** Emit one immediately-flushed NDJSON event. */
function stream_json_event(array $event): void
{
    if (in_job()) {
        job_log_event($event);
        return;
    }
    if (connection_aborted()) { return; }
    echo json_encode($event, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    @ob_flush();
    flush();
}

/** Did the client ask for an NDJSON progress stream (?stream=1)? */
function stream_requested(): bool
{
    return in_job() || ($_GET['stream'] ?? '') === '1';
}

/**
 * Start a progress stream when one was requested and return the output
 * callback that long actions forward command output to; null otherwise.
 */
function stream_output_callback(): ?callable
{
    static $callback = null;
    if (!stream_requested() || (PHP_SAPI === 'cli' && !in_job())) { return null; }
    if ($callback === null) {
        stream_json_start();
        stream_json_event(['type' => 'start']);
        $callback = static function (string $text, string $channel = 'stdout'): void {
            stream_json_event(['type' => 'output', 'channel' => $channel, 'text' => $text]);
        };
    }
    return $callback;
}

/** Finish an action endpoint: a stream "result" event, or a JSON response. */
function action_out(array $res): void
{
    if (in_job() || (stream_requested() && headers_sent())) {
        stream_json_event(['type' => 'result', 'result' => $res]);
        exit;
    }
    json_out($res, !empty($res['ok']) ? 200 : 400);
}

/**
 * Run $callback while holding an exclusive lock on data/<name>, so requests
 * that read, change and save the same file cannot undo each other's change.
 * Re-entrant within one process. When the lock cannot be taken, $locked is
 * returned (an error result by default) and $callback does not run.
 */
function with_file_lock(string $name, callable $callback, $locked = ['ok' => false, 'error' => 'Could not lock the panel state. Check data/ permissions.'])
{
    static $held = [];
    if (isset($held[$name])) { return $callback(); }
    $handle = @fopen(DATA_DIR . '/' . $name, 'c');
    if ($handle === false || !@flock($handle, LOCK_EX)) {
        if (is_resource($handle)) { fclose($handle); }
        return $locked;
    }
    $held[$name] = true;
    try {
        return $callback();
    } finally {
        unset($held[$name]);
        @flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/** Safely replace a JSON file in-place, never exposing a partial write. */
function write_json_file(string $path, array $data, int $mode = 0600, bool $pretty = true): bool
{
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        return false;
    }
    $json = json_encode($data, ($pretty ? JSON_PRETTY_PRINT : 0) | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        return false;
    }
    $tmp = @tempnam($dir, '.nebula-');
    if ($tmp === false) {
        return false;
    }
    $ok = @file_put_contents($tmp, $json . "\n", LOCK_EX) !== false;
    if ($ok) {
        @chmod($tmp, $mode);
        $ok = @rename($tmp, $path);
        // Windows cannot atomically replace an existing file with rename().
        // Keep a locked overwrite fallback for local development there.
        if (!$ok && PHP_OS_FAMILY === 'Windows') {
            $ok = @file_put_contents($path, $json . "\n", LOCK_EX) !== false;
            if ($ok) { @chmod($path, $mode); }
        }
    }
    if (is_file($tmp)) {
        @unlink($tmp);
    }
    return $ok;
}

/** Redirect within the app and stop. */
function redirect(string $route, array $params = []): void
{
    header('Location: ' . url($route, $params));
    exit;
}

/** Current CSRF token (creates one if needed). */
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

/** Hidden input for forms. */
function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

/**
 * Verify CSRF for a POST request. Accepts the token from the _csrf field or
 * the X-CSRF-Token header (used by fetch() calls). Aborts on mismatch.
 */
function csrf_check(): void
{
    // Jobs were CSRF-checked when the browser started them.
    if (in_job() || (function_exists('is_api_token_authenticated') && is_api_token_authenticated())) {
        return;
    }
    $sent = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], (string) $sent)) {
        if (is_json_request()) {
            json_out(['ok' => false, 'error' => 'Invalid CSRF token'], 419);
        }
        http_response_code(419);
        exit('Invalid CSRF token');
    }
}

function is_json_request(): bool
{
    return isset($_SERVER['HTTP_X_REQUESTED_WITH'])
        || strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false;
}

/** One date/time format across server-rendered pages: "7 Oct 2026, 09:21". */
function fmt_datetime($timestamp, bool $withTime = true): string
{
    if (is_string($timestamp) && !ctype_digit($timestamp)) {
        $timestamp = strtotime($timestamp);
    }
    $timestamp = (int) $timestamp;
    if ($timestamp <= 0) {
        return '—';
    }
    return date($withTime ? 'j M Y, H:i' : 'j M Y', $timestamp);
}

/** Meter colour from the configured health thresholds (mirrors app.js colorFor). */
function meter_color($pct): string
{
    global $config;
    if ($pct === null || $pct === '') { return 'var(--slate-500)'; }
    $pct = (float) $pct;
    if ($pct >= (float) ($config['health_critical_percent'] ?? 90)) { return 'var(--red-500)'; }
    if ($pct >= (float) ($config['health_warn_percent'] ?? 80)) { return 'var(--orange-500)'; }
    return 'var(--emerald-500)';
}

/**
 * The one "this feature needs something that is missing" state used by every
 * page: icon, title, explanation (trusted HTML) and fix actions.
 * Each action: ['label' => , 'href' => , 'icon' => , 'primary' => bool, 'attrs' => raw attribute string].
 */
function requirement_missing(string $icon, string $title, string $bodyHtml, array $actions = [], bool $inCard = true): string
{
    if (!$actions) {
        $actions[] = ['label' => 'Open Diagnostics', 'href' => url('diagnostics'), 'icon' => 'stethoscope'];
    }
    $buttons = '';
    foreach ($actions as $a) {
        $cls = 'btn ' . (!empty($a['primary']) ? 'btn-primary' : 'btn-secondary');
        $iconHtml = !empty($a['icon']) ? '<i data-lucide="' . e($a['icon']) . '"></i>' : '';
        $buttons .= isset($a['href'])
            ? '<a class="' . $cls . '" href="' . e($a['href']) . '">' . $iconHtml . e($a['label']) . '</a>'
            : '<button class="' . $cls . '" type="button" ' . ($a['attrs'] ?? '') . '>' . $iconHtml . e($a['label']) . '</button>';
    }
    $html = '<div class="empty-state requirement-missing" role="status">'
        . '<div class="es-icon"><i data-lucide="' . e($icon) . '"></i></div>'
        . '<div class="es-title">' . e($title) . '</div>'
        . '<div class="es-body">' . $bodyHtml . '</div>'
        . '<div class="es-actions">' . $buttons . '</div></div>';
    return $inCard ? '<div class="card">' . $html . '</div>' : $html;
}

/** The helper-missing variant shared by every page that needs nebula-helper. */
function helper_missing_state(string $feature, bool $inCard = true): string
{
    return requirement_missing('shield-alert', 'Privileged helper not installed',
        'The <span class="mono">nebula-helper</span> is required for ' . e($feature) . '. The banner at the top of this page explains what is wrong and gives the exact command that fixes it.',
        [], $inCard);
}

/** Machine-readable timestamp for <time datetime="">. */
function iso_datetime($timestamp): string
{
    $timestamp = is_string($timestamp) && !ctype_digit($timestamp) ? strtotime($timestamp) : (int) $timestamp;
    return $timestamp > 0 ? gmdate('c', $timestamp) : '';
}

/** Human-readable byte size. */
function human_bytes($bytes, int $decimals = 1): string
{
    $bytes = (float) $bytes;
    if ($bytes <= 0) {
        return '0 B';
    }
    $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
    $i = (int) floor(log($bytes, 1024));
    $i = max(0, min($i, count($units) - 1));
    return round($bytes / (1024 ** $i), $decimals) . ' ' . $units[$i];
}

/**
 * Render a view. With $withLayout, the view's output is wrapped in the
 * sidebar/topbar shell (layout.php). $data is extracted into scope.
 */
function render(string $view, array $data = [], bool $withLayout = true): void
{
    global $config;
    extract($data, EXTR_SKIP);
    $viewFile = APP_ROOT . '/views/' . $view . '.php';
    if (!is_file($viewFile)) {
        http_response_code(500);
        exit('View not found: ' . e($view));
    }
    ob_start();
    if ($withLayout) {
        $__view = $viewFile;
        $__active = $_GET['r'] ?? 'dashboard';
        require APP_ROOT . '/views/layout.php';
    } else {
        require $viewFile;
    }
    // Inline scripts carry the nonce explicitly in the templates. Never add it
    // to the rendered output wholesale: that would also bless any <script>
    // that reached the page through data.
    echo (string) ob_get_clean();
}

/**
 * JSON for embedding inside an inline <script>. Escapes <, >, &, ' and " so
 * data such as a file name containing "</script>" or "<script" cannot end
 * the script element or be mistaken for markup.
 */
function js_json($value): string
{
    return (string) json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}

/** Safe attachment header for arbitrary filesystem names. */
function attachment_header(string $filename): string
{
    $fallback = preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename) ?: 'download';
    return 'attachment; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($filename);
}

/**
 * Stream a file as an attachment. The session lock is released first: a
 * multi-gigabyte download would otherwise block every other request from the
 * same browser session until the transfer finished.
 */
function send_download(string $abs, string $type, bool $inline = false): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    @set_time_limit(0);
    while (ob_get_level() > 0) { @ob_end_clean(); }
    clearstatcache(true, $abs);
    $size = @filesize($abs);
    $handle = @fopen($abs, 'rb');
    if ($handle === false) {
        http_response_code(404);
        exit('Not found');
    }
    header('Content-Type: ' . $type);
    if ($inline) {
        // Preview only: no script, no navigation, no frames.
        header('Content-Disposition: inline');
        header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
        header('Cache-Control: private, max-age=60');
    } else {
        header('Content-Disposition: ' . attachment_header(basename($abs)));
    }
    header('Accept-Ranges: bytes');
    $start = 0;
    $end = $size !== false ? $size - 1 : -1;
    // A single byte range lets browsers and download managers resume a large
    // backup or upload instead of starting over.
    if ($size !== false && preg_match('/^bytes=(\d*)-(\d*)$/', (string) ($_SERVER['HTTP_RANGE'] ?? ''), $range)) {
        if ($range[1] === '' && $range[2] !== '') {
            $start = max(0, $size - (int) $range[2]);
        } else {
            $start = (int) $range[1];
            if ($range[2] !== '') { $end = min($end, (int) $range[2]); }
        }
        if ($start > $end || $start >= $size) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            fclose($handle);
            exit;
        }
        http_response_code(206);
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
    }
    if ($size !== false) {
        header('Content-Length: ' . ($end - $start + 1));
        fseek($handle, $start);
        $left = $end - $start + 1;
        while ($left > 0 && !feof($handle) && !connection_aborted()) {
            $chunk = fread($handle, (int) min(1048576, $left));
            if ($chunk === false || $chunk === '') { break; }
            echo $chunk;
            $left -= strlen($chunk);
            flush();
        }
    } else {
        fpassthru($handle);
    }
    fclose($handle);
}

/** Small shared cache for expensive read-only system snapshots. */
function cache_remember(string $key, int $ttl, callable $producer)
{
    $safe = preg_replace('/[^a-z0-9_-]/i', '-', $key) ?: 'cache';
    $dir = DATA_DIR . '/cache';
    if (!is_dir($dir)) { @mkdir($dir, 0700, true); }
    $path = $dir . '/' . $safe . '.json';
    $cached = @json_decode((string) @file_get_contents($path), true);
    if (is_array($cached) && (int) ($cached['expires'] ?? 0) >= time() && array_key_exists('value', $cached)) {
        return $cached['value'];
    }
    $lock = @fopen($path . '.lock', 'c');
    if ($lock === false || !@flock($lock, LOCK_EX)) { return $producer(); }
    try {
        // Another request may have populated the cache while this one waited.
        $cached = @json_decode((string) @file_get_contents($path), true);
        if (is_array($cached) && (int) ($cached['expires'] ?? 0) >= time() && array_key_exists('value', $cached)) {
            return $cached['value'];
        }
        $value = $producer();
        write_json_file($path, ['expires' => time() + max(1, $ttl), 'value' => $value]);
        return $value;
    } finally {
        @flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** Drop a cache_remember() entry so the next read recomputes it. */
function cache_forget(string $key): void
{
    $safe = preg_replace('/[^a-z0-9_-]/i', '-', $key) ?: 'cache';
    @unlink(DATA_DIR . '/cache/' . $safe . '.json');
}

/** Parse a php.ini size value such as "50M" into bytes (0 when unset). */
function ini_size_bytes(string $value): int
{
    $value = trim($value);
    if ($value === '' || !preg_match('/^(\d+)\s*([KMG]?)/i', $value, $m)) {
        return 0;
    }
    $bytes = (int) $m[1];
    switch (strtoupper($m[2])) {
        case 'G': $bytes *= 1024;
        // no break
        case 'M': $bytes *= 1024;
        // no break
        case 'K': $bytes *= 1024;
    }
    return $bytes;
}

/**
 * Read a JSON request body. API endpoints intentionally reject form bodies.
 * The cap is enforced on the bytes actually read, not only on the declared
 * Content-Length, so chunked requests cannot bypass it.
 */
function read_json_body(int $maxBytes = 1048576): array
{
    if (in_job()) {
        return is_array($GLOBALS['NEBULA_JOB_BODY'] ?? null) ? $GLOBALS['NEBULA_JOB_BODY'] : [];
    }
    $type = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    if ($type !== 'application/json') {
        json_out(['ok' => false, 'error' => 'Content-Type must be application/json.'], 415);
    }
    $tooLarge = 'Request body is too large (limit ' . human_bytes($maxBytes) . ').';
    $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($length > $maxBytes) {
        json_out(['ok' => false, 'error' => $tooLarge], 413);
    }
    // PHP discards a body larger than post_max_size before this code runs,
    // which would otherwise surface as a baffling "malformed JSON" error.
    $postMax = ini_size_bytes((string) ini_get('post_max_size'));
    if ($postMax > 0 && $length > $postMax) {
        json_out(['ok' => false, 'error' => 'Request body exceeds PHP post_max_size (' . ini_get('post_max_size') . ').'], 413);
    }
    $raw = (string) file_get_contents('php://input', false, null, 0, $maxBytes + 1);
    if (strlen($raw) > $maxBytes) {
        json_out(['ok' => false, 'error' => $tooLarge], 413);
    }
    try {
        $j = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        json_out(['ok' => false, 'error' => 'Malformed JSON request body.'], 400);
    }
    if (!is_array($j)) {
        json_out(['ok' => false, 'error' => 'JSON body must be an object.'], 400);
    }
    return $j;
}

/** Guard: only allow POST for a write endpoint, else 405 JSON. */
function require_post(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        json_out(['ok' => false, 'error' => 'POST required'], 405);
    }
}

const AUDIT_LOG_MAX_BYTES = 20 * 1024 * 1024;

/**
 * Return the last $lines lines of a (possibly large) text file without
 * reading the whole file into memory.
 */
function file_tail(string $path, int $lines, int $maxBytes = 4194304): string
{
    $lines = max(1, $lines);
    $handle = @fopen($path, 'rb');
    if ($handle === false) {
        return '';
    }
    $size = (int) (@filesize($path) ?: 0);
    $chunk = 65536;
    $buffer = '';
    $pos = $size;
    while ($pos > 0 && substr_count($buffer, "\n") <= $lines && strlen($buffer) < $maxBytes) {
        $read = min($chunk, $pos);
        $pos -= $read;
        fseek($handle, $pos);
        $buffer = (string) fread($handle, $read) . $buffer;
    }
    fclose($handle);
    $rows = preg_split('/\r?\n/', rtrim($buffer, "\r\n")) ?: [];
    if ($pos > 0 && count($rows) > $lines) {
        // The first row may be a partial line cut by the seek position.
        array_shift($rows);
    }
    $rows = array_values(array_filter($rows, static fn($row) => $row !== ''));
    return implode("\n", array_slice($rows, -$lines));
}

/** Append an entry to the audit log. */
function audit(string $action, string $detail = ''): void
{
    $clean = static function (string $value, int $max): string {
        $value = preg_replace('/[\r\n\x00-\x1F\x7F]+/', ' ', $value) ?? '';
        return substr(trim($value), 0, $max);
    };
    $user = $clean((string) (function_exists('current_user') ? (current_user() ?? 'anon') : ($_SESSION['username'] ?? 'anon')), 100);
    $ip = $clean(client_ip(), 64);
    $action = $clean($action, 120);
    $detail = redact_secrets($clean($detail, 2000));
    global $apiAuthId;
    if (function_exists('is_api_token_authenticated') && is_api_token_authenticated()) {
        $authId = 'token:' . $clean((string) ($apiAuthId ?? ''), 32);
    } elseif (in_job()) {
        $authId = 'job:' . NEBULA_JOB;
    } elseif (session_status() === PHP_SESSION_ACTIVE && session_id() !== '') {
        $authId = 'session:' . substr(hash('sha256', session_id()), 0, 16);
    } else {
        $authId = 'none';
    }
    $event = [
        'time' => date('c'),
        'actor' => $user,
        'role' => function_exists('current_role') ? current_role() : 'anonymous',
        'auth_id' => $authId,
        'ip' => $ip,
        'action' => $action,
        'detail' => $detail,
        'request_id' => request_id(),
    ];
    $log = DATA_DIR . '/audit.log';
    // Keep one rotated generation so the log cannot grow without bound. A
    // rename is atomic, so concurrent writers land in one file or the other.
    $size = @filesize($log);
    if ($size !== false && $size > AUDIT_LOG_MAX_BYTES) {
        $lock = @fopen($log . '.lock', 'c');
        if ($lock !== false && @flock($lock, LOCK_EX)) {
            // Re-check under the lock: another request may have rotated it.
            clearstatcache(true, $log);
            if ((int) @filesize($log) > AUDIT_LOG_MAX_BYTES) {
                @rename($log, $log . '.1');
            }
            @flock($lock, LOCK_UN);
        }
        if (is_resource($lock)) { fclose($lock); }
    }
    @file_put_contents($log, json_encode($event, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n", FILE_APPEND | LOCK_EX);
    if (function_exists('openlog') && function_exists('syslog')) {
        openlog('nebula-panel', LOG_PID, LOG_AUTHPRIV);
        syslog(LOG_NOTICE, json_encode($event, JSON_UNESCAPED_SLASHES));
        closelog();
    }
}

function request_id(): string
{
    static $id;
    if ($id === null) {
        $provided = (string) ($_SERVER['HTTP_X_REQUEST_ID'] ?? '');
        $id = preg_match('/^[A-Za-z0-9._-]{8,80}$/', $provided) ? $provided : bin2hex(random_bytes(8));
        if (!headers_sent()) header('X-Request-ID: ' . $id);
    }
    return $id;
}

function redact_secrets(string $value): string
{
    $value = preg_replace('#(https?://)[^/@\s:]+:[^/@\s]+@#i', '$1[redacted]@', $value) ?? $value;
    $value = preg_replace('/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]+/i', '$1 [redacted]', $value) ?? $value;
    $value = preg_replace('/\b(authorization|cookie)\s*[:=]\s*[^\r\n]+/i', '$1=[redacted]', $value) ?? $value;
    // Also prefixed names (DB_PASSWORD=, smtp-token:) and quoted JSON keys.
    $value = preg_replace('/\b([A-Za-z0-9_-]*(?:password|passwd|token|secret|api_?key))(["\']?)\s*[:=]\s*(?:"[^"]*"|\'[^\']*\'|[^\s,;]+)/i', '$1$2=[redacted]', $value) ?? $value;
    return $value;
}

/**
 * Client address, honoring X-Forwarded-For only from configured proxies.
 * Each proxy appends the address it received the request from, so walk the
 * list from the right and take the first hop that is not one of our own
 * proxies; the leftmost entries are whatever the client chose to send.
 */
function client_ip(): string
{
    global $config;
    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '-');
    $trusted = (array) ($config['trusted_proxies'] ?? []);
    if (!in_array($remote, $trusted, true)) {
        return $remote;
    }
    $hops = array_reverse(array_map('trim', explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))));
    foreach ($hops as $hop) {
        if (!filter_var($hop, FILTER_VALIDATE_IP)) { return $remote; }
        if (!in_array($hop, $trusted, true)) { return $hop; }
    }
    return $remote;
}
