<?php
/**
 * Websites module — manages Nginx virtual hosts via the privileged helper.
 * Nginx is the source of truth; data/sites.json tracks panel-side metadata
 * for listing. All shell tokens are escapeshellarg()'d and inputs are
 * validated with strict regexes before any helper_cmd() call.
 */

/** Is the privileged helper (which performs nginx/certbot work) installed? */
function sites_available(): bool
{
    return helper_available();
}

/** Path to the panel-side sites record. */
function sites_file(): string
{
    return DATA_DIR . '/sites.json';
}

/** Load the tracked sites (always an array). */
function sites_stored(): array
{
    $file = sites_file();
    if (!is_file($file)) {
        return [];
    }
    $j = json_decode((string) file_get_contents($file), true);
    return is_array($j) ? $j : [];
}

/** Read existing Nebula-style Nginx vhosts from the privileged helper. */
function sites_discover(): array
{
    if (!helper_available()) { return []; }
    // One request asks several times; remember the answer briefly. helper_run()
    // drops it as soon as this process changes anything.
    $known = $GLOBALS['__nebula_sites_discovered'] ?? null;
    if (is_array($known) && microtime(true) - $known['at'] < 5) { return $known['sites']; }
    [$code, $output] = helper_cmd('site-list', 30);
    if ($code !== 0) { return []; }
    $found = [];
    foreach (preg_split('/\r?\n/', trim($output)) as $line) {
        if ($line === '') { continue; }
        [$id, $domain, $docroot, $php, $ssl] = array_pad(explode("\t", $line, 5), 5, '');
        if (!preg_match('/^[a-f0-9]{32}$/', $id) || !sv_domain_ok($domain) || !sv_managed_path_ok($docroot, $id)) { continue; }
        $found[] = [
            'id' => $id,
            'domain' => $domain,
            'docroot' => $docroot,
            'php' => php_valid_version_for_site($php) ? $php : '',
            'ssl' => $ssl === 'yes',
            'server' => 'nginx',
            'created' => null,
            'discovered' => true,
        ];
    }
    $GLOBALS['__nebula_sites_discovered'] = ['at' => microtime(true), 'sites' => $found];
    return $found;
}

function php_valid_version_for_site(string $version): bool
{
    return $version === '' || (bool) preg_match('/^[0-9]+\.[0-9]+$/', $version);
}

/** Load tracked sites and reconcile any surviving Nginx vhosts. */
function sites_list(): array
{
    $stored = sites_stored();
    $byDomain = [];
    foreach ($stored as $site) {
        if (!empty($site['domain'])) { $byDomain[(string) $site['domain']] = $site; }
    }
    $changed = false;
    foreach (sites_discover() as $site) {
        $domain = (string) $site['domain'];
        if (!isset($byDomain[$domain])) {
            $byDomain[$domain] = $site;
            $changed = true;
        } else {
            // Nginx is authoritative for runtime fields after manual changes.
            foreach (['id', 'docroot', 'php', 'ssl', 'server'] as $field) {
                if (($byDomain[$domain][$field] ?? null) !== $site[$field]) {
                    $byDomain[$domain][$field] = $site[$field];
                    $changed = true;
                }
            }
        }
    }
    $sites = array_values($byDomain);
    if ($changed) {
        // Re-read under the lock so a concurrent change is merged, not lost.
        with_sites_lock(static function () use ($sites): void {
            $current = [];
            foreach (sites_stored() as $site) { $current[(string) ($site['domain'] ?? '')] = $site; }
            foreach ($sites as $site) { $current[(string) $site['domain']] = array_merge($current[(string) $site['domain']] ?? [], $site); }
            sites_save(array_values(array_filter($current, static fn($site) => !empty($site['domain']))));
        });
    }
    return $sites;
}

