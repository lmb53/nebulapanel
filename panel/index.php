<?php
/**
 * Nebula Panel — front controller.
 * Routes via ?r=<route>:
 *   - public:   setup, login, logout
 *   - api:      api/<name>  -> api/<name>.php  (self-contained, emits JSON)
 *   - pages:    <route>     -> views/<route>.php (wrapped in the shell)
 * Assets are served statically by the web server.
 */

require __DIR__ . '/lib/bootstrap.php';

// Parameters are used as strings throughout; "?path[]=x" is not a valid one.
$_GET = array_filter($_GET, 'is_string');
$_POST = array_filter($_POST, 'is_string');
$route = $_GET['r'] ?? 'dashboard';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// --------------------------------------------------------------------------
// Public routes (no auth): setup + login + logout
// --------------------------------------------------------------------------
switch ($route) {
    case 'setup':
        if (is_setup_complete()) {
            redirect('login');
        }
        $error = null;
        if ($method === 'POST') {
            csrf_check();
            // A typo here would lock the operator out: the token is single-use.
            if ((string) ($_POST['password'] ?? '') !== (string) ($_POST['password_confirm'] ?? '')) {
                render('setup', ['error' => 'The passwords do not match.', 'username' => (string) ($_POST['username'] ?? '')], false);
                return;
            }
            $res = create_admin(
                $_POST['username'] ?? '',
                $_POST['password'] ?? '',
                $_POST['bootstrap_token'] ?? ''
            );
            if ($res['ok']) {
                // create_admin() stores the trimmed name; log in with the same.
                attempt_login(trim((string) $_POST['username']), (string) $_POST['password']);
                redirect('setup-wizard');
            }
            $error = $res['error'];
        }
        render('setup', ['error' => $error, 'username' => (string) ($_POST['username'] ?? '')], false);
        return;

    case 'login':
        if (!is_setup_complete()) {
            redirect('setup');
        }
        if (is_logged_in()) {
            redirect('dashboard');
        }
        $error = null;
        if ($method === 'POST') {
            csrf_check();
            $loginName = (string) ($_POST['username'] ?? '');
            $retry = reserve_login_attempt(null, login_form_key($loginName));
            if ($retry > 0) {
                http_response_code(429);
                header('Retry-After: ' . $retry);
                audit('login', 'rate limited');
                $minutes = max(1, (int) ceil($retry / 60));
                $error = 'Too many sign-in attempts. Try again in ' . $minutes . ' minute' . ($minutes === 1 ? '' : 's') . '.';
                $locked = true;
            } elseif (($login = attempt_login($loginName, $_POST['password'] ?? '')) === 'mfa') {
                redirect('login-2fa');
            } elseif ($login === true) {
                redirect('dashboard');
            } else {
                audit('login', 'failed for ' . ($_POST['username'] ?? '?'));
                $error = 'Invalid username or password.';
            }
        }
        render('login', ['error' => $error, 'username' => (string) ($_POST['username'] ?? ''), 'locked' => $locked ?? false], false);
        return;

    case 'login-2fa':
        require_once APP_ROOT . '/lib/mod_mfa.php';
        if (is_logged_in()) {
            redirect('dashboard');
        }
        $pending = $_SESSION['mfa_pending'] ?? null;
        if (!is_array($pending) || time() - (int) ($pending['at'] ?? 0) > MFA_LOGIN_TTL) {
            unset($_SESSION['mfa_pending']);
            redirect('login', ['expired' => 1]);
        }
        $error = null;
        if ($method === 'POST' && in_array((string) ($_GET['passkey'] ?? ''), ['options', 'verify'], true)) {
            // Passkey second step (JSON, from the sign-in page's script).
            csrf_check();
            require_once APP_ROOT . '/lib/mod_passkeys.php';
            $throttleKey = 'mfa:' . (int) $pending['uid'];
            if ($_GET['passkey'] === 'options') {
                $options = passkey_login_options((int) $pending['uid']);
                json_out($options ? ['ok' => true, 'options' => $options] : ['ok' => false, 'error' => 'No passkey is available for this account here.'], $options ? 200 : 400);
            }
            if (($retry = reserve_login_attempt(null, $throttleKey)) > 0) {
                json_out(['ok' => false, 'error' => 'Too many attempts. Try again in ' . max(1, (int) ceil($retry / 60)) . ' minutes.'], 429);
            }
            $res = passkey_login_verify((int) $pending['uid'], (int) $pending['version'], read_json_body(65536));
            if (!empty($res['ok'])) {
                record_login_attempt(true, null, $throttleKey);
                login_establish($res['user'], true);
                audit('login', 'success (two-factor passkey ' . $res['passkey'] . ')');
                json_out(['ok' => true, 'redirect' => url('dashboard')]);
            }
            usleep(300000);
            $_SESSION['mfa_pending']['tries'] = (int) ($pending['tries'] ?? 0) + 1;
            audit('login', 'two-factor passkey rejected');
            if ($_SESSION['mfa_pending']['tries'] >= MFA_LOGIN_MAX_TRIES) {
                unset($_SESSION['mfa_pending']);
                json_out(['ok' => false, 'error' => 'Too many attempts. Sign in again.', 'redirect' => url('login', ['expired' => 1])], 400);
            }
            json_out(['ok' => false, 'error' => (string) ($res['error'] ?? 'The passkey was not accepted.')], 400);
        }
        if ($method === 'POST') {
            csrf_check();
            if (!empty($_POST['cancel'])) {
                unset($_SESSION['mfa_pending']);
                redirect('login');
            }
            $throttleKey = 'mfa:' . (int) $pending['uid'];
            $retry = reserve_login_attempt(null, $throttleKey);
            if ($retry > 0) {
                http_response_code(429);
                header('Retry-After: ' . $retry);
                audit('login', 'two-factor rate limited');
                $error = 'Too many attempts. Try again in ' . max(1, (int) ceil($retry / 60)) . ' minutes.';
            } else {
                $res = mfa_login_verify((int) $pending['uid'], (int) $pending['version'], (string) ($_POST['code'] ?? ''));
                if (!empty($res['ok'])) {
                    record_login_attempt(true, null, $throttleKey);
                    login_establish($res['user'], true);
                    audit('login', 'success (two-factor ' . ($res['method'] === 'recovery' ? 'recovery code' : 'app code') . ')');
                    if ($res['method'] === 'recovery') {
                        $_SESSION['flash_warning'] = 'You signed in with a recovery code. ' . count((array) ($res['user']['mfa']['recovery'] ?? [])) . ' remain — generate new ones on your account page.';
                    }
                    redirect('dashboard');
                }
                usleep(300000);
                $_SESSION['mfa_pending']['tries'] = (int) ($pending['tries'] ?? 0) + 1;
                audit('login', 'two-factor code rejected');
                if ($_SESSION['mfa_pending']['tries'] >= MFA_LOGIN_MAX_TRIES) {
                    unset($_SESSION['mfa_pending']);
                    redirect('login', ['expired' => 1]);
                }
                $error = (string) ($res['error'] ?? 'That code is not valid.');
            }
        }
        $hasPasskeys = false;
        foreach (panel_users() as $candidate) {
            if ((int) ($candidate['id'] ?? 0) === (int) $pending['uid']) { $hasPasskeys = !empty($candidate['mfa']['passkeys']); break; }
        }
        render('login-2fa', ['error' => $error, 'hasPasskeys' => $hasPasskeys], false);
        return;

    case 'deploy-hook':
        // Push-to-deploy webhook from a Git host: authenticated by the site's
        // secret in the URL, never by a session. POST only.
        if ($method !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit('POST required');
        }
        require_once APP_ROOT . '/lib/mod_api.php';
        require_once APP_ROOT . '/lib/mod_sites.php';
        require_once APP_ROOT . '/lib/mod_git.php';
        $hookHeaders = [];
        foreach (['x-hub-signature-256', 'x-hub-signature', 'x-gitea-signature', 'x-gogs-signature', 'x-forgejo-signature', 'x-gitlab-token'] as $hookHeader) {
            $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $hookHeader));
            if (isset($_SERVER[$serverKey])) { $hookHeaders[$hookHeader] = (string) $_SERVER[$serverKey]; }
        }
        $hookBody = (string) file_get_contents('php://input', false, null, 0, 26 * 1048576);
        $hook = git_hook_receive((string) ($_GET['site'] ?? ''), $hookHeaders, $hookBody, (string) ($_GET['token'] ?? ''));
        json_out(array_diff_key($hook, ['status' => true]), (int) $hook['status']);
        return;

    case 'logout':
        if ($method !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit('POST required');
        }
        csrf_check();
        logout_user();
        redirect('login');
        return;
}

