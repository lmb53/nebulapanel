# Nebula Panel — PHP Web Control Panel

A pre-production, self-hosted server control panel. The repository's application source
lives in the clearly named `panel/` directory. Installation copies those files
to a random URL prefix on first install. Without a domain, the quick installer
uses the server IP with a self-signed HTTPS certificate; set `LOCAL_ONLY=1` to
require an SSH port-forward.

> The random directory name is not a security boundary. Browsers will warn once
> about the domainless self-signed certificate. Add `DOMAIN` for publicly
> trusted HTTPS, restrict `ADMIN_IP`, or set `LOCAL_ONLY=1`.

## Quick install

On a fresh **Ubuntu 22.04 or 24.04** box, one command installs and configures
everything (Nginx + PHP-FPM, the panel, sudoers rules, the privileged helper,
firewall). The first run creates a random directory at
`/var/www/html/<random-prefix>/`; later runs reuse that active installation and
retain its private runtime state:

```bash
curl -fsSL https://raw.githubusercontent.com/lmb53/nebulapanel/main/install.sh | sudo env SOURCE=remote bash
```

With a panel domain and an administrator IP allowlist:

```bash
curl -fsSL https://raw.githubusercontent.com/lmb53/nebulapanel/main/install.sh | sudo env SOURCE=remote DOMAIN=panel.example.com ADMIN_IP=203.0.113.7 bash
```

The downloaded bootstrap resolves `REPO_REF` through GitHub and installs the
archive for that exact commit. For a reproducible or audited deployment, pin
both URLs to the same reviewed commit:

```bash
REVIEWED_COMMIT=<40-character-commit-sha>
curl -fsSL "https://raw.githubusercontent.com/lmb53/nebulapanel/${REVIEWED_COMMIT}/install.sh" |
  sudo env SOURCE=remote REPO_REF="${REVIEWED_COMMIT}" bash
```

Alternatively, install from a checked-out copy:

```bash
git clone https://github.com/lmb53/nebulapanel.git
cd nebulapanel
git checkout <reviewed-tag-or-commit>
sudo DOMAIN=panel.example.com ADMIN_IP=203.0.113.7 ./install.sh
```

The installer prints the URL, filesystem path, and a single-use one-hour
bootstrap token. Use that token to create the administrator account and run the
provisioning wizard. An unset `PANEL_PREFIX` reuses an existing active install and generates a
random one only on the first run. Set `PANEL_PREFIX=random` to deliberately rotate
the URL (runtime state is migrated), or use a fixed name. Options (env vars):
`PANEL_PREFIX`, `PANEL_PHP` (default `8.5`, or `system`), `WEBROOT`, `ADMIN_IP`, `DOMAIN`, `LOCAL_ONLY`, `FM_ROOT`, `REPO`, `REPO_REF`
(see [install.sh](install.sh)).

> The `main` one-liner is intentionally convenient and follows the current
> branch. Pin a reviewed commit when reproducibility or supply-chain assurance
> matters. Remote refs are resolved before the immutable archive is fetched.

## What works

