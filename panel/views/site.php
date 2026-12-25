<?php
/**
 * One website, everything in one place: overview, domain & DNS, SSL, PHP,
 * databases, files and backups. Each tab reuses the existing module and API,
 * and links to the full page for anything not covered here.
 */
require_once APP_ROOT . '/lib/mod_sites.php';
require_once APP_ROOT . '/lib/mod_backups.php';
require_once APP_ROOT . '/lib/mod_db.php';
require_once APP_ROOT . '/lib/mod_dns.php';
require_once APP_ROOT . '/lib/mod_domains.php';
require_once APP_ROOT . '/lib/mod_ssl.php';
require_once APP_ROOT . '/lib/files.php';

$siteId = (string) ($_GET['id'] ?? '');
$site = preg_match('/^[a-f0-9]{32}$/', $siteId) ? backup_find_site($siteId) : null;
if (!$site):
?>
<div class="page-header"><div><h1 class="page-title">Website not found</h1><p class="page-subtitle">It may have been deleted, or the link is out of date.</p></div></div>
<?= requirement_missing('globe', 'This website does not exist', 'Choose a website from the Websites page.', [['label' => 'All websites', 'href' => url('websites'), 'icon' => 'arrow-left', 'primary' => true]]) ?>
<?php
return;
endif;

$domain = (string) $site['domain'];
$docroot = (string) ($site['docroot'] ?? '');
$ssl = !empty($site['ssl']);
$siteUrl = ($ssl ? 'https://' : 'http://') . $domain;
$helper = helper_available();

// Usage
$diskUsed = 0; $fileCount = 0;
if ($helper && sv_managed_path_ok($docroot, $siteId)) {
    $stats = cache_remember('site-stats-' . $siteId, 600, static function () use ($siteId): ?array {
        [$c, $o] = helper_cmd('site-stats ' . escapeshellarg($siteId), 60);
        if ($c !== 0) { return null; }
        [$bytes, $files] = array_pad(explode("\t", trim($o), 2), 2, 0);
        return ['bytes' => max(0, (int) $bytes), 'files' => max(0, (int) $files)];
    });
    if (is_array($stats)) { $diskUsed = $stats['bytes']; $fileCount = $stats['files']; }
}

// DNS
$records = domain_dns_records($domain);
$serverIps = domain_server_ips();
$pointsHere = domain_points_here($records, $serverIps);
$zone = dns_zones()[$domain] ?? null;
$zoneRecords = is_array($zone) ? array_values((array) ($zone['records'] ?? [])) : [];

// SSL
$cert = null;
if ($helper) {
    $sslList = ssl_list();
    foreach ((array) ($sslList['certs'] ?? []) as $candidate) {
        $names = preg_split('/[\s,]+/', strtolower((string) ($candidate['domains'] ?? $candidate['name'] ?? ''))) ?: [];
        if (in_array($domain, $names, true) || strtolower((string) ($candidate['name'] ?? '')) === $domain) { $cert = $candidate; break; }
    }
}

// PHP
$phpVersions = $helper ? php_versions() : [];

// Databases
$linkedDbs = backup_site_databases($domain);
$dbServer = db_available() ? db_server_status() : ['ready' => false, 'message' => 'No MySQL/MariaDB client is installed.'];
$dbSizes = [];
if ($linkedDbs && $dbServer['ready']) {
    foreach ((array) (db_list()['databases'] ?? []) as $db) { $dbSizes[$db['name']] = (int) $db['size']; }
}

// Files
$filesPath = fm_link_path($docroot);
$listing = $filesPath !== null && is_dir($docroot) ? fm_list($docroot, 40) : null;

// Backups
$siteBackups = backup_list($siteId);
$schedule = backup_schedule();
$scheduled = !empty($schedule['enabled']) && (!$schedule['sites'] || in_array($siteId, $schedule['sites'], true));

// SFTP
$sftp = (array) ($site['sftp'] ?? []);
$sftpOn = !empty($sftp['enabled']);
$sftpUser = 'nebula-s-' . substr($siteId, 0, 12);
$sshPort = 22;
foreach ((array) @file('/etc/ssh/sshd_config', FILE_IGNORE_NEW_LINES) as $line) {
    if (preg_match('/^\s*Port\s+(\d{1,5})\s*$/i', (string) $line, $m)) { $sshPort = (int) $m[1]; break; }
}
$serverHost = preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')) ?: 'this server';

$tab = static fn(string $id, string $icon, string $label, bool $active = false, string $extra = ''): string =>
    '<button class="tab' . ($active ? ' active' : '') . '" type="button" data-tab-target="site-' . $id . '" data-tab-hash="' . $id . '" data-tab-panel-group="#sitePanels"><i data-lucide="' . $icon . '"></i>' . $label . $extra . '</button>';