/** Enrich tracked sites with their underlying web service and disk usage. */
function sites_with_runtime(): array
{
    $sites = sites_list();
    $serviceCache = [];
    foreach ($sites as &$site) {
        $server = strtolower((string) ($site['server'] ?? 'nginx'));
        if (!in_array($server, ['nginx', 'apache2'], true)) { $server = 'nginx'; }
        if (!isset($serviceCache[$server])) {
            $serviceCache[$server] = service_status($server);
        }
        $site['server'] = $server;
        $site['service'] = $serviceCache[$server];
        $site['disk_used'] = 0;
        $site['file_count'] = 0;
        $docroot = (string) ($site['docroot'] ?? '');
        $id = (string) ($site['id'] ?? '');
        if (sv_managed_path_ok($docroot, $id)) {
            // du + find over a whole site is slow on big sites; ten minutes
            // of staleness is fine for a usage figure.
            $stats = cache_remember('site-stats-' . $id, 600, static function () use ($id): ?array {
                [$c, $o] = helper_cmd('site-stats ' . escapeshellarg($id), 60);
                if ($c !== 0) { return null; }
                [$bytes, $files] = array_pad(explode("\t", trim($o), 2), 2, 0);
                return ['bytes' => max(0, (int) $bytes), 'files' => max(0, (int) $files)];
            });
            if (is_array($stats)) {
                $site['disk_used'] = $stats['bytes'];
                $site['file_count'] = $stats['files'];
            }
            $site['disk_total'] = is_dir($docroot) ? (int) (@disk_total_space($docroot) ?: 0) : 0;
            $site['disk_free'] = is_dir($docroot) ? (int) (@disk_free_space($docroot) ?: 0) : 0;
        }
    }
    unset($site);
    return $sites;
}

/** Persist the tracked sites (atomic JSON, private perms). */
function sites_save(array $s): bool
{
    return write_json_file(sites_file(), array_values($s));
}

/**
 * Run $callback holding the sites lock, so two requests that read, change
 * and save data/sites.json (create, delete, SSL, PHP switch, discovery)
 * cannot overwrite each other's change. Re-entrant within one request.
 */
function with_sites_lock(callable $callback)
{
    return with_file_lock('sites.lock', $callback, ['ok' => false, 'error' => 'Could not lock the website list. Check data/ permissions.']);
}

/** Validate a domain name. */
function sv_domain_ok($d): bool
{
    return domain_name_ok((string) $d);
}

/** Validate a filesystem path (absolute, safe charset, no traversal). */
function sv_path_ok($p): bool
{
    return (bool) preg_match('#^/[A-Za-z0-9._/-]+$#', (string) $p) && strpos((string) $p, '..') === false;
}

function sv_managed_path_ok(string $path, string $id): bool
{
    global $config;
    if (!preg_match('/^[a-f0-9]{32}$/', $id)) { return false; }
    $root = rtrim((string) ($config['sites_root'] ?? '/srv/nebula/sites'), '/');
    return $path === $root . '/' . $id . '/public';
}

/** Installed PHP-FPM versions reported by the helper (e.g. ["8.1","8.2"]). */
function php_versions(): array
{
    [$c, $o] = helper_cmd('php-versions', 20);
    if ($c !== 0) {
        return [];
    }
    return array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $o))));
}

/** Create a new website (docroot + nginx vhost via the helper). */
function site_create(string $domain, string $php): array
{
    return with_sites_lock(static fn() => site_create_locked($domain, $php));
}

function site_create_locked(string $domain, string $php): array
{
    $domain = strtolower(rtrim(trim($domain), '.'));
    if (!sv_domain_ok($domain)) {
        return ['ok' => false, 'error' => 'Invalid domain.'];
    }
    if (!in_array($php, php_versions(), true)) {
        return ['ok' => false, 'error' => 'PHP version not installed.'];
    }
    foreach (sites_list() as $s) {
        if (($s['domain'] ?? '') === $domain) {
            return ['ok' => false, 'error' => 'A site with that domain already exists.'];
        }
    }
    $id = bin2hex(random_bytes(16));
    global $config;
    $docroot = rtrim((string) ($config['sites_root'] ?? '/srv/nebula/sites'), '/') . '/' . $id . '/public';
    [$c, $o] = helper_cmd(
        'site-create ' . escapeshellarg($id) . ' ' . escapeshellarg($domain) . ' ' . escapeshellarg($php)
    );
    if ($c !== 0) {
        return ['ok' => false, 'error' => trim($o) ?: 'site-create failed'];
    }
    // sites_list() may have already rediscovered the vhost the helper just
    // created. Enrich that record instead of adding a duplicate row.
    $sites = sites_list();
    $record = [
        'id' => $id, 'domain' => $domain, 'docroot' => $docroot, 'php' => $php,
        'ssl' => false, 'server' => 'nginx', 'created' => date('c'),
    ];
    $recorded = false;
    foreach ($sites as &$site) {
        if (($site['domain'] ?? '') === $domain) {
            $site = array_merge($site, $record);
            unset($site['discovered']);
            $recorded = true;
            break;
        }
    }
    unset($site);
    if (!$recorded) { $sites[] = $record; }
    if (!sites_save($sites)) {
        // The host mutation succeeded, so make it inactive and recoverable
        // rather than leaving an untracked live vhost.
        helper_cmd('site-delete ' . escapeshellarg($id) . ' ' . escapeshellarg($domain) . ' archive');
        return ['ok' => false, 'error' => 'Website provisioning was rolled back because panel state could not be saved.'];
    }
    audit('site.create', $domain);
    return ['ok' => true];
}

