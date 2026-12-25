<?php
/**
 * File Manager backend — every path is confined below FM_ROOT.
 * The confinement check uses realpath() so symlinks and ../ can't escape.
 */

function fm_root(): string
{
    global $config;
    $root = realpath($config['fm_root'] ?? '/var/www');
    return $root ?: '';
}

function fm_forbidden_roots(): array
{
    global $config;
    $roots = array_merge([APP_ROOT, DATA_DIR], (array) ($config['fm_denied_paths'] ?? []));
    $resolved = [];
    foreach ($roots as $root) {
        $real = realpath((string) $root);
        if ($real !== false) { $resolved[] = rtrim($real, DIRECTORY_SEPARATOR); }
    }
    return array_values(array_unique($resolved));
}

function fm_path_forbidden(string $absolute): bool
{
    $absolute = rtrim($absolute, DIRECTORY_SEPARATOR);
    foreach (fm_forbidden_roots() as $blocked) {
        if ($absolute === $blocked || str_starts_with($absolute, $blocked . DIRECTORY_SEPARATOR)) { return true; }
    }
    return false;
}

/**
 * True when acting on $absolute as a whole (delete, move, rename, archive)
 * would also act on a panel-private path: the path is forbidden itself, or it
 * is an ancestor of one. Only possible when FM_ROOT is set to contain the
 * panel installation, but then deleting or archiving that parent would
 * destroy the panel or copy its secrets into a web-served folder.
 */
