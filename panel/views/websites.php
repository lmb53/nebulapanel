<?php
require_once APP_ROOT . '/lib/mod_sites.php';
require_once APP_ROOT . '/lib/mod_git.php';
require_once APP_ROOT . '/lib/files.php';
$available = sites_available();
$sites = $available ? sites_with_runtime() : sites_list();
$phpv = $available ? php_versions() : [];
$gitAvailable = git_available();
$nginxStatus = service_status('nginx');
$apacheStatus = service_status('apache2');
$serviceLabel = static fn(string $s): string => ['active' => 'Running', 'inactive' => 'Stopped', 'failed' => 'Failed', 'not-installed' => 'Not installed'][$s] ?? 'Unknown';
?>
<div class="page-header">
  <div>
    <h1 class="page-title">Websites</h1>
    <p class="page-subtitle"><?= count($sites) ?> site<?= count($sites) === 1 ? '' : 's' ?> configured</p>
  </div>
  <?php if ($available): ?>
  <div class="page-actions">
    <button class="btn btn-primary" type="button" id="wsToggle" aria-expanded="false" aria-controls="wsForm"><i data-lucide="plus"></i>Add website</button>
  </div>
  <?php endif; ?>
</div>

<?php if (!$available): ?>
  <?= helper_missing_state('website management') ?>
