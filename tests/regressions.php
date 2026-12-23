<?php
/**
 * Regression tests for defects found in review: each block names the bug it
 * guards against. The privileged helper is a stub that records how it was
 * called, so nothing here needs root.
 */
declare(strict_types=1);

$work = sys_get_temp_dir() . '/nebula-regressions-' . bin2hex(random_bytes(6));
mkdir($work . '/bin', 0700, true);
mkdir($work . '/data', 0700, true);
define('APP_ROOT', dirname(__DIR__) . '/panel');
define('DATA_DIR', $work . '/data');
define('NEBULA_HELPER', $work . '/bin/nebula-helper');
$config = require APP_ROOT . '/config.php';
$_SESSION = ['uid' => 1, 'username' => 'tester', 'role' => 'admin'];
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';

$remove = static function (string $path) use (&$remove): void {
    if (is_link($path) || !is_dir($path)) { @unlink($path); return; }
    foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) { $remove($path . '/' . $entry); }
    @rmdir($path);
};
register_shutdown_function(static function () use ($remove, $work): void { $remove($work); });

// "sudo -n <helper> ..." runs the stub helper directly.
file_put_contents($work . '/bin/sudo', "#!/bin/sh\nshift\nexec \"\$@\"\n");
file_put_contents(NEBULA_HELPER, <<<'SH'
#!/usr/bin/env bash
# Stub helper: logs its command line and its arguments separately.
D="$(dirname "$0")"
printf '%s\n' "$*" >> "$D/cmdline"
[[ "$1" == --args-on-stdin ]] || exit 9
CMD="$2"; mapfile -d '' -t ARGS
printf '%s\n' "$CMD" "${#ARGS[@]}" > "$D/last"
for A in "${ARGS[@]}"; do printf '%s' "$A" | base64 -w0; echo; done >> "$D/last"
echo "$CMD" >> "$D/calls"
[[ -f "$D/reply-$CMD" ]] && cat "$D/reply-$CMD"
[[ -f "$D/fail-$CMD" ]] && exit 1
exit 0
SH);
chmod($work . '/bin/sudo', 0755);
chmod(NEBULA_HELPER, 0755);
putenv('PATH=' . $work . '/bin:' . getenv('PATH'));

foreach (['helpers', 'auth', 'sys', 'modules', 'mod_sessions', 'mod_api', 'mod_jobs', 'mod_history', 'files', 'mod_sites', 'mod_db',
    'mod_backups', 'mod_dns', 'mod_mail', 'mod_ssl', 'mod_apps', 'mod_php', 'mod_scheduler'] as $lib) {
    require_once APP_ROOT . '/lib/' . $lib . '.php';
}

$failed = 0;
$check = static function (bool $ok, string $what) use (&$failed): void {
    echo ($ok ? 'ok - ' : 'not ok - ') . $what . "\n";
    if (!$ok) { $failed++; }
};
$lastArgs = static function () use ($work): array {
    $lines = explode("\n", rtrim((string) file_get_contents($work . '/bin/last'), "\n"));
    return array_map('base64_decode', array_slice($lines, 2, (int) $lines[1]));
};
$reply = static function (string $command, string $text) use ($work): void { file_put_contents($work . '/bin/reply-' . $command, $text); };
$calls = static fn(string $command): int => substr_count((string) @file_get_contents($work . '/bin/calls'), $command . "\n");

// --- Secrets on the helper's command line (process list, sudo log) ---------
$odd = "it's \\ a\ttab \"q\" \$HOME `id` ü";
helper_cmd('db-action ' . escapeshellarg('user-create') . ' ' . escapeshellarg($odd) . " '' last");
$check($lastArgs() === ['user-create', $odd, '', 'last'], 'helper arguments arrive unchanged, empty ones included');
db_create_user('shop', 'localhost', 'S3cret-passphrase', '');
$cmdline = (string) file_get_contents($work . '/bin/cmdline');
$check(!str_contains($cmdline, base64_encode('S3cret-passphrase')) && str_contains($cmdline, '--args-on-stdin db-action'),
    'passwords are not on the helper command line');
$big = str_repeat('x', 400000);
helper_cmd('php-ini-replace 8.3 ' . escapeshellarg(base64_encode($big)));
$check(($lastArgs()[1] ?? '') === base64_encode($big), 'arguments over 128 KB reach the helper');

// --- Process runner --------------------------------------------------------
$before = getrusage();
run_cmd('exec >/dev/null 2>&1; sleep 1');
$after = getrusage();
$cpu = $after['ru_utime.tv_sec'] - $before['ru_utime.tv_sec'] + $after['ru_stime.tv_sec'] - $before['ru_stime.tv_sec']
    + ($after['ru_utime.tv_usec'] - $before['ru_utime.tv_usec'] + $after['ru_stime.tv_usec'] - $before['ru_stime.tv_usec']) / 1e6;