function fm_path_protected(string $absolute): bool
{
    if (fm_path_forbidden($absolute)) {
        return true;
    }
    $prefix = rtrim($absolute, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    foreach (fm_forbidden_roots() as $blocked) {
        if (str_starts_with($blocked . DIRECTORY_SEPARATOR, $prefix)) { return true; }
    }
    return false;
}

function fm_absolute_allowed(string $absolute): bool
{
    $root = fm_root();
    $real = realpath($absolute);
    return $root !== '' && $real !== false
        && ($real === $root || str_starts_with($real, $root . DIRECTORY_SEPARATOR))
        && !fm_path_forbidden($real);
}

/**
 * Resolve a user-supplied relative path to an absolute path that is
 * guaranteed to live inside FM_ROOT. Returns null if it escapes or the
 * root is unavailable. $mustExist=false allows resolving a not-yet-created
 * target (e.g. for delete of a broken entry) by checking the parent.
 */
function fm_resolve(string $rel, bool $mustExist = true): ?string
{
    $root = fm_root();
    if ($root === '') {
        return null;
    }
    $rel = str_replace('\\', '/', $rel);
    $rel = ltrim($rel, '/');
    $candidate = $root . '/' . $rel;

    $real = realpath($candidate);
    if ($real === false) {
        if ($mustExist) {
            return null;
        }
        // Validate the parent directory instead.
        $parent = realpath(dirname($candidate));
        if ($parent === false) {
            return null;
        }
        $real = $parent . '/' . basename($candidate);
        $checkAgainst = $parent;
    } else {
        $checkAgainst = $real;
    }

    // Confinement: resolved path must be the root or sit beneath it.
    if ($checkAgainst !== $root && strpos($checkAgainst, $root . DIRECTORY_SEPARATOR) !== 0) {
        return null;
    }
    if (fm_path_forbidden($checkAgainst)) { return null; }
    return $real;
}

/**
 * Resolve a user-supplied path to the directory entry itself, without
 * following a final symlink. Operations that act on an entry (delete, rename,
 * move) must use this: fm_resolve() would hand back the link's *target*, so
 * deleting a link would delete whatever it points at. The parent is still
 * fully confined, and the File Manager root itself is never returned.
 */
function fm_resolve_entry(string $rel): ?string
{
    $rel = trim(str_replace('\\', '/', $rel), '/');
    if ($rel === '') {
        return null;
    }
    $name = basename($rel);
    if ($name === '' || $name === '.' || $name === '..') {
        return null;
    }
    $parentRel = dirname($rel);
    $parent = fm_resolve($parentRel === '.' ? '' : $parentRel);
    if ($parent === null || !is_dir($parent)) {
        return null;
    }
    $abs = $parent . '/' . $name;
    if (!is_link($abs) && (!file_exists($abs) || fm_path_protected($abs))) {
        return null;
    }
    return $abs;
}

/** Path relative to FM_ROOT, for display / links (uses '/' at root). */
function fm_rel(string $abs): string
{
    $root = fm_root();
    $rel = str_replace('\\', '/', substr($abs, strlen($root)));
    $rel = ltrim($rel, '/');
    return $rel === '' ? '' : $rel;
}

/** Return a safe File Manager-relative link target for an absolute path. */
function fm_link_path(string $abs): ?string
{
    $root = fm_root();
    $real = realpath($abs);
    if ($root === '' || $real === false) {
        return null;
    }
    if ($real !== $root && strpos($real, $root . DIRECTORY_SEPARATOR) !== 0) {
        return null;
    }
    return fm_rel($real);
}

/**
 * Website folders are named after the site's immutable 32-character ID
 * (/srv/nebula/sites/<id>/public). That keeps renames and confinement safe on
 * disk, but it is meaningless to a person, so the File Manager shows each
 * site's primary domain instead. Returns [realpath of site base => domain].
 */
function fm_site_labels(): array
{
    static $labels = null;
    if ($labels !== null) {
        return $labels;
    }
    global $config;
    $labels = [];
    $root = realpath(rtrim((string) ($config['sites_root'] ?? '/srv/nebula/sites'), '/'));
    $file = DATA_DIR . '/sites.json';
    if ($root === false || !is_file($file)) {
        return $labels;
    }
    $sites = json_decode((string) @file_get_contents($file), true);
    foreach (is_array($sites) ? $sites : [] as $site) {
        $id = (string) ($site['id'] ?? '');
        $domain = (string) ($site['domain'] ?? '');
        if ($domain !== '' && preg_match('/^[a-f0-9]{32}$/', $id)) {
            $labels[$root . '/' . $id] = $domain;
        }
    }
    return $labels;
}

/**
 * A managed website's base folder (sites_root/<id>) or its public/ folder.
 * The site's Nginx vhost, PHP pool and identity check point at these exact
 * paths, so renaming, moving or deleting them breaks the site.
 */
function fm_path_locked(string $abs): bool
{
    $abs = rtrim($abs, '/');
    if (fm_is_site_base($abs)) { return true; }
    return basename($abs) === 'public' && fm_is_site_base(dirname($abs));
}

const FM_LOCKED_MESSAGE = 'This is a website’s own folder. Rename or remove the website on the Websites page instead.';

/** True when $absDir is a managed website's base folder (sites_root/<id>). */
function fm_is_site_base(string $absDir): bool
{
    global $config;
    $root = realpath(rtrim((string) ($config['sites_root'] ?? '/srv/nebula/sites'), '/'));
    return $root !== false && dirname($absDir) === $root
        && (bool) preg_match('/^[a-f0-9]{32}$/', basename($absDir));
}

/** The name to show for an entry: a site's domain for its ID folder. */
function fm_display_name(string $abs, string $name): string
{
    return fm_site_labels()[rtrim($abs, '/')] ?? $name;
}

/** A File Manager-relative path for display, with a site's ID shown as its domain. */
function fm_display_path(string $rel): string
{
    $rel = trim(str_replace('\\', '/', $rel), '/');
    if ($rel === '') {
        return '';
    }
    $parts = explode('/', $rel);
    $parts[0] = fm_display_name(fm_root() . '/' . $parts[0], $parts[0]);
    return implode('/', $parts);
}

/**
 * A site's `sessions/` and `tmp/` folders hold PHP-FPM runtime data owned by
 * the site's own Unix user. They are not website content, so the File
 * Manager only shows `public/` inside a site folder.
 */
function fm_entry_hidden(string $absDir, string $name): bool
{
    return ($name === 'sessions' || $name === 'tmp') && fm_is_site_base($absDir);
}

/** Directory listings stop building full rows after this many entries. */
const FM_LIST_LIMIT = 2000;

/**
 * List a directory. Returns ['dirs' => [...], 'files' => [...]] sorted, plus
 * 'total' and 'truncated'. Reading names is cheap, but each row costs a
 * realpath, stat and owner/group lookup, so a folder with 100k entries (a
 * cache or session directory) is cut to the first $limit rows, folders first.
 */
function fm_list(string $absDir, int $limit = FM_LIST_LIMIT): array
{
    $handle = @opendir($absDir);
    if (!$handle) {
        return ['dirs' => [], 'files' => [], 'total' => 0, 'truncated' => false];
    }
    $dirNames = [];
    $fileNames = [];
    while (($entry = readdir($handle)) !== false) {
        if ($entry === '.' || $entry === '..' || fm_entry_hidden($absDir, $entry) || $entry === '.nebula-recovery-trash') {
            continue;
        }
        if (is_dir($absDir . '/' . $entry)) {
            $dirNames[] = $entry;
        } else {
            $fileNames[] = $entry;
        }
    }
    closedir($handle);
    // Natural order: file2 before file10.
    usort($dirNames, 'strnatcasecmp');
    usort($fileNames, 'strnatcasecmp');
    $total = count($dirNames) + count($fileNames);
    $truncated = $limit > 0 && $total > $limit;
    if ($truncated) {
        $dirNames = array_slice($dirNames, 0, $limit);
        $fileNames = array_slice($fileNames, 0, max(0, $limit - count($dirNames)));
    }
    $dirs = [];
    $files = [];
    foreach ([[$dirNames, true], [$fileNames, false]] as [$names, $isDir]) {
        foreach ($names as $entry) {
            $full = $absDir . '/' . $entry;
            $entryReal = realpath($full);
            if ($entryReal !== false && fm_path_forbidden($entryReal)) { continue; }
            $item = [
                'name'     => $entry,
                'label'    => fm_display_name($full, $entry),
                'rel'      => fm_rel($full),
                'is_dir'   => $isDir,
                'size'     => $isDir ? null : (@filesize($full) ?: 0),
                'mtime'    => @filemtime($full) ?: 0,
                'perms'    => substr(sprintf('%o', @fileperms($full) ?: 0), -4),
                'readable' => is_readable($full),
                'owner'    => fm_owner($full),
                'group'    => fm_group($full),
                'ext'      => $isDir ? '' : strtolower(pathinfo($full, PATHINFO_EXTENSION)),
                'locked'   => $isDir && fm_path_locked($full),
            ];
            if ($isDir) {
                $dirs[] = $item;
            } else {
                $files[] = $item;
            }
        }
    }
    // Site folders are listed by domain, so sort them by what is shown.
    usort($dirs, static fn(array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
    return ['dirs' => $dirs, 'files' => $files, 'total' => $total, 'truncated' => $truncated];
}

/** Breadcrumb segments for a relative path. */
function fm_breadcrumbs(string $rel): array
{
    $crumbs = [['name' => 'root', 'rel' => '']];
    $acc = '';
    $root = fm_root();
    foreach (array_filter(explode('/', $rel)) as $seg) {
        $acc = $acc === '' ? $seg : $acc . '/' . $seg;
        $crumbs[] = ['name' => fm_display_name($root . '/' . $acc, $seg), 'rel' => $acc];
    }
    return $crumbs;
}

/** Is this file safe to show inline as text? */
function fm_is_text(string $abs, int $maxBytes = 512000): bool
{
    $size = @filesize($abs);
    if ($size === false || $size > $maxBytes) {
        return false;
    }
    $sample = @file_get_contents($abs, false, null, 0, 4096);
    if ($sample === false) {
        return false;
    }
    // Treat as binary if it contains a null byte.
    return strpos($sample, "\0") === false;
}

/**
 * Why a file cannot be opened in the inline editor, or null when it can.
 * The editor round-trips text through the browser as UTF-8, so a file in any
 * other encoding would be silently rewritten (or blanked) on save.
 */
function fm_edit_block_reason(string $abs, int $maxBytes = 512000): ?string
{
    $size = @filesize($abs);
    if ($size === false) {
        return 'The file could not be read.';
    }
    if ($size > $maxBytes) {
        return 'The file is larger than ' . human_bytes($maxBytes) . ', the inline editor limit.';
    }
    $content = @file_get_contents($abs);
    if ($content === false) {
        return 'The file could not be read.';
    }
    if (strpos($content, "\0") !== false) {
        return 'This is a binary file.';
    }
    if (preg_match('//u', $content) !== 1) {
        return 'The file is not valid UTF-8 text; editing it inline would corrupt it.';
    }
    return null;
}

/** Owner name for an absolute path. Falls back to numeric uid, '?' on failure. */
function fm_owner(string $abs): string
{
    $uid = @fileowner($abs);
    if ($uid === false) {
        return '?';
    }
    // A folder's entries nearly always share an owner; look each up once.
    static $names = [];
    return $names[$uid] ??= (string) ((function_exists('posix_getpwuid') ? (@posix_getpwuid($uid) ?: []) : [])['name'] ?? $uid);
}

/** Group name for an absolute path. Falls back to numeric gid. */
function fm_group(string $abs): string
{
    $gid = @filegroup($abs);
    if ($gid === false) {
        return '?';
    }
    static $names = [];
    return $names[$gid] ??= (string) ((function_exists('posix_getgrgid') ? (@posix_getgrgid($gid) ?: []) : [])['name'] ?? $gid);
}

/** Lucide icon and colour for a file extension: [icon, colour]. */
function fm_icon(string $ext): array
{
    switch (strtolower($ext)) {
        case 'php': case 'phtml':
        case 'js': case 'mjs': case 'ts': case 'jsx': case 'tsx':
        case 'json': case 'yml': case 'yaml':
        case 'html': case 'htm': case 'css': case 'scss': case 'xml':
            return ['file-code-2', 'var(--blue-400)'];
        case 'jpg': case 'jpeg': case 'png': case 'gif': case 'webp': case 'svg': case 'bmp': case 'ico':
            return ['image', 'var(--orange-400)'];
        case 'mp4': case 'mov': case 'avi': case 'mkv': case 'webm':
            return ['file-video', 'var(--purple-400)'];
        case 'mp3': case 'wav': case 'flac': case 'ogg':
            return ['file-audio', 'var(--purple-400)'];
        case 'zip': case 'tar': case 'gz': case 'tgz': case 'rar': case '7z': case 'bz2':
            return ['file-archive', 'var(--emerald-400)'];
        case 'sql': case 'db': case 'sqlite':
            return ['database', 'var(--blue-400)'];
        case 'env':
            return ['key-round', 'var(--red-400)'];
        case 'pdf':
            return ['file-text', 'var(--red-400)'];
        case 'md': case 'markdown': case 'txt': case 'log':
            return ['file-text', 'var(--text-tertiary)'];
        case 'lock': case 'htpasswd':
            return ['lock', 'var(--text-tertiary)'];
        default:
            return ['file', 'var(--text-tertiary)'];
    }
}

/** File-manager pins and history live in panel-private data/. */
function fm_state_file(): string
{
    return DATA_DIR . '/file_manager.json';
}

function fm_state(): array
{
    $data = @json_decode((string) @file_get_contents(fm_state_file()), true);
    $key = (string) ((int) ($_SESSION['uid'] ?? 0));
    $state = is_array($data['users'][$key] ?? null) ? $data['users'][$key] : (is_array($data) ? $data : []);
    return [
        'pinned' => array_values(array_unique((array) ($state['pinned'] ?? []))),
        'recent' => array_values(array_unique((array) ($state['recent'] ?? []))),
    ];
}

function fm_save_state(array $state): bool
{
    return !empty(fm_update_state(static fn(array $current): array => $state)['ok']);
}

/** Mutate one user's File Manager state without losing concurrent changes. */
function fm_update_state(callable $mutator): array
{
    $path = fm_state_file();
    $lock = @fopen($path . '.lock', 'c');
    if ($lock === false || !@flock($lock, LOCK_EX)) { if (is_resource($lock)) fclose($lock); return ['ok'=>false]; }
    $data = @json_decode((string) @file_get_contents($path), true);
    $data = is_array($data) && isset($data['users']) ? $data : ['version'=>2,'users'=>[]];
    $key = (string) ((int) ($_SESSION['uid'] ?? 0));
    $current = is_array($data['users'][$key] ?? null) ? $data['users'][$key] : ['pinned'=>[],'recent'=>[]];
    $state = $mutator([
        'pinned'=>array_values(array_unique((array)($current['pinned']??[]))),
        'recent'=>array_values(array_unique((array)($current['recent']??[]))),
    ]);
    if (!is_array($state)) { @flock($lock, LOCK_UN); fclose($lock); return ['ok'=>false]; }
    $data['users'][$key] = [
        'pinned' => array_slice(array_values(array_unique((array) ($state['pinned'] ?? []))), 0, 30),
        'recent' => array_slice(array_values(array_unique((array) ($state['recent'] ?? []))), 0, 30),
    ];
    $ok = write_json_file($path, $data);
    @flock($lock, LOCK_UN); fclose($lock);
    return ['ok'=>$ok,'state'=>$data['users'][$key]];
}

function fm_clear_recent(): bool
{
    $result=fm_update_state(static function(array $state):array{$state['recent']=[];return $state;});return !empty($result['ok']);
}

function fm_record_recent(string $rel): void
{
    $abs = fm_resolve($rel);
    if ($abs === null || !is_file($abs)) {
        return;
    }
    $rel = fm_rel($abs);
    fm_update_state(static function(array $state) use($rel):array{
        $state['recent']=array_values(array_filter($state['recent'],fn($p)=>$p!==$rel));array_unshift($state['recent'],$rel);return $state;
    });
}

function fm_toggle_pin(string $rel): array
{
    $abs = fm_resolve($rel);
    if ($abs === null || !is_dir($abs)) {
        return ['ok' => false, 'error' => 'Only existing folders can be pinned.'];
    }
    $rel = fm_rel($abs);
    $pinned=false;
    $result=fm_update_state(static function(array $state) use($rel,&$pinned):array{
        $pinned=in_array($rel,$state['pinned'],true);$state['pinned']=array_values(array_filter($state['pinned'],fn($p)=>$p!==$rel));if(!$pinned)array_unshift($state['pinned'],$rel);return $state;
    });
    $ok = !empty($result['ok']);
    if ($ok) { audit($pinned ? 'file.unpin' : 'file.pin', $rel); }
    return $ok ? ['ok' => true, 'pinned' => !$pinned] : ['ok' => false, 'error' => 'Could not save pinned folders.'];
}

/** Resolve saved paths and discard stale/out-of-scope records. */
function fm_state_entries(string $key): array
{
    $state = fm_state();
    $items = [];
    foreach ((array) ($state[$key] ?? []) as $rel) {
        $abs = fm_resolve((string) $rel);
        if ($abs === null || ($key === 'pinned' ? !is_dir($abs) : !is_file($abs))) {
            continue;
        }
        $items[] = [
            'name' => basename($abs),
            'rel' => fm_rel($abs),
            'is_dir' => is_dir($abs),
            'size' => is_file($abs) ? (@filesize($abs) ?: 0) : null,
            'mtime' => @filemtime($abs) ?: 0,
            'perms' => substr(sprintf('%o', @fileperms($abs) ?: 0), -4),
            'owner' => fm_owner($abs),
            'group' => fm_group($abs),
            'ext' => is_file($abs) ? strtolower(pathinfo($abs, PATHINFO_EXTENSION)) : '',
        ];
    }
    return $items;
}

/** Create a zip (default) or .tar.gz archive in a directory within FM_ROOT. */
function fm_compress(array $paths, string $destDir, string $name): array
{
    $dest = fm_resolve($destDir);
    if ($dest === null || !is_dir($dest)) {
        return ['ok' => false, 'error' => 'Destination folder is not allowed.'];
    }
    $name = trim($name);
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,120}\.(zip|tar\.gz)$/i', $name, $match)) {
        return ['ok' => false, 'error' => 'Archive name must end in .zip or .tar.gz and use safe characters.'];
    }
    $target = $dest . '/' . $name;
    if (file_exists($target)) {
        return ['ok' => false, 'error' => 'An archive with that name already exists.'];
    }
    $paths = array_values(array_unique($paths));
    if (count($paths) > 100) {
        return ['ok' => false, 'error' => 'Select at most 100 items, or put them in one folder and compress that.'];
    }
    $rels = [];
    foreach ($paths as $rel) {
        $abs = fm_resolve((string) $rel);
        if ($abs === null || $abs === fm_root() || fm_path_protected($abs)) {
            return ['ok' => false, 'error' => 'One of the selected paths is not allowed.'];
        }
        $rels[] = fm_rel($abs);
    }
    if (!$rels) {
        return ['ok' => false, 'error' => 'Select at least one item to compress.'];
    }
    $format = strtolower($match[1]) === 'zip' ? 'zip' : 'tar.gz';
    $sources = [];
    foreach ($rels as $sourceRel) {
        $sourceAbs = fm_resolve($sourceRel);
        if ($sourceAbs === null) {
            return ['ok' => false, 'error' => 'One of the selected paths is no longer available.'];
        }
        $sources[] = escapeshellarg($sourceAbs);
    }
    // Hosting roots are commonly not writable by www-data. The root-owned
    // helper re-validates every path against FM_ROOT before invoking zip/tar.
    [$code, $out, $err] = helper_cmd(
        'file-compress ' . escapeshellarg($format) . ' ' . escapeshellarg($target) . ' ' . implode(' ', $sources),
        300
    );
    if ($code !== 0) {
        @unlink($target);
        return ['ok' => false, 'error' => trim($out . "\n" . $err) ?: 'Compression failed.'];
    }
    audit('file.compress', implode(', ', $rels) . ' -> ' . fm_rel($target));
    return ['ok' => true, 'path' => fm_rel($target)];
}

/** Archive types the File Manager can unpack. */
const FM_EXTRACT_PATTERN = '/\.(zip|tar|tar\.gz|tgz|tar\.bz2|tbz2|tar\.xz|txz)$/i';

function fm_is_extractable(string $name): bool
{
    return (bool) preg_match(FM_EXTRACT_PATTERN, $name);
}

/** The folder name suggested for an archive: "site-v2.tar.gz" -> "site-v2". */
function fm_archive_stem(string $name): string
{
    $stem = (string) preg_replace(FM_EXTRACT_PATTERN, '', $name);
    return $stem !== '' && $stem !== $name ? $stem : $name . '-extracted';
}

/**
 * Unpack an archive. $newFolder names a new folder inside $destDir to
 * extract into; '' extracts into $destDir itself (refusing to overwrite).
 */
function fm_extract(string $rel, string $destDir, string $newFolder = '', ?callable $onOutput = null): array
{
    $abs = fm_resolve($rel);
    if ($abs === null || !is_file($abs) || is_link($abs) || fm_path_protected($abs)) {
        return ['ok' => false, 'error' => 'Archive not found or not allowed.'];
    }
    if (!fm_is_extractable(basename($abs))) {
        return ['ok' => false, 'error' => 'Only .zip, .tar, .tar.gz, .tgz, .tar.bz2 and .tar.xz archives can be extracted.'];
    }
    $dest = fm_resolve($destDir);
    if ($dest === null || !is_dir($dest)) {
        return ['ok' => false, 'error' => 'Destination folder is not allowed.'];
    }
    $newFolder = trim($newFolder);
    if ($newFolder !== '') {
        if (!fm_valid_name($newFolder)) { return ['ok' => false, 'error' => 'Invalid folder name. ' . FM_NAME_RULES]; }
        if (file_exists($dest . '/' . $newFolder) || is_link($dest . '/' . $newFolder)) {
            return ['ok' => false, 'error' => 'A file or folder with that name already exists.'];
        }
    }
    if (!helper_available()) {
        return ['ok' => false, 'error' => 'Extracting archives needs the privileged helper. The banner at the top of the page gives the command that installs it.'];
    }
    $args = 'file-extract ' . escapeshellarg($abs) . ' ' . escapeshellarg($dest) . ' ' . escapeshellarg($newFolder !== '' ? $newFolder : '.');
    [$code, $out] = $onOutput ? helper_cmd_stream($args, $onOutput, 1800) : helper_cmd($args, 1800);
    audit('file.extract', fm_rel($abs) . ' -> ' . fm_rel($dest) . ($newFolder !== '' ? '/' . $newFolder : '') . ' (exit ' . $code . ')');
    if ($code !== 0) {
        return ['ok' => false, 'error' => trim((string) preg_replace('/^==> .*$/m', '', (string) $out)) ?: 'Extraction failed.'];
    }
    $target = $newFolder !== '' ? $dest . '/' . $newFolder : $dest;
    return ['ok' => true, 'path' => fm_rel($target), 'message' => trim((string) preg_replace('/^==> .*$/m', '', (string) $out))];
}

/** Shown whenever fm_valid_name() rejects a name. */
const FM_NAME_RULES = 'Names may use letters in any language, numbers, spaces and . _ - ( ) [ ] { } + , @ = ~ \' & ! # % (not ; $ ` | < > " \\ * ? : /, no leading dash or space, at most 255 bytes).';

/** Validate a single path segment (no separators, not . or ..). */
function fm_valid_name(string $n): bool
{
    // Keep in sync with valid_component() in bin/nebula-helper and NAME_RE in views/files.php.
    return $n !== '' && $n !== '.' && $n !== '..'
        && strlen($n) <= 255
        && preg_match('//u', $n) === 1
        && preg_match("/^[\\p{L}\\p{M}\\p{N}\\p{Pd}._ ()\\[\\]{}+,@=~'&!#%-]+$/u", $n) === 1
        && trim($n) === $n
        && $n[0] !== '-';
}

/** Names that make a web server or PHP execute or reconfigure a directory. */
function fm_executable_upload_name(string $name): bool
{
    return preg_match('/\.(?:php[0-9]?|pht|phtml|phar|phps)$/i', $name) === 1
        || in_array(strtolower($name), ['.htaccess', '.user.ini'], true);
}

function fm_stage_path(): ?string
{
    $dir = DATA_DIR . '/file-staging';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) return null;
    $path = $dir . '/' . bin2hex(random_bytes(16));
    return file_exists($path) ? null : $path;
}

