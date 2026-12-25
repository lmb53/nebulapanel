<?php
/** Lightweight cross-platform checks. Run: php tests/smoke.php */

$appRoot = dirname(__DIR__) . '/panel';
$testDir = sys_get_temp_dir() . '/nebula-smoke-' . bin2hex(random_bytes(6));
$fmTestDir = sys_get_temp_dir() . '/nebula-fm-smoke-' . bin2hex(random_bytes(6));
if (!mkdir($testDir, 0700, true)) {
    fwrite(STDERR, "Could not create test directory\n");
    exit(1);
}

define('APP_ROOT', $appRoot);
define('DATA_DIR', $testDir);
$config = require APP_ROOT . '/config.php';
$config['login_max_attempts'] = 3;
$config['login_window'] = 60;
$config['fm_root'] = $fmTestDir;
$_SERVER['REMOTE_ADDR'] = '198.51.100.250';

require APP_ROOT . '/lib/helpers.php';
require APP_ROOT . '/lib/auth.php';
require APP_ROOT . '/lib/sys.php';
require APP_ROOT . '/lib/mod_updates.php';
require APP_ROOT . '/lib/mod_cron.php';
require APP_ROOT . '/lib/mod_settings.php';
require APP_ROOT . '/lib/modules.php';
require APP_ROOT . '/lib/files.php';

$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) { $failures[] = $message; }
};

$jsonPath = $testDir . '/atomic.json';
$check(write_json_file($jsonPath, ['value' => 1]), 'initial JSON write failed');
$check(write_json_file($jsonPath, ['value' => 2]), 'replacement JSON write failed');
$json = json_decode((string) file_get_contents($jsonPath), true);
$check(($json['value'] ?? null) === 2, 'replacement JSON content was not preserved');

$attempts = [reserve_login_attempt(), reserve_login_attempt(), reserve_login_attempt(), reserve_login_attempt()];
$check($attempts[0] === 0 && $attempts[1] === 0 && $attempts[2] === 0, 'valid login attempts were blocked');
$check($attempts[3] > 0, 'login throttle did not activate');
record_login_attempt(true);
$check(login_retry_after() === 0, 'successful login did not clear the throttle');

mkdir($config['fm_root'], 0700, true);
mkdir($config['fm_root'] . '/site', 0700);
file_put_contents($config['fm_root'] . '/site/index.txt', 'ok');
$check(fm_resolve('site/index.txt') === realpath($config['fm_root'] . '/site/index.txt'), 'valid file-manager path was rejected');
$check(fm_resolve('../outside') === null, 'file-manager traversal was accepted');
$check(is_page_route('dashboard') && !is_page_route('../config'), 'page route whitelist failed');
$modules = nebula_modules();
$check(is_page_route('domains') && is_page_route('dns') && is_page_route('sshkeys') && is_page_route('notifications'), 'mockup-backed module routes are missing');
$check(is_page_route('api') && isset($modules['api']), 'authenticated API-token management page is not routed');
$check(($modules['files'][2] ?? '') === 'Hosting', 'File Manager is not in Hosting');
$check(($modules['backups'][2] ?? '') === 'Tools', 'Backups is not in Tools');
$check(!isset($modules['monitoring']) && !is_page_route('monitoring'), 'removed Monitoring page is still routed');
$check(role_route_allowed('users', 'admin') && !role_route_allowed('users', 'auditor') && role_route_allowed('logs', 'auditor'), 'RBAC route policy failed');
$check(role_can('services.control', 'operator') && !role_can('terminal.execute', 'operator') && !role_can('packages.manage', 'developer'), 'RBAC capabilities are too broad or incomplete');
$check(!role_route_allowed('terminal', 'operator') && !role_route_allowed('docker', 'developer') && !role_route_allowed('files', 'developer'), 'sensitive route policy failed');
$check(isset(panel_roles()['operator']) && isset(panel_roles()['developer']), 'panel roles are missing');
$bootstrapToken = bin2hex(random_bytes(32));
write_json_file(bootstrap_file(), ['hash' => hash('sha256', $bootstrapToken), 'expires_at' => time() + 300]);
$adminCreated = create_admin('smoke-admin', 'correct horse battery staple', $bootstrapToken);
$check(!empty($adminCreated['ok']) && count(panel_users()) === 1, 'initial panel administrator migration failed');
$userCreated = panel_user_create('smoke-operator', 'another correct horse battery staple', 'operator');
$createdUsers = panel_users();
$operatorId = (int) ($createdUsers[1]['id'] ?? 0);
$check(!empty($userCreated['ok']) && count($createdUsers) === 2 && $operatorId > 0, 'panel user creation failed');
$_SESSION['uid'] = 1; $_SESSION['username'] = 'smoke-admin'; $_SESSION['role'] = 'admin';
$check(!empty(panel_user_update($operatorId, 'auditor', true)['ok']), 'panel role update failed');
$check(empty(panel_user_update($operatorId, 'developer', true)['ok']), 'the not-yet-implemented developer role can still be assigned');
$check(!empty(panel_user_delete($operatorId)['ok']) && count(panel_users()) === 1, 'panel user deletion failed');
$oldVersion = (int) (panel_users()[0]['session_version'] ?? 0);
$passwordChange = change_admin_password('correct horse battery staple', 'replacement correct horse battery staple');
$changedAdmin = panel_users()[0] ?? [];
$check(!empty($passwordChange['ok']) && password_verify('replacement correct horse battery staple', (string) ($changedAdmin['hash'] ?? '')), 'panel-account password change failed');
$check(!password_verify('correct horse battery staple', (string) ($changedAdmin['hash'] ?? '')) && (int) ($changedAdmin['session_version'] ?? 0) === $oldVersion + 1, 'password change did not revoke older sessions');
$check(is_file(APP_ROOT . '/api/provision.php'), 'provisioning API endpoint is missing');
$check(is_file(APP_ROOT . '/api/ssl.php'), 'SSL API endpoint is missing');
$check(is_file(APP_ROOT . '/api/php.php'), 'PHP API endpoint is missing');
$check(is_file(APP_ROOT . '/api/file-state.php') && is_file(APP_ROOT . '/api/file-compress.php'), 'extended File Manager endpoints are missing');
$check(!is_file(APP_ROOT . '/api/file-owner.php'), 'arbitrary File Manager ownership changes are still exposed');
$check(is_file(APP_ROOT . '/api/file-tree.php') && is_file(APP_ROOT . '/api/dns.php') && is_file(APP_ROOT . '/api/users.php'), 'tree, DNS, or panel-user API endpoint is missing');
$sessionApiCommand = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/session-api.php');
[$sessionApiCode, $sessionApiOutput, $sessionApiError] = run_cmd($sessionApiCommand, 30);
$sessionApiResult = json_decode($sessionApiOutput, true);
$check(
    $sessionApiCode === 0
        && is_array($sessionApiResult)
        && !empty($sessionApiResult['ok'])
        && array_key_exists('mem', $sessionApiResult)
        && array_key_exists('disk', $sessionApiResult),
    'normal browser-session API routing failed (code=' . $sessionApiCode
        . ', output=' . json_encode($sessionApiOutput)
        . ', error=' . json_encode($sessionApiError) . ')'
);

// Email module: registration, RBAC and the mail helpers.
$check(is_page_route('mail') && ($modules['mail'][2] ?? '') === 'Hosting', 'Email module is not registered under Hosting');
$check(is_file(APP_ROOT . '/api/mail.php') && is_file(APP_ROOT . '/lib/mod_mail.php') && is_file(APP_ROOT . '/views/mail.php'), 'Email module files are missing');
$check(!role_can('mail.manage', 'operator') && !role_route_allowed('mail', 'operator') && !role_route_allowed('mail', 'auditor') && !role_route_allowed('mail', 'developer'), 'Email RBAC policy failed');
require APP_ROOT . '/lib/mod_mail.php';
$check(mail_valid_email('user@example.com') && !mail_valid_email('nope') && !mail_valid_email('user@localhost'), 'mail address validation failed');
$badMailHost = mail_setup('ubuntu');
$badCertEmail = mail_setup('mail.example.com', 'not-an-email');
$check(empty($badMailHost['ok']) && stripos((string) ($badMailHost['error'] ?? ''), 'hostname') !== false,
    'mail setup accepted a non-public hostname');