/**
 * Delete a managed website. A final backup (files and linked databases) is
 * taken first, the folder is archived (restorable until trash retention
 * runs out), and everything else that belonged to the site is cleaned up:
 * certificate, DNS zone, database links, backup schedule entry, Git state.
 * $dropDatabases also drops the linked databases (they are in the backup).
 */
function site_delete(string $domain, bool $dropDatabases = false, ?callable $onOutput = null): array
{
    return with_sites_lock(static fn() => site_delete_locked($domain, $dropDatabases, $onOutput));
}

function site_delete_locked(string $domain, bool $dropDatabases, ?callable $onOutput): array
{
    $domain = strtolower(rtrim(trim($domain), '.'));
    if (!sv_domain_ok($domain)) {
        return ['ok' => false, 'error' => 'Invalid domain.'];
    }
    $sites = sites_list();
    $id = '';
    foreach ($sites as $s) {
        if (($s['domain'] ?? '') === $domain) {
            $id = (string) ($s['id'] ?? '');
            break;
        }
    }
    if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
        return ['ok' => false, 'error' => 'This legacy site has no immutable ID and cannot be deleted by the panel. Migrate it first.'];
    }
    $step = static function (string $text) use ($onOutput): void { if ($onOutput) { $onOutput('==> ' . $text . "\n", 'stdout'); } };
    require_once APP_ROOT . '/lib/mod_backups.php';
    require_once APP_ROOT . '/lib/mod_db.php';
    $databases = backup_site_databases($domain);
    $step('Taking a final backup of the website' . ($databases ? ' and its databases' : ''));
    $final = backup_create($id, backup_default_label($domain, 'deleted-'), true, $onOutput, 'pre-delete');
    if (empty($final['ok'])) {
        return ['ok' => false, 'error' => 'The final backup failed, so nothing was deleted: ' . ($final['error'] ?? 'unknown error')];
    }
    // Deletion is deliberately recoverable. The helper owns the archive
    // location, so callers can never turn this into an arbitrary path delete.
    $step('Removing the website configuration and archiving its folder');
    $args = 'site-delete ' . escapeshellarg($id) . ' ' . escapeshellarg($domain) . ' archive';
    [$c, $o] = helper_cmd($args);
    if ($c !== 0) {
        return ['ok' => false, 'error' => trim($o) ?: 'site-delete failed'];
    }
    $sites = array_values(array_filter(sites_stored(), fn($s) => ($s['domain'] ?? '') !== $domain));
    if (!sites_save($sites)) {
        return ['ok' => false, 'error' => 'The site was archived, but panel state could not be updated. Repair data/sites.json before retrying.'];
    }
    $step('Cleaning up the certificate, DNS zone and links');
    helper_cmd('cert-delete ' . escapeshellarg($domain), 120); // no lineage is fine
    cache_forget('ssl-expiry'); cache_forget('cert-list');
    require_once APP_ROOT . '/lib/mod_dns.php';
    dns_forget_zone($domain);
    $dropped = [];
    $dropErrors = [];
    foreach ($dropDatabases ? $databases : [] as $database) {
        $step('Dropping database ' . $database);
        $res = db_drop($database);
        if (!empty($res['ok'])) { $dropped[] = $database; } else { $dropErrors[] = $database . ': ' . ($res['error'] ?? 'failed'); }
    }
    db_links_update(static function (array &$links) use ($databases): void { $links = array_diff_key($links, array_flip($databases)); });
    $schedule = backup_schedule();
    if (in_array($id, (array) $schedule['sites'], true)) {
        $schedule['sites'] = array_values(array_diff((array) $schedule['sites'], [$id]));
        write_json_file(backup_schedule_file(), $schedule);
    }
    audit('site.delete', $domain . ($dropped ? ' + dropped ' . implode(',', $dropped) : '') . ' (backup ' . $final['file'] . ')');
    return ['ok' => true, 'backup' => $final['file'], 'databases' => $databases, 'dropped' => $dropped]
        + ($dropErrors ? ['warning' => 'The website was deleted, but some databases were not: ' . implode('; ', $dropErrors)] : []);
}