/** Create a new directory named $name inside relative dir $relDir. */
function fm_mkdir(string $relDir, string $name): array
{
    $abs = fm_resolve($relDir);
    if ($abs === null || !is_dir($abs)) {
        return ['ok' => false, 'error' => 'Directory not found or not allowed.'];
    }
    if (!fm_valid_name($name)) {
        return ['ok' => false, 'error' => 'Invalid name. ' . FM_NAME_RULES];
    }
    $target = $abs . '/' . $name;
    if (file_exists($target)) {
        return ['ok' => false, 'error' => 'A file or folder with that name already exists.'];
    }
    if (!@mkdir($target, 0755)) {
        [$code,$out] = helper_cmd('file-mkdir ' . escapeshellarg($target));
        if ($code !== 0) return ['ok' => false, 'error' => trim($out) ?: 'Could not create directory.'];
    }
    audit('file.mkdir', fm_rel($target));
    return ['ok' => true];
}

/** Create a new empty file named $name inside relative dir $relDir. */
function fm_mkfile(string $relDir, string $name): array
{
    $abs = fm_resolve($relDir);
    if ($abs === null || !is_dir($abs)) {
        return ['ok' => false, 'error' => 'Directory not found or not allowed.'];
    }
    if (!fm_valid_name($name)) {
        return ['ok' => false, 'error' => 'Invalid name. ' . FM_NAME_RULES];
    }
    $target = $abs . '/' . $name;
    if (file_exists($target)) {
        return ['ok' => false, 'error' => 'A file or folder with that name already exists.'];
    }
    if (!@touch($target)) {
        [$code,$out] = helper_cmd('file-mkfile ' . escapeshellarg($target));
        if ($code !== 0) return ['ok' => false, 'error' => trim($out) ?: 'Could not create file.'];
    }
    audit('file.mkfile', fm_rel($target));
    return ['ok' => true];
}