$check($cpu < 0.5, 'waiting for a process that closed its output does not spin');
$check(run_cmd('echo out; echo err >&2; exit 3') === [3, "out\n", "err\n"], 'exit code and both streams are captured');
$check(run_cmd('sleep 5', 1)[0] === 124, 'a command is stopped at its timeout');
$seen = 0;
[, $kept] = run_cmd_stream('head -c 3000000 /dev/zero', static function (string $chunk) use (&$seen): void { $seen += strlen($chunk); }, 30);
$check($seen === 3000000 && strlen($kept) === RUN_CMD_MAX_CAPTURE, 'streaming sees all output while the copy stays bounded');

// --- Accounts ----------------------------------------------------------------
file_put_contents(DATA_DIR . '/admin.json', json_encode(['username' => 'old', 'hash' => password_hash('old password 123', PASSWORD_DEFAULT)]));
$check((panel_users()[0]['username'] ?? '') === 'old', 'an install from before panel-users.json keeps working');
file_put_contents(DATA_DIR . '/panel-users.json', '{"version":1,"users":[{"id":1,"usern');
$check(panel_users() === [], 'a damaged user store does not revive the old admin.json password');
$check(empty(panel_user_create('second', 'a long passphrase 99', 'auditor')['ok']), 'a damaged user store is not overwritten');
save_panel_users([['id' => 1, 'username' => 'tester', 'hash' => 'x', 'role' => 'admin', 'enabled' => true]]);
for ($i = 0; $i < 60; $i++) { reserve_login_attempt('198.51.100.' . $i, login_form_key('mfa:1')); }
$check(reserve_login_attempt('203.0.113.50', 'mfa:1') === 0, 'the sign-in form cannot use up an account\'s second-factor attempts');
$check(api_ip_allowed('2001:db8::1', ['2001:0DB8:0:0:0:0:0:1']) && !api_ip_allowed('2001:db8::2', ['2001:db8::1']) && !api_ip_allowed('-', ['::1']),
    'IPv6 token restrictions match any spelling of the address');

// --- Redaction ------------------------------------------------------------------
$redacted = redact_secrets('DB_PASSWORD=hunter2 {"smtp_password":"two words"} token: abc password=x');
$check(!preg_match('/hunter2|two words|abc|=x/', $redacted), 'prefixed and JSON secrets are redacted');
$check(redact_secrets('Password reset for bob; 3 tokens left') === 'Password reset for bob; 3 tokens left', 'ordinary text is left alone');

// --- Jobs --------------------------------------------------------------------------
$jobId = gmdate('YmdHis') . '-' . bin2hex(random_bytes(6));
jobs_dir();
file_put_contents(job_path($jobId, '.log'), json_encode(['type' => 'result', 'result' => ['ok' => true, 'output' => str_repeat('y', 1500000)]]) . "\n");
$events = job_events($jobId, 0);
$check(count($events['events']) === 1 && $events['offset'] === filesize(job_path($jobId, '.log')), 'a job event over 1 MB does not stall its reader');
job_save(['id' => $jobId, 'status' => 'running', 'pid' => 999999999, 'created_at' => 1000, 'finished_at' => null]);
jobs_prune(time() + JOB_RETENTION + 60);
$check(!is_file(job_path($jobId, '.json')), 'jobs whose worker died are pruned too');
$check(empty(job_start('backups', ['action' => 'offsite-reveal', 'password' => 'x'])['ok']), 'the off-site passphrase is never written to a job log');

// --- Websites ------------------------------------------------------------------------
$siteId = str_repeat('ab', 16);
$listing = "$siteId\tshop.example.com\t/srv/nebula/sites/$siteId/public\t8.3\tno\n";
$reply('site-list', $listing);
$start = $calls('site-list');
sites_list(); sites_list(); site_find('shop.example.com');
$check($calls('site-list') === $start + 1, 'one request lists the websites once');
helper_cmd('site-php x');
sites_list();
$check($calls('site-list') === $start + 2, 'a change makes the next read ask again');
db_links_update(static function (array &$links): void { $links = ['shopdb' => 'shop.example.com', 'other' => 'x.example.com']; });
db_drop('shopdb');
$check(db_links() === ['other' => 'x.example.com'], 'dropping a database removes only its own link');

// --- Trash -----------------------------------------------------------------------------
$config['fm_root'] = $work . '/files';
mkdir($work . '/files');
file_put_contents($work . '/files/a$b.txt', 'keep');
$trashed = fm_trash_move(fm_resolve_entry('a$b.txt'));
$check(!empty(fm_trash_restore((string) $trashed['id'])['ok']) && is_file($work . '/files/a$b.txt'), 'an entry with an unusual name can be restored');
$check(str_contains((string) (fm_compress(array_map('strval', range(1, 101)), '', 'x.zip')['error'] ?? ''), '100'),
    'compressing over 100 items is refused, not silently cut short');
