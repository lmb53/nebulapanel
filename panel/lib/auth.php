<?php
/**
 * Authentication: first-run setup, login, logout, guards.
 * Accounts are stored (hashed) in data/panel-users.json; data/admin.json only
 * matters for installs that predate it.
 */

function admin_file(): string
{
    return DATA_DIR . '/admin.json';
}

function panel_users_file(): string
{
    return DATA_DIR . '/panel-users.json';
}

/** Roles intentionally describe access to panel features, not Linux accounts. */
function panel_roles(): array
{
    return [
        'admin' => ['label' => 'Administrator', 'description' => 'Full panel access, including users, updates and settings.'],
        'operator' => ['label' => 'Operator', 'description' => 'Reads operational state and controls the fixed service allowlist; root-equivalent features remain administrator-only.'],
        'developer' => ['label' => 'Developer', 'assignable' => false, 'description' => 'Not assignable yet: per-website ownership is still to come, so this role is read-only. Existing developer accounts keep working.'],
        'auditor' => ['label' => 'Auditor', 'description' => 'Read-only access to dashboards, services, logs and diagnostics.'],
    ];
}

function panel_users(): array
{
    if (is_file(panel_users_file())) {
        $users = @json_decode((string) @file_get_contents(panel_users_file()), true);
        // Fail closed when the store cannot be read. Falling back to the
        // first-run admin.json would revive an old password without its
        // second factor (nebula-recovery reset-admin repairs a damaged store).
        return is_array($users) && is_array($users['users'] ?? null) ? array_map('panel_user_normalize', $users['users']) : [];
    }
    // Installs from before multiple panel users existed.
    $admin = @json_decode((string) @file_get_contents(admin_file()), true);
    if (!is_array($admin) || empty($admin['username']) || empty($admin['hash'])) { return []; }
    return [panel_user_normalize([
        'id' => 1, 'username' => (string) $admin['username'], 'hash' => (string) $admin['hash'],
        'role' => 'admin', 'enabled' => true, 'created' => (string) ($admin['created'] ?? date('c')),
    ])];
}

function panel_user_normalize(array $user): array
{
    $user['session_version'] = max(1, (int) ($user['session_version'] ?? 1));
    $user['enabled'] = !isset($user['enabled']) || (bool) $user['enabled'];
    $user['role'] = isset(panel_roles()[(string) ($user['role'] ?? '')]) ? (string) $user['role'] : 'auditor';
    return $user;
}

function with_panel_users_lock(callable $callback)
{
    return with_file_lock('panel-users.lock', $callback, ['ok' => false, 'error' => 'Could not lock the panel user store.']);
}

function save_panel_users(array $users): bool
{
    return write_json_file(panel_users_file(), ['version' => 1, 'users' => array_values($users)]);
}

function panel_user_public(array $user): array
{
    return [
        'id' => (int) ($user['id'] ?? 0), 'username' => (string) ($user['username'] ?? ''),
        'role' => (string) ($user['role'] ?? 'auditor'), 'enabled' => !isset($user['enabled']) || (bool) $user['enabled'],
        'created' => (string) ($user['created'] ?? ''), 'last_login' => (string) ($user['last_login'] ?? ''),
        'mfa' => !empty($user['mfa']['secret']) && !empty($user['mfa']['enabled_at']),
    ];
}

function panel_password_hash(string $password): string|false
{
    if (defined('PASSWORD_ARGON2ID')) {
        return password_hash($password, PASSWORD_ARGON2ID, [
            'memory_cost' => 65536,
            'time_cost' => 4,
            'threads' => 2,
        ]);
    }
    return password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
}

function panel_password_needs_rehash(string $hash): bool
{
    return defined('PASSWORD_ARGON2ID')
        ? password_needs_rehash($hash, PASSWORD_ARGON2ID, ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 2])
        : password_needs_rehash($hash, PASSWORD_BCRYPT, ['cost' => 12]);
}