$check(empty($badCertEmail['ok']) && stripos((string) ($badCertEmail['error'] ?? ''), 'email') !== false,
    'mail setup accepted an invalid certificate email');
$mailHash = mail_hash_password('a decent mailbox password');
$check(strpos($mailHash, '{SHA512-CRYPT}$6$') === 0 && crypt('a decent mailbox password', substr($mailHash, 14)) === substr($mailHash, 14), 'mail password hashing failed');
require APP_ROOT . '/lib/mod_dns.php';
$longTxt = 'v=DKIM1; k=rsa; p=' . str_repeat('A', 400);
$quoted = dns_txt_quote($longTxt);
$check(substr_count($quoted, '"') === 4 && dns_txt_quote('short') === '"short"', 'long TXT records are not split into 255-byte chunks');
$check(human_bytes(1048576) === '1 MB', 'byte formatting failed');
$check(fm_link_path($config['fm_root'] . '/site') === 'site', 'absolute file-manager link conversion failed');
$pinResult = fm_toggle_pin('site');
$check(!empty($pinResult['ok']) && count(fm_state_entries('pinned')) === 1, 'folder pinning failed');
fm_record_recent('site/index.txt');
$check(count(fm_state_entries('recent')) === 1, 'recent-file tracking failed');
$_SESSION['uid'] = 2;
$check(fm_state_entries('pinned') === [] && fm_state_entries('recent') === [], 'File Manager state leaked between panel users');
$_SESSION['uid'] = 1;
$originalHash = hash_file('sha256', $config['fm_root'] . '/site/index.txt');
file_put_contents($config['fm_root'] . '/site/index.txt', 'changed elsewhere');
$conflict = fm_save('site/index.txt', 'editor draft', $originalHash);
$check(!empty($conflict['conflict']) && file_get_contents($config['fm_root'] . '/site/index.txt') === 'changed elsewhere', 'stale editor save overwrote a changed file');
$currentHash = hash_file('sha256', $config['fm_root'] . '/site/index.txt');
$saved = fm_save('site/index.txt', 'saved safely', $currentHash);
$check(!empty($saved['ok']) && file_get_contents($config['fm_root'] . '/site/index.txt') === 'saved safely', 'conflict-aware file save failed');
mkdir($config['fm_root'] . '/site/private', 0700);
$config['fm_denied_paths'] = [$config['fm_root'] . '/site/private'];
$check(fm_resolve('site/private') === null && count(fm_list($config['fm_root'] . '/site')['dirs']) === 0, 'denied File Manager path was visible');

$chunks = '';
$streamCmd = escapeshellarg(PHP_BINARY) . ' --version';
[$streamCode, $streamOut] = run_cmd_stream($streamCmd, static function (string $chunk) use (&$chunks): void { $chunks .= $chunk; });
$check(
    $streamCode === 0 && strpos($streamOut, 'PHP') !== false && strpos($chunks, 'PHP') !== false,
    'streaming command runner failed (code=' . $streamCode . ', out=' . json_encode($streamOut) . ', chunks=' . json_encode($chunks) . ')'
);

$check(empty(upd_install_package('../bad')['ok']), 'unsafe package name was accepted');
$disabledCron = cron_parse_job_line('15 3 * * 1 /usr/bin/example', 4, false);
$check(($disabledCron['enabled'] ?? true) === false && ($disabledCron['schedule'] ?? '') === '15 3 * * 1', 'disabled cron job parsing failed');

// Fail2Ban module: files, RBAC routing and input validation.
require APP_ROOT . '/lib/mod_fail2ban.php';
$check(is_file(APP_ROOT . '/api/fail2ban.php'), 'Fail2Ban API endpoint is missing');
$check(api_route_owner('fail2ban') === 'firewall' && !role_route_allowed('firewall', 'operator') && !role_route_allowed('firewall', 'developer'), 'Fail2Ban API is not scoped to the admin-only firewall module');
$check(empty(f2b_action('unban', 'sshd', 'not-an-ip')['ok']) && empty(f2b_action('unban', 'bad jail', '198.51.100.7')['ok']), 'Fail2Ban ban/unban input validation failed');
$check(empty(f2b_action('drop', 'sshd', '198.51.100.7')['ok']), 'an unknown Fail2Ban action was accepted');

// Docker Compose: availability is reported with a reason the UI can act on.
require APP_ROOT . '/lib/mod_compose.php';
$composeAvail = compose_availability();
$check(array_key_exists('available', $composeAvail) && array_key_exists('installable', $composeAvail) && array_key_exists('reason', $composeAvail), 'compose availability does not report why Compose is missing');
$check($composeAvail['available'] || $composeAvail['reason'] !== '', 'unavailable Compose reported no reason');
$storeApp = compose_catalog_list()[0] ?? [];
$check(!empty($storeApp['logo']) && strpos($storeApp['logo'], 'logos/') !== false, 'App Store entries carry no official logo');
foreach (compose_catalog() as $storeKey => $storeEntry) {
    $check(!empty($storeEntry['logo']) && is_file(APP_ROOT . '/assets/' . $storeEntry['logo']), 'App Store logo file is missing for ' . $storeKey);
    $check(strpos((string) ($storeEntry['compose'] ?? ''), ':latest') === false, 'App Store still deploys a mutable latest image for ' . $storeKey);
    $check(strpos((string) ($storeEntry['compose'] ?? ''), '/etc/') === false, 'App Store still deploys a host bind mount for ' . $storeKey);
}

// Every icon named in a template must be in the shipped Lucide subset.
$subset = (string) @file_get_contents(APP_ROOT . '/assets/vendor/lucide-subset.js');
$missingIcons = [];
foreach (array_merge(glob(APP_ROOT . '/views/*.php') ?: [], [APP_ROOT . '/lib/modules.php', APP_ROOT . '/assets/app.js']) as $iconFile) {
    preg_match_all('/data-lucide="([a-z0-9-]+)"/', (string) file_get_contents($iconFile), $iconNames);
    foreach ($iconNames[1] as $iconName) {
        if (!str_contains($subset, '"' . $iconName . '":')) { $missingIcons[$iconName] = true; }
    }
}
$check(!$missingIcons, 'icons missing from lucide-subset.js (run node tools/build-icons.js): ' . implode(', ', array_keys($missingIcons)));
$helperSource = (string) file_get_contents(APP_ROOT . '/bin/nebula-helper');
$check(strpos($helperSource, "!= *\$'\\0'*") === false
    && strpos($helperSource, 'decode_payload_file "$ENCODED" "$PAYLOAD"') !== false,
    'binary payload validation can still reject every broker/SQL request');
$check(strpos($helperSource, '  db-query)') === false && strpos($helperSource, 'mysql --binary-mode') !== false,
    'raw SQL still reaches a root mysql client, or client commands are not disabled');
$check(strpos($helperSource, 'u:www-data:rX') !== false,
    'new website document roots do not grant Nginx read access');