/** Issue a Let's Encrypt certificate for a site (certbot --nginx via helper). */
function site_ssl(string $domain, string $email = '', ?callable $onOutput = null): array
{
    return with_sites_lock(static fn() => site_ssl_locked($domain, $email, $onOutput));
}

function site_ssl_locked(string $domain, string $email, ?callable $onOutput): array
{
    $domain = strtolower(rtrim(trim($domain), '.'));
    if (!sv_domain_ok($domain)) {
        return ['ok' => false, 'error' => 'Invalid domain.'];
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Invalid email.'];
    }
    $withWww = false;
    foreach (sites_stored() as $stored) {
        if (($stored['domain'] ?? '') === $domain) { $withWww = !empty(site_settings($stored)['www']); break; }
    }
    $args = 'site-ssl ' . escapeshellarg($domain) . ' ' . escapeshellarg($email) . ($withWww ? ' www' : '');
    [$c, $o] = $onOutput
        ? helper_cmd_stream($args, $onOutput, 300)
        : helper_cmd($args, 300);
    if ($c !== 0) {
        return ['ok' => false, 'error' => trim($o) ?: 'site-ssl failed'];
    }
    $sites = sites_list();
    foreach ($sites as &$s) {
        if (($s['domain'] ?? '') === $domain) {
            $s['ssl'] = true;
            break;
        }
    }
    unset($s);
    if (!sites_save($sites)) {
        return ['ok' => false, 'error' => 'TLS was issued, but panel state could not be updated.'];
    }
    audit('site.ssl', $domain);
    cache_forget('ssl-expiry'); cache_forget('cert-list');
    return ['ok' => true];
}

/** Switch an existing managed Nginx website to another installed PHP-FPM version. */
function site_set_php(string $domain, string $version): array
{
    return with_sites_lock(static fn() => site_set_php_locked($domain, $version));
}

function site_set_php_locked(string $domain, string $version): array
{
    $domain = strtolower(rtrim(trim($domain), '.'));
    if (!sv_domain_ok($domain)) { return ['ok' => false, 'error' => 'Invalid domain.']; }
    if (!in_array($version, php_versions(), true)) { return ['ok' => false, 'error' => 'PHP version is not installed.']; }
    $found = false;
    $id = '';
    foreach (sites_list() as $site) {
        if (($site['domain'] ?? '') === $domain) { $found = true; $id = (string) ($site['id'] ?? ''); break; }
    }
    if (!$found) { return ['ok' => false, 'error' => 'Website not found.']; }
    if (!preg_match('/^[a-f0-9]{32}$/', $id)) { return ['ok' => false, 'error' => 'Legacy site must be migrated before changing PHP.']; }
    [$code, $output] = helper_cmd('site-php ' . escapeshellarg($id) . ' ' . escapeshellarg($domain) . ' ' . escapeshellarg($version));
    if ($code !== 0) { return ['ok' => false, 'error' => trim($output) ?: 'Could not switch PHP version.']; }
    $sites = sites_list();
    foreach ($sites as &$site) { if (($site['domain'] ?? '') === $domain) { $site['php'] = $version; } }
    unset($site);
    if (!sites_save($sites)) {
        return ['ok' => false, 'error' => 'PHP was switched, but panel state could not be updated.'];
    }
    audit('site.php', $domain . ' -> ' . $version);
    return ['ok' => true];
}

/** Archived (deleted) websites still on disk, newest first. */
function sites_trash_list(): array
{
    if (!helper_available()) { return []; }
    [$code, $out] = helper_cmd('site-trash-list', 120);
    if ($code !== 0) { return []; }
    $rows = [];
    foreach (preg_split('/\r?\n/', trim($out)) as $line) {
        [$name, $domain, $deleted, $bytes] = array_pad(explode("\t", $line, 4), 4, '');
        if (!preg_match('/^[a-f0-9]{32}-[0-9]{8}-[0-9]{6}$/', $name)) { continue; }
        $rows[] = ['name' => $name, 'domain' => $domain, 'deleted_at' => (int) $deleted, 'size' => (int) $bytes];
    }
    usort($rows, static fn($a, $b) => $b['deleted_at'] <=> $a['deleted_at']);
    return $rows;
}