<?php else: ?>
  <div class="grid grid-3" style="margin-bottom:16px">
    <a class="stat-card" href="<?= e(url('service', ['name' => 'nginx'])) ?>" style="color:inherit">
      <div class="stat-top"><div class="stat-icon" style="background:color-mix(in srgb,var(--ok) 12%,transparent)"><i data-lucide="server-cog" style="color:var(--emerald-400)"></i></div><span class="badge <?= $nginxStatus === 'active' ? 'badge-emerald' : ($nginxStatus === 'failed' ? 'badge-red' : 'badge-slate') ?>"><span class="bdot"></span><?= e($serviceLabel($nginxStatus)) ?></span></div>
      <div class="stat-val text">Nginx</div><div class="stat-label">Web server and reverse proxy</div>
    </a>
    <a class="stat-card" href="<?= e(url('service', ['name' => 'apache2'])) ?>" style="color:inherit">
      <div class="stat-top"><div class="stat-icon" style="background:color-mix(in srgb,var(--warn) 12%,transparent)"><i data-lucide="server" style="color:var(--orange-400)"></i></div><span class="badge <?= $apacheStatus === 'active' ? 'badge-emerald' : 'badge-slate' ?>"><span class="bdot"></span><?= e($serviceLabel($apacheStatus)) ?></span></div>
      <div class="stat-val text">Apache</div><div class="stat-label"><?= $apacheStatus === 'not-installed' ? 'Optional backend behind Nginx' : 'Backend behind Nginx' ?></div>
    </a>
    <div class="stat-card">
      <div class="stat-top"><div class="stat-icon" style="background:color-mix(in srgb,var(--accent) 12%,transparent)"><i data-lucide="hard-drive" style="color:var(--blue-400)"></i></div></div>
      <div class="stat-val text"><?= e(human_bytes(array_sum(array_map(fn($site) => (int) ($site['disk_used'] ?? 0), $sites)))) ?></div><div class="stat-label">Used by all websites</div>
    </div>
  </div>

  <div class="card hidden" id="wsForm" style="margin-bottom:16px">
    <div class="card-header"><h3>Add website</h3></div>
    <div class="card-pad">
      <form class="form-grid" id="wsCreateForm" style="--cols:minmax(0,1fr) 160px minmax(0,240px) auto" novalidate>
        <div>
          <label class="field-label" for="wsDomain">Domain<span class="req" aria-hidden="true">*</span></label>
          <input class="input mono" id="wsDomain" required placeholder="example.com" pattern="^(?=.{1,253}$)([A-Za-z0-9](?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63}$" autocomplete="off" data-pattern-message="Enter a domain name such as example.com (no http:// or paths).">
        </div>
        <div>
          <label class="field-label" for="wsPhp">PHP version</label>
          <select class="select" id="wsPhp" required>
            <?php if (!$phpv): ?>
              <option value="" disabled selected>no PHP-FPM found</option>
            <?php else: ?>
              <?php foreach ($phpv as $v): ?>
                <option value="<?= e($v) ?>"<?= $v === end($phpv) ? ' selected' : '' ?>>PHP <?= e($v) ?></option>
              <?php endforeach; ?>
            <?php endif; ?>
          </select>
        </div>
        <div>
          <label class="field-label" for="wsEmail">Certificate email <span class="text-tertiary" style="font-weight:400">(optional)</span></label>
          <input class="input" id="wsEmail" type="email" placeholder="admin@example.com" autocomplete="email">
        </div>
        <button class="btn btn-primary" type="submit" id="wsCreate"><i data-lucide="plus"></i>Create website</button>
      </form>
      <div class="field-help" style="margin-top:10px">
        Each website receives an immutable ID, a confined document root, and a dedicated PHP-FPM identity.
      </div>
    </div>
  </div>

  <?php if ($sites): ?>
  <div class="flex items-center gap-2" style="margin-bottom:16px;flex-wrap:wrap">
    <button type="button" class="chip active" aria-pressed="true" data-ws-filter="all">All · <?= count($sites) ?></button>
    <button type="button" class="chip" aria-pressed="false" data-ws-filter="ssl">HTTPS · <?= count(array_filter($sites, fn($s) => !empty($s['ssl']))) ?></button>
    <button type="button" class="chip" aria-pressed="false" data-ws-filter="nossl">No SSL · <?= count(array_filter($sites, fn($s) => empty($s['ssl']))) ?></button>
  </div>
  <?php endif; ?>

  <?php if (!$sites): ?>
    <div class="card"><div class="empty-state" id="wsEmpty">
      <div class="es-icon"><i data-lucide="globe"></i></div>
      <div class="es-title">No websites yet</div>
      <div class="es-body">Each site gets its own folder, PHP pool and web server configuration.</div>
      <div class="es-actions"><button class="btn btn-primary" type="button" data-ws-add><i data-lucide="plus"></i>Add website</button></div>
    </div></div>
  <?php else: ?>
    <div class="grid site-grid" id="wsGrid" style="margin-bottom:24px">
      <?php foreach ($sites as $s): ?>
        <?php
          $domain = (string) ($s['domain'] ?? '');
          $docroot = (string) ($s['docroot'] ?? '');
          $php = (string) ($s['php'] ?? '');
          $ssl = !empty($s['ssl']);
          $url = ($ssl ? 'https://' : 'http://') . $domain;
          $filesPath = fm_link_path($docroot);
          $server = (string) ($s['server'] ?? 'nginx');
          $service = (string) ($s['service'] ?? 'unknown');
          $diskUsed = (int) ($s['disk_used'] ?? 0);
          $diskTotal = (int) ($s['disk_total'] ?? 0);
          $diskPct = $diskTotal > 0 ? min(100, ($diskUsed / $diskTotal) * 100) : 0;
        ?>
        <div class="card" data-ws-card data-ws-ssl-state="<?= $ssl ? 'ssl' : 'nossl' ?>" style="padding:16px">
          <div class="flex items-center gap-3" style="margin-bottom:12px">
            <div style="width:36px;height:36px;border-radius:8px;background:color-mix(in srgb,var(--accent) 12%,transparent);display:flex;align-items:center;justify-content:center;flex-shrink:0"><i data-lucide="globe" style="width:17px;height:17px;color:var(--blue-400)"></i></div>
            <div style="flex:1;min-width:0">
              <div style="font-weight:700;font-size:14px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">
                <?php if (preg_match('/^[a-f0-9]{32}$/', (string) ($s['id'] ?? ''))): ?><a href="<?= e(url('site', ['id' => $s['id']])) ?>" title="Manage <?= e($domain) ?>"><?= e($domain) ?></a><?php else: ?><a href="<?= e($url) ?>" target="_blank" rel="noopener"><?= e($domain) ?></a><?php endif; ?>
              </div>
            </div>
          </div>
          <div class="flex gap-2" style="margin-bottom:14px;flex-wrap:wrap">
            <?php if ($php !== ''): ?><span class="badge badge-slate">PHP <?= e($php) ?></span><?php endif; ?>
            <span class="badge <?= $service === 'active' ? 'badge-emerald' : 'badge-slate' ?>"><span class="bdot"></span><?= e($server === 'apache2' ? 'Apache' : 'Nginx') ?> · <?= e(['active' => 'running', 'inactive' => 'stopped', 'failed' => 'failed'][$service] ?? $service) ?></span>
            <?php if ($ssl): ?>
              <span class="badge badge-emerald"><span class="bdot"></span>HTTPS</span>
            <?php else: ?>
              <span class="badge badge-slate">No SSL</span>
            <?php endif; ?>
            <?php if (!empty($s['git']) && is_array($s['git'])): ?>
              <span class="badge badge-purple" title="<?= e((string) ($s['git']['url'] ?? '')) ?>"><i data-lucide="git-branch" style="width:11px;height:11px;vertical-align:-1px"></i> <?= e((string) ($s['git']['branch'] ?? 'git')) ?></span>
            <?php endif; ?>
          </div>
          <div style="font-size:12px;color:var(--text-tertiary);margin-bottom:4px">Disk used · <?= e(human_bytes($diskUsed)) ?><?= $diskTotal ? ' of ' . e(human_bytes($diskTotal)) . ' filesystem' : '' ?></div>
          <div class="progress" style="margin-bottom:8px"><div style="width:<?= e(number_format($diskPct, 1, '.', '')) ?>%;background:var(--blue-500)"></div></div>
          <div class="flex items-center gap-3" style="font-size:12px;color:var(--text-tertiary);margin-bottom:12px"><span><i data-lucide="files" style="width:12px;height:12px;vertical-align:-2px"></i> <?= number_format((int) ($s['file_count'] ?? 0)) ?> files</span><?php if ($diskTotal): ?><span><?= e(human_bytes((int) ($s['disk_free'] ?? 0))) ?> free</span><?php endif; ?></div>
          <div class="site-card-actions">
            <a class="icon-btn" href="<?= e($url) ?>" target="_blank" rel="noopener" title="Visit"><i data-lucide="external-link"></i></a>
            <?php if ($filesPath !== null): ?>
              <a class="icon-btn" href="<?= e(url('files', ['path' => $filesPath])) ?>" title="Explore website files"><i data-lucide="folder-open"></i></a>
            <?php else: ?>
              <button class="icon-btn" disabled title="Document root is outside the File Manager root or does not exist"><i data-lucide="folder-x"></i></button>
            <?php endif; ?>
            <a class="icon-btn" href="<?= e(url('databases', ['website' => $domain])) ?>" title="Databases"><i data-lucide="database"></i></a>
            <a class="icon-btn" href="<?= e(url('logs')) ?>" title="Logs"><i data-lucide="scroll-text"></i></a>
            <?php if ($gitAvailable): ?>
              <button class="icon-btn" data-ws-git="<?= e($domain) ?>"<?= !empty($s['git']) ? ' style="color:var(--purple-400)"' : '' ?> title="Git deployment"><i data-lucide="git-branch"></i></button>
            <?php endif; ?>
            <?php if (!$ssl): ?>
              <button class="icon-btn" type="button" data-ws-ssl="<?= e($domain) ?>" title="Issue SSL certificate" aria-label="Issue SSL certificate for <?= e($domain) ?>"><i data-lucide="shield-plus"></i></button>
            <?php endif; ?>
            <div class="topbar-spacer" style="flex:1"></div>
            <?php if (preg_match('/^[a-f0-9]{32}$/', (string) ($s['id'] ?? ''))): ?><a class="btn btn-secondary btn-sm" href="<?= e(url('site', ['id' => $s['id']])) ?>"><i data-lucide="settings-2"></i>Manage</a><?php endif; ?>
            <button class="icon-btn danger" type="button" data-ws-del="<?= e($domain) ?>" title="Delete website" aria-label="Delete <?= e($domain) ?>"><i data-lucide="trash-2"></i></button>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <div class="card hidden" id="wsNoMatch"><div class="empty-state">
      <div class="es-icon"><i data-lucide="globe"></i></div>
      <div class="es-title">No sites match this filter</div>
    </div></div>
  <?php endif; ?>

  <?php if (sites_available()): ?>
  <div class="card hidden" id="wsArchived" style="margin-top:16px">
    <div class="card-header"><div><h3>Deleted websites</h3><span class="muted">Archived folders are removed automatically after <?= (int) ($config['trash_retention_days'] ?? 30) ?> days. To bring a site back, create it again and restore its final backup (named <span class="mono">deleted-…</span>) from Backups.</span></div>
      <a class="btn btn-secondary btn-sm" href="<?= e(url('backups')) ?>"><i data-lucide="archive-restore"></i>Backups</a></div>
    <div class="table-wrap"><table class="data-table"><thead><tr><th>Website</th><th>Deleted</th><th class="num">Size</th><th class="actions-col"><span class="sr-only">Actions</span></th></tr></thead><tbody id="wsArchivedBody"></tbody></table></div>
  </div>
  <script nonce="<?= e(csp_nonce()) ?>">
  document.addEventListener('DOMContentLoaded', async () => {
    const { apiGet, apiPost, toast, fmtDate, fmtBytes, confirm: ask } = window.Nebula;
    let res;
    try { res = await apiGet('sites&trash=1', { background: true }); } catch (e) { return; }
    const rows = res.archived || [];
    if (!rows.length) return;
    const body = document.getElementById('wsArchivedBody');
    rows.forEach((row) => {
      const tr = document.createElement('tr');
      const cell = (text, cls) => { const td = document.createElement('td'); if (cls) td.className = cls; td.textContent = text; return td; };
      const when = cell(fmtDate(row.deleted_at));
      when.dataset.sortValue = row.deleted_at;
      const size = cell(fmtBytes(row.size), 'num mono text-tertiary');
      size.dataset.sortValue = row.size;
      const actions = document.createElement('td'); actions.className = 'actions-col';
      const purge = document.createElement('button'); purge.type = 'button'; purge.className = 'btn btn-danger btn-sm'; purge.textContent = 'Delete permanently';
      purge.addEventListener('click', async () => {
        if (!await ask({ title: 'Permanently delete the archived files of ' + (row.domain || row.name) + '?', message: 'Its final backup on the Backups page is not affected.', danger: true, confirmLabel: 'Delete permanently' })) return;
        const r = await apiPost('sites', { action: 'trash-purge', name: row.name });
        if (r.ok) { tr.remove(); toast('Archived files deleted', 'success'); } else toast(r.error || 'Failed', 'error');
      });
      actions.appendChild(purge);
      tr.append(cell(row.domain || row.name, 'cell-strong'), when, size, actions);
      body.appendChild(tr);
    });
    document.getElementById('wsArchived').classList.remove('hidden');
  });
  </script>
  <?php endif; ?>

  <script nonce="<?= e(csp_nonce()) ?>">
  document.addEventListener('DOMContentLoaded', () => {
    const { apiPost, streamPost, toast } = window.Nebula;

    const form = document.getElementById('wsForm');
    document.querySelector('[data-ws-add]')?.addEventListener('click', () => { if (form?.classList.contains('hidden')) document.getElementById('wsToggle')?.click(); document.getElementById('wsDomain')?.focus(); });
    document.getElementById('wsToggle')?.addEventListener('click', (event) => {
      form?.classList.toggle('hidden');
      const open = form && !form.classList.contains('hidden');
      event.currentTarget.setAttribute('aria-expanded', open ? 'true' : 'false');
      if (open) document.getElementById('wsDomain')?.focus();
    });
    if (location.hash === '#add') document.getElementById('wsToggle')?.click();

    document.querySelectorAll('[data-ws-filter]').forEach((chip) => {
      chip.addEventListener('click', () => {
        const f = chip.getAttribute('data-ws-filter');
        document.querySelectorAll('[data-ws-filter]').forEach((c) => { c.classList.toggle('active', c === chip); c.setAttribute('aria-pressed', c === chip ? 'true' : 'false'); });
        let visible = 0;
        document.querySelectorAll('[data-ws-card]').forEach((card) => {
          const state = card.getAttribute('data-ws-ssl-state');
          const show = f === 'all' || f === state;
          card.classList.toggle('hidden', !show);
          if (show) visible++;
        });
        document.getElementById('wsNoMatch')?.classList.toggle('hidden', visible !== 0);
      });
    });

    document.getElementById('wsCreateForm')?.addEventListener('submit', async (event) => {
      event.preventDefault();
      const domainInput = document.getElementById('wsDomain');
      domainInput.value = domainInput.value.trim().toLowerCase().replace(/^https?:\/\//, '').replace(/\/.*$/, '');
      if (!window.Nebula.validateForm(event.currentTarget)) return;
      const button = document.getElementById('wsCreate');
      window.Nebula.setBusy(button, true);
      const res = await apiPost('sites', { action: 'create', domain: domainInput.value, php: document.getElementById('wsPhp').value });
      window.Nebula.setBusy(button, false);
      if (res.ok) { toast('Website created', 'success'); setTimeout(() => location.reload(), 500); }
      else toast(res.error || 'Could not create the website', 'error');
    });

    document.querySelectorAll('[data-ws-ssl]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const domain = btn.getAttribute('data-ws-ssl');
        if (!await window.Nebula.confirm({ title: 'Issue a certificate for ' + domain + '?', message: 'Let’s Encrypt must be able to reach this domain over HTTP.', icon: 'shield-check', confirmLabel: 'Issue certificate' })) return;
        const email = document.getElementById('wsEmail').value.trim();
        const res = await window.Nebula.runTask({ title: 'Issuing certificate for ' + domain, endpoint: 'sites', body: { action: 'ssl', domain, email }, initialStep: 'Requesting a certificate from Let’s Encrypt', successMessage: 'Certificate issued' });
        if (res.ok) { toast('SSL issued', 'success'); setTimeout(() => location.reload(), 500); }
      });
    });

    document.querySelectorAll('[data-ws-del]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const domain = btn.getAttribute('data-ws-del');
        const choice = await window.Nebula.dialog({ title: 'Delete ' + domain + '?', danger: true, confirmLabel: 'Delete website',
          message: 'A final backup of the files and linked databases is taken first (Backups page). Then the site goes offline: its Nginx config, DNS zone and certificate are removed and its folder is archived.',
          option: { label: 'Also drop the linked databases', help: 'They are in the final backup. Leave this off to keep them on the Databases page as "Not linked".' } });
        if (!choice.ok) return;
        const res = await window.Nebula.runTask({ title: 'Deleting ' + domain, endpoint: 'sites', body: { action: 'delete', domain, drop_databases: !!choice.option }, initialStep: 'Taking a final backup', successMessage: 'Website deleted' });
        if (res.ok) { toast('Deleted ' + domain + ' — final backup ' + (res.backup || 'saved'), 'success'); if (res.warning) toast(res.warning, 'error'); btn.closest('[data-ws-card]')?.remove(); }
        else if (!res.background) toast(res.error || 'Failed', 'error');
      });
    });
  });
  </script>

  <?php if ($gitAvailable): ?>
  <div class="drawer-overlay hidden" id="wsGitDrawer"><div class="drawer" style="width:min(560px,96vw)">
    <div class="drawer-header"><div><strong id="wsGitTitle">Git deployment</strong><div class="muted mono" id="wsGitDomain" style="font-size:11px"></div></div><button class="icon-btn" data-close-git><i data-lucide="x"></i></button></div>
    <div class="drawer-body"><div class="form-stack">
      <div id="wsGitStatus" class="muted" style="font-size:13px">Loading…</div>
      <div><label class="field-label" for="wsGitUrl">Repository URL</label><input class="input mono" id="wsGitUrl" placeholder="https://github.com/user/repo.git or git@github.com:user/repo.git" autocomplete="off"><div class="field-help">Public repositories work with their HTTPS URL. For a private repository use its SSH URL and add this site’s deploy key to the repository (read-only).</div></div>
      <details class="git-extra" id="wsGitKeyBox"><summary>Deploy key for private repositories</summary>
        <div class="field-help">Add this public key to the repository as a read-only deploy key (GitHub: Settings → Deploy keys; GitLab: Settings → Repository → Deploy keys).</div>
        <div class="cmd-line"><code id="wsGitKey" class="mono" style="overflow-wrap:anywhere">Open to create the key…</code><button class="btn btn-secondary btn-sm" type="button" id="wsGitKeyCopy"><i data-lucide="copy"></i>Copy</button></div>
      </details>
      <details class="git-extra" id="wsGitHookBox"><summary>Deploy on push (webhook)</summary>
        <div class="field-help" id="wsGitHookState">Create a webhook and add it to the repository with its secret (GitHub, Gitea, Forgejo: Settings → Webhooks, content type JSON, push events, paste the secret; GitLab: Settings → Webhooks, paste the secret as the Secret token). Every push to the branch then deploys automatically; deploys appear under Jobs.</div>
        <div class="cmd-line hidden" id="wsGitHookLine"><code id="wsGitHookUrl" class="mono" style="overflow-wrap:anywhere"></code><button class="btn btn-secondary btn-sm" type="button" id="wsGitHookCopy"><i data-lucide="copy"></i>Copy URL</button></div>
        <div class="cmd-line hidden" id="wsGitHookSecretLine"><code id="wsGitHookSecret" class="mono" style="overflow-wrap:anywhere"></code><button class="btn btn-secondary btn-sm" type="button" id="wsGitHookSecretCopy"><i data-lucide="copy"></i>Copy secret</button></div>
        <div class="flex gap-2"><button class="btn btn-secondary btn-sm" type="button" id="wsGitHookCreate"><i data-lucide="webhook"></i>Create webhook URL</button><button class="btn btn-ghost btn-sm" type="button" id="wsGitHookOff">Turn off</button></div>
      </details>
      <div><label class="field-label" for="wsGitBranch">Branch</label><input class="input mono" id="wsGitBranch" value="main" autocomplete="off"></div>
      <div class="notice notice-warning" style="font-size:12px"><i data-lucide="alert-triangle"></i><div>Connecting or pulling force-updates tracked files in the document root to match the repository. Uncommitted local changes there are discarded.</div></div>
      <pre class="mono hidden" id="wsGitOut" style="margin:0;padding:12px;font-size:12px;line-height:1.5;white-space:pre-wrap;max-height:28vh;overflow:auto;background:var(--bg-surface-2);border-radius:8px"></pre>
    </div></div>
    <div class="drawer-footer"><button class="btn btn-ghost" id="wsGitDisconnect" style="margin-right:auto;color:var(--red-400)">Disconnect</button><button class="btn btn-secondary" id="wsGitPull"><i data-lucide="refresh-cw"></i>Pull latest</button><button class="btn btn-primary" id="wsGitConnect"><i data-lucide="git-branch"></i>Connect</button></div>
  </div></div>
  <script nonce="<?= e(csp_nonce()) ?>">
  document.addEventListener('DOMContentLoaded', () => {
    const { apiGet, apiPost, streamPost, toast } = window.Nebula;
    const $ = (id) => document.getElementById(id);
    const drawer = $('wsGitDrawer'); if (!drawer) return;
    let domain = '';
    const esc = (t) => String(t == null ? '' : t).replace(/[&<>"]/g, (c) => ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;' }[c]));
    document.querySelectorAll('[data-ws-git]').forEach((b) => b.addEventListener('click', () => openGit(b.getAttribute('data-ws-git'))));
    document.querySelectorAll('[data-close-git]').forEach((b) => (b.onclick = () => drawer.classList.add('hidden')));
    drawer.addEventListener('click', (e) => { if (e.target === drawer) drawer.classList.add('hidden'); });

    async function openGit(d) {
      domain = d; $('wsGitDomain').textContent = d;
      $('wsGitOut').classList.add('hidden'); $('wsGitOut').textContent = '';
      $('wsGitStatus').textContent = 'Loading…'; drawer.classList.remove('hidden');
      try { renderStatus(await apiGet('git&domain=' + encodeURIComponent(d))); }
      catch (e) { $('wsGitStatus').textContent = 'Could not load git status.'; }
    }
    // Deploy key: created on first view.
    $('wsGitKeyBox')?.addEventListener('toggle', async (event) => {
      if (!event.target.open || !domain) return;
      const res = await apiPost('git', { action: 'deploy-key', domain });
      $('wsGitKey').textContent = res.ok ? res.public_key : (res.error || 'Could not create the key');
    });
    $('wsGitKeyCopy')?.addEventListener('click', () => window.Nebula.copyText($('wsGitKey').textContent).then((ok) => toast(ok ? 'Deploy key copied' : 'Copy failed', ok ? 'success' : 'error')));
    $('wsGitHookCreate')?.addEventListener('click', async () => {
      if ($('wsGitHookCreate').dataset.exists === '1' && !await window.Nebula.confirm({ title: 'Replace the webhook URL?', message: 'The current URL stops working; update it in the repository settings.', confirmLabel: 'Replace', warning: true })) return;
      const res = await apiPost('git', { action: 'hook-rotate', domain });
      if (!res.ok) { toast(res.error || 'Failed', 'error'); return; }
      $('wsGitHookUrl').textContent = res.url; $('wsGitHookLine').classList.remove('hidden');
      $('wsGitHookSecret').textContent = res.secret || ''; $('wsGitHookSecretLine').classList.toggle('hidden', !res.secret);
      $('wsGitHookState').textContent = 'Add this URL and secret to the repository’s webhook settings now — the secret is shown only once. Pushes then deploy automatically.';
      $('wsGitHookCreate').dataset.exists = '1';
    });
    $('wsGitHookCopy')?.addEventListener('click', () => window.Nebula.copyText($('wsGitHookUrl').textContent).then((ok) => toast(ok ? 'Webhook URL copied' : 'Copy failed', ok ? 'success' : 'error')));
    $('wsGitHookSecretCopy')?.addEventListener('click', () => window.Nebula.copyText($('wsGitHookSecret').textContent).then((ok) => toast(ok ? 'Webhook secret copied' : 'Copy failed', ok ? 'success' : 'error')));
    $('wsGitHookOff')?.addEventListener('click', async () => {
      const res = await apiPost('git', { action: 'hook-disable', domain });
      toast(res.ok ? 'Webhook turned off' : (res.error || 'Failed'), res.ok ? 'success' : 'error');
      if (res.ok) { $('wsGitHookLine').classList.add('hidden'); $('wsGitHookState').textContent = 'Off. Create a new URL to deploy on push again.'; $('wsGitHookCreate').dataset.exists = '0'; }
    });

    function renderStatus(r) {
      const s = $('wsGitStatus');
      const hook = !!(r && r.meta && r.meta.hook_created);
      if ($('wsGitHookCreate')) {
        $('wsGitHookCreate').dataset.exists = hook ? '1' : '0';
        $('wsGitHookCreate').lastChild.textContent = hook ? 'Replace webhook URL' : 'Create webhook URL';
        $('wsGitHookState').textContent = hook
          ? (r.meta.hook_signed === false
            ? 'On since ' + window.Nebula.fmtDate(r.meta.hook_created) + ' with an older URL that carries its secret. Replace it to switch to a signed webhook (URL plus secret), which keeps the secret out of server logs.'
            : 'On since ' + window.Nebula.fmtDate(r.meta.hook_created) + '. The secret was shown when it was created; replace the webhook to get a new one.')
          : $('wsGitHookState').textContent;
        $('wsGitHookLine').classList.add('hidden');
      }
      if (!r || r.available === false) { s.textContent = 'Git is not installed on the server.'; }
      else if (r.connected) {
        s.innerHTML = `Connected to <span class="mono">${esc(r.remote)}</span> · branch <strong>${esc(r.branch)}</strong>`
          + (r.commit ? `<br>Last commit <span class="mono">${esc(r.commit)}</span> ${esc(r.subject)}` : '')
          + (r.dirty ? '<br><span style="color:var(--orange-400)">Working tree has local changes.</span>' : '');
        if (r.remote) $('wsGitUrl').value = r.remote;
        if (r.branch) $('wsGitBranch').value = r.branch;
        $('wsGitDisconnect').style.display = ''; $('wsGitPull').style.display = '';
        $('wsGitConnect').innerHTML = '<i data-lucide="rotate-cw"></i>Reconnect';
      } else {
        s.textContent = 'Not connected. Enter a repository to deploy into this document root.';
        $('wsGitDisconnect').style.display = 'none'; $('wsGitPull').style.display = 'none';
        $('wsGitConnect').innerHTML = '<i data-lucide="git-branch"></i>Connect';
        const m = r.meta || {};
        if (m.url) $('wsGitUrl').value = m.url;
        if (m.branch) $('wsGitBranch').value = m.branch;
      }
      if (window.lucide) lucide.createIcons();
    }
    async function runStream(body, ok) {
      const out = $('wsGitOut'); out.classList.remove('hidden'); out.textContent = '';
      const r = await streamPost('git', body, (ev) => { if (ev.type === 'output') { out.textContent += ev.text; out.scrollTop = out.scrollHeight; } });
      toast(r.ok ? ok : (r.error || 'Git operation failed'), r.ok ? 'success' : 'error');
      if (r.ok) { try { renderStatus(await apiGet('git&domain=' + encodeURIComponent(domain))); } catch (e) {} }
      return r;
    }
    $('wsGitConnect').onclick = () => {
      const url = $('wsGitUrl').value.trim(), branch = $('wsGitBranch').value.trim() || 'main';
      if (!url) { toast('Enter a repository URL', 'warning'); return; }
      runStream({ action: 'connect', domain, url, branch }, 'Repository connected');
    };
    $('wsGitPull').onclick = () => runStream({ action: 'pull', domain }, 'Pulled latest changes');
    $('wsGitDisconnect').onclick = async () => {
      if (!await window.Nebula.confirm({ title: 'Disconnect this repository?', message: 'The files stay; only the .git link is removed.', warning: true, icon: 'unlink', confirmLabel: 'Disconnect' })) return;
      const r = await apiPost('git', { action: 'disconnect', domain, remove: true });
      toast(r.ok ? 'Disconnected' : (r.error || 'Failed'), r.ok ? 'success' : 'error');
      if (r.ok) { try { renderStatus(await apiGet('git&domain=' + encodeURIComponent(domain))); } catch (e) {} }
    };
  });
  </script>
  <?php endif; ?>
<?php endif; ?>