$check(strpos($helperSource, 'server_name $DOMAIN;') !== false, 'site vhost still adds an implicit hostname');
$check(strpos($helperSource, '[[ "$WITH_WWW" == www ]] && NAMES+=(-d "www.$DOMAIN")') !== false, 'SSL issuance requests www without the site opting in');
$check(strpos($helperSource, "tr -dc 'a-zA-Z0-9' </dev/urandom | head") === false, 'phpMyAdmin secret generation still has the pipefail/SIGPIPE bug');
$check(strpos($helperSource, 'FM_ROOT_FILE=/etc/nebula-panel/fm-root') !== false, 'privileged File Manager confinement is missing');
$check(strpos($helperSource, 'PANEL_ROOT_FILE=/etc/nebula-panel/panel-root') !== false && strpos($helperSource, 'panel-update)') !== false, 'confined privileged panel updater is missing');
$check(strpos($helperSource, 'install -m 0755 -o root -g root "$SOURCE/bin/nebula-helper" /usr/local/bin/nebula-helper') !== false, 'panel-update does not refresh the privileged helper from the staged release');
$check(strpos($helperSource, 'file-compress)') !== false && strpos($helperSource, 'zip -ryq') !== false, 'privileged zip compression is missing or follows symlinks');
$check(strpos($helperSource, 'systemd-run --quiet') !== false, 'PHP-FPM reload is not deferred');
$check(strpos($helperSource, 'systemctl reload "php${VER}-fpm"') === false, 'a website action can still reload its serving PHP-FPM process inline');
$check(strpos($helperSource, 'site-list)') !== false && strpos($helperSource, 'site-php)') !== false, 'website recovery or PHP reassignment helper is missing');
$check(strpos($helperSource, 'php-extension)') !== false && strpos($helperSource, 'php-ini-replace)') !== false, 'expanded PHP management helper actions are missing');
$check(strpos($helperSource, 'pma-signon)') !== false && strpos($helperSource, "SignonSession") !== false, 'phpMyAdmin signed signon support is missing');
$check(strpos($helperSource, 'roundcube-install)') !== false && strpos($helperSource, 'webmail-remove)') !== false, 'Roundcube installer or generic webmail remover is missing');
$check(strpos($helperSource, 'site-cron-put)') !== false && strpos($helperSource, 'crontab -u "$SITE_USER" "$TMP"') !== false, 'per-site crontabs do not run as the site user');
$check(strpos($helperSource, 'ChrootDirectory %h') !== false && strpos($helperSource, 'ForceCommand internal-sftp') !== false, 'website SFTP is not chrooted to SFTP only');
// Root must never create, chown, chmod or ACL a path inside a tenant's tree.
$check(strpos($helperSource, 'install -d -m 0700 -o "$SITE_USER" -g "$SITE_USER" "$SITE_BASE/.ssh"') === false
    && strpos($helperSource, 'site_own_dir_check "$SITE_BASE/.ssh"') !== false, 'enabling SFTP lets root follow a site-planted .ssh symlink');
$check(strpos($helperSource, 'rm -f -- "$ARCHIVE/.nebula-site"') !== false && strpos($helperSource, '( set -C; printf') !== false,
    'archiving a deleted site writes its metadata through a site-planted symlink');
$check(preg_match('/^\s*setfacl -R -P -m "u:\$\{PANEL_USER\}:rX,u:www-data:rX" "\$(SITE|DST)_PUBLIC"/m', $helperSource) === 0
    && strpos($helperSource, 'runuser -u "$owner" -- setfacl -R -P') !== false, 'tenant trees are ACL-walked as root');
$check(strpos($helperSource, 'php_admin_value[open_basedir] = $SITE_BASE:/tmp') === false && strpos($helperSource, 'putenv') !== false,
    'site PHP pools share /tmp or allow putenv (LD_PRELOAD escape)');
$check(substr_count($helperSource, 'disable_symlinks if_not_owner') >= 3, 'site, panel or web-app servers follow cross-owner symlinks');
$check(strpos($helperSource, '"$SOURCE/bin/nebula-helper" /usr/local/bin/nebula-helper') !== false
    && strpos($helperSource, 'data/_update/"*') === false, 'self-update installs a helper staged by the panel');
$check(strpos($helperSource, 'DPkg::Post-Invoke') !== false && strpos($helperSource, 'webapps-refresh') !== false, 'web-app copies do not follow package security updates');
$check(strpos($helperSource, 'runuser -u "$SRC_USER" -- tar -C "$SRC_PUBLIC" --one-file-system') !== false
    && strpos($helperSource, 'runuser -u "$DST_USER" -- tar -C "$DST_PUBLIC" --no-same-owner') !== false
    && strpos($helperSource, 'rsync -a --delete --one-file-system --no-specials --no-devices "$SRC_PUBLIC/"') === false,
    'site cloning must read and write as the two site users, never walk tenant trees as root');
require_once APP_ROOT . '/lib/mod_sites.php';
$check(empty(site_cron_add('missing.example', '* * * * *', 'echo hi')['ok']) && empty(site_sftp('missing.example', true, 'short')['ok'])
    && empty(site_clone('missing.example', 'copy.example', false)['ok']), 'site cron/SFTP/clone accept an unknown website');
$check(strpos($helperSource, 'system-backup)') !== false && strpos($helperSource, '--exclude="${PANEL_DATA#/}/backups"') !== false, 'server configuration backup is missing or would include the backup store');
require_once APP_ROOT . '/lib/mod_offsite.php';
$check(empty(offsite_save(['endpoint' => 'http://s3.example.com', 'bucket' => 'b-1'])['ok']) && empty(offsite_save(['endpoint' => 'https://s3.example.com/path'])['ok'])
    && empty(offsite_save(['bucket' => 'Bad_Bucket'])['ok']) && empty(offsite_save(['prefix' => '../x y'])['ok']), 'off-site settings accept unsafe endpoints or names');
$check(empty(offsite_save(['enabled' => true, 'endpoint' => 'https://s3.example.com', 'bucket' => 'nebula'])['ok']), 'off-site copies can be enabled without credentials');
$check(empty(offsite_test()['ok']) && empty(offsite_fetch('../../etc-20260101-000000.tar.gz')['ok']), 'off-site operations run unconfigured or with unsafe names');
$check(empty(backup_restore('system-20260101-000000.tar.gz', true, [])['ok']), 'a server configuration backup can be restored into a website');
@unlink(offsite_file());
$check(strpos($helperSource, 'auto-updates)') !== false && strpos($helperSource, 'APT::Periodic::Unattended-Upgrade "1"') !== false, 'automatic security updates are missing');
$check(str_contains((string) file_get_contents(APP_ROOT . '/lib/mod_updates.php'), '--force-confold') && str_contains($helperSource, 'Dpkg::Options::=--force-confold'), 'package upgrades can stop at a configuration-file prompt');
$check(empty(upd_upgrade(null, 'dist-upgrade; id')['ok']) && empty(upd_auto_set(true, '25:00')['ok']), 'upgrade mode or reboot time is not validated');
$check(strpos($helperSource, 'snappymail-install)') === false, 'SnappyMail installer is still present (Roundcube is the only supported webmail)');
$check(strpos($helperSource, 'compose-install)') !== false, 'Docker Compose installer helper action is missing');
$check(strpos($helperSource, 'docker-query)') !== false && strpos($helperSource, 'compose-run)') !== false,
    'typed Docker/Compose helper actions are missing');
$check(strpos($helperSource, 'docker(-compose|[[:space:]]+compose)?') === false,
    'the generic root Docker command broker is still enabled');
$check(strpos($helperSource, 'f2b-status)') !== false && strpos($helperSource, 'f2b-unban|f2b-ban)') !== false, 'Fail2Ban helper actions are missing');
$check(strpos($helperSource, 'mail-stats)') !== false, 'mail statistics helper action is missing');
$check(strpos($helperSource, 'HOSTFQDN="${1:-}"') !== false
    && strpos($helperSource, 'certbot "${CERTBOT_ARGS[@]}"') !== false
    && strpos($helperSource, 'useradd --system -g vmail') !== false,
    'mail setup does not preflight an explicit hostname/certificate or create a portable system user');
$check(strpos($helperSource, 'read -r email hash quota || [[ -n "$email" ]]') !== false && strpos($helperSource, 'read -r d || [[ -n "$d" ]]') !== false, 'mail-apply drops the final line without a trailing newline (single-mailbox login bug)');
$check(function_exists('mail_webmail_install') && function_exists('mail_webmail_remove') && function_exists('mail_webmail_installed'), 'webmail functions are missing');
$snappy = mail_webmail_install('snappymail');
$check(empty($snappy['ok']) && stripos((string) ($snappy['error'] ?? ''), 'roundcube') !== false, 'SnappyMail is still installable');
// Mail statistics: syslog timestamps carry no year, so a "future" stamp is last year's.
$check(mail_log_time('Jan 02 03:04:05 host postfix/smtp[1]: x') !== null, 'syslog mail-log timestamps are not parsed');
$check(mail_log_time('not a log line') === null, 'a non-log line was parsed as a timestamp');
$check(mail_log_time(date('M d H:i:s', strtotime('+40 days')) . ' host postfix/smtp[1]: x') < time(), 'a year-less future timestamp was not rolled back a year');
$check(mail_log_reason('Jul 01 00:00:00 h postfix/smtp[1]: A1: to=<a@b>, status=bounced (host said: 550 no such user)') === 'host said: 550 no such user', 'the SMTP reason was not extracted from a status line');
$pmaSource = (string) file_get_contents(APP_ROOT . '/lib/mod_pma.php');
$check(strpos($pmaSource, "session_name('NebulaPmaSignon')") === false && strpos($pmaSource, 'pma_write_ticket(') !== false,
    'phpMyAdmin sign-on must hand over a single-use ticket, never touch a PHP session from the panel pool');