?>
<div class="page-header">
  <div>
    <div class="breadcrumb"><a href="<?= e(url('websites')) ?>">Websites</a><i data-lucide="chevron-right"></i><span><?= e($domain) ?></span></div>
    <h1 class="page-title"><?= e($domain) ?></h1>
    <p class="page-subtitle flex flex-wrap gap-2" style="margin-top:8px">
      <?php if (!empty($site['php'])): ?><span class="badge badge-slate">PHP <?= e($site['php']) ?></span><?php endif; ?>
      <span class="badge <?= $ssl ? 'badge-emerald' : 'badge-slate' ?>"><span class="bdot"></span><?= $ssl ? 'HTTPS' : 'No SSL' ?></span>
      <?php if ($pointsHere === true): ?><span class="badge badge-emerald">DNS points here</span><?php elseif ($pointsHere === false): ?><span class="badge badge-orange">DNS not pointing here</span><?php endif; ?>
    </p>
  </div>
  <div class="page-actions"><?php if ($helper && role_can('websites.manage')): ?><button class="btn btn-secondary" type="button" id="siteClone"><i data-lucide="copy"></i>Clone…</button><?php endif; ?><a class="btn btn-secondary" href="<?= e($siteUrl) ?>" target="_blank" rel="noopener"><i data-lucide="external-link"></i>Visit site</a></div>
</div>

<div class="tabs page-tabs" id="siteTabs">
  <?= $tab('overview', 'layout-dashboard', 'Overview', true) ?>
  <?= $tab('domain', 'earth', 'Domain &amp; DNS') ?>
  <?= $tab('ssl', 'shield-check', 'SSL', false, $cert && ($cert['days'] ?? 99) <= 21 ? ' <span class="badge badge-orange">' . (int) $cert['days'] . 'd</span>' : '') ?>
  <?= $tab('php', 'code-2', 'PHP') ?>
  <?= $tab('databases', 'database', 'Databases', false, $linkedDbs ? ' <span class="badge badge-slate">' . count($linkedDbs) . '</span>' : '') ?>
  <?= $tab('files', 'folder-tree', 'Files') ?>
  <?= $tab('schedule', 'calendar-clock', 'Scheduled tasks') ?>
  <?= $tab('backups', 'archive-restore', 'Backups', false, $siteBackups ? ' <span class="badge badge-slate">' . count($siteBackups) . '</span>' : '') ?>
</div>