/** Rename the entry at $rel to $newName (same directory). */
function fm_rename(string $rel, string $newName): array
{
    $abs = fm_resolve_entry($rel);
    if ($abs === null) {
        return ['ok' => false, 'error' => 'Path not found or not allowed.'];
    }
    if (fm_path_locked($abs)) {
        return ['ok' => false, 'error' => FM_LOCKED_MESSAGE];
    }
    if (!fm_valid_name($newName)) {
        return ['ok' => false, 'error' => 'Invalid name. ' . FM_NAME_RULES];
    }
    $target = dirname($abs) . '/' . $newName;
    if ($target === $abs) {
        return ['ok' => true];
    }
    if (file_exists($target) || is_link($target)) {
        return ['ok' => false, 'error' => 'A file or folder with that name already exists.'];
    }
    if (!@rename($abs, $target)) {
        [$code,$out] = helper_cmd('file-rename ' . escapeshellarg($abs) . ' ' . escapeshellarg($target));
        if ($code !== 0) return ['ok' => false, 'error' => trim($out) ?: 'Rename failed.'];
    }
    audit('file.rename', fm_rel($abs) . ' -> ' . fm_rel($target));
    return ['ok' => true];
}

/** Change permissions of the entry at $rel to octal $mode. */
function fm_chmod(string $rel, string $mode): array
{
    $abs = fm_resolve($rel);
    if ($abs === null || !file_exists($abs)) {
        return ['ok' => false, 'error' => 'Path not found or not allowed.'];
    }
    if (fm_is_site_base($abs)) {
        return ['ok' => false, 'error' => 'Permissions of a website’s own folder are managed by the panel.'];
    }
    // The UI shows and submits modes as "0755"; accept that form but never a
    // special-bit digit (setuid/setgid/sticky stay out of reach).
    $mode = trim($mode);
    if (preg_match('/^0[0-7]{3}$/', $mode)) {
        $mode = substr($mode, 1);
    }
    if (!preg_match('/^[0-7]{3}$/', $mode)) {
        return ['ok' => false, 'error' => 'Invalid mode. Use three octal digits, e.g. 644 or 0755.'];
    }
    if (!@chmod($abs, octdec($mode))) {
        [$code, $out] = helper_cmd('file-chmod ' . escapeshellarg($abs) . ' ' . escapeshellarg($mode));
        if ($code !== 0) {
            return ['ok' => false, 'error' => trim($out) ?: 'chmod failed (permissions?).'];
        }
    }
    audit('file.chmod', fm_rel($abs) . ' ' . $mode);
    return ['ok' => true];
}