/** Local password baseline used for setup, panel users, and password changes. */
function panel_password_error(string $password, string $username = ''): ?string
{
    if (strlen($password) < 12 || strlen($password) > 1024) {
        return 'Password must be between 12 and 1024 characters.';
    }
    $normal = strtolower(preg_replace('/[^a-z0-9]/i', '', $password) ?? '');
    $common = [
        'password', 'password123', 'password1234', 'admin123456',
        'administrator', 'letmein123456', 'qwerty123456', 'welcome123456',
        'changeme1234', '123456789012',
    ];
    if (in_array($normal, $common, true)) {
        return 'Choose a password that is not in the local common-password list.';
    }
    $userNormal = strtolower(preg_replace('/[^a-z0-9]/i', '', $username) ?? '');
    if (strlen($userNormal) >= 3 && str_contains($normal, $userNormal)) {
        return 'Password must not contain the username.';
    }
    return null;
}

function panel_user_create(string $username, string $password, string $role): array
{
    $username = trim($username);
    if (!preg_match('/^[A-Za-z0-9_.-]{3,64}$/', $username)) return ['ok' => false, 'error' => 'Username must be 3-64 letters, numbers, dots, dashes, or underscores.'];
    if (($passwordError = panel_password_error($password, $username)) !== null) return ['ok' => false, 'error' => $passwordError];
    if (!isset(panel_roles()[$role])) return ['ok' => false, 'error' => 'Invalid role.'];
    if ((panel_roles()[$role]['assignable'] ?? true) === false) return ['ok' => false, 'error' => 'That role cannot be assigned yet.'];
    return with_panel_users_lock(function () use ($username, $password, $role): array {
        $users = panel_users();
        // Saving over a store that could not be read would drop every account.
        if (!$users) { return ['ok' => false, 'error' => 'The panel user store could not be read.']; }
        foreach ($users as $user) {
            if (strcasecmp((string) ($user['username'] ?? ''), $username) === 0) {
                return ['ok' => false, 'error' => 'That username already exists.'];
            }
        }
        $ids = array_map(fn($user) => (int) ($user['id'] ?? 0), $users);
        $users[] = [
            'id' => $ids ? max($ids) + 1 : 1,
            'username' => $username,
            'hash' => panel_password_hash($password),
            'role' => $role,
            'enabled' => true,
            'created' => date('c'),
            'session_version' => 1,
        ];
        if (!save_panel_users($users)) { return ['ok' => false, 'error' => 'Could not save the panel user.']; }
        audit('panel_user.create', $username . ' (' . $role . ')');
        return ['ok' => true];
    });
}

function panel_user_update(int $id, string $role, bool $enabled, string $password = ''): array
{
    if (!isset(panel_roles()[$role])) return ['ok' => false, 'error' => 'Invalid role.'];
    $res = with_panel_users_lock(function () use ($id, $role, $enabled, $password): array {
        $users = panel_users();
        $found = false;
        foreach ($users as &$user) {
            if ((int) ($user['id'] ?? 0) !== $id) { continue; }
            if (($user['role'] ?? '') !== $role && (panel_roles()[$role]['assignable'] ?? true) === false) {
                return ['ok' => false, 'error' => 'That role cannot be assigned yet.'];
            }
            if ((int) ($_SESSION['uid'] ?? 0) === $id && (!$enabled || $role !== 'admin')) {
                return ['ok' => false, 'error' => 'You cannot disable or demote your own active administrator account.'];
            }
            if ($password !== '' && ($passwordError = panel_password_error($password, (string) ($user['username'] ?? ''))) !== null) {
                return ['ok' => false, 'error' => $passwordError];
            }
            $changed = ($user['role'] ?? '') !== $role || (bool) ($user['enabled'] ?? true) !== $enabled || $password !== '';
            $user['role'] = $role;
            $user['enabled'] = $enabled;
            if ($password !== '') { $user['hash'] = panel_password_hash($password); }
            // Signs the user out everywhere when their access or password changes.
            if ($changed) { $user['session_version'] = max(1, (int) ($user['session_version'] ?? 1)) + 1; }
            $found = true;
            break;
        }
        unset($user);
        if (!$found) { return ['ok' => false, 'error' => 'Panel user not found.']; }
        // A bearer token has no session account, so the self-demotion guard
        // above cannot protect the last administrator on its own.
        if (!array_filter($users, fn($user) => ($user['role'] ?? '') === 'admin' && !empty($user['enabled']))) {
            return ['ok' => false, 'error' => 'At least one enabled administrator is required.'];
        }
        if (!save_panel_users($users)) { return ['ok' => false, 'error' => 'Could not save the panel user.']; }
        // Setting your own password here must not sign out the session that did it.
        if ((int) ($_SESSION['uid'] ?? 0) === $id) {
            foreach ($users as $saved) {
                if ((int) ($saved['id'] ?? 0) === $id) { session_persist(['session_version' => (int) $saved['session_version']]); break; }
            }
        }
        audit('panel_user.update', 'id ' . $id . ' (' . $role . ', ' . ($enabled ? 'enabled' : 'disabled') . ')');
        return ['ok' => true, 'password_changed' => $password !== ''];
    });
    if (!empty($res['ok']) && !empty($res['password_changed'])) {
        require_once APP_ROOT . '/lib/mod_api.php';
        api_tokens_revoke_owner($id, 'password reset by an administrator');
    }
    unset($res['password_changed']);
    return $res;
}