function sites_trash_purge(string $name): array
{
    if (!preg_match('/^[a-f0-9]{32}-[0-9]{8}-[0-9]{6}$/', $name)) {
        return ['ok' => false, 'error' => 'Invalid archive.'];
    }
    [$code, $out] = helper_cmd('site-trash-purge ' . escapeshellarg($name), 600);
    if ($code !== 0) { return ['ok' => false, 'error' => trim($out) ?: 'Could not remove the archived website.']; }
    audit('site.trash.purge', $name);
    return ['ok' => true];
}

/** Per-site settings with their defaults (what a new site's vhost/pool use). */
function site_settings_defaults(): array
{
    return ['www' => false, 'redirect' => 'none', 'memory_limit' => 256, 'upload_mb' => 64,
        'max_execution_time' => 60, 'max_input_vars' => 1000, 'display_errors' => false, 'max_children' => 5];
}

function site_settings(array $site): array
{
    return array_merge(site_settings_defaults(), array_intersect_key((array) ($site['settings'] ?? []), site_settings_defaults()));
}

/** Validate and apply per-site settings (vhost names/redirect, PHP limits, pool size). */
function site_save_settings(string $domain, array $input): array
{
    return with_sites_lock(static function () use ($domain, $input): array {
        $domain = strtolower(rtrim(trim($domain), '.'));
        $sites = sites_list();
        $index = null;
        foreach ($sites as $i => $site) { if (($site['domain'] ?? '') === $domain) { $index = $i; break; } }
        if ($index === null || !preg_match('/^[a-f0-9]{32}$/', (string) ($sites[$index]['id'] ?? ''))) {
            return ['ok' => false, 'error' => 'Website not found.'];
        }
        $current = site_settings($sites[$index]);
        $next = [
            'www' => (bool) ($input['www'] ?? $current['www']),
            'redirect' => (string) ($input['redirect'] ?? $current['redirect']),
            'memory_limit' => (int) ($input['memory_limit'] ?? $current['memory_limit']),
            'upload_mb' => (int) ($input['upload_mb'] ?? $current['upload_mb']),
            'max_execution_time' => (int) ($input['max_execution_time'] ?? $current['max_execution_time']),
            'max_input_vars' => (int) ($input['max_input_vars'] ?? $current['max_input_vars']),
            'display_errors' => (bool) ($input['display_errors'] ?? $current['display_errors']),
            'max_children' => (int) ($input['max_children'] ?? $current['max_children']),
        ];
        if (!in_array($next['redirect'], ['none', 'to-www', 'to-apex'], true)) { return ['ok' => false, 'error' => 'Invalid redirect choice.']; }
        if (!$next['www'] && $next['redirect'] !== 'none') { return ['ok' => false, 'error' => 'Turn on the www name before redirecting to or from it.']; }
        $limits = ['memory_limit' => [32, 16384, 'Memory limit'], 'upload_mb' => [1, 10240, 'Upload size'], 'max_execution_time' => [5, 3600, 'Execution time'],
            'max_input_vars' => [100, 100000, 'Input variables'], 'max_children' => [1, 50, 'PHP workers']];
        foreach ($limits as $key => [$min, $max, $label]) {
            if ($next[$key] < $min || $next[$key] > $max) { return ['ok' => false, 'error' => "$label must be between $min and $max."]; }
        }
        $site = $sites[$index];
        [$code, $out] = helper_cmd('site-settings ' . implode(' ', array_map('escapeshellarg', [
            (string) $site['id'], $domain, $next['www'] ? 'yes' : 'no', $next['redirect'], $next['memory_limit'] . 'M', (string) $next['upload_mb'],
            (string) $next['max_execution_time'], (string) $next['max_input_vars'], $next['display_errors'] ? 'on' : 'off', (string) $next['max_children'],
        ])), 120);
        if ($code !== 0) { return ['ok' => false, 'error' => trim($out) ?: 'Could not apply the settings.']; }
        $sites[$index]['settings'] = $next;
        if (!sites_save($sites)) { return ['ok' => false, 'error' => 'The settings were applied, but panel state could not be saved.']; }
        audit('site.settings', $domain);
        $warning = $next['www'] && !$current['www'] && !empty($site['ssl'])
            ? 'Issue the certificate again (SSL tab) so it also covers www.' . $domain . '.' : null;
        return ['ok' => true, 'settings' => $next] + ($warning ? ['warning' => $warning] : []);
    });
}