| Feature | Status |
|---|---|
| Token-gated first-run setup (Argon2id where available) + login/logout | ✅ |
| **Two-factor sign-in** — authenticator-app codes (TOTP: Google Authenticator, 1Password, Authy…) with QR setup, ten single-use recovery codes, replay protection, and an administrator reset; **passkeys** (Touch ID, Windows Hello, phones, security keys) as a faster second factor | ✅ |
| Session idle/absolute expiry, rotation, CSRF, account/IP throttling, structured audit | ✅ |
| **Active sessions** — see every browser signed in to your account (device, address, last activity) and sign out one or all others | ✅ |
| **Dashboard** — live charts plus 6-hour / 24-hour / 7-day CPU, memory and disk history, load, services, top processes and actionable health alerts (including SSL certificates about to expire) | ✅ |
| **Alerts** — email or webhook (Slack, Discord, ntfy, generic JSON) notifications for low disk or inodes on any filesystem, memory and swap pressure, failed services, old or failing (including off-site) backups, expiring certificates and panel problems; notifies on change after a configurable delay, with reminders and recovery messages; email through local sendmail or an SMTP relay | ✅ |
| **Services** — tabbed per-instance manager, virtual hosts, logs, start / stop / restart + boot state | ✅ sudo |
| **Install Apps** — install apache2/redis/mariadb/fail2ban/ModSecurity + extra PHP versions with live output, each shown with its official brand logo. Every install runs in its own systemd unit, so a closed tab, a timeout or a PHP-FPM restart cannot leave dpkg half-configured; an interrupted dpkg is repaired automatically before the next install. Apache runs as a loopback backend (127.0.0.1:8080) beside Nginx | ✅ sudo/helper |
| **Updates** — list upgradable, update one/all, full upgrade with a preview of added/removed packages, autoremove, and **automatic security updates** (unattended-upgrades, optional reboot time) | ✅ sudo |
| **Users & RBAC** — panel accounts with administrator/operator/developer/auditor roles, plus system-account inventory | ✅ |
| **SSH Keys** — list/add/revoke authorized keys for interactive users | ✅ helper |
| **Cron** — administrator-only CRUD on the panel account's crontab | ✅ |
| **Security** — UFW status, enable/disable, add/delete rules, plus a **Fail2Ban** tab showing every jail's counters, the live banned-IP list with one-click unban, manual ban, and recent ban activity, and a **ModSecurity** tab (OWASP Core Rule Set WAF for nginx: blocking / detection-only / off, with nginx-validated switching and recent findings) | ✅ sudo/helper |
| **Logs** — journalctl per-unit + `/var/log` file tails | ✅ |
| **Websites** — immutable IDs, confined roots, per-site Unix/FPM identity, usage, TLS, Git deploy (HTTPS or SSH deploy key, push-to-deploy webhook), www/redirect and per-site PHP limits, **scheduled tasks** run as the site user, chrooted **SFTP** access, and **clone to a staging domain** with database copies; deletion takes a final backup, then archives to root-owned trash. Each site has its own page with Overview, Domain & DNS, SSL, PHP, Databases, Files, Scheduled tasks and Backups tabs | ✅ helper |
| **Domains + DNS** — authoritative BIND zones and record CRUD for panel-managed domains | ✅ helper |
| **SSL** — list / issue / renew / delete certbot certificates + validated custom PEM upload | ✅ helper |
| **PHP** — per-version ini settings (memory_limit, upload size…) + modules | ✅ helper |
| **Databases** — website-owned MariaDB/MySQL DB/user CRUD, passwords, read-only/full grants, export/import (chunked upload) and per-database quick access | ✅ sudo |
| **phpMyAdmin** — one-click install + password-free, short-lived signed per-database signon, served on its own origin (port 2096) and rebuilt from its package after every update | ✅ helper |
| **Email** — one-click Postfix + Dovecot + OpenDKIM mail server, virtual mailboxes & aliases, per-domain **DKIM** keys, copy-ready **MX / SPF / DKIM / DMARC** records (auto-publish to panel DNS zones), a **statistics dashboard** (sent/received/bounced/rejected, per-day chart, top senders & recipients, mailbox storage) and one-click **Roundcube** webmail | ✅ helper |
| **Docker** — create/control containers with their published ports, view container logs, pull/remove/prune images, manage volumes and networks, **Compose stacks (editable docker-compose.yml, deploy/pull/restart/logs, one-click Compose install when the CLI plugin is missing)** and a one-click **App Store** of popular self-hosted apps with official brand logos | ✅ sudo |
| **File Manager** — expandable tree previews, browse/pinned/recent, recoverable trash (restore, delete permanently, empty), create **and extract** archives (.zip, .tar, .tar.gz, .tar.bz2, .tar.xz — upload a zip and unpack it into `public/`), popup multi-tab editor, search, image preview, ownership, permissions and resumable drag-drop upload of files and folders up to 1 GB | ✅ helper |
| **Diagnostics** — environment + per-privilege sudo checks with fix hints | ✅ |
| **Backups** — website files plus a `mysqldump` of every linked database, **restore** (into the original site or a re-created one, with an automatic safety copy first), nightly or weekly **schedule** with keep-the-last-N retention, **server configuration** backups, **encrypted off-site copies** to S3-compatible storage, verify / download / delete | ✅ helper |
| **Terminal** — audited non-interactive command runner | ✅ |
| **System Info** — OS, kernel, CPU, RAM, disk, network, plus **Restart server / Shut down** for administrators (also in the account menu; refused while packages are installing unless confirmed) | ✅ helper |
| **Panel updates** — self-update from GitHub (check + apply), fetched and verified by the root helper itself, optionally requiring signed commits, as the *Nebula Panel* tab of **Updates** | ✅ |
| **Settings** — panel name, session timeout, health thresholds, alerts · **My account** — password, two-factor sign-in and active sessions for every role · searchable, filterable **audit log** with CSV/JSON export under **Security** | ✅ |
| **Notifications** — live operational inbox, top-bar dropdown, mark-read and delete state | ✅ |
| **Bearer API** — named, scoped, expiring, optionally IP-bound tokens under `api/v1`, owned by the person who creates them (never above their role) | ✅ |