function panel_user_delete(int $id): array
{
    if ((int) ($_SESSION['uid'] ?? 0) === $id) return ['ok' => false, 'error' => 'You cannot delete your own active account.'];
    $res = with_panel_users_lock(function () use ($id): array {
        $users = panel_users();
        $next = array_values(array_filter($users, fn($user) => (int) ($user['id'] ?? 0) !== $id));
        if (count($next) === count($users)) { return ['ok' => false, 'error' => 'Panel user not found.']; }
        $admins = array_filter($next, fn($user) => ($user['role'] ?? '') === 'admin' && (!isset($user['enabled']) || $user['enabled']));
        if (!$admins) { return ['ok' => false, 'error' => 'At least one enabled administrator is required.']; }
        if (!save_panel_users($next)) { return ['ok' => false, 'error' => 'Could not save the panel users.']; }
        audit('panel_user.delete', 'id ' . $id);
        return ['ok' => true];
    });
    if (!empty($res['ok'])) {
        // Their tokens already stop authenticating; remove them from the list too.
        require_once APP_ROOT . '/lib/mod_api.php';
        api_tokens_revoke_owner($id, 'account deleted');
    }
    return $res;
}


function current_role(): string
{
    if (function_exists('is_api_token_authenticated') && is_api_token_authenticated()) {
        global $apiAuthRole;
        return (string) ($apiAuthRole ?? 'auditor');
    }
    return (string) ($_SESSION['role'] ?? 'auditor');
}

function role_can(string $capability, ?string $role = null): bool
{
    $role = $role ?? current_role();
    if ($role === 'admin') { return true; }
    $common = ['dashboard.read','services.read','logs.read','sysinfo.read','diagnostics.read','notifications.read'];
    $caps = $role === 'operator'
        ? array_merge($common, ['services.control'])
        : $common;
    return in_array($capability, $caps, true);
}

function require_capability(string $capability): void
{
    if (role_can($capability)) { return; }
    if (function_exists('is_json_request') && is_json_request()) {
        json_out(['ok' => false, 'error' => 'Your role does not have permission for this action.'], 403);
    }
    http_response_code(403);
    exit('Forbidden');
}

/** Clear the route of items (health alerts, notifications) the current role cannot open. */
function items_linkable_for_role(array $items): array
{
    return array_map(static function ($item) {
        if (is_array($item) && isset($item['route']) && !role_route_allowed((string) $item['route'])) {
            $item['route'] = null;
        }
        return $item;
    }, $items);
}

function role_route_allowed(string $route, ?string $role = null): bool
{
    $role = $role ?? current_role();
    if ($role === 'admin') return true;
    return in_array($route, ['dashboard','services','service','logs','sysinfo','diagnostics','notifications','account'], true);
}