<div id="sitePanels">
  <!-- Overview -->
  <section data-tab-panel id="site-overview">
    <div class="grid grid-4" style="margin-bottom:16px">
      <div class="stat-card"><div class="stat-val text"><?= e(human_bytes($diskUsed)) ?></div><div class="stat-label"><?= number_format($fileCount) ?> files in public/</div></div>
      <div class="stat-card"><div class="stat-val text"><?= $cert ? e(($cert['valid'] ?? true) ? (($cert['days'] ?? '?') . ' days') : 'Expired') : ($ssl ? 'HTTPS' : 'None') ?></div><div class="stat-label"><?= $cert ? 'Certificate validity left' : 'SSL certificate' ?></div></div>
      <div class="stat-card"><div class="stat-val text"><?= count($linkedDbs) ?></div><div class="stat-label">Linked database<?= count($linkedDbs) === 1 ? '' : 's' ?></div></div>
      <div class="stat-card"><div class="stat-val text"><?= $siteBackups ? e(fmt_datetime($siteBackups[0]['mtime'], false)) : 'Never' ?></div><div class="stat-label">Last backup<?= $scheduled ? ' · scheduled ' . e($schedule['frequency']) : '' ?></div></div>
    </div>
    <div class="card">
      <div class="card-header"><h3>Details</h3></div>
      <div class="card-pad kv">
        <div class="fm-prop-row"><span class="k">Domain</span><span class="v"><a href="<?= e($siteUrl) ?>" target="_blank" rel="noopener"><?= e($siteUrl) ?></a></span></div>
        <div class="fm-prop-row"><span class="k">Web server</span><span class="v"><?= e(($site['server'] ?? 'nginx') === 'apache2' ? 'Apache' : 'Nginx') ?> · <?= !empty($site['php']) ? 'PHP ' . e((string) $site['php']) : 'static files only' ?></span></div>
        <?php if (!empty($site['created'])): ?><div class="fm-prop-row"><span class="k">Created</span><span class="v"><?= e(fmt_datetime($site['created'])) ?></span></div><?php endif; ?>
        <details class="site-tech">
          <summary>Technical details</summary>
          <div class="fm-prop-row"><span class="k">Site ID</span><span class="v mono"><?= e($siteId) ?></span></div>
          <div class="fm-prop-row"><span class="k">Document root</span><span class="v mono" style="overflow-wrap:anywhere"><?= e($docroot) ?></span></div>
          <div class="fm-prop-row"><span class="k">PHP-FPM identity</span><span class="v mono">nebula-s-<?= e(substr($siteId, 0, 12)) ?></span></div>
        </details>
        <div class="flex gap-2" style="margin-top:14px;flex-wrap:wrap">
          <?php if ($filesPath !== null): ?><a class="btn btn-secondary btn-sm" href="<?= e(url('files', ['path' => $filesPath])) ?>"><i data-lucide="folder-open"></i>Open files</a><?php endif; ?>
          <a class="btn btn-secondary btn-sm" href="<?= e(url('logs')) ?>"><i data-lucide="scroll-text"></i>Logs</a>
          <button class="btn btn-secondary btn-sm" type="button" data-site-backup><i data-lucide="archive"></i>Back up now</button>
        </div>
      </div>
    </div>
  </section>

  <!-- Domain & DNS -->
  <section data-tab-panel id="site-domain" class="hidden">
    <?php $ss = site_settings($site); ?>
    <div class="card" style="margin-bottom:16px">
      <div class="card-header"><div><h3>Names &amp; redirect</h3><span class="muted">Which host names this site answers to, and which one is canonical</span></div></div>
      <form class="card-pad form-grid" id="siteNamesForm" style="--cols:minmax(0,1fr) minmax(0,1fr) auto" novalidate>
        <label class="modal-option"><input type="checkbox" id="snWww"<?= $ss['www'] ? ' checked' : '' ?>><span>Also serve <span class="mono">www.<?= e($domain) ?></span></span></label>
        <div><label class="field-label" for="snRedirect">Canonical name</label><select class="select" id="snRedirect">
          <option value="none"<?= $ss['redirect'] === 'none' ? ' selected' : '' ?>>No redirect</option>
          <option value="to-apex"<?= $ss['redirect'] === 'to-apex' ? ' selected' : '' ?>>Redirect www → <?= e($domain) ?></option>
          <option value="to-www"<?= $ss['redirect'] === 'to-www' ? ' selected' : '' ?>>Redirect <?= e($domain) ?> → www</option>
        </select></div>
        <button class="btn btn-primary" type="submit"><i data-lucide="save"></i>Save names</button>
      </form>
      <div class="card-pad field-help" style="padding-top:0">The www name needs its own DNS record (a CNAME to <?= e($domain) ?> works). After turning it on, issue the certificate again so HTTPS covers it.</div>
    </div>
    <div class="grid grid-2">
      <div class="card">
        <div class="card-header"><h3>Public DNS</h3><?php if ($pointsHere === true): ?><span class="badge badge-emerald"><span class="bdot"></span>Points to this server</span><?php elseif ($pointsHere === false): ?><span class="badge badge-orange"><span class="bdot"></span>Not pointing here</span><?php endif; ?></div>
        <div class="table-wrap"><table class="data-table"><thead><tr><th>Type</th><th>Value</th></tr></thead><tbody>
          <?php foreach ($records as $record): ?><tr><td><span class="badge badge-slate mono"><?= e((string) ($record['type'] ?? '')) ?></span></td><td class="mono cell-wrap"><?= e(domain_record_value($record)) ?></td></tr><?php endforeach; ?>
          <?php if (!$records): ?><tr class="empty-row"><td colspan="2">No public DNS records found for <?= e($domain) ?>.</td></tr><?php endif; ?>
        </tbody></table></div>
        <?php if ($pointsHere === false && $serverIps): ?><div class="card-pad field-help">Create an <span class="mono">A</span> record for <span class="mono"><?= e($domain) ?></span> pointing to <span class="mono"><?= e(implode(', ', $serverIps)) ?></span> at your DNS provider, or use the panel’s DNS zone.</div><?php endif; ?>
      </div>
      <div class="card">
        <div class="card-header"><h3>Panel DNS zone</h3><a class="btn btn-secondary btn-sm" href="<?= e(url('dns', ['domain' => $domain])) ?>"><?= $zone ? 'Edit records' : 'Open DNS' ?><i data-lucide="arrow-right"></i></a></div>
        <?php if ($zone): ?>
        <div class="table-wrap"><table class="data-table"><thead><tr><th>Name</th><th>Type</th><th>Value</th></tr></thead><tbody>
          <?php foreach (array_slice($zoneRecords, 0, 20) as $record): ?><tr><td class="mono"><?= e((string) ($record['name'] ?? '@')) ?></td><td><span class="badge badge-slate mono"><?= e((string) ($record['type'] ?? '')) ?></span></td><td class="mono cell-wrap"><div class="value-clamp" title="<?= e((string) ($record['value'] ?? '')) ?>"><?= e((string) ($record['value'] ?? '')) ?></div></td></tr><?php endforeach; ?>
          <?php if (!$zoneRecords): ?><tr class="empty-row"><td colspan="3">The zone has no records yet.</td></tr><?php endif; ?>
        </tbody></table></div>
        <?php else: ?>
        <div class="card-pad field-help" style="margin:0">This server is not authoritative for <?= e($domain) ?>. Host its DNS here from the DNS page and delegate to <span class="mono"><?= e(implode(', ', dns_nameservers())) ?></span>, or keep using your current DNS provider.</div>
        <?php endif; ?>
      </div>
    </div>
  </section>

  <!-- SSL -->
  <section data-tab-panel id="site-ssl" class="hidden">
    <div class="card">
      <div class="card-header"><h3>SSL certificate</h3><a class="btn btn-secondary btn-sm" href="<?= e(url('ssl')) ?>">All certificates<i data-lucide="arrow-right"></i></a></div>
      <div class="card-pad kv">
        <?php if (!$helper): ?>
          <?= helper_missing_state('certificates', false) ?>
        <?php elseif ($cert): $days = $cert['days'] ?? null; ?>
          <div class="fm-prop-row"><span class="k">Certificate</span><span class="v mono"><?= e((string) $cert['name']) ?></span></div>
          <div class="fm-prop-row"><span class="k">Covers</span><span class="v mono" style="overflow-wrap:anywhere"><?= e((string) ($cert['domains'] ?? $cert['name'])) ?></span></div>
          <div class="fm-prop-row"><span class="k">Expires</span><span class="v"><?= e(fmt_datetime((string) ($cert['expiry'] ?? ''), false)) ?> <span class="badge <?= !($cert['valid'] ?? true) || ($days !== null && $days <= 7) ? 'badge-red' : ($days !== null && $days <= 21 ? 'badge-orange' : 'badge-emerald') ?>"><?= ($cert['valid'] ?? true) ? e(($days ?? '?') . ' days left') : 'Expired' ?></span></span></div>
          <?php if ($days !== null && $days <= 21): ?><div class="notice notice-warning" style="margin-top:12px"><i data-lucide="triangle-alert"></i><div>Certbot renews certificates 30 days before they expire, so automatic renewal is probably failing. Renew now to see the error.</div></div><?php endif; ?>
          <div style="margin-top:14px"><button class="btn btn-secondary" type="button" data-site-renew="<?= e((string) $cert['name']) ?>"><i data-lucide="refresh-cw"></i>Renew now</button></div>
        <?php else: ?>
          <p class="field-help" style="margin-top:0">No certificate covers <?= e($domain) ?> yet. Let’s Encrypt must be able to reach the domain over HTTP<?= $pointsHere === false ? ' — <strong>its DNS does not point to this server yet</strong>' : '' ?>.</p>
          <form class="form-grid" id="siteSslForm" style="--cols:minmax(0,320px) auto" novalidate>
            <div><label class="field-label" for="siteSslEmail">Expiry notices email <span class="text-tertiary" style="font-weight:400">(optional)</span></label><input class="input" id="siteSslEmail" type="email" autocomplete="email" placeholder="admin@<?= e($domain) ?>"></div>
            <button class="btn btn-primary" type="submit"><i data-lucide="shield-plus"></i>Issue certificate</button>
          </form>
        <?php endif; ?>
      </div>
    </div>
  </section>

  <!-- PHP -->
  <section data-tab-panel id="site-php" class="hidden">
    <div class="card">
      <div class="card-header"><h3>PHP version</h3><a class="btn btn-secondary btn-sm" href="<?= e(url('php')) ?>">PHP settings<i data-lucide="arrow-right"></i></a></div>
      <div class="card-pad">
        <?php if (!$phpVersions): ?>
          <p class="field-help" style="margin:0">No PHP-FPM versions are available. Install one from <a href="<?= e(url('apps')) ?>">Install Apps</a>.</p>
        <?php else: ?>
          <form class="form-grid" id="sitePhpForm" style="--cols:minmax(0,200px) auto" novalidate>
            <div><label class="field-label" for="sitePhp">Runs on</label>
              <select class="select" id="sitePhp"><?php foreach ($phpVersions as $v): ?><option value="<?= e($v) ?>"<?= ($site['php'] ?? '') === $v ? ' selected' : '' ?>>PHP <?= e($v) ?></option><?php endforeach; ?></select>
            </div>
            <button class="btn btn-primary" type="submit" id="sitePhpSave"><i data-lucide="save"></i>Switch version</button>
          </form>
          <div class="field-help" style="margin-top:10px">The site’s private PHP-FPM pool moves to the chosen version; extensions are per version on the PHP page.</div>
        <?php endif; ?>
      </div>
    </div>
    <?php $ss = site_settings($site); ?>
    <div class="card" style="margin-top:16px">
      <div class="card-header"><div><h3>Limits for this website</h3><span class="muted">Only this site’s PHP pool and web server block change</span></div></div>
      <form class="card-pad" id="siteLimitsForm" novalidate>
        <div class="form-grid" style="--cols:repeat(auto-fill,minmax(180px,1fr))">
        <div><label class="field-label" for="slMemory">Memory limit (MB)</label><input class="input mono" id="slMemory" type="number" min="32" max="16384" value="<?= (int) $ss['memory_limit'] ?>"></div>
        <div><label class="field-label" for="slUpload">Largest upload (MB)</label><input class="input mono" id="slUpload" type="number" min="1" max="10240" value="<?= (int) $ss['upload_mb'] ?>"></div>
        <div><label class="field-label" for="slExec">Max execution time (s)</label><input class="input mono" id="slExec" type="number" min="5" max="3600" value="<?= (int) $ss['max_execution_time'] ?>"></div>
        <div><label class="field-label" for="slVars">Max input variables</label><input class="input mono" id="slVars" type="number" min="100" max="100000" value="<?= (int) $ss['max_input_vars'] ?>"></div>
        <div><label class="field-label" for="slChildren">PHP workers</label><input class="input mono" id="slChildren" type="number" min="1" max="50" value="<?= (int) $ss['max_children'] ?>"><div class="field-help">Requests this site can run at once.</div></div>
        <div><label class="field-label" for="slDisplay">Show PHP errors in pages</label><select class="select" id="slDisplay"><option value="0"<?= $ss['display_errors'] ? '' : ' selected' ?>>No (log only)</option><option value="1"<?= $ss['display_errors'] ? ' selected' : '' ?>>Yes (development)</option></select></div>
        </div>
        <div style="margin-top:16px"><button class="btn btn-primary" type="submit" id="slSave"><i data-lucide="save"></i>Apply limits</button></div>
      </form>
    </div>
  </section>

  <!-- Databases -->
  <section data-tab-panel id="site-databases" class="hidden">
    <div class="card">
      <div class="card-header"><h3>Databases</h3><a class="btn btn-secondary btn-sm" href="<?= e(url('databases', ['website' => $domain])) ?>"><i data-lucide="plus"></i>Create or link</a></div>
      <?php if (!$dbServer['ready']): ?><div class="card-pad"><div class="notice notice-info"><i data-lucide="info"></i><div><?= e((string) $dbServer['message']) ?></div></div></div><?php endif; ?>
      <div class="table-wrap"><table class="data-table"><thead><tr><th>Database</th><th class="num">Size</th><th class="actions-col"><span class="sr-only">Actions</span></th></tr></thead><tbody>
        <?php foreach ($linkedDbs as $db): ?><tr><td class="mono"><?= e($db) ?></td><td class="num mono text-tertiary"><?= isset($dbSizes[$db]) ? e(human_bytes($dbSizes[$db])) : '—' ?></td><td class="actions-col"><?php if (role_route_allowed('phpmyadmin')): ?><a class="btn btn-secondary btn-sm" href="<?= e(url('phpmyadmin')) ?>"><i data-lucide="table-properties"></i>phpMyAdmin</a><?php endif; ?></td></tr><?php endforeach; ?>
        <?php if (!$linkedDbs): ?><tr class="empty-row"><td colspan="3">No databases are linked to this website. Linked databases are included in its backups.</td></tr><?php endif; ?>
      </tbody></table></div>
    </div>
  </section>

  <!-- Files -->
  <section data-tab-panel id="site-files" class="hidden">
    <div class="card">
      <div class="card-header"><div><h3>Files</h3><span class="muted">Website content (public/)</span></div><?php if ($filesPath !== null): ?><a class="btn btn-primary btn-sm" href="<?= e(url('files', ['path' => $filesPath])) ?>"><i data-lucide="folder-open"></i>Open in File Manager</a><?php endif; ?></div>
      <?php if ($listing === null): ?>
        <div class="card-pad field-help" style="margin:0">The document root is outside the File Manager root or is not readable by the panel.</div>
      <?php else: $entries = [];
        foreach ($listing['dirs'] ?? [] as $d) { $entries[] = ['name' => $d['label'] ?? $d['name'], 'icon' => 'folder', 'color' => 'var(--purple-400)', 'size_h' => '—', 'mtime' => $d['mtime'], 'href' => url('files', ['path' => $d['rel']]), 'edit' => false]; }
        foreach ($listing['files'] ?? [] as $f) { [$fIcon, $fColor] = fm_icon((string) $f['ext']); $entries[] = ['name' => $f['label'] ?? $f['name'], 'icon' => $fIcon, 'color' => $fColor, 'size_h' => human_bytes($f['size']), 'mtime' => $f['mtime'], 'href' => url('file-edit', ['path' => $f['rel']]), 'edit' => true]; }
      ?>
        <div class="table-wrap"><table class="data-table"><thead><tr><th>Name</th><th class="num">Size</th><th>Modified</th></tr></thead><tbody>
          <?php foreach (array_slice($entries, 0, 40) as $entry): ?><tr><td class="cell-fill"><div class="fm-name-cell"><span class="f-ic-wrap" aria-hidden="true"><i data-lucide="<?= e($entry['icon']) ?>" style="color:<?= e($entry['color']) ?>"></i></span><a class="fname" href="<?= e($entry['href']) ?>"<?= $entry['edit'] ? ' data-open-editor' : '' ?>><?= e($entry['name']) ?></a></div></td><td class="num mono text-tertiary"><?= e($entry['size_h'] ?? '') ?></td><td class="text-tertiary nowrap"><?= e(fmt_datetime($entry['mtime'] ?? 0)) ?></td></tr><?php endforeach; ?>
          <?php if (!$entries): ?><tr class="empty-row"><td colspan="3">public/ is empty. Upload a .zip in the File Manager and extract it here.</td></tr><?php endif; ?>
        </tbody></table></div>
        <?php if (count($entries) > 40 || !empty($listing['truncated'])): ?><div class="card-pad field-help" style="margin:0">Showing the first 40 items.</div><?php endif; ?>
      <?php endif; ?>
    </div>
    <?php if ($helper && role_can('websites.manage')): ?>
    <div class="card" style="margin-top:16px">
      <div class="card-header"><div><h3>SFTP access</h3><span class="muted">Upload with FileZilla, WinSCP or an editor; locked to this website, no shell</span></div>
        <span class="badge <?= $sftpOn ? 'badge-emerald' : 'badge-slate' ?>"><span class="bdot"></span><?= $sftpOn ? 'On' : 'Off' ?></span></div>
      <div class="card-pad kv">
        <div class="fm-prop-row"><span class="k">Host</span><span class="v mono"><?= e((string) $serverHost) ?></span></div>
        <div class="fm-prop-row"><span class="k">Port</span><span class="v mono"><?= (int) $sshPort ?></span></div>
        <div class="fm-prop-row"><span class="k">Username</span><span class="v mono"><?= e($sftpUser) ?></span></div>
        <div class="fm-prop-row"><span class="k">Starts in</span><span class="v mono">/public</span></div>
        <div class="flex gap-2" style="margin-top:12px">
          <button class="btn btn-primary btn-sm" type="button" id="sftpEnable"><i data-lucide="key-round"></i><?= $sftpOn ? 'Set new password' : 'Turn on SFTP' ?></button>
          <?php if ($sftpOn): ?><button class="btn btn-secondary btn-sm" type="button" id="sftpDisable"><i data-lucide="lock"></i>Turn off</button><?php endif; ?>
        </div>
        <div class="field-help">SSH keys can be added to <span class="mono">.ssh/authorized_keys</span> in the website folder. The firewall must allow port <?= (int) $sshPort ?>.</div>
      </div>
    </div>
    <?php endif; ?>
  </section>

  <!-- Schedule -->
  <section data-tab-panel id="site-schedule" class="hidden">
    <div class="card">
      <div class="card-header"><div><h3>Scheduled tasks</h3><span class="muted">Run as the website’s own user (<span class="mono"><?= e($sftpUser) ?></span>), not root</span></div></div>
      <form class="card-pad form-grid" id="siteCronForm" style="--cols:minmax(140px,200px) minmax(0,1fr) auto">
        <div><label class="field-label" for="scSchedule">Schedule</label><input class="input mono" id="scSchedule" placeholder="*/5 * * * *" list="scPresets" required autocomplete="off">
          <datalist id="scPresets"><option value="*/5 * * * *">Every 5 minutes</option><option value="@hourly">Hourly</option><option value="@daily">Daily</option><option value="0 3 * * 0">Weekly (Sunday 03:00)</option></datalist></div>
        <div><label class="field-label" for="scCommand">Command</label><input class="input mono" id="scCommand" placeholder="php <?= e($docroot) ?>/artisan schedule:run" required autocomplete="off"></div>
        <button class="btn btn-primary" type="submit" id="scAdd"><i data-lucide="plus"></i>Add</button>
      </form>
      <div class="table-wrap"><table class="data-table"><thead><tr><th>Schedule</th><th>Command</th><th class="actions-col"><span class="sr-only">Actions</span></th></tr></thead><tbody id="scBody"><tr class="empty-row"><td colspan="3">Loading…</td></tr></tbody></table></div>
      <div class="card-pad field-help" style="margin:0">Escape every <span class="mono">%</span> as <span class="mono">\%</span>. Output is discarded unless the command redirects it, e.g. <span class="mono">&gt;&gt; ~/logs/cron.log 2&gt;&amp;1</span>.</div>
    </div>
  </section>

  <!-- Backups -->
  <section data-tab-panel id="site-backups" class="hidden">
    <div class="card">
      <div class="card-header"><div><h3>Backups</h3><span class="muted"><?= $scheduled ? 'Backed up automatically ' . e($schedule['frequency'] === 'weekly' ? 'every week' : 'every night') . ', keeping ' . (int) $schedule['keep'] : 'Not in the backup schedule' ?></span></div>
        <div class="flex gap-2"><button class="btn btn-primary btn-sm" type="button" data-site-backup><i data-lucide="archive"></i>Back up now</button><a class="btn btn-secondary btn-sm" href="<?= e(url('backups', ['site' => $siteId])) ?>"><i data-lucide="history"></i>Restore…</a></div></div>
      <div class="table-wrap"><table class="data-table"><thead><tr><th>Archive</th><th>Contents</th><th class="num">Size</th><th>Created</th></tr></thead><tbody>
        <?php foreach (array_slice($siteBackups, 0, 10) as $b): ?><tr><td class="mono cell-wrap" style="font-size:13px"><?= e($b['file']) ?></td><td><span class="badge badge-slate">Files</span><?php foreach ($b['databases'] as $db): ?> <span class="badge badge-blue mono"><?= e($db) ?></span><?php endforeach; ?></td><td class="num mono text-tertiary"><?= e(human_bytes($b['size'])) ?></td><td class="text-tertiary"><?= e(fmt_datetime($b['mtime'])) ?></td></tr><?php endforeach; ?>
        <?php if (!$siteBackups): ?><tr class="empty-row"><td colspan="4">No backups of this website yet.</td></tr><?php endif; ?>
      </tbody></table></div>
    </div>
  </section>
