<?php
/**
 * System introspection + service control.
 * Linux-first (reads /proc, uses systemctl). Every function degrades
 * gracefully to null / 'n/a' on non-Linux so the UI never fatals.
 */

/** How a command is launched: in its own session, so a timeout can stop the whole group. */
function command_launch_spec(string|array $cmd)
{
    if (PHP_OS_FAMILY === 'Linux' && is_executable('/usr/bin/setsid')) {
        return is_array($cmd) ? array_merge(['/usr/bin/setsid'], $cmd) : ['/usr/bin/setsid', '/bin/sh', '-c', $cmd];
    }
    return $cmd;
}

function terminate_command_process($proc, array $status): void
{
    $pid = (int) ($status['pid'] ?? 0);
    if ($pid > 1 && function_exists('posix_kill') && defined('SIGTERM')) {
        @posix_kill(-$pid, SIGTERM);
        usleep(200000);
        if (defined('SIGKILL')) { @posix_kill(-$pid, SIGKILL); }
        return;
    }
    @proc_terminate($proc);
    usleep(200000);
    @proc_terminate($proc, 9);
}

/** Captured output is bounded; the streaming callback still sees everything. */
const RUN_CMD_MAX_CAPTURE = 2 * 1024 * 1024;

/** Run a shell command and capture its output (bounded at 2 MB): [exit code, stdout, stderr]. */
function run_cmd(string $cmd, int $timeout = 15): array
{
    return run_process($cmd, null, $timeout);
}

/**
 * Run a shell command while forwarding output as it arrives.
 *
 * The callback receives ($chunk, $channel), where channel is stdout or
 * stderr. A bounded copy is still returned for auditing/error messages.
 */
function run_cmd_stream(string $cmd, callable $onChunk, int $timeout = 15): array
{
    return run_process($cmd, $onChunk, $timeout);
}

/**
 * The one process runner behind run_cmd() and helper_cmd(). $cmd is a shell
 * command line, or an argument list that is executed without a shell. $stdin
 * is written to the process and then closed; $mergeStderr sends stderr to
 * stdout, in order.
 */
function run_process(string|array $cmd, ?callable $onChunk = null, int $timeout = 15, ?string $stdin = null, bool $mergeStderr = false): array
{
    if (!function_exists('proc_open')) {
        return [127, '', 'proc_open disabled'];
    }
    $desc = [1 => ['pipe', 'w'], 2 => $mergeStderr ? ['redirect', 1] : ['pipe', 'w']];
    if ($stdin !== null) { $desc[0] = ['pipe', 'r']; }
    $proc = @proc_open(command_launch_spec($cmd), $desc, $pipes);
    if (!is_resource($proc)) {
        return [127, '', 'could not start process'];
    }
    $timeout = max(1, $timeout);
    $channels = [1 => 'stdout', 2 => 'stderr'];
    $captured = [1 => '', 2 => ''];
    $capturedBytes = 0;
    $truncated = false;
    $timedOut = false;
    foreach ($pipes as $pipe) { stream_set_blocking($pipe, false); }
    $drain = static function (int $fd) use (&$pipes, &$captured, &$capturedBytes, &$truncated, $channels, $onChunk): void {
        if (!isset($pipes[$fd])) { return; }
        $chunk = (string) stream_get_contents($pipes[$fd]);
        // Stop watching a stream once it ends: select() reports a finished
        // pipe as readable forever, which would turn the wait into a busy loop.
        if (feof($pipes[$fd])) { fclose($pipes[$fd]); unset($pipes[$fd]); }
        if ($chunk === '') { return; }
        $left = RUN_CMD_MAX_CAPTURE - $capturedBytes;
        if (strlen($chunk) > $left) { $truncated = true; }
        if ($left > 0) {
            $kept = strlen($chunk) > $left ? substr($chunk, 0, $left) : $chunk;
            $captured[$fd] .= $kept;
            $capturedBytes += strlen($kept);
        }
        if ($onChunk) { $onChunk($chunk, $channels[$fd]); }
    };
    $start = microtime(true);
    while (true) {
        if (isset($pipes[0])) {
            $written = $stdin === '' ? 0 : @fwrite($pipes[0], $stdin);
            // false (or a closed reader) ends the input; 0 means "try again".
            $stdin = $written === false ? '' : (string) substr((string) $stdin, $written);
            if ($stdin === '') { fclose($pipes[0]); unset($pipes[0]); }
        }
        $drain(1);
        $drain(2);
        $status = proc_get_status($proc);
        if (!$status['running']) { break; }
        if (microtime(true) - $start >= $timeout) {
            $timedOut = true;
            terminate_command_process($proc, $status);
            break;
        }
        $readable = array_intersect_key($pipes, [1 => true, 2 => true]);
        $writable = isset($pipes[0]) ? [$pipes[0]] : [];
        $except = null;
        if (!$readable && !$writable) {
            usleep(20000); // every stream is closed but the process still runs
        } elseif (@stream_select($readable, $writable, $except, 0, 200000) === false) {
            usleep(20000);
        }
    }
    $drain(1);
    $drain(2);
    foreach ($pipes as $pipe) { fclose($pipe); }
    $closeCode = proc_close($proc);
    $code = $timedOut ? 124 : (($status['exitcode'] ?? -1) >= 0 ? $status['exitcode'] : $closeCode);
    [1 => $out, 2 => $err] = $captured;
    if ($timedOut) {
        $message = 'Command timed out after ' . $timeout . " seconds.\n";
        $err .= ($err === '' ? '' : "\n") . trim($message);
        if ($onChunk) { $onChunk($message, 'stderr'); }
    }
    if ($truncated) {
        $err .= ($err === '' ? '' : "\n") . 'Captured command output was truncated at 2 MB.';
    }
    return [$code, $out, $err];
}