function api_route_owner(string $name): string
{
    $map = ['metrics'=>'dashboard','metrics-history'=>'dashboard','health'=>'dashboard','processes'=>'dashboard','file-upload'=>'files','file-state'=>'files','file-save'=>'files','file-rename'=>'files','file-op'=>'files','file-mkfile'=>'files','file-mkdir'=>'files','file-chmod'=>'files','file-compress'=>'files','file-extract'=>'files','file-delete'=>'files','file-trash'=>'files','file-tree'=>'files','file-upload-chunk'=>'files','file-search'=>'files','sites'=>'websites','git'=>'websites','compose'=>'docker','fail2ban'=>'firewall','audit'=>'firewall','modsecurity'=>'firewall','provision'=>'apps','pma'=>'phpmyadmin','selfupdate'=>'selfupdate','jobs'=>'dashboard','search'=>'dashboard'];
    return $map[$name] ?? $name;
}

function can_access_api(string $name, string $method): bool
{
    // Every signed-in person may manage their own account (password change),
    // including read-only roles; bearer tokens may not.
    if ($name === 'account') {
        return !(function_exists('is_api_token_authenticated') && is_api_token_authenticated());
    }
    // Read/dismissed notification state is per person, so read-only roles
    // may change their own (it changes nothing on the server).
    if ($name === 'notifications') {
        return true;
    }
    if (!role_route_allowed(api_route_owner($name))) return false;
    if ($method !== 'GET' && current_role() === 'auditor') return false;
    return true;
}

/** Has an admin account been created yet? */
function is_setup_complete(): bool
{
    return is_file(panel_users_file()) || is_file(admin_file());
}

function bootstrap_file(): string
{
    return DATA_DIR . '/bootstrap.json';
}

/** Create the admin account (first-run only). */
function create_admin(string $username, string $password, string $bootstrapToken = ''): array
{
    $username = trim($username);
    if (!preg_match('/^[A-Za-z0-9_.-]{3,64}$/', $username)) {
        return ['ok' => false, 'error' => 'Username must be 3–64 letters, numbers, dots, dashes, or underscores.'];
    }
    if (($passwordError = panel_password_error($password, $username)) !== null) {
        return ['ok' => false, 'error' => $passwordError];
    }
    $bootstrap = @json_decode((string) @file_get_contents(bootstrap_file()), true);
    if (!is_array($bootstrap)
        || empty($bootstrap['hash'])
        || (int) ($bootstrap['expires_at'] ?? 0) < time()
        || !hash_equals((string) $bootstrap['hash'], hash('sha256', $bootstrapToken))) {
        audit('setup.denied', 'invalid or expired bootstrap token');
        return ['ok' => false, 'error' => 'The bootstrap token is invalid or expired. Re-run the installer to issue a new one.'];
    }
    $hash = panel_password_hash($password);
    if ($hash === false) {
        return ['ok' => false, 'error' => 'Could not hash the password.'];
    }
    $lock = @fopen(DATA_DIR . '/setup.lock', 'c');
    if ($lock === false || !@flock($lock, LOCK_EX)) {
        if (is_resource($lock)) { @fclose($lock); }
        return ['ok' => false, 'error' => 'Could not lock the setup process. Check data directory permissions.'];
    }
    if (is_setup_complete()) {
        @flock($lock, LOCK_UN);
        fclose($lock);
        return ['ok' => false, 'error' => 'The administrator account has already been created.'];
    }
    $data = [
        'username' => $username,
        'hash'     => $hash,
        'created'  => date('c'),
    ];
    $ok = write_json_file(admin_file(), $data)
        && save_panel_users([panel_user_normalize(['id'=>1,'username'=>$username,'hash'=>$hash,'role'=>'admin','enabled'=>true,'created'=>$data['created']])]);
    @flock($lock, LOCK_UN);
    fclose($lock);
    if (!$ok) {
        return ['ok' => false, 'error' => 'Could not write ' . admin_file() . ' — check permissions.'];
    }
    @unlink(bootstrap_file());
    audit('setup.complete', $username);
    return ['ok' => true];
}