Rows marked **sudo** are routed through the root-owned validating helper; no
tool receives a direct wildcard sudo grant. The panel is modular: each feature is `lib/mod_<x>.php` +
`views/<x>.php` (+ `api/<x>.php`), registered in `lib/modules.php`.

Metrics read Linux `/proc` and use `systemctl`, so **run this on the Linux VPS**.
On macOS/Windows the pages load but most metrics show `n/a`.

The initial versioned API contract is in [`docs/openapi.yaml`](docs/openapi.yaml).

## Requirements

- Linux VPS (Ubuntu/Debian assumed)
- PHP 8.0+ with FPM, and `proc_open` enabled (default)
- Nginx or Apache

## Screenshots

The panel follows your operating system's light or dark preference until you
pick a theme with the moon/sun button. Fonts are bundled, so nothing is loaded
from third-party servers.

| Dark | Light |
|---|---|
| ![Dashboard, dark theme](docs/screenshots/dashboard-dark.png) | ![Dashboard, light theme](docs/screenshots/dashboard-light.png) |
| ![Services, dark theme](docs/screenshots/services-dark.png) | ![File Manager, light theme](docs/screenshots/file-manager-light.png) |
| ![Install Apps, dark theme](docs/screenshots/install-apps-dark.png) | ![Security, light theme](docs/screenshots/security-light.png) |
| ![Command palette (Ctrl/Cmd+K)](docs/screenshots/command-palette-dark.png) | ![Sign in](docs/screenshots/sign-in-dark.png) |

On phones the sidebar becomes a labelled drawer:

<p>
  <img src="docs/screenshots/mobile-dashboard-light.png" alt="Dashboard on a phone" width="260">
  <img src="docs/screenshots/mobile-navigation-light.png" alt="Navigation drawer on a phone" width="260">
</p>

## Development checks