$check(strpos($helperSource, "session_name('NebulaPmaSignon')") !== false && strpos($helperSource, '@unlink($path);') !== false,
    'phpMyAdmin sign-on script must start its own session and consume the ticket');
$check(strpos($pmaSource, "\$state['accounts'][\$key] = \$account") === false, 'phpMyAdmin passwords are still persisted outside short-lived launches');
$check(strpos($helperSource, 'cert-upload)') !== false && strpos($helperSource, 'openssl x509') !== false, 'custom certificate installation is missing');
$check(strpos($helperSource, 'dns-zone-put)') !== false && strpos($helperSource, 'named-checkzone') !== false, 'authoritative DNS helper support is missing');
$check(!is_page_route('file-view'), 'obsolete file viewer route is still enabled');
$installerSource = (string) file_get_contents(dirname(__DIR__) . '/install.sh');
$check(strpos($installerSource, 'api/file-owner.php') === false
    && strpos($installerSource, 'api/file-chmod.php') !== false,
    'installer release validation still requires the removed ownership endpoint');

// The installer aborts on any file it lists but cannot find, so a manifest that
// drifts ahead of the tree bricks every install ("Deployed source is
// incomplete"). Both installer manifests are checked against the real tree here
// rather than by naming individual files, so deletions cannot outrun them.
$installerList = static function (string $source, string $marker): array {
    if (!preg_match('/for ' . preg_quote($marker, '/') . ' in (.*?);\s*do/s', $source, $m)) {
        return [];
    }
    $names = preg_split('/\s+/', trim(str_replace('\\', ' ', $m[1])));
    return array_values(array_filter((array) $names, static fn($n) => $n !== ''));
};

$requiredFiles = $installerList($installerSource, '_required');
$check($requiredFiles !== [], 'installer release manifest could not be parsed');
foreach ($requiredFiles as $required) {
    $check(is_file(APP_ROOT . '/' . $required),
        "installer requires $required but it is missing from the panel source");
}

$installerViews = $installerList($installerSource, 'v');
$check($installerViews !== [], 'installer view integrity list could not be parsed');
foreach ($installerViews as $view) {
    $check(is_file(APP_ROOT . "/views/$view.php"),
        "installer expects views/$view.php but it is missing from the panel source");
}
// Every routed page must also be covered, or the check silently passes on a
// release that is missing a view the panel will try to render.
foreach (array_merge(array_keys(nebula_modules()), nebula_extra_routes()) as $route) {
    $check(in_array($route, $installerViews, true),
        "installer view integrity check does not cover the routed page '$route'");
}
$check(strpos($installerSource, 'repair_legacy_modsecurity_loader') !== false
    && strpos($helperSource, 'repair_legacy_modsecurity_loader') !== false,
    'updates and later package installs do not repair the legacy broken ModSecurity loader');
$check(strpos($installerSource, 'Reusing active panel prefix') !== false && strpos($installerSource, 'Migrated runtime state') !== false, 'reinstall state preservation is missing');
$check(strpos($installerSource, 'bind9 bind9-utils') === false
    && strpos($installerSource, 'ufw allow 53/udp') === false
    && strpos($helperSource, 'install -y bind9 bind9-utils') !== false
    && strpos($helperSource, 'ufw allow 53/udp') !== false,
    'authoritative DNS is not installed/opened lazily on first use');
$check(strpos($installerSource, 'chown -R root:root "$DEST"') !== false && strpos($installerSource, 'chown -R "$PANEL_USER:$PANEL_USER" "$DEST/data"') !== false, 'panel code/data ownership separation is missing');
$check(strpos($installerSource, 'sudo_line tar') === false, 'broad root tar permission is still installed');
$check(strpos($installerSource, 'nebula-panel-selfsigned.crt') !== false
    && strpos($installerSource, "listen 443 ssl'\"\$H2_LISTEN\"") !== false
    && strpos($installerSource, 'CERT_NAMES+=("IP:${SERVER_IP}")') !== false
    && strpos($installerSource, 'subjectAltName=${CERT_SAN}') !== false,
    'self-signed HTTPS provisioning (IP and DOMAIN) is missing');
$check(strpos($installerSource, 'request_terminate_timeout = 930s') !== false
    && strpos($installerSource, 'fastcgi_read_timeout 930s;') !== false
    && strpos($installerSource, 'env[PATH] = /usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin') !== false,
    'long operations or command discovery are not configured for the dedicated panel FPM pool');
$websitesSource = (string) file_get_contents(APP_ROOT . '/views/websites.php');
$check(strpos($websitesSource, 'id="wsRoot"') === false
    && strpos($websitesSource, '<label class="field-label">Document root</label>') === false,
    'the website creation form still exposes the automatically allocated document root');
$check(strpos($websitesSource, '<?= e($docroot) ?>') === false,
    'the website list still renders its internal document-root identifier');
$check(strpos($websitesSource, "runTask({ title: 'Issuing certificate for '") !== false
    && strpos($websitesSource, "endpoint: 'sites', body: { action: 'ssl'") !== false,
    'website SSL issuance has no streamed progress dialog');
$dashboardSource = (string) file_get_contents(APP_ROOT . '/views/dashboard.php');
$check(strpos($dashboardSource, '$initialMem = mem_info();') !== false
    && strpos($dashboardSource, '$initialDisk = disk_info') !== false,
    'dashboard resource cards have no server-rendered fallback');
$indexSource = (string) file_get_contents(APP_ROOT . '/index.php');
$check(strpos($indexSource, 'catch (Throwable $error)') !== false
    && strpos($indexSource, "stream_json_event(['type' => 'result'") !== false,
    'API failures are not converted to structured JSON/stream results');
$uploadSource = (string) file_get_contents(APP_ROOT . '/views/files.php');
$check(strpos($uploadSource, 'Replace it with the uploaded file?') !== false, 'upload overwrite confirmation is missing');
$check(strpos($uploadSource, 'fm-tree-section-title">Pinned') === false && strpos($uploadSource, 'No subfolders') === false, 'File Manager tree still includes removed sidebar placeholders');
$check(strpos($uploadSource, 'fmPropsBackdrop') !== false && strpos($uploadSource, "closest('[data-fm-details]')") !== false, 'File Manager details drawer trigger or dismiss layer is missing');
$editorSource = (string) file_get_contents(APP_ROOT . '/views/file-edit.php');
$check(strpos($editorSource, 'nebula-editor-drafts-v2') !== false && strpos($editorSource, "execCommand('findNext')") !== false, 'persistent editor drafts or find navigation is missing');
$cronSource = (string) file_get_contents(APP_ROOT . '/views/cron.php');
$check(strpos($cronSource, 'data-cron-toggle') !== false && strpos($cronSource, 'data-cron-part') !== false, 'cron toggle or visual schedule controls are missing');
$layoutSource = (string) file_get_contents(APP_ROOT . '/views/layout.php');
$bootstrapSource = (string) file_get_contents(APP_ROOT . '/lib/bootstrap.php');
$check(strpos($layoutSource, "in_array(\$active, ['dashboard', 'mail'], true)") !== false && strpos($layoutSource, 'vendor/chart-4.4.9.umd.min.js') !== false, 'Chart.js is not scoped to the pages that draw charts');
$check(strpos((string) file_get_contents(APP_ROOT . '/lib/bootstrap.php'), "font-src 'self'") !== false && is_file(APP_ROOT . '/assets/vendor/fonts/instrument-sans-latin.woff2'), 'theme fonts must be vendored locally for the font-src CSP');
$check(strpos($layoutSource, 'cdn.jsdelivr.net') === false && strpos($layoutSource, 'fonts.googleapis.com') === false, 'layout still requires third-party browser assets');
$check(strpos($bootstrapSource, "frame-ancestors 'none'") !== false && strpos($bootstrapSource, "script-src 'self' 'nonce-") !== false, 'restrictive CSP is missing');
$check(is_file(APP_ROOT . '/assets/vendor/lucide-1.8.0.min.js') && is_file(APP_ROOT . '/assets/vendor/codemirror-5.65.16.min.js'), 'local browser dependencies are missing');
$check(strpos($layoutSource, 'theme_boot_script()') !== false
    && strpos($layoutSource, 'theme_boot_script()') < strpos($layoutSource, "asset('style.css')"),
    'the theme boot script must run before the stylesheet to avoid a dark flash');