/** Save text content to the file at $rel. */
function fm_save(string $rel, string $content, string $expectedHash = ''): array
{
    $abs = fm_resolve($rel);
    if ($abs === null || !is_file($abs)) {
        return ['ok' => false, 'error' => 'File not found or not allowed.'];
    }
    if (strlen($content) > 5 * 1024 * 1024) {
        return ['ok' => false, 'error' => 'Content too large (max 5 MB).'];
    }
    $currentHash = hash_file('sha256', $abs) ?: '';
    if ($expectedHash !== '' && !hash_equals($currentHash, $expectedHash)) {
        return ['ok'=>false,'conflict'=>true,'error'=>'This file changed on disk after you opened it. Reload or copy your draft before saving.','current_hash'=>$currentHash];
    }
    // An in-place replace by the panel account would hand the file to that
    // account. Only do it for files the panel already owns in a directory it
    // can write; everything else goes through the owner-preserving helper.
    $owner = @fileowner($abs);
    $selfOwned = !function_exists('posix_geteuid') || ($owner !== false && $owner === posix_geteuid());
    if (is_writable($abs) && is_writable(dirname($abs)) && ($selfOwned || !helper_available())) {
        $tmp = @tempnam(dirname($abs), '.nebula-edit-');
        if ($tmp === false || @file_put_contents($tmp, $content, LOCK_EX) === false) {
            if (is_string($tmp)) @unlink($tmp);
            return ['ok' => false, 'error' => 'Save failed (permissions?).'];
        }
        @chmod($tmp, @fileperms($abs) & 0777);
        if (!@rename($tmp, $abs)) { @unlink($tmp); return ['ok'=>false,'error'=>'Could not replace the file atomically.']; }
    } elseif (is_writable($abs) && !helper_available()) {
        // No helper and no writable directory for a temp file: write in place.
        if (@file_put_contents($abs, $content, LOCK_EX) === false) {
            return ['ok' => false, 'error' => 'Save failed (permissions?).'];
        }
    } else {
        $staged = fm_stage_path();
        if ($staged === null || @file_put_contents($staged, $content, LOCK_EX) === false) {
            if ($staged !== null) @unlink($staged);
            return ['ok'=>false,'error'=>'Could not stage the file update.'];
        }
        @chmod($staged,0600);
        [$code,$out] = helper_cmd('file-install '.escapeshellarg($staged).' '.escapeshellarg($abs).' yes');
        if ($code !== 0) { @unlink($staged); return ['ok'=>false,'error'=>trim($out)?:'Could not install the file update.']; }
    }
    audit('file.save', fm_rel($abs));
    return ['ok' => true, 'hash' => hash_file('sha256', $abs) ?: '', 'mtime' => @filemtime($abs) ?: time()];
}

/** Recursively copy a file or directory tree. */
function fm_copy_recursive(string $src, string $dst): bool
{
    // Never follow symlinks while recursively copying: a link below FM_ROOT
    // may point outside the confined tree. Copy the link itself instead.
    if (is_link($src)) {
        $target = @readlink($src);
        return $target !== false && @symlink($target, $dst);
    }
    if (is_dir($src)) {
        if (!@mkdir($dst, 0755) && !is_dir($dst)) {
            return false;
        }
        $handle = @opendir($src);
        if (!$handle) {
            return false;
        }
        $ok = true;
        while (($entry = readdir($handle)) !== false) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (!fm_copy_recursive($src . '/' . $entry, $dst . '/' . $entry)) {
                $ok = false;
            }
        }
        closedir($handle);
        return $ok;
    }
    return @copy($src, $dst);
}

/** Copy or move the entry at $rel into directory $destDir. */
function fm_op(string $rel, string $destDir, string $op): array
{
    if ($op !== 'copy' && $op !== 'move') {
        return ['ok' => false, 'error' => 'Invalid operation.'];
    }
    // A move relocates the entry itself (a symlink stays a symlink); a copy
    // reads through to the content it names.
    $abs = $op === 'move' ? fm_resolve_entry($rel) : fm_resolve($rel);
    if ($abs === null || $abs === fm_root() || (!file_exists($abs) && !is_link($abs))) {
        return ['ok' => false, 'error' => 'Source not found or not allowed.'];
    }
    if ($op === 'move' && fm_path_locked($abs)) {
        return ['ok' => false, 'error' => FM_LOCKED_MESSAGE];
    }
    $destAbs = fm_resolve($destDir);
    if ($destAbs === null || !is_dir($destAbs)) {
        return ['ok' => false, 'error' => 'Destination not found or not allowed.'];
    }
    $target = $destAbs . '/' . basename($abs);
    if (is_dir($abs) && !is_link($abs) && ($destAbs === $abs || strpos($destAbs, $abs . DIRECTORY_SEPARATOR) === 0)) {
        return ['ok' => false, 'error' => 'A folder cannot be copied or moved into itself.'];
    }
    if ($op === 'move' && dirname($abs) === $destAbs) {
        return ['ok' => false, 'error' => 'The item is already in that folder.'];
    }
    if (file_exists($target) || is_link($target)) {
        return ['ok' => false, 'error' => 'Target already exists in destination.'];
    }
    $useHelper = helper_available() && (!is_writable($destAbs) || ($op === 'move' && !is_writable(dirname($abs))));
    if ($useHelper) {
        [$code,$out] = helper_cmd('file-op ' . escapeshellarg($op) . ' ' . escapeshellarg($abs) . ' ' . escapeshellarg($target), 300);
        if ($code !== 0) return ['ok' => false, 'error' => trim($out) ?: ucfirst($op) . ' failed.'];
    } else {
        $ok = $op === 'copy'
            ? (is_dir($abs) ? fm_copy_recursive($abs, $target) : @copy($abs, $target))
            : @rename($abs, $target);
        if (!$ok) return ['ok' => false, 'error' => ucfirst($op) . ' failed (permissions?).'];
    }
    audit('file.' . $op, fm_rel($abs) . ' -> ' . fm_rel($target));
    return ['ok' => true];
}

/** Explain a PHP upload error code in terms the operator can act on. */
function fm_upload_error_message(int $code): string
{
    switch ($code) {
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            return 'The file exceeds PHP\'s upload_max_filesize (' . (ini_get('upload_max_filesize') ?: '?')
                . '). Re-run install.sh to apply the panel\'s upload limits.';
        case UPLOAD_ERR_PARTIAL:
            return 'The upload was interrupted before it finished. Try again.';
        case UPLOAD_ERR_NO_FILE:
            return 'No file uploaded.';
        case UPLOAD_ERR_NO_TMP_DIR:
        case UPLOAD_ERR_CANT_WRITE:
            return 'The server could not store the upload (temporary directory missing or not writable).';
        case UPLOAD_ERR_EXTENSION:
            return 'A PHP extension blocked the upload.';
    }
    return 'Upload error (code ' . $code . ').';
}