// --------------------------------------------------------------------------
// Bearer API authentication happens before the session guard. Tokens have an
// identity, role, expiry and endpoint scopes, and never use CSRF.
// --------------------------------------------------------------------------
if (strpos($route, 'api/') === 0) {
    // API-token helpers are also needed to distinguish an ordinary browser
    // session from a bearer-authenticated request during scope enforcement.
    // Load them for every API route, not only when an Authorization header is
    // present; otherwise normal session API calls fatal before reaching the
    // endpoint or the structured error handler.
    require_once APP_ROOT . '/lib/mod_api.php';
}
if (strpos($route, 'api/') === 0
    && preg_match('/^Bearer\s+(.+)$/i', (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''), $bearer)
    && !api_token_authenticate(trim($bearer[1]))) {
        json_out(['ok' => false, 'error' => 'Invalid or expired bearer token.'], 401);
}

require_auth(strpos($route, 'api/') === 0);

// --------------------------------------------------------------------------
// First-run provisioning wizard (standalone full-screen, auth required).
// --------------------------------------------------------------------------
if ($route === 'setup-wizard') {
    require_capability('panel.provision');
    render('setup-wizard', [], false);
    return;
}

// One-time, HMAC-signed phpMyAdmin signon handoff. Authentication is still
// required, and database credentials are transferred server-side via a
// dedicated PHP session rather than exposed in the URL.
if ($route === 'pma-signon') {
    require_capability('phpmyadmin.use');
    require APP_ROOT . '/lib/mod_pma.php';
    pma_accept_signon((string) ($_GET['token'] ?? ''));
}