function login_attempts_file(): string
{
    return DATA_DIR . '/login_attempts.json';
}

/** Each address may make this many times the per-account attempt budget. */
const LOGIN_IP_ATTEMPT_MULTIPLIER = 4;
/** One account may receive this many times the budget from all addresses together. */
const LOGIN_ACCOUNT_ATTEMPT_MULTIPLIER = 6;

/**
 * The address a throttle is keyed on. IPv6 clients usually control a whole
 * /64, so counting single addresses there would let one client rotate
 * through billions of them.
 */
function login_throttle_ip(string $ip): string
{
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $packed = @inet_pton($ip);
        if ($packed !== false && strlen($packed) === 16) {
            return bin2hex(substr($packed, 0, 8)) . '::/64';
        }
    }
    return $ip;
}

function login_ip_key(string $ip): string
{
    return 'ip:' . hash('sha256', login_throttle_ip($ip));
}

/**
 * The throttle key for a name typed into the sign-in form. Other checks use
 * keys such as "mfa:1" in the same store; without this, anyone could use up
 * an account's second-factor budget by "signing in" as that key.
 */
function login_form_key(string $username): string
{
    return str_replace(':', '_', $username);
}

function login_pair_key(string $ip, string $username): string
{
    return hash('sha256', login_throttle_ip($ip) . "\0" . strtolower(trim($username)));
}

function login_account_key(string $username): string
{
    return 'acct:' . hash('sha256', strtolower(trim($username)));
}

/** Drop attempts older than the window; returns the pruned store. */
function login_attempts_prune(array $data, int $window): array
{
    $cutoff = time() - $window;
    foreach ($data as $k => $attempts) {
        $data[$k] = is_array($attempts)
            ? array_values(array_filter($attempts, fn($ts) => (int) $ts > $cutoff)) : [];
        if (!$data[$k]) { unset($data[$k]); }
    }
    return $data;
}

/** Run $mutator over the attempt store under an exclusive lock. */
function login_attempts_mutate(callable $mutator, $locked)
{
    global $config;
    $window = max(60, (int) ($config['login_window'] ?? 600));
    $path = login_attempts_file();
    $handle = @fopen($path, 'c+');
    if ($handle === false || !@flock($handle, LOCK_EX)) {
        if (is_resource($handle)) { @fclose($handle); }
        return $locked;
    }
    $data = json_decode((string) stream_get_contents($handle), true);
    $data = login_attempts_prune(is_array($data) ? $data : [], $window);
    $result = $mutator($data, $window);
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, (string) json_encode($data));
    fflush($handle);
    @flock($handle, LOCK_UN);
    fclose($handle);
    @chmod($path, 0600);
    return $result;
}

/** Seconds until a bucket with $max attempts frees a slot (0 = free now). */
function login_bucket_retry(array $attempts, int $max, int $window): int
{
    if (count($attempts) < $max) { return 0; }
    return max(1, ((int) $attempts[count($attempts) - $max] + $window) - time());
}

/** Return seconds until another login is allowed (0 means allowed). */
function login_retry_after(?string $ip = null, string $username = ''): int
{
    global $config;
    $ip = $ip ?? client_ip();
    $max = max(1, (int) ($config['login_max_attempts'] ?? 5));
    $window = max(60, (int) ($config['login_window'] ?? 600));
    $data = @json_decode((string) @file_get_contents(login_attempts_file()), true);
    $data = login_attempts_prune(is_array($data) ? $data : [], $window);
    return login_bucket_retry($data[login_pair_key($ip, $username)] ?? [], $max, $window);
}

/**
 * Atomically reserve one attempt, returning retry seconds when blocked.
 * Three budgets apply: address+account, the address alone (so one client
 * cannot cycle through usernames), and the account alone (so a distributed
 * guess at one account is slowed too). $accountBudget=false skips the last
 * one for keys that are not usernames.
 */