/** Handle an uploaded file into relative directory $relDir. */
function fm_upload(string $relDir, array $file, bool $overwrite = false): array
{
    global $config;
    $abs = fm_resolve($relDir);
    if ($abs === null || !is_dir($abs)) {
        return ['ok' => false, 'error' => 'Directory not found or not allowed.'];
    }
    if (empty($file) || !isset($file['tmp_name'], $file['name'], $file['error'])) {
        return ['ok' => false, 'error' => 'No file uploaded.'];
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => fm_upload_error_message((int) $file['error'])];
    }
    if (!is_uploaded_file($file['tmp_name'])) {
        return ['ok' => false, 'error' => 'Invalid upload.'];
    }
    $measuredSize = @filesize((string) $file['tmp_name']);
    $size = max(0, $measuredSize === false ? (int) ($file['size'] ?? 0) : (int) $measuredSize);
    $maxBytes = max(1024 * 1024, (int) ($config['max_upload_bytes'] ?? 50 * 1024 * 1024));
    if ($size > $maxBytes) {
        return ['ok' => false, 'error' => 'Upload exceeds the configured ' . human_bytes($maxBytes) . ' limit.'];
    }
    $free = @disk_free_space($abs);
    if ($free !== false && $free < $size + 16 * 1024 * 1024) {
        return ['ok' => false, 'error' => 'Not enough free disk space for this upload.'];
    }
    $name = basename((string) $file['name']);
    if (!fm_valid_name($name)) {
        return ['ok' => false, 'error' => 'Invalid file name “' . $name . '”. ' . FM_NAME_RULES];
    }
    if (empty($config['allow_php_uploads']) && fm_executable_upload_name($name)) {
        return ['ok' => false, 'error' => '“' . $name . '” was not uploaded: PHP files, .htaccess and .user.ini uploads are disabled by policy.'];
    }
    $target = $abs . '/' . $name;
    if (file_exists($target)) {
        if (!$overwrite) {
            return ['ok' => false, 'conflict' => true, 'name' => $name, 'error' => 'A file with that name already exists.'];
        }
        if (!is_file($target) || is_link($target)) {
            return ['ok' => false, 'error' => 'Only an existing regular file can be overwritten.'];
        }
    }
    if (helper_available()) {
        $staged = fm_stage_path();
        if ($staged === null || !@move_uploaded_file($file['tmp_name'], $staged)) {
            if ($staged !== null) @unlink($staged);
            return ['ok'=>false,'error'=>'Could not stage uploaded file.'];
        }
        @chmod($staged,0600);
        [$code,$out] = helper_cmd('file-install '.escapeshellarg($staged).' '.escapeshellarg($target).' '.($overwrite?'yes':'no'),120);
        if ($code !== 0) { @unlink($staged); return ['ok'=>false,'error'=>trim($out)?:'Could not install uploaded file.']; }
    } elseif (!@move_uploaded_file($file['tmp_name'], $target)) {
        return ['ok' => false, 'error' => 'Could not save uploaded file (permissions?).'];
    }
    audit($overwrite ? 'file.upload.overwrite' : 'file.upload', fm_rel($target));
    return ['ok' => true, 'overwritten' => $overwrite];
}

// ---------------------------------------------------------------------------
// Recoverable trash. Deleted entries are moved under the panel's private data
// directory (never browsable through FM_ROOT) together with a small manifest
// recording where they came from, so they can be restored or purged later.
// ---------------------------------------------------------------------------

function fm_trash_dir(): string
{
    return DATA_DIR . '/trash/files';
}

/** Recursively remove a tree without following symlinks. */
function fm_remove_tree(string $path): bool
{
    if (is_dir($path) && !is_link($path)) {
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') { continue; }
            if (!fm_remove_tree($path . '/' . $entry)) { return false; }
        }
        return @rmdir($path);
    }
    return @unlink($path);
}

/** Total size of a file or tree, capped to keep listings cheap. */
function fm_tree_size(string $path, int &$budget = 20000): int
{
    if (is_link($path) || --$budget < 0) { return 0; }
    if (!is_dir($path)) { return (int) (@filesize($path) ?: 0); }
    $total = 0;
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') { continue; }
        $total += fm_tree_size($path . '/' . $entry, $budget);
    }
    return $total;
}

/** Move an entry inside FM_ROOT to the trash. */
function fm_trash_move(string $abs): array
{
    $dir = fm_trash_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return ['ok' => false, 'error' => 'The trash folder could not be created.'];
    }
    $id = gmdate('YmdHis') . '-' . bin2hex(random_bytes(6));
    $slot = $dir . '/' . $id;
    if (!@mkdir($slot, 0700)) {
        return ['ok' => false, 'error' => 'The trash folder is not writable.'];
    }
    $isDir = is_dir($abs) && !is_link($abs);
    $meta = [
        'id' => $id,
        'name' => basename($abs),
        'rel' => fm_rel($abs),
        'is_dir' => $isDir,
        'size' => fm_tree_size($abs),
        'deleted_at' => time(),
        'deleted_by' => (string) ($_SESSION['username'] ?? ''),
    ];
    $payload = $slot . '/payload';
    // rename() is atomic on the same filesystem; across filesystems fall back
    // to copy-then-remove so the original only disappears once it is safe.
    $moved = @rename($abs, $payload);
    if (!$moved && !is_link($abs)) {
        $copied = $isDir ? fm_copy_recursive($abs, $payload) : @copy($abs, $payload);
        if (!$copied) {
            if (file_exists($payload)) { fm_remove_tree($payload); }
        } elseif (fm_remove_tree($abs)) {
            $moved = true;
        } else {
            // The copy is complete but part of the original could not be
            // removed. Never throw the copy away now: it may be the only
            // full version left. Keep it in the trash and say so.
            $meta['partial'] = true;
            write_json_file($slot . '/meta.json', $meta);
            audit('file.trash', $meta['rel'] . ' (partial)');
            return ['ok' => false, 'code' => 'trash_partial', 'trashed' => true, 'id' => $id,
                'error' => 'A complete copy is in the trash, but some items could not be removed from the original folder (permission denied). Nothing was lost.'];
        }
    }
    if (!$moved) {
        @rmdir($slot);
        return ['ok' => false, 'code' => 'trash_failed',
            'error' => 'This item could not be moved to the trash (permission denied). You can delete it permanently instead.'];
    }
    write_json_file($slot . '/meta.json', $meta);
    audit('file.trash', $meta['rel']);
    return ['ok' => true, 'trashed' => true, 'id' => $id];
}

/** Trashed entries, newest first. */
function fm_trash_list(): array
{
    $items = [];
    foreach (glob(fm_trash_dir() . '/*/meta.json') ?: [] as $metaFile) {
        $meta = json_decode((string) @file_get_contents($metaFile), true);
        if (!is_array($meta) || !preg_match('/^[0-9]{14}-[a-f0-9]{12}$/', (string) ($meta['id'] ?? ''))) { continue; }
        $items[] = [
            'id' => $meta['id'],
            'name' => (string) ($meta['name'] ?? ''),
            'rel' => (string) ($meta['rel'] ?? ''),
            'is_dir' => !empty($meta['is_dir']),
            'size' => (int) ($meta['size'] ?? 0),
            'deleted_at' => (int) ($meta['deleted_at'] ?? 0),
            'deleted_by' => (string) ($meta['deleted_by'] ?? ''),
        ];
    }
    usort($items, fn($a, $b) => $b['deleted_at'] <=> $a['deleted_at']);
    return $items;
}

function fm_trash_slot(string $id): ?string
{
    if (!preg_match('/^[0-9]{14}-[a-f0-9]{12}$/', $id)) { return null; }
    $slot = fm_trash_dir() . '/' . $id;
    return is_file($slot . '/meta.json') ? $slot : null;
}