foreach (['login', 'setup', 'setup-wizard'] as $standalone) {
    $check(strpos((string) file_get_contents(APP_ROOT . "/views/$standalone.php"), 'theme_boot_script()') !== false,
        "views/$standalone.php does not apply the stored theme before paint");
}

require_once APP_ROOT . '/lib/mod_docker.php';
$parsedPorts = dk_parse_ports('0.0.0.0:8080->80/tcp, :::8080->80/tcp, 9000/tcp');
$check(count($parsedPorts) === 2, 'dual-stack port mappings should collapse to one entry');
$check($parsedPorts[0]['host'] === '8080' && $parsedPorts[0]['container'] === '80/tcp' && $parsedPorts[0]['published'],
    'published container ports are not parsed as host -> container');
$check($parsedPorts[1]['host'] === '' && !$parsedPorts[1]['published'], 'exposed-only ports should not be marked published');
$check(dk_parse_ports('') === [], 'a container with no ports should parse to an empty list');

$appsSource = (string) file_get_contents(APP_ROOT . '/lib/mod_apps.php');
foreach (['apache', 'mariadb', 'certbot', 'git', 'modsecurity'] as $logo) {
    $check(is_file(APP_ROOT . "/assets/logos/$logo.svg"), "assets/logos/$logo.svg is missing");
}
$check(strpos($appsSource, "'logo' => 'logos/apache.svg'") !== false, 'the app catalog does not use official brand logos');
$check(strpos($appsSource, "'helper' => 'modsec'") !== false, 'ModSecurity is missing from the app catalog');
$helperSource = (string) file_get_contents(dirname(APP_ROOT) . '/panel/bin/nebula-helper');
foreach (['modsec-status', 'modsec-install', 'modsec-uninstall', 'modsec-mode', 'modsec-log'] as $cmd) {
    $check(strpos($helperSource, "\n  $cmd)") !== false || strpos($helperSource, "$cmd)") !== false,
        "nebula-helper is missing the $cmd command");
}
$check(strpos($helperSource, 'Include $CRS_RULES/*.conf') !== false
    && strpos($helperSource, 'echo "Include /usr/share/modsecurity-crs/owasp-crs.load"') === false
    && strpos($helperSource, '$MODSEC_ENABLE.nebula-bak') !== false,
    'ModSecurity still uses the Apache CRS loader or lacks rollback protection');
$check(is_file(APP_ROOT . '/api/modsecurity.php') && strpos((string) file_get_contents(APP_ROOT . '/lib/auth.php'), "'modsecurity'=>'firewall'") !== false,
    'the ModSecurity API is not mapped to the firewall route');

$updaterSource = (string) file_get_contents(APP_ROOT . '/lib/mod_selfupdate.php');
$check(strpos($updaterSource, "preg_match('/^[a-f0-9]{40}$/") !== false && strpos($updaterSource, 'panel-update') !== false, 'self-update is not pinned and delegated to the confined helper');
$check(strpos($updaterSource, 'git ls-remote') !== false, 'self-update does not resolve the configured Git ref directly');

@unlink($config['fm_root'] . '/site/index.txt');
@rmdir($config['fm_root'] . '/site/private');
@rmdir($config['fm_root'] . '/site');
@rmdir($config['fm_root']);
@unlink($jsonPath);
@unlink(login_attempts_file());
@unlink(admin_file());
@unlink(bootstrap_file());
@unlink(panel_users_file());
@unlink(DATA_DIR . '/panel-users.lock');

// ---------------------------------------------------------------------------
// Post-action refresh: a page whose widgets are drawn by independent view
// scripts must refresh all of them after a mutation. Docker draws containers in
// one block and compose stacks in another, so an App Store install used to
// leave the new container invisible until a manual page reload.
// ---------------------------------------------------------------------------
$appJs = (string) file_get_contents(APP_ROOT . '/assets/app.js');
$check(strpos($appJs, 'registerRefresh') !== false && strpos($appJs, 'refreshAll') !== false,
    'the shared refresh bus is missing from app.js');
$dockerView = (string) file_get_contents(APP_ROOT . '/views/docker.php');
$check(substr_count($dockerView, 'window.Nebula.registerRefresh') >= 2,
    'the Docker page does not register both of its independent loaders with the refresh bus');
$check(preg_match('/action:\s*\'install\'[^;]*?window\.Nebula\.refreshAll/s', $dockerView) === 1
    || strpos($dockerView, "if(r.ok){window.Nebula.refreshAll(1500);") !== false,
    'an App Store install still refreshes only the compose widgets, so new containers stay hidden');
$check(strpos($dockerView, 'toast(r.ok?ok:(r.error||\'Compose action failed\'),r.ok?\'success\':\'error\');loadCompose();}') === false,
    'a streamed compose lifecycle action still refreshes only its own block');
// Install Apps is server-rendered, so installed badges, the PHP version list
// and the sidebar only change on reload.
$appsView = (string) file_get_contents(APP_ROOT . '/views/apps.php');
$check(strpos($appsView, 'reloadWithLog') !== false && strpos($appsView, 'location.reload') !== false,
    'installing a package leaves the Install Apps page showing pre-install state');
$check(strpos($appsView, 'sessionStorage') !== false,
    'the refresh after an install discards the command output');

// ---------------------------------------------------------------------------
// App Store stacks bind to loopback, so a reverse proxy is the supported way to
// reach one. The UI must say so rather than implying host:port works.
// ---------------------------------------------------------------------------
require_once APP_ROOT . '/lib/mod_compose.php';
$check(function_exists('compose_stack_ports') && function_exists('compose_proxy_create')
    && function_exists('compose_proxy_remove'), 'reverse-proxy support is missing from the compose module');
$check(strpos($dockerView, 'proxy-create') !== false && strpos($dockerView, 'Publish on a hostname') !== false,
    'the Stacks tab offers no way to publish a loopback-bound stack');
$check(stripos($dockerView, 'will not respond') !== false,
    'the install drawer still implies the published host port is reachable');
$helperSourceProxy = $helperSource;
$check(strpos($helperSourceProxy, 'proxy-create)') !== false && strpos($helperSourceProxy, 'proxy_pass http://127.0.0.1:') !== false,
    'the helper cannot create a reverse-proxy vhost');
$check(strpos($helperSourceProxy, 'proxy_set_header Upgrade') !== false && strpos($helperSourceProxy, 'connection_upgrade') !== false,
    'proxied apps that need websockets (Uptime Kuma, code-server, n8n) would break');
// Proxy targets are constrained to ports the stack actually publishes.
$check(empty(compose_proxy_create('app.example.com', 'no-such-stack', 8080)['ok']),
    'a proxy can be created for a stack that does not exist');
$check(empty(compose_proxy_create('not a hostname', 'whatever', 8080)['ok']),
    'a proxy accepts an invalid hostname');

// Auto-publishing: a stack's ports become proxy vhosts on deploy, and stop
// being them when the stack no longer publishes them (or is removed).
$check(function_exists('compose_autoproxy') && function_exists('compose_http_ports')
    && function_exists('compose_proxy_domain'), 'automatic stack publishing is missing');
$stackDir = DATA_DIR . '/stacks/smoke-gitea';
@mkdir($stackDir, 0700, true);
file_put_contents($stackDir . '/docker-compose.yml',
    "services:\n  gitea:\n    image: gitea/gitea:1.22.6\n    ports:\n      - \"127.0.0.1:3000:3000\"\n      - \"127.0.0.1:2222:22\"\n");