function site_find(string $domain): ?array
{
    $domain = strtolower(rtrim(trim($domain), '.'));
    foreach (sites_list() as $site) {
        if (($site['domain'] ?? '') === $domain && preg_match('/^[a-f0-9]{32}$/', (string) ($site['id'] ?? ''))) { return $site; }
    }
    return null;
}

/** The site's own crontab as lines (jobs run as the site's Unix user). */
function site_cron_lines(string $domain): array
{
    $site = site_find($domain);
    if ($site === null) { return ['ok' => false, 'error' => 'Website not found.']; }
    [$code, $out] = helper_cmd('site-cron-get ' . escapeshellarg((string) $site['id']), 30);
    if ($code !== 0) { return ['ok' => false, 'error' => trim($out) ?: 'Could not read the schedule.']; }
    $lines = array_values(array_filter(preg_split('/\r?\n/', rtrim($out)), static fn($l) => $l !== ''));
    $jobs = [];
    foreach ($lines as $i => $line) {
        if ($line[0] === '#' || preg_match('/^[A-Z_]+=/', $line)) { continue; }
        if (preg_match('/^(@\w+)\s+(.+)$/', $line, $m) || preg_match('/^((?:\S+\s+){4}\S+)\s+(.+)$/', $line, $m)) {
            $jobs[] = ['index' => $i, 'schedule' => $m[1], 'command' => $m[2], 'raw' => $line];
        }
    }
    return ['ok' => true, 'lines' => $lines, 'jobs' => $jobs];
}

function site_cron_save_lines(array $site, array $lines): array
{
    $text = $lines ? implode("\n", $lines) . "\n" : '';
    [$code, $out] = helper_cmd('site-cron-put ' . escapeshellarg((string) $site['id']) . ' ' . escapeshellarg(base64_encode($text)), 30);
    return $code === 0 ? ['ok' => true] : ['ok' => false, 'error' => trim($out) ?: 'Could not save the schedule.'];
}

function site_cron_add(string $domain, string $schedule, string $command): array
{
    return with_file_lock('site-cron.lock', static fn() => site_cron_add_locked($domain, $schedule, $command));
}

function site_cron_add_locked(string $domain, string $schedule, string $command): array
{
    require_once APP_ROOT . '/lib/mod_cron.php';
    $site = site_find($domain);
    if ($site === null) { return ['ok' => false, 'error' => 'Website not found.']; }
    $schedule = trim($schedule); $command = trim($command);
    if (($error = cron_validate($schedule, $command)) !== null) { return ['ok' => false, 'error' => $error]; }
    $current = site_cron_lines($domain);
    if (empty($current['ok'])) { return $current; }
    $lines = $current['lines'];
    $lines[] = $schedule . ' ' . $command;
    $res = site_cron_save_lines($site, $lines);
    if (!empty($res['ok'])) { audit('site.cron.add', $domain . ' ' . $schedule); }
    return $res;
}

function site_cron_delete(string $domain, int $index, string $expect): array
{
    return with_file_lock('site-cron.lock', static fn() => site_cron_delete_locked($domain, $index, $expect));
}

function site_cron_delete_locked(string $domain, int $index, string $expect): array
{
    $site = site_find($domain);
    if ($site === null) { return ['ok' => false, 'error' => 'Website not found.']; }
    $current = site_cron_lines($domain);
    if (empty($current['ok'])) { return $current; }
    $lines = $current['lines'];
    if (!isset($lines[$index]) || $lines[$index] !== $expect) {
        return ['ok' => false, 'conflict' => true, 'error' => 'The schedule changed since this page loaded. Refresh and try again.'];
    }
    array_splice($lines, $index, 1);
    $res = site_cron_save_lines($site, $lines);
    if (!empty($res['ok'])) { audit('site.cron.delete', $domain . ' #' . $index); }
    return $res;
}