/** Restore a trashed entry to its original folder (renaming on conflict). */
function fm_trash_restore(string $id): array
{
    $slot = fm_trash_slot($id);
    if ($slot === null) { return ['ok' => false, 'error' => 'That item is no longer in the trash.']; }
    $meta = json_decode((string) @file_get_contents($slot . '/meta.json'), true) ?: [];
    $rel = (string) ($meta['rel'] ?? '');
    $parentRel = str_replace('\\', '/', dirname($rel));
    if ($parentRel === '.' || $parentRel === '/') { $parentRel = ''; }
    $parent = fm_resolve($parentRel);
    if ($parent === null || !is_dir($parent)) {
        return ['ok' => false, 'error' => 'The original folder “' . ($parentRel ?: '/') . '” no longer exists. Recreate it, then restore again.'];
    }
    $name = basename($rel);
    // The name comes from the panel's own record of an entry that existed; it
    // need not meet the rules for new names (a site may have created "a$b").
    if (in_array($name, ['', '.', '..'], true)) { return ['ok' => false, 'error' => 'The trashed item has an invalid name.']; }
    $target = $parent . '/' . $name;
    if (file_exists($target) || is_link($target)) {
        // Keep the extension after the suffix ("a (restored).txt"), but treat
        // a dotfile such as ".env" as having none (".env (restored)").
        $ext = empty($meta['is_dir']) ? pathinfo($name, PATHINFO_EXTENSION) : '';
        $stem = $ext !== '' ? substr($name, 0, -strlen($ext) - 1) : $name;
        if ($stem === '') { $stem = $name; $ext = ''; }
        for ($i = 1; (file_exists($target) || is_link($target)) && $i < 100; $i++) {
            $target = $parent . '/' . $stem . ' (restored' . ($i > 1 ? ' ' . $i : '') . ')' . ($ext !== '' ? '.' . $ext : '');
        }
        // rename() replaces an existing file, so never fall through on a clash.
        if (file_exists($target) || is_link($target)) {
            return ['ok' => false, 'error' => 'Too many items named “' . $name . '” already exist in the original folder. Rename one, then restore again.'];
        }
    }
    $payload = $slot . '/payload';
    $ok = @rename($payload, $target);
    if (!$ok) {
        $ok = (is_dir($payload) ? fm_copy_recursive($payload, $target) : @copy($payload, $target)) && fm_remove_tree($payload);
    }
    if (!$ok) { return ['ok' => false, 'error' => 'Restore failed (permission denied in the destination folder).']; }
    @unlink($slot . '/meta.json');
    @rmdir($slot);
    audit('file.restore', fm_rel($target));
    return ['ok' => true, 'path' => fm_rel($target)];
}

/** Permanently delete one trashed entry. */
function fm_trash_purge(string $id): array
{
    $slot = fm_trash_slot($id);
    if ($slot === null) { return ['ok' => false, 'error' => 'That item is no longer in the trash.']; }
    if (!fm_remove_tree($slot)) { return ['ok' => false, 'error' => 'The item could not be removed from the trash.']; }
    audit('file.purge', $id);
    return ['ok' => true];
}

/** Permanently delete everything in the trash. */
function fm_trash_empty(): array
{
    $failed = 0;
    foreach (fm_trash_list() as $item) {
        if (empty(fm_trash_purge($item['id'])['ok'])) { $failed++; }
    }
    return $failed ? ['ok' => false, 'error' => "$failed item(s) could not be removed."] : ['ok' => true];
}


// ---------------------------------------------------------------------------
// Chunked uploads: large files (and whole folders) arrive in pieces of a few
// megabytes, so the web server's request limit no longer caps the file size
// and an interrupted upload can resume from the last piece received.
// ---------------------------------------------------------------------------

/** Bytes per upload chunk the browser sends (well under post_max_size). */
const FM_CHUNK_BYTES = 8 * 1024 * 1024;

function fm_upload_limit(): int
{
    global $config;
    return max(1024 * 1024, (int) ($config['max_upload_bytes'] ?? 1024 * 1024 * 1024));
}

/**
 * Create the folders of a relative sub-path (from a folder upload) below
 * $absDir, one validated component at a time. Returns the deepest folder.
 */
function fm_ensure_subdirs(string $absDir, string $subdir): array
{
    $subdir = trim(str_replace('\\', '/', $subdir), '/');
    if ($subdir === '') { return ['ok' => true, 'dir' => $absDir]; }
    $parts = explode('/', $subdir);
    if (count($parts) > 32) { return ['ok' => false, 'error' => 'The folder structure is too deep.']; }
    $current = $absDir;
    foreach ($parts as $part) {
        if (!fm_valid_name($part)) { return ['ok' => false, 'error' => 'Invalid folder name “' . $part . '”. ' . FM_NAME_RULES]; }
        $next = $current . '/' . $part;
        if (is_link($next)) { return ['ok' => false, 'error' => '“' . $part . '” is a link, not a folder.']; }
        if (!is_dir($next)) {
            if (file_exists($next)) { return ['ok' => false, 'error' => '“' . $part . '” exists and is not a folder.']; }
            $made = fm_mkdir(fm_rel($current), $part);
            if (empty($made['ok'])) { return $made; }
        }
        $resolved = fm_resolve(fm_rel($next));
        if ($resolved === null || !is_dir($resolved)) { return ['ok' => false, 'error' => 'Could not create “' . $part . '”.']; }
        $current = $resolved;
    }
    return ['ok' => true, 'dir' => $current];
}

/** Paths of an in-progress chunked upload. */
function fm_chunk_paths(string $uploadId): ?array
{
    if (!preg_match('/^[a-f0-9]{32}$/', $uploadId)) { return null; }
    $dir = DATA_DIR . '/file-staging';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) { return null; }
    return ['data' => $dir . '/' . $uploadId, 'meta' => $dir . '/' . $uploadId . '.json'];
}

/**
 * Receive one chunk. $offset must equal the bytes already received (the
 * reply always says how many that is, so a client can resume after a
 * failure). The last chunk installs the file like a normal upload.
 */