$check(compose_stack_ports('smoke-gitea') === [2222, 3000], 'loopback port parsing failed');
// An HTTP vhost in front of Gitea's SSH port would be broken, so it is skipped
// and the bare hostname goes to the web port rather than the numerically lowest.
$check(compose_http_ports('smoke-gitea') === [3000], 'auto-publishing would proxy a non-HTTP port');
$check(compose_set_proxy_domain('')['ok'] && compose_proxy_domain() === '',
    'clearing the auto-publish domain failed');
$check(empty(compose_set_proxy_domain('not a domain')['ok']),
    'the auto-publish base domain accepts an invalid value');
$check(compose_autoproxy('smoke-gitea') === ['created' => [], 'removed' => [], 'errors' => []],
    'stacks are auto-published even with auto-publishing disabled');
$check(!empty(compose_set_proxy_domain('apps.example.test')['ok']), 'saving the auto-publish domain failed');
$check(compose_proxy_hostname('smoke-gitea', 3000, true) === 'smoke-gitea.apps.example.test'
    && compose_proxy_hostname('smoke-gitea', 2222, false) === 'smoke-gitea-2222.apps.example.test'
    && compose_proxy_hostname('my_stack', 80, true) === 'my-stack.apps.example.test',
    'auto-published hostname derivation is wrong (underscores are illegal in hostnames)');
// Ports that vanish from the compose file must not leave a vhost behind.
write_json_file(compose_proxy_file(), [
    'stale.apps.example.test' => ['stack' => 'smoke-gitea', 'port' => 9999, 'created' => date('c')],
], 0600);
$stale = compose_stale_proxies('smoke-gitea');
$check(count($stale) === 1 && $stale[0]['domain'] === 'stale.apps.example.test',
    'a proxy for a port the stack no longer publishes is not detected as stale');
// Removal needs the privileged helper; without it the vhost record is kept and
// the failure reported rather than silently dropped.
$pruned = compose_autoproxy('smoke-gitea');
$check($pruned['errors'] !== [] || $pruned['removed'] === ['stale.apps.example.test'],
    'a stale proxy is neither removed nor reported');
compose_set_proxy_domain('');
@unlink(compose_proxy_file());
@unlink(compose_settings_file());
@unlink($stackDir . '/docker-compose.yml');
@rmdir($stackDir);
@rmdir(DATA_DIR . '/stacks');
$composeApi = (string) file_get_contents(APP_ROOT . '/api/compose.php');
$check(strpos($composeApi, 'compose_report_autoproxy') !== false
    && strpos($composeApi, "case 'proxy-domain':") !== false,
    'the compose API does not auto-publish stacks after a deploy');
$check(preg_match('/\$action === \'up\' && !empty\(\$res\[\'ok\'\]\)/', $composeApi) === 1,
    'deploying a stack does not reconcile its proxies');
$check(strpos($dockerView, 'dkProxyDomain') !== false && stripos($dockerView, 'Auto-publish under') !== false,
    'there is no UI to set the auto-publish base domain');

// ---------------------------------------------------------------------------
// Databases: the page needs a reachable *server*, not just the mysql client.
// ---------------------------------------------------------------------------
require_once APP_ROOT . '/lib/mod_db.php';
$check(function_exists('db_server_status') && function_exists('db_error'),
    'database server diagnosis is missing');
$dbStatus = db_server_status();
$check(in_array($dbStatus['state'], ['ready', 'stopped', 'absent', 'no-client'], true)
    && array_key_exists('message', $dbStatus) && array_key_exists('ready', $dbStatus),
    'db_server_status did not return a usable state');
$check($dbStatus['ready'] === true || trim((string) $dbStatus['message']) !== '',
    'an unavailable database server produced no explanation');
// The raw client error names a socket path and no remedy; the panel must not show it bare.
$socketError = "ERROR 2002 (HY000): Can't connect to local MySQL server through socket '/var/run/mysqld/mysqld.sock' (2)";
$translated = db_error($socketError, 1);
$check($translated !== $socketError && stripos($translated, 'mysqld.sock') === false,
    'the raw MySQL socket error is still surfaced to the user verbatim');
$check(stripos($translated, 'install') !== false || stripos($translated, 'start') !== false
    || stripos($translated, 'running') !== false,
    'the translated database connection error suggests no action');
$dbView = (string) file_get_contents(APP_ROOT . '/views/databases.php');
$check(strpos($dbView, 'db_server_status()') !== false && strpos($dbView, 'db_available()') === false,
    'the Databases page still gates on the client binary instead of the server');

// ---------------------------------------------------------------------------
// Webmail needs the hostname the mail stack was set up with — Postfix's
// myhostname is the *system* hostname when Postfix arrived as a dependency,
// which sends the certificate lookup to a name that never had one issued.
// ---------------------------------------------------------------------------
$check(function_exists('mail_hostname'), 'the configured mail hostname is not recorded');
$mailSource = (string) file_get_contents(APP_ROOT . '/lib/mod_mail.php');
$check(strpos($mailSource, "mail_set_fields(['hostname' => \$hostname])") !== false,
    'mail setup does not persist the hostname it issued the certificate for');
$check(preg_match('/webmail.*install.*escapeshellarg\(\$hostname\)/s', $mailSource) === 1,
    'the webmail installer is not told which hostname to trust');
$noHost = mail_webmail_install('roundcube');
$check(empty($noHost['ok']) && stripos((string) ($noHost['error'] ?? ''), 'mail') !== false,
    'webmail installs before the mail stack owns a hostname');
$check(strpos($helperSource, 'mail_cert_dir()') !== false,
    'the helper cannot resolve a certbot lineage directory');
$check(preg_match('/roundcube-install\)(.*?)\n  # roundcube-remove/s', $helperSource, $rcBlock) === 1
    && strpos($rcBlock[1], '/etc/letsencrypt/live/${HOSTFQDN}/fullchain.pem') === false
    && strpos($rcBlock[1], 'mail_cert_dir') !== false,
    'the webmail installer still assumes the bare certbot lineage path');
$check(preg_match('/roundcube-install\)(.*?)\n  # roundcube-remove/s', $helperSource, $rcMsg) === 1
    && stripos($rcMsg[1], 'Set up mail') !== false,
    'the missing-certificate error does not tell the user how to fix it');

// ---------------------------------------------------------------------------
// UI audit regressions.
// ---------------------------------------------------------------------------
// A File Manager delete must be handled once: app.js used to bind a second
// confirm + request to the same button with contradictory wording.
$check(strpos($appJs, "[data-fm-delete]") === false, 'app.js still binds the File Manager delete button a second time');
$check(substr_count((string) file_get_contents(APP_ROOT . '/views/files.php'), "querySelectorAll('[data-fm-delete]')") === 1,
    'the File Manager delete button is not bound exactly once');
// Native browser dialogs were replaced by the in-app modal everywhere.
foreach (glob(APP_ROOT . '/views/*.php') as $viewFile) {
    $viewSource = (string) file_get_contents($viewFile);
    $check(preg_match('/(?<![.\w])(confirm|prompt|alert)\(/', $viewSource) === 0,
        basename($viewFile) . ' still uses a native confirm()/prompt()/alert() dialog');
}
// Recoverable trash: move, list, restore, purge.
$trashRoot = $config['fm_root'];
@mkdir($trashRoot, 0700, true);
@mkdir($trashRoot . '/trash-case', 0700);
file_put_contents($trashRoot . '/trash-case/note.txt', 'keep me');
$moved = fm_trash_move((string) realpath($trashRoot . '/trash-case/note.txt'));
$check(!empty($moved['ok']) && !file_exists($trashRoot . '/trash-case/note.txt'), 'moving a file to the trash failed');
$listed = fm_trash_list();
$check(count($listed) === 1 && $listed[0]['rel'] === 'trash-case/note.txt', 'the trash does not list the deleted item with its original path');
$restored = fm_trash_restore((string) ($listed[0]['id'] ?? ''));
$check(!empty($restored['ok']) && (string) @file_get_contents($trashRoot . '/trash-case/note.txt') === 'keep me', 'restoring from the trash failed');
$check(fm_trash_list() === [], 'a restored item is still listed in the trash');
fm_trash_move((string) realpath($trashRoot . '/trash-case/note.txt'));
$check(!empty(fm_trash_empty()['ok']) && fm_trash_list() === [], 'emptying the trash failed');
$check(fm_trash_restore('../../etc') === ['ok' => false, 'error' => 'That item is no longer in the trash.'], 'trash ids are not validated');
@rmdir($trashRoot . '/trash-case');
@rmdir(DATA_DIR . '/trash/files');
@rmdir(DATA_DIR . '/trash');
// Natural file ordering (file2 before file10).
@mkdir($trashRoot . '/order', 0700);
foreach (['file10.log', 'file2.log', 'file1.log'] as $orderName) { touch($trashRoot . '/order/' . $orderName); }
$ordered = array_column(fm_list((string) realpath($trashRoot . '/order'))['files'], 'name');
$check($ordered === ['file1.log', 'file2.log', 'file10.log'], 'File Manager listing is not in natural order');
foreach (['file10.log', 'file2.log', 'file1.log'] as $orderName) { @unlink($trashRoot . '/order/' . $orderName); }
@rmdir($trashRoot . '/order');
// Navigation registry: H1/nav parity, parents for sub-pages, Panel Updates merged into Updates.
$check(nav_active_route('service') === 'services' && nav_active_route('file-edit') === 'files' && nav_active_route('selfupdate') === 'updates',
    'sub-pages do not highlight their parent navigation item');
