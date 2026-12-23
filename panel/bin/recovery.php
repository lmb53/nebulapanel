<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || (function_exists('posix_geteuid') && posix_geteuid() !== 0)) {
    fwrite(STDERR, "Run this recovery command locally as root.\n");
    exit(1);
}

$root = dirname(__DIR__);
$data = $root . '/data';
$command = $argv[1] ?? '';
if (!is_dir($data)) {
    fwrite(STDERR, "Panel data directory is missing.\n");
    exit(1);
}

// Files are handed to the panel's own account: written root-owned, the panel
// could no longer read its user store after a reset.
$dataOwner = (int) @fileowner($data);
$dataGroup = (int) @filegroup($data);
$atomic = static function (string $path, array $value) use ($dataOwner, $dataGroup): void {
    $tmp = tempnam(dirname($path), '.recovery-');
    if ($tmp === false || file_put_contents($tmp, json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX) === false) {
        throw new RuntimeException('Could not stage recovery state.');
    }
    chmod($tmp, 0600);
    if ($dataOwner > 0 && (!@chown($tmp, $dataOwner) || !@chgrp($tmp, $dataGroup))) {
        @unlink($tmp);
        throw new RuntimeException('Could not hand recovery state to the panel account.');
    }
    if (!rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('Could not replace recovery state.');
    }
};

try {
    if ($command === 'issue-bootstrap') {
        $token = bin2hex(random_bytes(32));
        $atomic($data . '/bootstrap.json', ['hash'=>hash('sha256',$token),'expires_at'=>time()+3600]);
        echo "Bootstrap token (single-use, one hour): $token\n";
        exit(0);
    }
    if ($command !== 'reset-admin') {
        fwrite(STDERR, "Usage: nebula-recovery reset-admin | issue-bootstrap\n");
        exit(2);
    }
    $username = trim((string) fgets(STDIN));
    $password = rtrim((string) fgets(STDIN), "\r\n");
    if (!preg_match('/^[A-Za-z0-9_.-]{3,64}$/', $username) || strlen($password) < 12 || strlen($password) > 1024) {
        throw new RuntimeException('Username or password does not meet the panel baseline.');
    }
    $normal = strtolower(preg_replace('/[^a-z0-9]/i','',$password) ?? '');
    $userNormal = strtolower(preg_replace('/[^a-z0-9]/i','',$username) ?? '');
    if (in_array($normal,['password','password123','password1234','admin123456','administrator','letmein123456','qwerty123456','welcome123456','changeme1234','123456789012'],true)
        || (strlen($userNormal)>=3 && str_contains($normal,$userNormal))) {
        throw new RuntimeException('Password is in the local common-password policy or contains the username.');
    }
    $hash = password_hash($password, PASSWORD_ARGON2ID, ['memory_cost'=>65536,'time_cost'=>4,'threads'=>2]);
    if ($hash === false) throw new RuntimeException('Password hashing failed.');
    // The panel may be saving a sign-in at this moment.
    $lock = @fopen($data . '/panel-users.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) throw new RuntimeException('Could not lock the panel user store.');
    if ($dataOwner > 0) { @chown($data . '/panel-users.lock', $dataOwner); @chgrp($data . '/panel-users.lock', $dataGroup); }
    $path = $data . '/panel-users.json';
    $stored = json_decode((string) @file_get_contents($path), true);
    $users = is_array($stored['users'] ?? null) ? $stored['users'] : [];
    $index = null;
    // The account of that name, else the first administrator (who is renamed):
    // two accounts must never end up sharing a name.
    foreach ($users as $i=>$user) {
        if (strcasecmp((string)($user['username']??''), $username) === 0) { $index=$i; break; }
        if ($index === null && ($user['role']??'') === 'admin') { $index=$i; }
    }
    $record = $index === null ? ['id'=>max(array_merge([0], array_map(static fn($u) => (int) ($u['id'] ?? 0), $users))) + 1,'created'=>date('c')] : $users[$index];
    $record['username']=$username;$record['hash']=$hash;$record['role']='admin';$record['enabled']=true;
    $record['session_version']=max(1,(int)($record['session_version']??1))+1;$record['updated']=date('c');
    // A reset is how an administrator locked out of their authenticator gets back in.
    unset($record['mfa'], $record['mfa_pending']);
    if ($index === null) $users[]=$record; else $users[$index]=$record;
    $atomic($path,['version'=>1,'users'=>array_values($users)]);
    $atomic($data.'/admin.json',['username'=>$username,'hash'=>$hash,'updated'=>date('c')]);
    // API tokens minted by whoever held the account before the reset die with it.
    $tokensFile = $data . '/api_tokens.json';
    $tokens = json_decode((string) @file_get_contents($tokensFile), true);
    if (is_array($tokens)) {
        $kept = array_values(array_filter($tokens, static fn($t) => is_array($t) && (int) ($t['owner_id'] ?? 0) !== (int) $record['id'] && isset($t['owner_id'])));
        if (count($kept) !== count($tokens)) {
            $atomic($tokensFile, $kept);
            echo 'Revoked ' . (count($tokens) - count($kept)) . " API token(s) of that account (and any without an owner).\n";
        }
    }
    foreach (glob($data.'/sessions/*') ?: [] as $session) {
        if (is_file($session) && !is_link($session)) @unlink($session);
    }
    echo "Administrator reset. Existing sessions were revoked.\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