function reserve_login_attempt(?string $ip = null, string $username = '', bool $accountBudget = true): int
{
    global $config;
    $ip = $ip ?? client_ip();
    $max = max(1, (int) ($config['login_max_attempts'] ?? 5));
    return (int) login_attempts_mutate(static function (array &$data, int $window) use ($ip, $username, $max, $accountBudget): int {
        $pair = login_pair_key($ip, $username);
        $ipKey = login_ip_key($ip);
        $acct = login_account_key($username);
        $retry = max(
            login_bucket_retry($data[$pair] ?? [], $max, $window),
            login_bucket_retry($data[$ipKey] ?? [], $max * LOGIN_IP_ATTEMPT_MULTIPLIER, $window),
            $accountBudget && $username !== '' ? login_bucket_retry($data[$acct] ?? [], $max * LOGIN_ACCOUNT_ATTEMPT_MULTIPLIER, $window) : 0
        );
        if ($retry === 0) {
            $data[$pair][] = time();
            $data[$ipKey][] = time();
            if ($accountBudget && $username !== '') { $data[$acct][] = time(); }
        }
        return $retry;
    }, max(60, (int) ($config['login_window'] ?? 600))); // fail closed if the store is unavailable
}

function record_login_attempt(bool $success, ?string $ip = null, string $username = ''): void
{
    $ip = $ip ?? client_ip();
    login_attempts_mutate(static function (array &$data) use ($success, $ip, $username): void {
        $pair = login_pair_key($ip, $username);
        if (!$success) {
            $data[$pair][] = time();
            return;
        }
        unset($data[$pair]);
        // Only failures should count against the shared budgets; give back
        // the slots reserve_login_attempt() took for this login.
        foreach ([login_ip_key($ip), login_account_key($username)] as $key) {
            if (!empty($data[$key])) {
                array_pop($data[$key]);
                if (!$data[$key]) { unset($data[$key]); }
            }
        }
    }, null);
}

/**
 * Throttle a re-authentication (current-password or second-factor check for
 * a sensitive change). Returns an error message when blocked.
 */
function reauth_throttle_error(string $purpose = 'reauth'): ?string
{
    $retry = reserve_login_attempt(null, $purpose . ':' . (int) ($_SESSION['uid'] ?? 0), false);
    if ($retry <= 0) { return null; }
    return 'Too many attempts. Try again in ' . max(1, (int) ceil($retry / 60)) . ' minute' . ($retry > 60 ? 's' : '') . '.';
}

function reauth_succeeded(string $purpose = 'reauth'): void
{
    record_login_attempt(true, null, $purpose . ':' . (int) ($_SESSION['uid'] ?? 0));
}

/** A hash to verify against when no account matches, so timing does not reveal valid names. */
function login_dummy_hash(): string
{
    static $hash = null;
    if ($hash === null) {
        $file = DATA_DIR . '/login-dummy.hash';
        $stored = (string) @file_get_contents($file);
        if ($stored === '' || panel_password_needs_rehash($stored)) {
            $stored = (string) panel_password_hash(bin2hex(random_bytes(16)));
            @file_put_contents($file, $stored, LOCK_EX);
            @chmod($file, 0600);
        }
        $hash = $stored;
    }
    return $hash;
}

/**
 * Attempt a password login. Returns true when signed in, 'mfa' when the
 * account still has to pass the two-factor step, false on failure.
 */