$check(!isset($modules['selfupdate']) && is_page_route('selfupdate') && is_page_route('account'), 'Updates/account routing is wrong');
$check(($modules['firewall'][1] ?? '') === 'Security', 'the Security nav label does not match its page title');
$check(role_route_allowed('account', 'auditor') && role_route_allowed('account', 'operator'), 'non-admin roles cannot reach their own account page');
// Service display names and PHP version defaults.
$check(service_display_name('mariadb') === 'MariaDB' && service_display_name('php8.3-fpm') === 'PHP 8.3-FPM' && service_display_name('ufw') === 'UFW',
    'service display names are not formatted');
require_once APP_ROOT . '/lib/mod_apps.php';
$check(php_latest_version() === '8.5', 'the latest supported PHP version is not 8.5');
$check(strpos($installerSource, 'PANEL_PHP="${PANEL_PHP:-8.5}"') !== false, 'the installer does not default the panel to PHP 8.5');

// Browsers compile pattern="" with the RegExp `v` flag, which rejects an
// unescaped "-" at the edge of a character class and unescaped ( ) [ { } / |
// inside one. An invalid pattern silently disables that field's validation.
$badPatterns = [];
foreach (glob(APP_ROOT . '/views/*.php') ?: [] as $viewFile) {
    preg_match_all('/\bpattern="([^"]*)"/', (string) file_get_contents($viewFile), $found);
    foreach ($found[1] as $pattern) {
        preg_match_all('/(?<!\\\\)\[((?:\\\\.|[^\]\\\\])*)\]/', $pattern, $classes);
        foreach ($classes[1] as $class) {
            $body = ltrim($class, '^');
            if (preg_match('/^-|(?<!\\\\)-$|(?<!\\\\)[(){}\[\/|]/', $body)) {
                $badPatterns[] = basename($viewFile) . ': ' . $pattern;
            }
        }
    }
}
$check(!$badPatterns, 'pattern attributes the browser rejects under the v flag: ' . implode('; ', $badPatterns));

// ---- Two-factor: RFC 6238 SHA-1 vectors (6-digit truncation) -------------
require_once APP_ROOT . '/lib/mod_mfa.php';
require_once APP_ROOT . '/lib/qrcode.php';
$rfcSecret = mfa_base32_encode('12345678901234567890');
$check($rfcSecret === 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 'base32 encoding does not match RFC 4648');
$check(mfa_base32_decode($rfcSecret) === '12345678901234567890', 'base32 decoding does not round-trip');
foreach ([59 => '287082', 1111111109 => '081804', 1234567890 => '005924', 2000000000 => '279037'] as $time => $expected) {
    $check(mfa_code($rfcSecret, intdiv($time, 30)) === $expected, "TOTP code at $time is not $expected");
}
$check(mfa_verify_code($rfcSecret, '287082', 0, 59) === 1, 'a valid TOTP code was rejected');
$check(mfa_verify_code($rfcSecret, '287082', 1, 59) === null, 'a replayed TOTP code was accepted');
$check(mfa_verify_code($rfcSecret, '28708', 0, 59) === null && mfa_verify_code($rfcSecret, 'abcdef', 0, 59) === null, 'malformed TOTP codes were accepted');
[$plainCodes, $hashCodes] = mfa_new_recovery_codes();
$check(count(array_unique($plainCodes)) === 10 && preg_match('/^[a-z2-7]{4}-[a-z2-7]{4}-[a-z2-7]{3}$/', $plainCodes[0]) === 1, 'recovery codes have the wrong shape');
$user = ['mfa' => ['secret' => $rfcSecret, 'enabled_at' => 'x', 'last_step' => 0, 'recovery' => $hashCodes]];
$check(mfa_check_and_consume($user, strtoupper($plainCodes[3])) === 'recovery' && count($user['mfa']['recovery']) === 9, 'a recovery code was not consumed');
$check(mfa_check_and_consume($user, $plainCodes[3]) === null, 'a consumed recovery code was accepted again');
$check(count(NebulaQr::matrix('A')) === 21 && count(NebulaQr::matrix(str_repeat('x', 131))) === 49, 'QR versions are not chosen by capacity');

// ---- Backup schedule maths and retention ----------------------------------
require_once APP_ROOT . '/lib/mod_backups.php';
$now = mktime(15, 30, 0, 11, 4, 2026); // Wednesday
$daily = ['enabled' => true, 'frequency' => 'daily', 'hour' => 2, 'weekday' => 0, 'last_run' => 0];
$check(backup_schedule_last_slot($daily, $now) === mktime(2, 0, 0, 11, 4, 2026), 'daily slot is not today at 02:00');
$check(backup_schedule_next($daily, $now) === mktime(2, 0, 0, 11, 5, 2026), 'next daily run is not tomorrow at 02:00');
$check(backup_schedule_due($daily, $now) && !backup_schedule_due(['last_run' => $now] + $daily, $now), 'daily due-ness is wrong');
$late = ['hour' => 23] + $daily;
$check(backup_schedule_last_slot($late, $now) === mktime(23, 0, 0, 11, 3, 2026), 'a later hour today should fall back to yesterday');
$weekly = ['frequency' => 'weekly', 'weekday' => 1] + $daily;
$check(backup_schedule_last_slot($weekly, $now) === mktime(2, 0, 0, 11, 2, 2026), 'weekly slot is not the previous Monday');
$check(!backup_schedule_due(['enabled' => false] + $daily, $now), 'a disabled schedule must never be due');
mkdir(DATA_DIR . '/backups', 0700, true);
$site = str_repeat('b', 32);
foreach ([1, 2, 3, 4] as $n) {
    $file = 'auto-site-2026110' . $n . '-020000.tar.gz';
    file_put_contents(DATA_DIR . '/backups/' . $file, 'x');
    touch(DATA_DIR . '/backups/' . $file, $now - (10 - $n) * 86400);
    write_json_file(DATA_DIR . '/backups/' . $file . '.manifest.json', ['site_id' => $site, 'kind' => 'scheduled', 'scheduled' => true]);
}
file_put_contents(DATA_DIR . '/backups/manual-20261001-020000.tar.gz', 'x');
touch(DATA_DIR . '/backups/manual-20261001-020000.tar.gz', $now - 40 * 86400);
write_json_file(DATA_DIR . '/backups/manual-20261001-020000.tar.gz.manifest.json', ['site_id' => $site, 'kind' => 'manual']);
$pruned = backup_apply_retention(2);
$remaining = array_column(backup_list(), 'file');
$check(count($pruned) === 2 && in_array('auto-site-20261104-020000.tar.gz', $remaining, true) && !in_array('auto-site-20261101-020000.tar.gz', $remaining, true), 'retention did not keep the newest scheduled backups');
$check(in_array('manual-20261001-020000.tar.gz', $remaining, true), 'retention removed a manual backup');
$check(backup_resolve('../config.php') === null && backup_resolve('x.tar.gz') === null, 'backup path validation is too loose');
foreach (glob(DATA_DIR . '/backups/*') as $f) { @unlink($f); }
@rmdir(DATA_DIR . '/backups');