Run every suite before deploying (it exits non-zero if any fails and points to
the failing suite's log):

```bash
bash tests/run-all.sh
```

It runs the smoke, security, robustness, regression, session and end-to-end HTTP suites
(the last against PHP's built-in server), the helper contract and sandbox
tests, ShellCheck at warning level, and JavaScript syntax checks. CI also lints
every PHP file and checks that the icon subset is current
(`node tools/build-icons.js` after adding an icon). Do not leave
`/usr/local/bin/nebula-helper` installed on a development machine while testing:
the suites then exercise the real helper.

## Repairing an existing installation

Re-running the corrected installer with the same prefix repairs the helper and
sudoers rules without replacing `data/` (accounts, settings, backups, and audit
history are preserved). For example:

```bash
git fetch --tags
git checkout <reviewed-tag-or-commit>
sudo PANEL_PREFIX=5cc813be4cbdf4b3c35be176 ./install.sh
```

Use the prefix from your current `/var/www/html/<prefix>/` path. Omitting it
intentionally creates a separate random installation.

Re-running also repairs the panel's Nginx block as the explicit
`default_server`. This matters after adding a hosted website: requests made by
bare server IP continue to reach the panel instead of whichever domain vhost
Nginx loaded first.

## Install

Use `install.sh`; a manual copy misses the dedicated panel/webapp/site FPM
pools, root-owned site registry, broker policy, bootstrap token, and Nginx
confinement. Review the script and pin the source commit before running it.

### Nginx

```nginx
# Inside your server { } block. No rewrites needed — routing is query-param based.
location /RANDOM_PREFIX/ {
    index index.php;
    try_files $uri $uri/ /RANDOM_PREFIX/index.php$is_args$args;
}
location ~ ^/RANDOM_PREFIX/(api|data|lib|views|bin)/ { deny all; return 404; }
location = /RANDOM_PREFIX/config.php { deny all; return 404; }
location ~ \.php$ {
    include snippets/fastcgi-php.conf;
    fastcgi_pass unix:/run/php/nebula-panel.sock;
}
```

### Apache

`mod_php` or PHP-FPM + the bundled `.htaccess` files deny direct access to
`api/`, `data/`, `bin/`, `lib/`, `views/`, and `config.php`. Ensure
`AllowOverride All` for the directory.

## Privileges (sudoers)

Several modules drive tools that need root. The installer writes one rule to
`/etc/sudoers.d/nebula-panel`:

```
nebula-panel ALL=(root) NOPASSWD: /usr/local/bin/nebula-helper *
```

The root-owned helper accepts fixed actions, validates resource IDs and
arguments again at the privilege boundary, and confines site paths with
root-owned filesystem identity state. Docker remains root-equivalent, so
Docker, package, database, site, file, cron, firewall, terminal, and related
operations are administrator-only.

Modules whose tool/sudo rule is missing degrade gracefully: read-only status
still shows and actions return a clear permission error in the UI.

### The privileged helper (`nebula-helper`)

Website provisioning, SSL, and phpMyAdmin install need to write nginx configs,
create docroots, and run certbot — operations that would otherwise require a
broad `tee`/`ln`/`mkdir`/`certbot` sudo grant. Instead the installer deploys a
single **root-owned** script to `/usr/local/bin/nebula-helper` with one tight
sudoers rule:

```
nebula-panel ALL=(root) NOPASSWD: /usr/local/bin/nebula-helper *
```

The helper accepts only a fixed set of validated subcommands covering site,
certificate, DNS, PHP, File Manager, phpMyAdmin, and panel-update operations and
re-validates every argument itself. It lives **outside** the web-writable tree
and is root-owned, so web identities cannot alter it. A self-update names only
a commit: the helper fetches, checks and installs that release (helper
included) itself; re-run `install.sh` when installer-owned FPM, Nginx, account,
or sudoers configuration changes.

## First run

1. Visit the HTTPS URL printed by the installer, or use its loopback URL through
   an SSH port-forward.
2. Enter the single-use bootstrap token and create the admin username + password.
3. Then the **provisioning wizard** opens: pick the services to install (MariaDB,
   a PHP version, phpMyAdmin, Redis, Fail2Ban, Certbot, Docker, …). It installs
   each in order with live progress, via apt + the privileged helper. You can
   skip and add more later from **Install Apps**.
4. You're in. Credentials and RBAC state are hashed into `data/panel-users.json`.

For local account recovery, run `sudo nebula-recovery reset-admin`. It updates
the administrator with Argon2id, turns off their two-factor sign-in (for a lost
phone) and revokes existing sessions without exposing
setup publicly. `sudo nebula-recovery issue-bootstrap` rotates the one-hour
single-use setup token when initialization has not yet completed.

## Background scheduler, backups and alerts

The installer adds a systemd timer, `nebula-panel-scheduler.timer`, that runs
`bin/scheduler.php` every five minutes as the panel user. Each run:

- records a CPU / memory / disk / load sample for the dashboard's history
  charts (kept for 8 days);
- runs the **backup schedule** when its slot has passed (Backups → Schedule:
  nightly or weekly at a chosen hour, all or selected websites, with or
  without databases) and then deletes scheduled archives beyond *keep the
  last N* per website — manual and pre-restore safety copies are never pruned.
  It can also back up the server configuration, and copies new archives
  off-site when Backups → Off-site copies is on;
- evaluates the dashboard health checks and sends **alerts** (Settings →
  Alerts) when something changes: a new problem, a warning that becomes
  critical, a reminder while it persists, and a recovery message.

Check it with `systemctl list-timers nebula-panel-scheduler.timer` and run it
once by hand with `sudo -u nebula-panel php <panel-dir>/bin/scheduler.php`.
If the timer stops, the dashboard shows “Background scheduler stopped” with the
command that re-enables it.

**Database dumps.** A backup includes every database linked to the website on
the Databases page, dumped with `mysqldump --single-transaction` into
`databases/<name>.sql` inside the archive. **Restore** verifies the archive's
checksum, takes a safety backup of the current site (unless you opt out),
replaces `public/` as the site's own Unix user, and drops and re-imports each
selected database. To recover a deleted website, re-create it with the same
domain and restore the archive into it.

**Alert email** is sent through the server's local mail system (`sendmail`,
which the Email page installs) or through an SMTP relay set under Settings →
Alerts; otherwise use a webhook. ntfy topics take a
plain topic URL such as `https://ntfy.sh/my-server-alerts`.

**Two-factor sign-in** is per account under My account. An administrator can
reset another user's 2FA from Users; `sudo nebula-recovery reset-admin` clears
it for a locked-out administrator.

## Email

The **Email** page (Hosting section) runs a complete self-hosted mail server
with as little configuration as possible:

1. **Install & configure mail server** — one click installs and wires up
   **Postfix** (SMTP + TLS-required submission on 587), **Dovecot** (implicit
   TLS IMAP 993 / POP3S 995 with SASL), and **OpenDKIM** (signing milter). Mailboxes
   are *virtual* and file-backed — there is no SQL to configure. When UFW is
   active the standard mail ports are opened automatically.
2. **Add a mail domain**, then create **mailboxes** (full-address + password) and
   **aliases / forwarders** on it. Every change regenerates the Postfix and
   Dovecot maps atomically through the privileged helper, so the panel and the
   running server never drift. Passwords are stored only as SHA-512 crypt hashes.
3. **DKIM** keys are generated per domain automatically. The page shows the
   ready-to-paste **MX, SPF, DKIM, and DMARC** DNS records; for domains that are
   panel-managed authoritative zones you can **publish them to DNS in one click**
   (long DKIM keys are split into valid 255-byte TXT chunks). For externally
   hosted DNS, copy each record with the copy button.
4. **Roundcube webmail** installs to its own random URL on the web-app port
   (2096, a separate origin from the panel) with one click,
   pre-configured against this server's local IMAP/SMTP with zero-config SQLite
   storage. Users sign in with their full email address and mailbox password.
5. **Stats** aggregates the Postfix/Dovecot logs and the maildirs on disk:
   messages sent, received, bounced, deferred and rejected, mailbox logins and
   failed logins, current queue depth, a per-day delivery chart, top senders and
   recipients, per-mailbox storage, and the most recent delivery problems with
   the SMTP reason behind each one.

The page is tabbed (Overview · Stats · Mailboxes · Aliases · DNS & DKIM ·
Webmail). The
**Reconfigure / repair** button on the Overview tab re-applies the
Postfix/Dovecot/OpenDKIM configuration — use it if mail clients or webmail can't
log in after an upgrade.

> Deliverable mail also needs correct **reverse DNS (PTR)** for the server IP and
> an unblocked outbound port 25 — both are set at your hosting provider, not in
> the panel. The mail stack runs entirely through `nebula-helper`, so re-run
> `install.sh` first if the helper is missing.

## Hardening (do this before exposing it)

- **HTTPS** — required away from loopback. Monitor certificate renewal.
- **IP allow-list** the location block to your admin IPs.
- **Rate-limit** `/<random-prefix>/?r=login` (nginx `limit_req` or fail2ban).
- If TLS terminates at a reverse proxy, add only that proxy's IP to
  `trusted_proxies` in `config.php`; forwarded headers are ignored otherwise.
- Keep `'debug' => false` in `config.php`.
## Architecture

```
panel/             source directory; installed under a random public name
  index.php         front controller — ?r=<route>: public / api/<x> / page views
  config.php        panel name, fm_root, service whitelist, timeouts
  lib/
    bootstrap.php   sessions, config (+ data/settings.json overrides), includes
    helpers.php     url()/asset()/e()/json_out()/csrf/render()/audit()/read_json_body()
    auth.php        setup, login, logout, guards
    sys.php         /proc metrics, run_cmd(), sudo_cmd(), has_cmd()
    modules.php     nav + route registry (single source of truth)
    files.php       path-safe file manager backend
    mod_*.php       one backend per feature (cron, firewall, db, docker, …)
  api/
    <x>.php         one JSON endpoint per feature (drop-in: ?r=api/<x>)
  views/
    layout.php      shell; <x>.php self-loads its data and renders
  assets/           style.css, app.js (exposes window.Nebula for view scripts)
  data/             panel-users.json, settings.json, audit.log, backups/ (web-denied)
```

**Adding a module** = drop `lib/mod_x.php` + `views/x.php` (+ `api/x.php`) and add
one row to `lib/modules.php`. No edits to the router or nav needed.

Routing is query-param based (`?r=...`) so it works identically under Nginx,
Apache, and `php -S` with **zero rewrite rules**. Page views self-load their
data; API endpoints are self-contained files that emit JSON via `json_out()`.

## Self-update (Panel Updates page)

The **Panel Updates** page checks the configured GitHub repo (`config.php` →
`repo` / `repo_ref`, default `lmb53/nebulapanel@main`) and can apply updates
in place:

1. Compares the deployed commit SHA (recorded in `data/version.json` at install)
   against the latest commit via the GitHub API.
2. On **Update now**: resolves the configured ref to an immutable commit,
   downloads that commit, validates archive paths and PHP syntax, then asks the
   root-owned helper to take a required snapshot and deploy it while preserving
   `data/` and `config.php`.

The installer keeps application code root-owned and only `data/` writable by the
dedicated `nebula-panel` process. Notes:
- `config.php` is intentionally **not** overwritten, so new config keys from an
  update won't appear automatically — diff it against the repo after a major
  update. Runtime prefs (panel name, timeout) live in `data/settings.json` and
  are unaffected.
- Roll back by extracting the pre-update snapshot from `data/backups/`.
- Pin `repo_ref` to a tag/commit for reproducible, reviewed updates.
- Existing installations must re-run `install.sh` once to install the hardened
  update helper and `/etc/nebula-panel/panel-root` confinement file.

## Still to build (natural next steps)

- **Websites** — staged releases, rollback, wildcard certificates, Apache mode
- **Recovery** — SFTP backup destinations, mailbox backups and tested drills
- **Authentication** — passwordless passkey sign-in and step-up checks
- **Live PTY terminal** — real interactive shell (needs a WebSocket sidecar)
```
