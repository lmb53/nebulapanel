<?php
/** @var string $__view  absolute path to the inner view */
/** @var string $__active current route for nav highlighting */
/** @var array  $config */
require_once APP_ROOT . '/lib/mod_apps.php';
$active = $__active ?? 'dashboard';
$navActive = nav_active_route($active);
$pageTitle = isset($errorCode) ? ((int) $errorCode === 403 ? 'Access denied' : 'Page not found') : page_title_for($active);
$roleLabel = panel_roles()[current_role()]['label'] ?? ucfirst(current_role());
$userName = (string) (current_user() ?? '');
// Build nav grouped by section from the module registry.
$nav = [];
foreach (nebula_modules() as $route => $m) {
    if (!role_route_allowed($route)) { continue; }
    $nav[$m[2]][] = [$route, $m[0], $m[1]];
}
// Server identity for the top-bar breadcrumb.
$shellFacts = system_facts();
$navSection = $navActive !== '' ? (nebula_modules()[$navActive][2] ?? '') : '';
$crumbParts = array_values(array_filter([(string) $shellFacts['hostname'], $navSection]));
// One shared explanation when privileged features cannot work, instead of
// the same "helper not installed" message repeated on half the pages.
$helperState = is_linux() ? helper_state() : 'ok';
$helperFix = $helperState !== 'ok' && current_role() === 'admin' ? helper_fix_commands() : [];
$flashWarning = (string) ($_SESSION['flash_warning'] ?? '');
unset($_SESSION['flash_warning']);
// Chart.js is only shipped to pages that draw charts.
$needsCharts = in_array($active, ['dashboard', 'mail'], true);
function nav_link(string $route, string $icon, string $label, string $active): string
{
    $isActive = $route === $active;
    return '<a class="nav-item' . ($isActive ? ' active' : '') . '" href="' . e(url($route)) . '" title="' . e($label) . '" data-route="' . e($route) . '"'
        . ($isActive ? ' aria-current="page"' : '') . '>'
        . '<i data-lucide="' . e($icon) . '" aria-hidden="true"></i><span class="nav-label">' . e($label) . '</span></a>';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title><?= e(($pageTitle !== '' ? $pageTitle . ' · ' : '') . $config['panel_name']) ?></title>
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<?= favicon_tags() ?>
<?= theme_boot_script() ?>
<link rel="preload" href="<?= e(base_url() . '/assets/vendor/fonts/instrument-sans-latin.woff2') ?>" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="<?= e(base_url() . '/assets/vendor/fonts/bricolage-grotesque-latin.woff2') ?>" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= e(asset('style.css')) ?>">
<script src="<?= e(asset('vendor/lucide-subset.js')) ?>" defer></script>
<?php if ($needsCharts): ?>
<script src="<?= e(asset('vendor/chart-4.4.9.umd.min.js')) ?>"></script>
<?php endif; ?>
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<meta name="base-url" content="<?= e(base_url()) ?>">
<meta name="server-timezone" content="<?= e(date_default_timezone_get()) ?>">
<meta name="session-timeout" content="<?= (int) ($config['session_timeout'] ?? 1800) ?>">
<meta name="health-thresholds" content="<?= (int) ($config['health_warn_percent'] ?? 80) ?>,<?= (int) ($config['health_critical_percent'] ?? 90) ?>">
</head>
<body class="<?= $active === 'file-edit' ? 'editor-window' : '' ?>">
<a class="sr-only" href="#main">Skip to content</a>
<div class="app-shell">
  <div class="sidebar-backdrop" id="sidebarBackdrop"></div>
  <aside class="sidebar" id="sidebar" aria-label="Main navigation">
    <a class="sidebar-brand" href="<?= e(url('dashboard')) ?>" title="<?= e($config['panel_name']) ?>">
      <span class="logo-mark" aria-hidden="true"><?= brand_mark_svg() ?></span>
      <span class="brand-name"><?= e($config['panel_name']) ?></span>
    </a>
    <nav class="sidebar-scroll" id="sidebarNav">
      <div class="nav-group nav-pinned hidden" id="navPinned">
        <div class="nav-section-title static"><span class="nav-section-label">Pinned</span></div>
        <div id="navPinnedItems"></div>
      </div>
      <?php foreach ($nav as $section => $items): ?>
        <?php $sectionId = 'nav-' . strtolower(preg_replace('/[^a-z0-9]+/i', '-', $section)); ?>
        <div class="nav-group" data-nav-group="<?= e($section) ?>">
          <button class="nav-section-title" type="button" aria-expanded="true" aria-controls="<?= e($sectionId) ?>"><span class="nav-section-label"><?= e($section) ?></span><i data-lucide="chevron-down" aria-hidden="true"></i></button>
          <div id="<?= e($sectionId) ?>">
          <?php foreach ($items as $it): ?>
            <?= nav_link($it[0], $it[1], $it[2], $navActive) ?>
          <?php endforeach; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </nav>
    <div class="quota" id="miniHealth" role="group" aria-label="Server resources">
      <div class="q-item" title="CPU usage"><div class="q-row"><span>CPU</span><span data-mh="cpu">–</span></div><div class="q-bar" role="progressbar" aria-label="CPU usage" aria-valuemin="0" aria-valuemax="100"><div data-mh-bar="cpu" style="width:0"></div></div></div>
      <div class="q-item" title="Memory usage"><div class="q-row"><span>RAM</span><span data-mh="mem">–</span></div><div class="q-bar" role="progressbar" aria-label="Memory usage" aria-valuemin="0" aria-valuemax="100"><div data-mh-bar="mem" style="width:0"></div></div></div>
      <div class="q-item" title="Disk usage (/)"><div class="q-row"><span>Disk</span><span data-mh="disk">–</span></div><div class="q-bar" role="progressbar" aria-label="Disk usage" aria-valuemin="0" aria-valuemax="100"><div data-mh-bar="disk" style="width:0"></div></div></div>
    </div>
    <div class="sidebar-footer">
      <form method="post" action="<?= e(url('logout')) ?>" style="margin:0">
        <?= csrf_field() ?>
        <button class="collapse-btn" type="submit" title="Sign out">
          <i data-lucide="log-out" aria-hidden="true"></i><span class="nav-label">Sign out</span>
        </button>
      </form>
      <button class="collapse-btn" id="collapseBtn" type="button" title="Collapse sidebar" aria-label="Collapse sidebar" aria-pressed="false"><i data-lucide="panel-left-close" aria-hidden="true"></i><span class="nav-label">Collapse</span></button>
    </div>
  </aside>

  <div class="main-col">
    <header class="topbar">
      <button class="icon-btn nav-toggle" id="navToggle" type="button" aria-label="Open navigation" title="Menu" aria-controls="sidebar" aria-expanded="false"><i data-lucide="menu"></i></button>
      <div class="top-heading">
        <div class="top-crumb"><?= e(implode(' / ', $crumbParts)) ?></div>
        <div class="top-title"><?= e($pageTitle !== '' ? $pageTitle : $config['panel_name']) ?></div>
      </div>
      <div class="topbar-spacer"></div>
      <button class="search-trigger" id="searchTrigger" type="button" aria-haspopup="dialog" aria-controls="cmdk" aria-label="Search pages (Ctrl+K)"><i data-lucide="search" aria-hidden="true"></i><span>Search or jump to…</span><span class="kbd" aria-hidden="true">⌘K</span></button>
      <?php if ($navActive !== '' && role_route_allowed($navActive)): ?>
      <button class="icon-btn" id="pinToggle" type="button" data-route="<?= e($navActive) ?>" aria-pressed="false" title="Pin this page to the sidebar" aria-label="Pin this page to the sidebar"><i data-lucide="star"></i></button>
      <?php endif; ?>
      <button class="icon-btn" id="themeToggle" type="button" title="Toggle theme" aria-label="Toggle theme"><i data-lucide="moon"></i></button>
      <div class="topbar-menu">
        <button class="icon-btn jobs-trigger" id="jobsTrigger" type="button" title="Jobs" aria-label="Jobs" aria-haspopup="true" aria-expanded="false" aria-controls="jobsMenu"><i data-lucide="list-checks"></i><span class="jobs-spinner" aria-hidden="true"></span></button>
        <div class="dropdown-menu notification-menu hidden" id="jobsMenu">
          <div class="dropdown-head"><div><strong>Jobs</strong><span id="jobsCount">Loading…</span></div></div>
          <div class="notification-menu-list" id="jobsMenuList"><div class="fm-empty-hint">Loading jobs…</div></div>
        </div>
      </div>
      <div class="topbar-menu">
        <button class="icon-btn" id="notificationTrigger" type="button" title="Notifications" aria-label="Notifications" aria-haspopup="true" aria-expanded="false" aria-controls="notificationMenu"><i data-lucide="bell"></i><span class="dot-badge hidden" id="notificationDot"></span></button>
        <div class="dropdown-menu notification-menu hidden" id="notificationMenu">
          <div class="dropdown-head"><div><strong>Notifications</strong><span id="notificationCount">Loading…</span></div><button class="btn btn-ghost btn-sm" type="button" id="notificationReadAll">Mark all as read</button></div>
          <div class="notification-menu-list" id="notificationMenuList"><div class="fm-empty-hint">Loading notifications…</div></div>
          <a class="dropdown-foot" href="<?= e(url('notifications')) ?>">View all notifications <i data-lucide="arrow-right" aria-hidden="true"></i></a>
        </div>
      </div>
      <div class="topbar-menu">
        <button class="avatar" id="accountTrigger" type="button" title="<?= e($userName . ' · ' . $roleLabel) ?>" aria-label="Account menu for <?= e($userName) ?>" aria-haspopup="true" aria-expanded="false" aria-controls="accountMenu"><?= e(strtoupper(substr($userName !== '' ? $userName : 'U', 0, 2))) ?></button>
        <div class="dropdown-menu account-menu hidden" id="accountMenu">
          <div class="dropdown-head"><div><strong><?= e($userName) ?></strong><span>Signed in as <?= e($roleLabel) ?></span></div></div>
          <div class="menu-list">
            <a class="menu-item" href="<?= e(url('account')) ?>"><i data-lucide="user-round-cog" aria-hidden="true"></i>My account &amp; password</a>
            <button class="menu-item" type="button" data-theme-toggle><i data-lucide="sun-moon" aria-hidden="true"></i>Switch theme</button>
            <?php if (role_can('system.power')): ?>
            <button class="menu-item" type="button" data-power-action="reboot"><i data-lucide="rotate-ccw" aria-hidden="true"></i>Restart server</button>
            <button class="menu-item danger" type="button" data-power-action="poweroff"><i data-lucide="power" aria-hidden="true"></i>Shut down server</button>
            <?php endif; ?>
            <form method="post" action="<?= e(url('logout')) ?>" style="margin:0"><?= csrf_field() ?><button class="menu-item danger" type="submit"><i data-lucide="log-out" aria-hidden="true"></i>Sign out</button></form>
          </div>
        </div>
      </div>
    </header>

    <main class="page<?= $active === 'files' ? ' page-file-manager' : ($active === 'file-edit' ? ' page-file-editor' : '') ?>" id="main" tabindex="-1">
      <?php if ($helperState !== 'ok' && $active !== 'file-edit'): ?>
      <div class="notice notice-warning helper-banner" role="status">
        <i data-lucide="shield-alert"></i>
        <div style="min-width:0;flex:1">
          <?php if ($helperState === 'outdated'): ?>
          <strong>The privileged helper is older than this panel version</strong>
          <div>The panel was updated but <span class="mono">/usr/local/bin/nebula-helper</span> was not, so newer actions (such as backup restore and archive extraction) fail until it is reinstalled.</div>
          <?php else: ?>
          <strong><?= $helperState === 'missing' ? 'The privileged helper is not installed' : 'The privileged helper is installed but the panel cannot run it' ?></strong>
          <div>Websites, Domains, DNS, SSL, PHP, Databases, Email, Backups, Docker, SSH keys and File Manager changes need <span class="mono">nebula-helper</span><?= $helperState === 'missing' ? ', which normally lives at <span class="mono">/usr/local/bin/nebula-helper</span>' : ', but its sudo rule in <span class="mono">/etc/sudoers.d/nebula-panel</span> is missing or wrong' ?>. Those pages show “helper not installed” until this is fixed.</div>
          <?php endif; ?>
          <?php if ($helperFix): ?>
          <details class="helper-fix">
            <summary>How to fix it</summary>
            <p>On the server, as root, re-run the installer for this version. It reinstalls the helper and its sudo rule and keeps your data:</p>
            <div class="cmd-line"><code><?= e($helperFix['reinstall']) ?></code><button class="btn btn-secondary btn-sm" type="button" data-copy-text="<?= e($helperFix['reinstall']) ?>"><i data-lucide="copy"></i>Copy</button></div>
            <p>Or repair only the <?= $helperState === 'missing' ? 'helper and its sudo rule' : ($helperState === 'outdated' ? 'helper' : 'sudo rule') ?>:</p>
            <?php if ($helperState === 'missing' || $helperState === 'outdated'): ?><div class="cmd-line"><code><?= e($helperFix['helper']) ?></code><button class="btn btn-secondary btn-sm" type="button" data-copy-text="<?= e($helperFix['helper']) ?>"><i data-lucide="copy"></i>Copy</button></div><?php endif; ?>
            <?php if ($helperState !== 'outdated'): ?><div class="cmd-line"><code><?= e($helperFix['sudoers']) ?></code><button class="btn btn-secondary btn-sm" type="button" data-copy-text="<?= e($helperFix['sudoers']) ?>"><i data-lucide="copy"></i>Copy</button></div><?php endif; ?>
            <p>Then reload this page. <a href="<?= e(url('diagnostics')) ?>">Diagnostics</a> re-checks every privilege.</p>
          </details>
          <?php elseif (current_role() !== 'admin'): ?>
          <div style="margin-top:4px">Ask an administrator to fix it.</div>
          <?php endif; ?>
        </div>
      </div>
      <?php endif; ?>
      <?php if ($flashWarning !== ''): ?>
      <div class="notice notice-warning" role="alert" style="margin-bottom:16px"><i data-lucide="triangle-alert"></i><div><?= e($flashWarning) ?> <a href="<?= e(url('account')) ?>#mfa">My account</a></div></div>
      <?php endif; ?>
      <?php
      // Everything above that touches the session is done. Release its lock, so
      // a page that takes a while does not hold up every other request (live
      // metrics, jobs, other tabs) from the same browser.
      if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
      require $__view;
      ?>
    </main>
  </div>
</div>

<!-- Command palette -->
<div class="cmdk-overlay hidden" id="cmdk">
  <div class="cmdk" aria-label="Search pages">
    <div class="cmdk-input"><i data-lucide="search" aria-hidden="true" style="width:16px;height:16px;color:var(--text-tertiary)"></i><input id="cmdkInput" placeholder="Search pages, websites, mailboxes, databases…" autocomplete="off" aria-label="Search pages and features" aria-controls="cmdkList"></div>
    <div class="cmdk-list" id="cmdkList" role="listbox">
      <?php foreach (nebula_modules() as $route => $m): ?>
        <?php if (!role_route_allowed($route)) continue; ?>
        <div class="cmdk-item" role="option" data-href="<?= e(url($route)) ?>" data-label="<?= e(strtolower($m[1] . ' ' . $m[2] . ' ' . ($m[3] ?? ''))) ?>">
          <i data-lucide="<?= e($m[0]) ?>" aria-hidden="true"></i><span><?= e($m[1]) ?></span>
          <span class="cmdk-section"><?= e($m[2]) ?></span>
        </div>
      <?php endforeach; ?>
      <div class="cmdk-item" role="option" data-href="<?= e(url('account')) ?>" data-label="my account password profile sign in">
        <i data-lucide="user-round-cog" aria-hidden="true"></i><span>My account</span><span class="cmdk-section">Account</span>
      </div>
      <div class="cmdk-empty hidden" id="cmdkEmpty">Nothing matches your search.</div>
    </div>
  </div>
</div>

<div class="toast-stack" id="toastStack" role="status" aria-live="polite"></div>
<script nonce="<?= e(csp_nonce()) ?>">window.NEBULA_PAGE = window.NEBULA_PAGE || <?= js_json($active) ?>;</script>
<script src="<?= e(asset('app.js')) ?>"></script>
</body>
</html>