function attempt_login(string $username, string $password): bool|string
{
    if (!is_setup_complete()) {
        return false;
    }
    $matched = null;
    $wanted = strtolower(trim($username));
    foreach (panel_users() as $candidate) {
        // Usernames are unique case-insensitively, so match them that way too.
        if (hash_equals(strtolower((string) ($candidate['username'] ?? '')), $wanted)) { $matched = $candidate; break; }
    }
    // Always run one full password hash, even for unknown accounts, so the
    // response time does not reveal which usernames exist.
    $hash = is_array($matched) && !empty($matched['hash']) ? (string) $matched['hash'] : login_dummy_hash();
    $passwordOk = password_verify($password, $hash) && is_array($matched)
        && (!isset($matched['enabled']) || (bool) $matched['enabled']) && !empty($matched['hash']);
    if (!$passwordOk) {
        // Constant-ish delay to blunt brute force / timing.
        usleep(300000);
        return false;
    }
    // Re-read and update under the same lock so a concurrent disable, password
    // reset, role change, or login cannot be silently overwritten here.
    $loginUpdate = with_panel_users_lock(function () use ($matched, $password): array {
        $users = panel_users();
        foreach ($users as &$candidate) {
            if ((int) ($candidate['id'] ?? 0) !== (int) ($matched['id'] ?? 0)) { continue; }
            if (empty($candidate['enabled']) || empty($candidate['hash']) || !password_verify($password, (string) $candidate['hash'])) {
                unset($candidate);
                return ['ok' => false];
            }
            if (panel_password_needs_rehash((string) $candidate['hash'])) {
                $candidate['hash'] = panel_password_hash($password);
            }
            $candidate['last_login'] = date('c');
            $fresh = $candidate;
            unset($candidate);
            if (!save_panel_users($users)) { return ['ok' => false]; }
            return ['ok' => true, 'user' => $fresh];
        }
        unset($candidate);
        return ['ok' => false];
    });
    if (empty($loginUpdate['ok'])) { return false; }
    $matched = $loginUpdate['user'];
    record_login_attempt(true, null, $username);
    require_once APP_ROOT . '/lib/mod_mfa.php';
    if (mfa_user_enabled($matched)) {
        // The password was right; the session is not signed in until the
        // second factor is verified on the login-2fa step.
        if (session_status() === PHP_SESSION_ACTIVE) { session_regenerate_id(true); }
        $_SESSION = [];
        $_SESSION['mfa_pending'] = [
            'uid' => (int) ($matched['id'] ?? 0),
            'version' => max(1, (int) ($matched['session_version'] ?? 1)),
            'at' => time(),
            'tries' => 0,
        ];
        audit('login', 'password accepted, awaiting two-factor code for ' . ($matched['username'] ?? '?'));
        return 'mfa';
    }
    login_establish($matched);
    audit('login', 'success');
    return true;
}

/** Seconds a sign-in (or a password re-check) counts as recent for sensitive changes. */
const RECENT_AUTH_WINDOW = 900;

/**
 * Sensitive account changes (API tokens, panel users) need a browser session
 * that proved its password recently, so a stolen or forgotten-open session
 * cannot quietly mint long-lived credentials. Bearer tokens may never do
 * these. Answers 403 {code: reauth_required} for the browser to prompt.
 */
function require_recent_auth(): void
{
    if (function_exists('is_api_token_authenticated') && is_api_token_authenticated()) {
        json_out(['ok' => false, 'error' => 'API tokens cannot manage tokens or panel users. Use a signed-in browser session.'], 403);
    }
    if ((int) ($_SESSION['uid'] ?? 0) > 0 && time() - (int) ($_SESSION['auth_at'] ?? 0) <= RECENT_AUTH_WINDOW) {
        return;
    }
    $mfa = false;
    foreach (panel_users() as $user) {
        if ((int) ($user['id'] ?? 0) === (int) ($_SESSION['uid'] ?? 0)) {
            $mfa = !empty($user['mfa']['secret']) && !empty($user['mfa']['enabled_at']);
            break;
        }
    }
    json_out(['ok' => false, 'error' => 'Confirm your password to continue.', 'code' => 'reauth_required',
        'reauth' => ['mfa' => $mfa, 'message' => 'For your security, confirm your password before changing API tokens or panel users.']], 403);
}