function is_linux(): bool
{
    return PHP_OS_FAMILY === 'Linux' && is_dir('/proc');
}

/** Is a binary available on PATH? */
function has_cmd(string $bin): bool
{
    // Asked many times per request (has_cmd('curl'), has_cmd('mysql')...);
    // the answer does not change during one.
    static $known = [];
    if (!array_key_exists($bin, $known)) {
        $found = false;
        if (preg_match('/^[A-Za-z0-9._+-]+$/', $bin)) {
            foreach (explode(':', (string) (getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin')) as $dir) {
                if ($dir !== '' && is_file($dir . '/' . $bin) && is_executable($dir . '/' . $bin)) { $found = true; break; }
            }
        }
        $known[$bin] = $found;
    }
    return $known[$bin];
}

/** Simple HTTP GET. Returns [ok(bool), body]. Uses curl if present. */
function http_get(string $url, int $timeout = 60): array
{
    if (has_cmd('curl')) {
        [$code, $out] = run_cmd(
            'curl -fsSL --max-time ' . (int) $timeout
            . ' -H ' . escapeshellarg('User-Agent: NebulaPanel')
            . ' ' . escapeshellarg($url),
            $timeout + 5
        );
        return [$code === 0, $out];
    }
    $ctx = stream_context_create(['http' => [
        'header'  => "User-Agent: NebulaPanel\r\n",
        'timeout' => $timeout,
    ]]);
    $body = @file_get_contents($url, false, $ctx);
    return [$body !== false, (string) $body];
}

/** Download a URL to a local file. Returns true on success. */
function http_download(string $url, string $dest, int $timeout = 300): bool
{
    if (has_cmd('curl')) {
        [$code] = run_cmd(
            'curl -fsSL --max-time ' . (int) $timeout
            . ' -H ' . escapeshellarg('User-Agent: NebulaPanel')
            . ' -o ' . escapeshellarg($dest)
            . ' ' . escapeshellarg($url),
            $timeout + 5
        );
        return $code === 0;
    }
    $data = http_get($url, $timeout);
    return $data[0] && @file_put_contents($dest, $data[1]) !== false;
}

/** Run a command as root via passwordless sudo. Returns [code, out, err]. */
function sudo_cmd(string $cmd, int $timeout = 30): array
{
    return helper_cmd('broker-command ' . escapeshellarg(base64_encode($cmd)), $timeout);
}

function sudo_cmd_stream(string $cmd, callable $onChunk, int $timeout = 30): array
{
    return helper_cmd_stream('broker-command ' . escapeshellarg(base64_encode($cmd)), $onChunk, $timeout);
}

/** Absolute path to the privileged helper (installed by install.sh). */
if (!defined('NEBULA_HELPER')) { define('NEBULA_HELPER', '/usr/local/bin/nebula-helper'); }

/** Is the privileged helper installed? */
function helper_available(): bool
{
    return is_file(NEBULA_HELPER);
}

/**
 * Helper actions that only read state. They run on page loads and polls, so
 * auditing them buried the real changes in noise; everything else is audited.
 */
function helper_action_is_read_only(string $args): bool
{
    $parts = preg_split('/\s+/', trim($args), 3);
    $action = $parts[0] ?? '';
    static $reads = ['panel-job', 'php-versions', 'loopback-guard', 'site-list', 'site-stats', 'site-git-status', 'docker-query', 'docker-logs',
        'compose-list', 'compose-version', 'f2b-status', 'f2b-jail', 'f2b-log', 'modsec-status', 'modsec-log',
        'mail-status', 'mail-stats', 'mail-diag', 'mail-dkim', 'mail-queue', 'cert-list', 'site-trash-list', 'site-git-key', 'site-cron-get', 'ssh-keys-list', 'log-read-unit', 'log-read-file'];
    if (in_array($action, $reads, true)) { return true; }
    if ($action === 'db-action') {
        return in_array(trim((string) ($parts[1] ?? ''), "'"), ['list', 'version', 'schema-users', 'users'], true);
    }
    if ($action === 'auto-updates') {
        return trim((string) ($parts[1] ?? ''), "'") === 'status';
    }
    if ($action === 'compose-run') {
        return (bool) preg_match("/^'?(plugin|standalone)'? '?(logs|validate)'?/", (string) ($parts[1] ?? '') . ' ' . (string) ($parts[2] ?? ''));
    }
    return false;
}

function helper_audit(string $args, array $result, float $started): void
{
    if (helper_action_is_read_only($args)) { return; }
    $action = preg_split('/\s+/', trim($args), 2)[0] ?? 'unknown';
    audit('helper.command', 'action=' . $action . ' outcome=' . ((int) $result[0] === 0 ? 'success' : 'failure')
        . ' exit=' . (int) $result[0] . ' duration_ms=' . (int) round((microtime(true) - $started) * 1000));
}

/** Turn a string of escapeshellarg()'d arguments back into an argument list. */
function helper_split_args(string $args): array
{
    $list = [];
    $current = null; // null = between arguments, so '' is kept as an argument
    for ($i = 0, $n = strlen($args); $i < $n; $i++) {
        $char = $args[$i];
        if ($char === "'") {
            $end = strpos($args, "'", $i + 1);
            if ($end === false) { $end = $n; }
            $current = ($current ?? '') . substr($args, $i + 1, $end - $i - 1);
            $i = $end;
        } elseif ($char === '\\' && $i + 1 < $n) {
            $current = ($current ?? '') . $args[++$i];
        } elseif ($char === ' ' || $char === "\t" || $char === "\n") {
            if ($current !== null) { $list[] = $current; $current = null; }
        } else {
            $current = ($current ?? '') . $char;
        }
    }
    if ($current !== null) { $list[] = $current; }
    return $list;
}

/** Does the installed helper read its arguments from stdin? (Older ones do not.) */
function helper_accepts_stdin_args(): bool
{
    static $accepts = null;
    return $accepts ??= str_contains((string) @file_get_contents(NEBULA_HELPER), '--args-on-stdin');
}

/**
 * Invoke the privileged helper via sudo. $args must already be
 * escapeshellarg()'d by the caller. Returns [code, out, err].
 *
 * Arguments travel over stdin, not the command line: every local account
 * (hosted sites included) can read the process list, and sudo logs the whole
 * command, so passwords, private keys and mailbox hashes must not be on it.
 * It also lifts the kernel's 128 KB limit on a single argument.
 */
function helper_cmd(string $args, int $timeout = 180): array
{
    return helper_run($args, null, $timeout);
}

function helper_cmd_stream(string $args, callable $onChunk, int $timeout = 180): array
{
    return helper_run($args, $onChunk, $timeout);
}

function helper_run(string $args, ?callable $onChunk, int $timeout): array
{
    if (!helper_available()) {
        return [127, '', 'nebula-helper is not installed (re-run install.sh).'];
    }
    $started = microtime(true);
    $argv = helper_split_args($args);
    $stdin = null;
    if (helper_accepts_stdin_args()) {
        $values = array_slice($argv, 1);
        $stdin = $values ? implode("\0", $values) . "\0" : '';
        $argv = ['--args-on-stdin', (string) ($argv[0] ?? '')];
    }
    $result = run_process(array_merge(['sudo', '-n', NEBULA_HELPER], $argv), $onChunk, $timeout, $stdin, true);
    // Anything that may have changed server state invalidates what this
    // request remembered about it (see sites_discover()).
    if (!helper_action_is_read_only($args)) { unset($GLOBALS['__nebula_sites_discovered']); }
    helper_audit($args, $result, $started);
    return $result;
}

/** Normalise a sudo/permission failure into a friendly message. */
function sudo_error(string $out, int $code): string
{
    if (stripos($out, 'a password is required') !== false || stripos($out, 'may not run sudo') !== false) {
        return 'Permission denied — verify nebula-helper and its single sudoers rule.';
    }
    return trim($out) ?: ('Command failed (exit ' . $code . ').');
}

/** CPU usage percent derived from the previous cached /proc/stat sample. */
function cpu_usage(): ?float
{
    if (!is_readable('/proc/stat')) {
        return null;
    }
    $read = function () {
        $line = @file('/proc/stat')[0] ?? '';
        $p = preg_split('/\s+/', trim($line));
        if (($p[0] ?? '') !== 'cpu') {
            return null;
        }
        // user nice system idle iowait irq softirq steal; the guest columns that
        // follow are already counted in user and nice.
        $vals = array_map('intval', array_slice($p, 1, 8));
        $idle = ($vals[3] ?? 0) + ($vals[4] ?? 0); // idle + iowait
        $total = array_sum($vals);
        return [$idle, $total];
    };
    $current = $read();
    if (!$current) { return null; }
    $path = DATA_DIR . '/cache/cpu-sample.json';
    if (!is_dir(dirname($path))) { @mkdir(dirname($path), 0700, true); }
    $lock = @fopen($path . '.lock', 'c');
    if ($lock !== false) { @flock($lock, LOCK_EX); }
    try {
        $previous = @json_decode((string) @file_get_contents($path), true);
        $now = microtime(true);
        // Several pollers (top bar, dashboard, scheduler) call this at once.
        // A delta over a few milliseconds is mostly noise, so within two
        // seconds of the last sample reuse its reading instead of replacing it.
        if (is_array($previous) && isset($previous['time']) && $now - (float) $previous['time'] < 2.0) {
            return isset($previous['value']) ? (float) $previous['value'] : null;
        }
        $value = null;
        if (is_array($previous) && isset($previous['idle'], $previous['total'])) {
            $dTotal = $current[1] - (int) $previous['total'];
            $dIdle = $current[0] - (int) $previous['idle'];
            if ($dTotal > 0) { $value = round(max(0, min(100, (1 - $dIdle / $dTotal) * 100)), 1); }
        }
        write_json_file($path, ['idle' => $current[0], 'total' => $current[1], 'time' => $now, 'value' => $value]);
        return $value;
    } finally {
        if ($lock !== false) { @flock($lock, LOCK_UN); fclose($lock); }
    }
}

/** Memory info in bytes: [total, used, available]. */
function mem_info(): ?array
{
    if (!is_readable('/proc/meminfo')) {
        return null;
    }
    $info = [];
    foreach (file('/proc/meminfo') as $line) {
        if (preg_match('/^(\w+):\s+(\d+)\s*kB/', $line, $m)) {
            $info[$m[1]] = (int) $m[2] * 1024;
        }
    }
    if (!isset($info['MemTotal'])) {
        return null;
    }
    $total = $info['MemTotal'];
    $avail = $info['MemAvailable'] ?? ($info['MemFree'] ?? 0);
    return ['total' => $total, 'available' => $avail, 'used' => $total - $avail,
        'swap_total' => (int) ($info['SwapTotal'] ?? 0), 'swap_used' => max(0, (int) ($info['SwapTotal'] ?? 0) - (int) ($info['SwapFree'] ?? 0))];
}

/**
 * Space and inode use of every real filesystem (no tmpfs, overlays, snaps),
 * keyed by mount point: [total, used, free, pct, inodes_pct].
 */
function mount_usage(): array
{
    $skip = '-x tmpfs -x devtmpfs -x overlay -x squashfs -x efivarfs -x ramfs -x nsfs -x fuse.lxcfs -x iso9660';
    [$code, $out] = run_cmd('df -P -B1 ' . $skip . ' 2>/dev/null', 10);
    if ($code !== 0 && trim((string) $out) === '') { return []; }
    $readOnly = [];
    foreach ((array) @file('/proc/mounts', FILE_IGNORE_NEW_LINES) as $line) {
        $m = explode(' ', (string) $line);
        if (isset($m[3]) && in_array('ro', explode(',', $m[3]), true)) { $readOnly[stripcslashes($m[1])] = true; }
    }
    $mounts = [];
    foreach (array_slice(preg_split('/\r?\n/', trim((string) $out)), 1) as $line) {
        $f = preg_split('/\s+/', trim($line), 6);
        if (count($f) < 6 || !ctype_digit($f[1]) || (int) $f[1] === 0 || isset($readOnly[$f[5]])) { continue; }
        if (preg_match('#^/(proc|sys|dev|run|snap)(/|$)|^/boot/efi$#', $f[5])) { continue; }
        $mounts[$f[5]] = ['total' => (int) $f[1], 'used' => (int) $f[2], 'free' => (int) $f[3],
            'pct' => round((int) $f[2] / max(1, (int) $f[2] + (int) $f[3]) * 100, 1), 'inodes_pct' => null];
    }
    [, $out] = run_cmd('df -P -i ' . $skip . ' 2>/dev/null', 10);
    foreach (array_slice(preg_split('/\r?\n/', trim((string) $out)), 1) as $line) {
        $f = preg_split('/\s+/', trim($line), 6);
        if (count($f) < 6 || !isset($mounts[$f[5]]) || !ctype_digit($f[1]) || (int) $f[1] === 0) { continue; }
        $mounts[$f[5]]['inodes_pct'] = round((int) $f[2] / max(1, (int) $f[1]) * 100, 1);
    }
    return $mounts;
}

/** Disk info for a mount point in bytes: [total, used, free]. */
function disk_info(string $path = '/'): ?array
{
    $total = @disk_total_space($path);
    $free = @disk_free_space($path);
    if ($total === false || $free === false) {
        return null;
    }
    return ['total' => $total, 'free' => $free, 'used' => $total - $free];
}

/** System uptime in seconds. */
function uptime_seconds(): ?int
{
    if (is_readable('/proc/uptime')) {
        $c = file_get_contents('/proc/uptime');
        return (int) floatval(explode(' ', trim($c))[0]);
    }
    return null;
}

function format_uptime(?int $s): string
{
    if ($s === null) {
        return 'n/a';
    }
    $d = intdiv($s, 86400);
    $h = intdiv($s % 86400, 3600);
    $m = intdiv($s % 3600, 60);
    return sprintf('%dd %dh %dm', $d, $h, $m);
}

/** Load averages [1m, 5m, 15m]. */
function load_avg(): array
{
    if (!function_exists('sys_getloadavg')) {
        return [0, 0, 0];
    }
    $l = @sys_getloadavg();
    return $l ?: [0, 0, 0];
}

/** Broad server facts for the System Info page. */
function system_facts(): array
{
    $os = php_uname('s') . ' ' . php_uname('r');
    if (is_readable('/etc/os-release')) {
        $osr = parse_ini_file('/etc/os-release');
        if (!empty($osr['PRETTY_NAME'])) {
            $os = $osr['PRETTY_NAME'];
        }
    }
    $cpuModel = 'n/a';
    $cpuCores = 0;
    if (is_readable('/proc/cpuinfo')) {
        foreach (file('/proc/cpuinfo') as $line) {
            if (strpos($line, 'model name') === 0 && $cpuModel === 'n/a') {
                $cpuModel = trim(explode(':', $line, 2)[1] ?? 'n/a');
            }
            if (strpos($line, 'processor') === 0) {
                $cpuCores++;
            }
        }
    }
    return [
        'hostname'    => gethostname() ?: 'n/a',
        'os'          => $os,
        'kernel'      => php_uname('r'),
        'arch'        => php_uname('m'),
        'cpu_model'   => $cpuModel,
        'cpu_cores'   => $cpuCores ?: (int) (shell_exec('nproc 2>/dev/null') ?: 0),
        'php_version' => PHP_VERSION,
        'uptime'      => format_uptime(uptime_seconds()),
        'server_time' => date('Y-m-d H:i:s T'),
    ];
}

/** Network interfaces with addresses (Linux). */
function net_interfaces(): array
{
    [$code, $out] = run_cmd('ip -o -4 addr show 2>/dev/null');
    $ifaces = [];
    if ($code === 0 && $out !== '') {
        foreach (explode("\n", $out) as $line) {
            $p = preg_split('/\s+/', trim($line));
            if (isset($p[1], $p[3])) {
                $ifaces[] = ['name' => $p[1], 'addr' => $p[3]];
            }
        }
    }
    return $ifaces;
}

// --- Service control --------------------------------------------------------

/**
 * Fetch active/load/enablement state for many units with one systemctl call
 * (the Services page and health checks used to run two or three processes
 * per unit). Results are memoised for the rest of the request.
 */
function service_states(array $units): array
{
    $memo = &$GLOBALS['__nebula_service_states'];
    $memo = is_array($memo) ? $memo : [];
    $wanted = array_values(array_filter(array_unique($units), static fn($u) => !isset($memo[$u]) && preg_match('/^[A-Za-z0-9@._-]+$/', (string) $u)));
    if ($wanted && is_linux()) {
        [$code, $out] = run_cmd('systemctl show --property=Id,ActiveState,LoadState,UnitFileState,MemoryCurrent -- '
            . implode(' ', array_map(static fn($u) => escapeshellarg($u . '.service'), $wanted)) . ' 2>/dev/null', 20);
        $blocks = $code === 0 ? preg_split('/\n\s*\n/', trim($out)) : [];
        foreach ($wanted as $i => $unit) {
            $fields = [];
            foreach (preg_split('/\r?\n/', (string) ($blocks[$i] ?? '')) as $line) {
                [$key, $value] = array_pad(explode('=', $line, 2), 2, '');
                $fields[$key] = trim($value);
            }
            $memo[$unit] = $fields;
        }
    }
    $result = [];
    foreach ($units as $unit) { $result[$unit] = $memo[$unit] ?? []; }
    return $result;
}

/** Drop memoised state after changing a unit. */
function service_states_forget(string $unit): void
{
    unset($GLOBALS['__nebula_service_states'][$unit]);
}

/** Status of one systemd unit: active|inactive|failed|not-installed|unknown. */
function service_status(string $name): string
{
    if (!is_linux()) {
        return 'unknown';
    }
    $state = service_states([$name])[$name] ?? [];
    $active = (string) ($state['ActiveState'] ?? '');
    $load = (string) ($state['LoadState'] ?? '');
    if ($active === 'active' || $active === 'reloading') {
        return 'active';
    }
    if ($active === 'failed') {
        return 'failed';
    }
    if ($load === 'not-found') {
        return 'not-installed';
    }
    // systemctl gave no answer (no systemd, or no permission): fall back to the
    // unit files on disk so a missing service is never reported as "Stopped".
    if ($load === '') {
        foreach (['/lib/systemd/system', '/etc/systemd/system', '/usr/lib/systemd/system'] as $dir) {
            if (is_file("$dir/$name.service")) {
                return 'inactive';
            }
        }
        return 'not-installed';
    }
    return 'inactive';
}

/** Human display name for a systemd unit ("php8.3-fpm" → "PHP 8.3-FPM"). */
function service_display_name(string $unit): string
{
    $unit = preg_replace('/\.service$/', '', $unit) ?? $unit;
    $known = [
        'nginx' => 'Nginx', 'apache2' => 'Apache', 'mariadb' => 'MariaDB', 'mysql' => 'MySQL',
        'redis-server' => 'Redis', 'redis' => 'Redis', 'memcached' => 'Memcached', 'docker' => 'Docker',
        'ssh' => 'SSH', 'sshd' => 'SSH', 'cron' => 'Cron', 'ufw' => 'UFW', 'fail2ban' => 'Fail2Ban',
        'postfix' => 'Postfix', 'dovecot' => 'Dovecot', 'opendkim' => 'OpenDKIM', 'named' => 'BIND', 'bind9' => 'BIND',
    ];
    if (isset($known[$unit])) {
        return $known[$unit];
    }
    if (preg_match('/^php([0-9.]+)-fpm$/', $unit, $m)) {
        return 'PHP ' . $m[1] . '-FPM';
    }
    return ucfirst($unit);
}

/** Statuses for the whitelist. */
function services_overview(array $whitelist): array
{
    service_states($whitelist); // one systemctl call for the whole list
    $rows = [];
    foreach ($whitelist as $svc) {
        $rows[] = ['name' => $svc, 'label' => service_display_name($svc), 'status' => service_status($svc), 'enabled' => service_enabled($svc)];
    }
    return $rows;
}

/** Whether a unit is enabled at boot. Null for missing/unsupported units. */
function service_enabled(string $name): ?bool
{
    if (!is_linux()) {
        return null;
    }
    $state = (string) (service_states([$name])[$name]['UnitFileState'] ?? '');
    if (in_array($state, ['enabled', 'enabled-runtime'], true)) {
        return true;
    }
    if (in_array($state, ['disabled', 'masked', 'static', 'indirect', 'alias', 'generated', 'transient'], true)) {
        return false;
    }
    return null;
}

/**
 * Perform a service action. $action in start|stop|restart|enable|disable.
 * The requested action is validated by the privileged helper.
 */
function service_action(string $name, string $action, array $whitelist): array
{
    if (!in_array($name, $whitelist, true)) {
        return ['ok' => false, 'error' => 'Service not allowed.'];
    }
    if (!in_array($action, ['start', 'stop', 'restart', 'enable', 'disable'], true)) {
        return ['ok' => false, 'error' => 'Invalid action.'];
    }
    [$code, $out, $err] = helper_cmd(
        'service-action ' . escapeshellarg($action) . ' ' . escapeshellarg($name),
        30
    );
    audit('service.' . $action, $name . ' (exit ' . $code . ')');
    if ($code !== 0) {
        $msg = trim($out . ' ' . $err);
        return ['ok' => false, 'error' => $msg ?: 'Command failed (exit ' . $code . ').'];
    }
    service_states_forget($name);
    return ['ok' => true, 'status' => service_status($name), 'enabled' => service_enabled($name)];
}

/**
 * Whether privileged features can work: ok | missing | broken | outdated.
 * "broken" means the panel's sudo rule does not let the helper run;
 * "outdated" means it is older than the panel's copy. Cached for a minute and deliberately not audited (it runs on page
 * loads, not on behalf of an action).
 */
function helper_state(): string
{
    if (!helper_available()) { return 'missing'; }
    return (string) cache_remember('helper-state', 60, static function (): string {
        [$code] = run_cmd('sudo -n ' . NEBULA_HELPER . ' php-versions 2>&1', 10);
        if ($code !== 0) { return 'broken'; }
        // A panel self-update does not replace the root-owned helper, so new
        // privileged actions would fail with "unknown command" until it is.
        $shipped = @hash_file('sha256', APP_ROOT . '/bin/nebula-helper');
        $installed = @hash_file('sha256', NEBULA_HELPER);
        return $shipped && $installed && !hash_equals($shipped, $installed) ? 'outdated' : 'ok';
    });
}

/** The commands that repair a missing or broken helper, for the banner. */
function helper_fix_commands(): array
{
    global $config;
    $user = 'nebula-panel';
    if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
        $info = @posix_getpwuid(posix_geteuid());
        if (is_array($info) && preg_match('/^[a-z_][a-z0-9_-]{0,31}$/', (string) ($info['name'] ?? ''))) { $user = $info['name']; }
    }
    $version = @json_decode((string) @file_get_contents(DATA_DIR . '/version.json'), true);
    $ref = is_array($version) && preg_match('/^[a-f0-9]{40}$/', (string) ($version['sha'] ?? '')) ? $version['sha'] : (string) ($config['repo_ref'] ?? 'main');
    $repo = preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', (string) ($config['repo'] ?? '')) ? $config['repo'] : 'lmb53/nebulapanel';
    $helperSource = APP_ROOT . '/bin/nebula-helper';
    return [
        'reinstall' => 'curl -fsSL https://raw.githubusercontent.com/' . $repo . '/' . $ref . '/install.sh | sudo env SOURCE=remote REPO_REF=' . $ref . ' bash',
        'helper' => 'sudo install -m 0755 -o root -g root ' . escapeshellarg($helperSource) . ' /usr/local/bin/nebula-helper',
        'sudoers' => "echo '" . $user . " ALL=(root) NOPASSWD: /usr/local/bin/nebula-helper *' | sudo tee /etc/sudoers.d/nebula-panel >/dev/null && sudo chmod 0440 /etc/sudoers.d/nebula-panel && sudo visudo -cf /etc/sudoers.d/nebula-panel",
    ];
}