// --------------------------------------------------------------------------
// JSON API routes: api/<name> -> api/<name>.php
// --------------------------------------------------------------------------
if (strpos($route, 'api/') === 0) {
    // API calls can be concurrent (metrics + health + page actions). Release
    // PHP's per-session file lock once authentication/timeout checks are done.
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $versioned = str_starts_with($route, 'api/v1/');
    $name = $versioned ? substr($route, 7) : substr($route, 4);
    $file = APP_ROOT . '/api/' . $name . '.php';
    if (preg_match('/^[a-z0-9_-]+$/', $name) && is_file($file)) {
        try {
            if (!can_access_api($name, $method)) {
                json_out(['ok' => false, 'error' => 'Your role does not have permission for this action.'], 403);
            }
            if (is_api_token_authenticated() && !api_token_scope_allows($name, $method)) {
                json_out(['ok' => false, 'error' => 'The bearer token does not allow this endpoint.'], 403);
            }
            require $file;
        } catch (Throwable $error) {
            $safeMessage = redact_secrets($error->getMessage());
            error_log('API ' . $name . ' failed [' . request_id() . ']: ' . $safeMessage
                . ' in ' . basename($error->getFile()) . ':' . $error->getLine());
            $result = [
                'ok' => false,
                'error' => $safeMessage !== '' ? $safeMessage : 'Internal API error.',
                'code' => 'internal_error',
                'request_id' => request_id(),
            ];
            if (($_GET['stream'] ?? '') === '1') {
                if (!headers_sent()) { stream_json_start(); }
                stream_json_event(['type' => 'result', 'result' => $result]);
                exit;
            }
            json_out($result, 500);
        }
        return;
    }
    json_out(['ok' => false, 'error' => 'Unknown endpoint'], 404);
}

// --------------------------------------------------------------------------
// Special: streaming file download (not a rendered page).
// --------------------------------------------------------------------------
if ($route === 'file-download') {
    require_capability('files.manage');
    require APP_ROOT . '/lib/files.php';
    $abs = fm_resolve($_GET['path'] ?? '');
    if ($abs === null || !is_file($abs) || !is_readable($abs)) {
        http_response_code(404);
        exit('Not found');
    }
    if (($_GET['inline'] ?? '') === '1') {
        // Image preview in the details pane: safe raster types only.
        $mime = fm_preview_mime($abs);
        if ($mime === null) {
            http_response_code(415);
            exit('No preview for this file type');
        }
        send_download($abs, $mime, true);
        return;
    }
    fm_record_recent(fm_rel($abs));
    audit('file.download', fm_rel($abs));
    send_download($abs, 'application/octet-stream');
    return;
}

if ($route === 'db-export-download') {
    require_capability('databases.manage');
    require APP_ROOT . '/lib/mod_db.php';
    $abs = db_export_resolve((string) ($_GET['file'] ?? ''));
    if ($abs === null) {
        http_response_code(404);
        exit('Not found');
    }
    audit('db.export.download', basename($abs));
    send_download($abs, 'application/gzip');
    return;
}

if ($route === 'backup-download') {
    require_capability('backups.manage');
    require APP_ROOT . '/lib/mod_backups.php';
    $abs = backup_resolve($_GET['file'] ?? '');
    if ($abs === null || !is_file($abs)) {
        http_response_code(404);
        exit('Not found');
    }
    audit('backup.download', basename($abs));
    send_download($abs, 'application/gzip');
    return;
}

// --------------------------------------------------------------------------
// HTML page routes: views load their own data.
// --------------------------------------------------------------------------
if (is_page_route($route)) {
    if (!role_route_allowed($route)) {
        http_response_code(403);
        render('error', ['errorCode' => 403], true);
        return;
    }
    // Panel self-update lives as a tab of the Updates page.
    if ($route === 'selfupdate') {
        render('updates', ['updatesTab' => 'panel'], true);
        return;
    }
    render($route, [], true);
    return;
}

http_response_code(404);
render('error', ['errorCode' => 404], true);