/** Verify the password (and second factor) again and mark the session as recently authenticated. */
function reauthenticate_session(string $password, string $code): array
{
    require_once APP_ROOT . '/lib/mod_mfa.php';
    $uid = (int) ($_SESSION['uid'] ?? 0);
    $res = mfa_update_user($uid, static function (array &$user) use ($password, $code) {
        if (empty($user['enabled'])) { return 'Your account is disabled.'; }
        return mfa_reauth($user, $password, $code);
    });
    if (empty($res['ok'])) {
        usleep(300000);
        return ['ok' => false, 'error' => (string) ($res['error'] ?? 'That did not match.')];
    }
    session_persist(['auth_at' => time()]);
    audit('session.reauth');
    return ['ok' => true];
}

/** Turn the current session into a signed-in session for $user. */
function login_establish(array $user, bool $mfaVerified = false): void
{
    if (session_status() === PHP_SESSION_ACTIVE) { session_regenerate_id(true); }
    $_SESSION = [];
    $_SESSION['uid'] = (int) ($user['id'] ?? 1);
    $_SESSION['username'] = (string) ($user['username'] ?? '');
    $_SESSION['role'] = (string) ($user['role'] ?? 'auditor');
    $_SESSION['session_version'] = max(1, (int) ($user['session_version'] ?? 1));
    $_SESSION['last_seen'] = time();
    $_SESSION['created_at'] = time();
    $_SESSION['rotated_at'] = time();
    $_SESSION['auth_at'] = time();
    $_SESSION['mfa_verified'] = $mfaVerified;
    require_once APP_ROOT . '/lib/mod_sessions.php';
    session_registry_register();
}

/**
 * Write values into the caller's session even after index.php has released
 * the session lock (it does so before every API endpoint). Without this a
 * $_SESSION write made by an endpoint is silently discarded.
 */
function session_persist(array $values): void
{
    $reopened = false;
    if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) {
        $reopened = @session_start();
    }
    foreach ($values as $key => $value) {
        $_SESSION[$key] = $value;
    }
    if ($reopened) {
        session_write_close();
    }
}

function refresh_session_identity(): void
{
    $uid = (int) ($_SESSION['uid'] ?? 0);
    $matched = null;
    foreach (panel_users() as $user) {
        if ((int) ($user['id'] ?? 0) === $uid) { $matched = $user; break; }
    }
    $expected = max(1, (int) ($matched['session_version'] ?? 1));
    $actual = max(1, (int) ($_SESSION['session_version'] ?? 1));
    if (!$matched || empty($matched['enabled']) || $expected !== $actual) {
        logout_user();
        return;
    }
    $_SESSION['username'] = (string) $matched['username'];
    $_SESSION['role'] = (string) ($matched['role'] ?? 'auditor');
}

function logout_user(): void
{
    if (!empty($_SESSION['username'])) {
        audit('logout');
    }
    if (!empty($_SESSION['sid_token']) && function_exists('session_registry_forget')) {
        session_registry_forget((string) $_SESSION['sid_token']);
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000, 'path' => $p['path'], 'domain' => $p['domain'],
            'secure' => $p['secure'], 'httponly' => $p['httponly'], 'samesite' => $p['samesite'] ?? 'Lax',
        ]);
    }
    session_destroy();
}

function current_user(): ?string
{
    if (function_exists('is_api_token_authenticated') && is_api_token_authenticated()) {
        global $apiAuthLabel;
        return 'token:' . (string) $apiAuthLabel;
    }
    return $_SESSION['username'] ?? null;
}

function is_logged_in(): bool
{
    return !empty($_SESSION['uid'])
        || (function_exists('is_api_token_authenticated') && is_api_token_authenticated());
}

/**
 * Guard: require an authenticated session or bounce to login/setup. API
 * callers get a JSON 401 instead of an HTML login page they cannot parse.
 */
function require_auth(bool $json = false): void
{
    if (!is_setup_complete()) {
        if ($json) {
            json_out(['ok' => false, 'error' => 'Panel setup has not been completed.', 'login' => url('setup')], 401);
        }
        redirect('setup');
    }
    if (!is_logged_in()) {
        if ($json) {
            json_out(['ok' => false, 'error' => 'Your session has expired. Sign in again.', 'login' => url('login')], 401);
        }
        redirect('login');
    }
}