/** Turn SFTP access (chrooted to the site folder, no shell) on or off. */
function site_sftp(string $domain, bool $enable, string $password = ''): array
{
    return with_sites_lock(static function () use ($domain, $enable, $password): array {
        $site = site_find($domain);
        if ($site === null) { return ['ok' => false, 'error' => 'Website not found.']; }
        if ($enable && (strlen($password) < 12 || strlen($password) > 256 || str_contains($password, ':') || !preg_match('/^[\x20-\x7E]+$/', $password))) {
            return ['ok' => false, 'error' => 'Use a password of at least 12 printable characters, without a colon.'];
        }
        $args = 'site-sftp ' . escapeshellarg((string) $site['id']) . ' ' . ($enable ? 'enable ' . escapeshellarg(base64_encode($password)) : 'disable');
        [$code, $out] = helper_cmd($args, 60);
        if ($code !== 0) { return ['ok' => false, 'error' => trim($out) ?: 'Could not change SFTP access.']; }
        $sites = sites_stored();
        foreach ($sites as &$stored) {
            if (($stored['id'] ?? '') === $site['id']) {
                $stored['sftp'] = $enable ? ['enabled' => true, 'since' => date('c'), 'user' => 'nebula-s-' . substr((string) $site['id'], 0, 12)] : ['enabled' => false];
            }
        }
        unset($stored);
        sites_save($sites);
        audit('site.sftp.' . ($enable ? 'enable' : 'disable'), $domain);
        return ['ok' => true, 'user' => 'nebula-s-' . substr((string) $site['id'], 0, 12)];
    });
}

/**
 * Copy a website to a new domain (staging): same PHP version and limits,
 * the files, and optionally copies of its linked databases (linked to the
 * copy). The copy's configuration still names the original databases until
 * it is edited; the result says which copies were made.
 */
function site_clone(string $sourceDomain, string $newDomain, bool $copyDatabases, ?callable $onOutput = null): array
{
    $step = static function (string $text) use ($onOutput): void { if ($onOutput) { $onOutput('==> ' . $text . "\n", 'stdout'); } };
    $source = site_find($sourceDomain);
    if ($source === null) { return ['ok' => false, 'error' => 'Source website not found.']; }
    $step('Creating ' . $newDomain);
    $created = site_create($newDomain, (string) ($source['php'] ?? ''));
    if (empty($created['ok'])) { return $created; }
    $target = site_find($newDomain);
    if ($target === null) { return ['ok' => false, 'error' => 'The new website was created but could not be found.']; }
    $newDomain = (string) $target['domain']; // the canonical spelling the links and settings use
    [$code, $out] = $onOutput ? helper_cmd_stream('site-clone-files ' . escapeshellarg((string) $source['id']) . ' ' . escapeshellarg((string) $target['id']), $onOutput, 3600)
        : helper_cmd('site-clone-files ' . escapeshellarg((string) $source['id']) . ' ' . escapeshellarg((string) $target['id']), 3600);
    if ($code !== 0) { return ['ok' => false, 'error' => 'The site was created but copying files failed: ' . trim($out)]; }
    $settings = site_settings($source);
    $settings['www'] = false; $settings['redirect'] = 'none';
    site_save_settings($newDomain, $settings);
    $copies = [];
    if ($copyDatabases) {
        require_once APP_ROOT . '/lib/mod_db.php';
        require_once APP_ROOT . '/lib/mod_backups.php';
        $existing = array_column(db_list()['databases'] ?? [], 'name');
        foreach (backup_site_databases((string) $source['domain']) as $database) {
            $base = substr($database, 0, 56) . '_copy';
            $name = $base;
            for ($n = 2; in_array($name, $existing, true); $n++) { $name = $base . $n; }
            $step('Copying database ' . $database . ' to ' . $name);
            [$dc, $do] = db_action('clone', [$database, $name], 3600);
            if ($dc !== 0) { return ['ok' => false, 'error' => 'Files were copied, but copying database ' . $database . ' failed: ' . db_error($do, $dc)]; }
            $linked = db_link_website($name, $newDomain);
            if (empty($linked['ok'])) { $step('Could not link ' . $name . ' to ' . $newDomain . ': ' . ($linked['error'] ?? '')); }
            $existing[] = $name;
            $copies[$database] = $name;
        }
    }
    audit('site.clone', $sourceDomain . ' -> ' . $newDomain . ($copies ? ' (+ ' . implode(',', $copies) . ')' : ''));
    $message = 'Copied to ' . $newDomain . '.';
    if ($copies) {
        $message .= ' Database copies: ' . implode(', ', array_map(static fn($from, $to) => "$from → $to", array_keys($copies), $copies))
            . '. Edit the copy’s configuration (for example wp-config.php) to use them — until then it still talks to the original databases.';
    }
    return ['ok' => true, 'domain' => $newDomain, 'id' => $target['id'], 'databases' => $copies, 'message' => $message];
}