function fm_upload_chunk(array $p, string $chunk): array
{
    global $config;
    $paths = fm_chunk_paths((string) ($p['upload_id'] ?? ''));
    if ($paths === null) { return ['ok' => false, 'error' => 'Invalid upload id.']; }
    $total = (int) ($p['total'] ?? -1);
    $offset = (int) ($p['offset'] ?? -1);
    $name = (string) ($p['name'] ?? '');
    $relDir = (string) ($p['dir'] ?? '');
    $subdir = (string) ($p['subdir'] ?? '');
    $overwrite = !empty($p['overwrite']);
    if ($total < 0 || $offset < 0 || $offset + strlen($chunk) > $total) { return ['ok' => false, 'error' => 'Invalid upload range.']; }
    if ($total > fm_upload_limit()) { return ['ok' => false, 'error' => 'Upload exceeds the configured ' . human_bytes(fm_upload_limit()) . ' limit.']; }
    if (!fm_valid_name($name)) { return ['ok' => false, 'error' => 'Invalid file name “' . $name . '”. ' . FM_NAME_RULES]; }
    if (empty($config['allow_php_uploads']) && fm_executable_upload_name($name)) {
        return ['ok' => false, 'error' => '“' . $name . '” was not uploaded: PHP files, .htaccess and .user.ini uploads are disabled by policy.'];
    }
    // purpose=staging: keep the file in the panel's private staging area and
    // hand back its id (database imports); nothing is written below FM_ROOT.
    $staging = ($p['purpose'] ?? '') === 'staging';
    if ($staging) {
        if (!preg_match('/\.(sql|sql\.gz|gz)$/i', $name)) { return ['ok' => false, 'error' => 'Upload a .sql or .sql.gz file.']; }
        $base = DATA_DIR;
        $relDir = '';
        $subdir = '';
    } else {
        $base = fm_resolve($relDir);
        if ($base === null || !is_dir($base)) { return ['ok' => false, 'error' => 'Directory not found or not allowed.']; }
    }
    $meta = @json_decode((string) @file_get_contents($paths['meta']), true);
    $identity = ['uid' => (int) ($_SESSION['uid'] ?? 0), 'name' => $name, 'dir' => $relDir, 'subdir' => $subdir, 'total' => $total];
    if ($offset === 0 && !is_array($meta)) {
        $free = @disk_free_space($base);
        if ($free !== false && $free < $total + 32 * 1024 * 1024) { return ['ok' => false, 'error' => 'Not enough free disk space for this upload.']; }
        $target = $base . '/' . trim(str_replace('\\', '/', $subdir), '/') . '/' . $name;
        if (!$staging && !$overwrite && (file_exists($target) || is_link($target))) {
            return ['ok' => false, 'conflict' => true, 'name' => $name, 'error' => 'A file with that name already exists.'];
        }
        $meta = $identity + ['created' => time()];
        if (!write_json_file($paths['meta'], $meta) || @file_put_contents($paths['data'], '') === false) {
            return ['ok' => false, 'error' => 'Could not start the upload (is data/ writable?).'];
        }
        @chmod($paths['data'], 0600);
    }
    if (!is_array($meta) || array_intersect_key($meta, $identity) != $identity) {
        return ['ok' => false, 'error' => 'This upload does not match the one in progress. Start it again.', 'restart' => true];
    }
    clearstatcache(true, $paths['data']);
    $have = (int) @filesize($paths['data']);
    if ($offset !== $have) {
        return ['ok' => false, 'resume' => true, 'received' => $have, 'error' => 'Resume from byte ' . $have . '.'];
    }
    if ($chunk !== '' && @file_put_contents($paths['data'], $chunk, FILE_APPEND | LOCK_EX) === false) {
        return ['ok' => false, 'error' => 'Could not store the uploaded data (disk full?).'];
    }
    $have += strlen($chunk);
    if ($have < $total) {
        return ['ok' => true, 'done' => false, 'received' => $have];
    }
    if ($staging) {
        $staged = bin2hex(random_bytes(16));
        if (!@rename($paths['data'], DATA_DIR . '/file-staging/' . $staged)) { fm_upload_abort($paths); return ['ok' => false, 'error' => 'Could not store the upload.']; }
        @unlink($paths['meta']);
        return ['ok' => true, 'done' => true, 'received' => $have, 'staged' => $staged];
    }
    // Complete: create any folders from a folder upload, then install.
    $dir = fm_ensure_subdirs($base, $subdir);
    if (empty($dir['ok'])) { fm_upload_abort($paths); return $dir; }
    $target = $dir['dir'] . '/' . $name;
    if (file_exists($target) || is_link($target)) {
        if (!$overwrite) { fm_upload_abort($paths); return ['ok' => false, 'conflict' => true, 'name' => $name, 'error' => 'A file with that name already exists.']; }
        if (!is_file($target) || is_link($target)) { fm_upload_abort($paths); return ['ok' => false, 'error' => 'Only an existing regular file can be overwritten.']; }
    }
    if (helper_available()) {
        $staged = fm_stage_path();
        if ($staged === null || !@rename($paths['data'], $staged)) { fm_upload_abort($paths); return ['ok' => false, 'error' => 'Could not stage the uploaded file.']; }
        @unlink($paths['meta']);
        [$code, $out] = helper_cmd('file-install ' . escapeshellarg($staged) . ' ' . escapeshellarg($target) . ' ' . ($overwrite ? 'yes' : 'no'), 600);
        if ($code !== 0) { @unlink($staged); return ['ok' => false, 'error' => trim($out) ?: 'Could not install the uploaded file.']; }
    } else {
        $mode = is_file($target) ? (@fileperms($target) & 0777) : (0666 & ~umask());
        if (!@rename($paths['data'], $target)) { fm_upload_abort($paths); return ['ok' => false, 'error' => 'Could not save the uploaded file (permissions?).']; }
        @chmod($target, $mode ?: 0644); // staging files are private (0600); the web server must be able to read uploads
        @unlink($paths['meta']);
    }
    audit($overwrite ? 'file.upload.overwrite' : 'file.upload', fm_rel($target) . ' (' . human_bytes($total) . ')');
    return ['ok' => true, 'done' => true, 'received' => $have, 'overwritten' => $overwrite, 'path' => fm_rel($target)];
}

function fm_upload_abort(array $paths): void
{
    @unlink($paths['data']);
    @unlink($paths['meta']);
}

/** Drop chunked uploads abandoned for more than a day. */
function fm_upload_prune(): int
{
    $removed = 0;
    foreach (glob(DATA_DIR . '/file-staging/*.json') ?: [] as $meta) {
        if (time() - (int) @filemtime($meta) > 86400) {
            @unlink(substr($meta, 0, -5));
            @unlink($meta);
            $removed++;
        }
    }
    // Complete files nobody used: a database dump uploaded but never imported,
    // or a save interrupted before the helper installed it.
    foreach (glob(DATA_DIR . '/file-staging/*') ?: [] as $file) {
        if (preg_match('/^[a-f0-9]{32}$/', basename($file)) && !is_file($file . '.json')
            && time() - (int) @filemtime($file) > 86400 && @unlink($file)) { $removed++; }
    }
    return $removed;
}

/**
 * Find entries whose name contains $query below $relDir (case-insensitive),
 * without following symlinks. Bounded in entries scanned and time spent.
 */
function fm_search(string $relDir, string $query, int $limit = 300): array
{
    $base = fm_resolve($relDir);
    if ($base === null || !is_dir($base)) { return ['ok' => false, 'error' => 'Folder not found or not allowed.']; }
    $query = mb_strtolower(trim($query), 'UTF-8');
    if (mb_strlen($query, 'UTF-8') < 2) { return ['ok' => false, 'error' => 'Type at least two characters.']; }
    $results = [];
    $scanned = 0;
    $started = microtime(true);
    $complete = true;
    $stack = [$base];
    while ($stack) {
        $dir = array_pop($stack);
        $handle = @opendir($dir);
        if (!$handle) { continue; }
        while (($entry = readdir($handle)) !== false) {
            if ($entry === '.' || $entry === '..' || $entry === '.nebula-recovery-trash' || fm_entry_hidden($dir, $entry)) { continue; }
            $full = $dir . '/' . $entry;
            if (++$scanned > 50000 || microtime(true) - $started > 4) { $complete = false; break 2; }
            $isDir = is_dir($full) && !is_link($full);
            if ($isDir && !fm_path_forbidden($full)) { $stack[] = $full; }
            if (str_contains(mb_strtolower($entry, 'UTF-8'), $query)) {
                $results[] = ['name' => $entry, 'rel' => fm_rel($full), 'display' => fm_display_path(fm_rel($full)), 'is_dir' => $isDir,
                    'size' => $isDir ? null : (int) (@filesize($full) ?: 0), 'mtime' => (int) (@filemtime($full) ?: 0)];
                if (count($results) >= $limit) { $complete = false; break 2; }
            }
        }
        closedir($handle);
    }
    usort($results, static fn($a, $b) => strnatcasecmp($a['rel'], $b['rel']));
    return ['ok' => true, 'results' => $results, 'complete' => $complete, 'scanned' => $scanned];
}

/** MIME type for inline image preview, or null when the file is not a safe raster image. */
function fm_preview_mime(string $abs): ?string
{
    $types = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif',
        'webp' => 'image/webp', 'avif' => 'image/avif', 'bmp' => 'image/bmp', 'ico' => 'image/x-icon'];
    $mime = $types[strtolower(pathinfo($abs, PATHINFO_EXTENSION))] ?? null;
    if ($mime === null || (int) @filesize($abs) > 20 * 1024 * 1024) { return null; }
    if (function_exists('finfo_open')) {
        $detected = (string) @finfo_file(finfo_open(FILEINFO_MIME_TYPE), $abs);
        if ($detected !== '' && !str_starts_with($detected, 'image/') || $detected === 'image/svg+xml') { return null; }
    }
    return $mime;
}