</div>

<script nonce="<?= e(csp_nonce()) ?>">
document.addEventListener('DOMContentLoaded', () => {
  const { apiPost, toast, runTask, setBusy } = window.Nebula;
  const siteId = <?= js_json($siteId) ?>, domain = <?= js_json($domain) ?>;
  // Files open in the shared editor window, as in the File Manager.
  document.querySelectorAll('[data-open-editor]').forEach((link) => link.addEventListener('click', (event) => {
    if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault(); window.Nebula.openEditor(link.href);
  }));
  const reloadTo = (hash) => { location.hash = hash; location.reload(); };
  document.querySelectorAll('[data-site-backup]').forEach((btn) => btn.addEventListener('click', async () => {
    const res = await runTask({ title: 'Backing up ' + domain, endpoint: 'backups', body: { action: 'create', site_id: siteId, label: '', include_databases: true }, successMessage: 'Backup created' });
    if (res.ok) { toast('Backup created', 'success'); reloadTo('backups'); }
  }));
  document.getElementById('siteSslForm')?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const res = await runTask({ title: 'Issuing certificate for ' + domain, endpoint: 'sites', body: { action: 'ssl', domain, email: document.getElementById('siteSslEmail').value.trim() }, initialStep: 'Requesting a certificate from Let’s Encrypt', successMessage: 'Certificate issued' });
    if (res.ok) { toast('Certificate issued', 'success'); reloadTo('ssl'); }
  });
  document.querySelector('[data-site-renew]')?.addEventListener('click', async (event) => {
    const res = await runTask({ title: 'Renewing certificate', endpoint: 'ssl', body: { action: 'renew', name: event.currentTarget.dataset.siteRenew }, successMessage: 'Renewed' });
    if (res.ok) { toast('Certificate renewed', 'success'); reloadTo('ssl'); }
  });
  const saveSettings = async (settings, tab, button) => {
    setBusy(button, true);
    const res = await apiPost('sites', { action: 'settings', domain, settings });
    setBusy(button, false);
    if (res.ok) { toast(res.warning || 'Settings applied', res.warning ? 'warning' : 'success'); setTimeout(() => reloadTo(tab), res.warning ? 2500 : 500); }
    else toast(res.error || 'Could not apply the settings', 'error');
  };
  document.getElementById('siteLimitsForm')?.addEventListener('submit', (event) => {
    event.preventDefault();
    const v = (id) => Number(document.getElementById(id).value);
    saveSettings({ memory_limit: v('slMemory'), upload_mb: v('slUpload'), max_execution_time: v('slExec'), max_input_vars: v('slVars'),
      max_children: v('slChildren'), display_errors: document.getElementById('slDisplay').value === '1' }, 'php', document.getElementById('slSave'));
  });
  document.getElementById('snWww')?.addEventListener('change', (event) => { if (!event.target.checked) document.getElementById('snRedirect').value = 'none'; });
  document.getElementById('siteNamesForm')?.addEventListener('submit', (event) => {
    event.preventDefault();
    saveSettings({ www: document.getElementById('snWww').checked, redirect: document.getElementById('snRedirect').value }, 'domain', event.submitter);
  });
  // Scheduled tasks (the site user's crontab)
  const scBody = document.getElementById('scBody');
  const td = (text, cls) => { const cell = document.createElement('td'); if (cls) cell.className = cls; cell.textContent = text; return cell; };
  const loadCron = async () => {
    const res = await apiPost('sites', { action: 'cron-list', domain });
    scBody.replaceChildren();
    if (!res.ok) { const row = document.createElement('tr'); row.className = 'empty-row'; row.append(td(res.error || 'Could not load the schedule.')); row.firstChild.colSpan = 3; scBody.append(row); return; }
    if (!res.jobs.length) { const row = document.createElement('tr'); row.className = 'empty-row'; row.append(td('No scheduled tasks for this website.')); row.firstChild.colSpan = 3; scBody.append(row); return; }
    res.jobs.forEach((job) => {
      const row = document.createElement('tr');
      const actions = td('', 'actions-col');
      const del = document.createElement('button'); del.type = 'button'; del.className = 'icon-btn danger'; del.title = 'Delete task'; del.setAttribute('aria-label', 'Delete task');
      del.innerHTML = '<i data-lucide="trash-2"></i>';
      del.addEventListener('click', async () => {
        if (!await window.Nebula.confirm({ title: 'Delete this scheduled task?', message: job.raw, danger: true, confirmLabel: 'Delete' })) return;
        const out = await apiPost('sites', { action: 'cron-delete', domain, index: job.index, expect: job.raw });
        toast(out.ok ? 'Task deleted' : (out.error || 'Could not delete'), out.ok ? 'success' : 'error');
        loadCron();
      });
      actions.append(del);
      row.append(td(job.schedule, 'mono'), td(job.command, 'mono'), actions);
      scBody.append(row);
    });
    if (window.lucide) lucide.createIcons();
  };
  let cronLoaded = false;
  const maybeLoadCron = () => { if (!cronLoaded && !document.getElementById('site-schedule').classList.contains('hidden')) { cronLoaded = true; loadCron(); } };
  document.querySelector('[data-tab-target="site-schedule"]')?.addEventListener('click', () => setTimeout(maybeLoadCron, 0));
  setTimeout(maybeLoadCron, 0);
  document.getElementById('siteCronForm')?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const button = document.getElementById('scAdd'); setBusy(button, true);
    const res = await apiPost('sites', { action: 'cron-add', domain, schedule: document.getElementById('scSchedule').value.trim(), command: document.getElementById('scCommand').value.trim() });
    setBusy(button, false);
    if (res.ok) { toast('Task added', 'success'); event.target.reset(); loadCron(); } else toast(res.error || 'Could not add the task', 'error');
  });
  // SFTP
  document.getElementById('sftpEnable')?.addEventListener('click', async () => {
    const password = await window.Nebula.prompt({ title: 'SFTP password', label: 'Password for ' + <?= js_json($sftpUser) ?>, type: 'password',
      message: 'At least 12 characters. Store it in your SFTP client — it is not shown again.', confirmLabel: 'Save', autocomplete: 'new-password',
      validate: (v) => v.length < 12 ? 'Use at least 12 characters.' : (v.includes(':') ? 'Do not use a colon.' : null) });
    if (password === null) return;
    const res = await apiPost('sites', { action: 'sftp', domain, enable: true, password });
    if (res.ok) { toast('SFTP is on', 'success'); reloadTo('files'); } else toast(res.error || 'Could not turn on SFTP', 'error');
  });
  document.getElementById('sftpDisable')?.addEventListener('click', async () => {
    if (!await window.Nebula.confirm({ title: 'Turn off SFTP?', message: 'Connected clients are disconnected at their next login and the password stops working.', confirmLabel: 'Turn off' })) return;
    const res = await apiPost('sites', { action: 'sftp', domain, enable: false });
    if (res.ok) { toast('SFTP is off', 'success'); reloadTo('files'); } else toast(res.error || 'Could not turn off SFTP', 'error');
  });
  // Clone to a new domain
  document.getElementById('siteClone')?.addEventListener('click', async () => {
    const choice = await window.Nebula.dialog({ title: 'Clone ' + domain, icon: 'copy', confirmLabel: 'Clone',
      message: 'Copies the files, PHP version and limits to a new website. The new domain should point to this server before you issue SSL.',
      input: { label: 'New domain', placeholder: 'staging.' + domain, mono: true, validate: (v) => /^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i.test(v) ? null : 'Enter a domain like staging.example.com' },
      option: <?= js_json($linkedDbs ? ['label' => 'Also copy the linked databases (' . implode(', ', $linkedDbs) . ')', 'checked' => true, 'help' => 'The copy still uses the original databases until you edit its configuration to use the new copies.'] : null) ?> });
    if (!choice.ok) return;
    const res = await runTask({ title: 'Cloning to ' + choice.value, endpoint: 'sites', body: { action: 'clone', domain, new_domain: choice.value.toLowerCase(), databases: !!choice.option }, successMessage: 'Cloned' });
    if (res.ok) { await window.Nebula.dialog({ title: 'Website cloned', icon: 'circle-check', message: res.message, confirmLabel: 'Open the copy', cancelLabel: 'Stay here' }).then((r) => { if (r.ok) location.href = <?= js_json(url('site')) ?> + '&id=' + encodeURIComponent(res.id); }); }
  });
  document.getElementById('sitePhpForm')?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const button = document.getElementById('sitePhpSave'); setBusy(button, true);
    const res = await apiPost('sites', { action: 'php', domain, version: document.getElementById('sitePhp').value });
    setBusy(button, false);
    if (res.ok) { toast('PHP version switched', 'success'); setTimeout(() => reloadTo('php'), 400); } else toast(res.error || 'Could not switch PHP', 'error');
  });
});
</script>