@mkdir(DATA_DIR . '/file-staging');
$orphan = DATA_DIR . '/file-staging/' . str_repeat('c', 32);
file_put_contents($orphan, 'dump'); touch($orphan, time() - 90000);
$fresh = DATA_DIR . '/file-staging/' . str_repeat('d', 32);
file_put_contents($fresh, 'dump');
fm_upload_prune();
$check(!file_exists($orphan) && is_file($fresh), 'uploaded dumps nobody imported are cleaned up after a day');

// --- Backups --------------------------------------------------------------------------------
$partial = backup_store() . '/.shop-20260101-000000.tar.gz.tmp';
$enc = backup_store() . '/.offsite-0123456789ab.enc';
$real = backup_store() . '/shop-20260101-000000.tar.gz';
foreach ([$partial, $enc, $real] as $file) { file_put_contents($file, 'x'); touch($file, time() - 90000); }
$check(backup_prune_partials() === 2 && is_file($real), 'only half-written archives are pruned');
unlink($real);
backup_schedule_save(['enabled' => true, 'hour' => 0, 'frequency' => 'daily']);
$saved = backup_schedule(); $saved['last_run'] = 0; write_json_file(backup_schedule_file(), $saved);
$started = scheduler_start_backups(time());
$check(($started['ran'] ?? '') !== false && $calls('scheduler-backups') === 1, 'due backups run in the helper\'s own unit, not as a child systemd would kill');

// --- DNS and mail -----------------------------------------------------------------------------
write_json_file(DATA_DIR . '/mail.json', ['domains' => ['shop.example.com' => []], 'hostname' => 'mail.example.com']);
$first = mail_dns_publish('shop.example.com');
$second = mail_dns_publish('shop.example.com');
$check(!empty($first['ok']) && !empty($second['ok']), 'mail DNS records can be published again');
$check(count(array_filter(dns_zone_records('shop.example.com'), static fn($r) => $r['type'] === 'SRV')) === 4, 'republishing does not multiply the SRV records');
mail_set_fields(['webmail' => ['kind' => 'roundcube'], 'roundcube' => null]);
$check(mail_state()['hostname'] === 'mail.example.com' && mail_state()['webmail']['kind'] === 'roundcube', 'updating one mail field keeps the others');
write_json_file(DATA_DIR . '/mail.json', ['domains' => ['shop.example.com' => []], 'accounts' => [['email' => 'a@shop.example.com', 'hash' => 'h',
    'autoreply' => ['enabled' => true, 'subject' => 's', 'body' => 'b', 'days' => 2, 'until' => '2999-12-31']]]]);
mail_apply();
$check(str_ends_with(base64_decode($lastArgs()[3]), "\t2\t2999-12-31"), 'the autoresponder end date reaches the mail server');
$log = "source=test\n== log ==\n";
for ($i = 0; $i < 60; $i++) { $log .= date('Y-m-d\TH:i:s', time() - 6000 + $i * 60) . " mx postfix/smtp[1]: ABCDEF$i: to=<u$i@x.test>, status=bounced (no such user)\n"; }
$reply('mail-stats', $log);
$stats = mail_stats(2);
$check($stats['totals']['bounced'] === 60 && count($stats['recent']) === 40 && $stats['recent'][0]['address'] === 'u59@x.test',
    'recent mail problems are the newest ones, newest first');

// --- Certificates and PHP -------------------------------------------------------------------------
$check(php_support_status('8.4', strtotime('2026-12-01'))['key'] === 'active' && php_support_status('8.4', strtotime('2027-01-05'))['key'] === 'security'
    && php_support_status('8.2', strtotime('2027-01-05'))['key'] === 'eol' && php_support_status('7.4')['key'] === 'eol', 'PHP support status follows the calendar');
if (has_cmd('dpkg-query')) {
    $check(packages_installed(['dpkg', 'surely-not-a-package']) === ['dpkg' => true, 'surely-not-a-package' => false], 'package state comes from one query');
}

// --- History ----------------------------------------------------------------------------------------
$check(history_record(true, ['cpu' => 1.0]) && !history_record(false, ['cpu' => 2.0]) && count(history_load()) === 1, 'polls between samples do not add rows');
$check(!str_contains((string) file_get_contents(history_file()), "\n    "), 'resource history is stored compactly');

echo $failed ? "$failed regression check(s) failed\n" : "regression checks passed\n";
exit($failed ? 1 : 0);