// ---- Resource history -------------------------------------------------------
require_once APP_ROOT . '/lib/mod_history.php';
$t0 = $now - 3600;
foreach ([0, 300, 600, 900] as $i => $offset) {
    history_record(true, ['cpu' => 10.0 * ($i + 1), 'mem' => 50.0, 'disk' => 70.0, 'load' => 0.5], $t0 + $offset);
}
$check(!history_record(true, ['cpu' => 1, 'mem' => 1, 'disk' => 1, 'load' => 1], $t0 + 930), 'history accepted two samples within a minute');
history_record(true, ['cpu' => 1, 'mem' => 1, 'disk' => 1, 'load' => 1], $now - 9 * 86400);
$series = history_series('6h', $now);
$check(count($series['points']) === 4 && $series['points'][0]['cpu'] === 10.0 && $series['points'][3]['cpu_peak'] === 40.0, 'history series lost or mangled samples');
$check($series['samples'] === 4, 'history kept a sample older than its retention');
$check(count(history_series('7d', $now)['points']) === 1 && history_series('7d', $now)['points'][0]['cpu'] === 25.0, 'hourly buckets do not average their samples');
@unlink(history_file()); @unlink(history_file() . '.lock');

// ---- Alerts: notify on change, not on every check ---------------------------
require_once APP_ROOT . '/lib/mod_alerts.php';
write_json_file(alerts_file(), ['enabled' => true, 'emails' => [], 'webhooks' => [['type' => 'generic', 'url' => 'http://127.0.0.1:9/']],
    'events' => ['resources' => true, 'services' => true, 'backups' => true, 'ssl' => true, 'panel' => true, 'updates' => false], 'remind_hours' => 24, 'notify_resolved' => true, 'delay_minutes' => 0]);
$disk = ['level' => 'warning', 'key' => 'disk', 'title' => 'Disk space running low', 'detail' => '85%'];
$updates = ['level' => 'warning', 'key' => 'updates', 'title' => '25 updates', 'detail' => ''];
$r1 = alerts_evaluate($now, ['items' => [$disk, $updates]]);
$r2 = alerts_evaluate($now + 300, ['items' => [$disk]]);
$r3 = alerts_evaluate($now + 600, ['items' => [['level' => 'critical'] + $disk]]);
$r4 = alerts_evaluate($now + 600 + 25 * 3600, ['items' => [['level' => 'critical'] + $disk]]);
$r5 = alerts_evaluate($now + 700 + 25 * 3600, ['items' => []]);
$check($r1['sent'] === 1, 'a new problem did not alert exactly once (disabled categories must not alert)');
$check($r2['sent'] === 0, 'an unchanged problem alerted again');
$check($r3['sent'] === 1 && $r4['sent'] === 1, 'escalation or the daily reminder did not alert');
$check($r5['sent'] === 1 && $r5['active'] === 0, 'recovery did not alert');
$check(empty($r1['ok']) && str_contains((string) ($r1['error'] ?? ''), 'Generic JSON'), 'a failed webhook delivery is not reported');
@unlink(alerts_state_file());
$cfg = json_decode((string) file_get_contents(alerts_file()), true); $cfg['delay_minutes'] = 10; write_json_file(alerts_file(), $cfg);
$d1 = alerts_evaluate($now, ['items' => [$disk]]);
$d2 = alerts_evaluate($now + 300, ['items' => []]);
$d3 = alerts_evaluate($now + 600, ['items' => [$disk]]);
$d4 = alerts_evaluate($now + 900, ['items' => [$disk]]);
$d5 = alerts_evaluate($now + 1200, ['items' => [$disk]]);
$check($d1['sent'] === 0 && $d2['sent'] === 0 && $d3['sent'] === 0 && $d4['sent'] === 0 && $d5['sent'] === 1, 'a short-lived problem paged, or a persistent one was not reported after the delay');
$check(empty(alerts_save(['enabled' => false, 'smtp' => ['host' => 'smtp.example.com', 'port' => 587, 'security' => 'none', 'username' => 'u', 'password' => 'p', 'from' => 'a@example.com']])['ok']),
    'an SMTP password can be sent to a remote server without TLS');
$check(empty(alerts_save(['enabled' => false, 'smtp' => ['host' => 'smtp.example.com', 'port' => 587, 'security' => 'starttls', 'from' => "a@example.com\r\nBcc: x@evil"]])['ok']), 'SMTP sender header injection is accepted');
$text = alerts_text([['type' => 'problem', 'level' => 'critical', 'title' => 'A', 'detail' => 'x'], ['type' => 'resolved', 'level' => 'ok', 'title' => 'Resolved: B', 'detail' => '']]);
$check($text['level'] === 'critical' && str_contains($text['subject'], '1 problem') && str_contains($text['body'], '[RESOLVED]'), 'alert text summarises the batch wrongly');
foreach ([alerts_file(), alerts_state_file()] as $f) { @unlink($f); }
foreach (glob(DATA_DIR . '/*.lock') ?: [] as $f) { @unlink($f); }
foreach (glob(DATA_DIR . '/.nebula-*') ?: [] as $f) { @unlink($f); }

// ---- Firewall rules and file icons shown in the views ----------------------
require_once APP_ROOT . '/lib/mod_firewall.php';
foreach ([
    '22/tcp                     LIMIT IN    Anywhere' => ['22/tcp', 'limit', 'Limit', 'Anywhere', ''],
    '443/tcp                    ALLOW IN    Anywhere                   # Nebula web' => ['443/tcp', 'allow', 'Allow', 'Anywhere', 'Nebula web'],
    '80/tcp (v6)                ALLOW IN    Anywhere (v6)' => ['80/tcp (v6)', 'allow', 'Allow', 'Anywhere (v6)', ''],
    '25/tcp                     DENY OUT    10.0.0.0/8' => ['25/tcp', 'deny', 'Deny out', '10.0.0.0/8', ''],
    'something unexpected' => ['something unexpected', '', 'Rule', '—', ''],
] as $raw => $expected) {
    $check(array_values(fw_rule_parts($raw)) === $expected, 'the UFW rule was not split into its parts: ' . $raw);
}
$iconSubset = (string) file_get_contents(APP_ROOT . '/assets/vendor/lucide-subset.js');
foreach (['php', 'PNG', 'mp4', 'mp3', 'zip', 'sql', 'env', 'pdf', 'md', 'lock', 'unknown'] as $ext) {
    [$icon, $colour] = fm_icon($ext);
    $check(str_contains($iconSubset, '"' . $icon . '"') && str_starts_with($colour, 'var(--'), "the .$ext file icon ($icon) is not in the bundled icon set");
}

// ---- Background scheduler runs standalone from the CLI ---------------------
$schedDir = sys_get_temp_dir() . '/nebula-sched-' . bin2hex(random_bytes(4));
register_shutdown_function(static function () use ($schedDir, $fmTestDir): void {
    foreach ([$schedDir, $fmTestDir] as $dir) { if (is_dir($dir)) { fm_remove_tree($dir); } }
});
mkdir($schedDir, 0700);
$cmd = 'NEBULA_DATA_DIR=' . escapeshellarg($schedDir) . ' NEBULA_SCHEDULER_ALLOW_ROOT=1 ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(APP_ROOT . '/bin/scheduler.php') . ' --quiet 2>&1';
exec($cmd, $schedOut, $schedCode);
$schedState = json_decode((string) @file_get_contents($schedDir . '/scheduler.json'), true);
$check($schedCode === 0 && is_file($schedDir . '/metrics-history.json') && !empty($schedState['report']['history']['recorded']), 'the scheduler CLI did not run its jobs: ' . implode(' ', $schedOut));
foreach (array_merge(glob($schedDir . '/*') ?: [], glob($schedDir . '/cache/*') ?: []) as $f) { @unlink($f); }
@rmdir($schedDir . '/cache'); @rmdir($schedDir);

@unlink(DATA_DIR . '/setup.lock');
@unlink(fm_state_file());
@unlink(fm_state_file() . '.lock');
@unlink(DATA_DIR . '/audit.log');
@rmdir($testDir);

if ($failures) {
    foreach ($failures as $failure) { fwrite(STDERR, "FAIL: $failure\n"); }
    exit(1);
}

echo "Nebula smoke tests passed.\n";
