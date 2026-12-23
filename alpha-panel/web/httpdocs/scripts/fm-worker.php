<?php

/**
 * File Manager Worker — runs as the FTP user via `runuser -u`.
 *
 * Invoked by LocalDomainFileManagerService through proc_open. All filesystem
 * operations execute with the calling user's UID so ownership and permissions
 * are enforced by the kernel — no chown, no privilege juggling. Worker exits
 * with code 0 on success, 1 on error; error messages go to stderr, payload
 * data goes to stdout (JSON for structured, raw bytes for `read`).
 *
 * CLI args use `--key=value` form; arrays are JSON-encoded.
 */

declare(strict_types=1);

/*
 * Hard guard: this script must NEVER run under a web SAPI. Even though the
 * file lives inside the document root, a request like GET /scripts/fm-worker.php
 * could be routed to PHP-FPM/FrankenPHP. We refuse anything that is not the
 * CLI binary invoked with a real $argv — no headers, no output, no error
 * messages that could leak filesystem info to a remote attacker.
 */
if (PHP_SAPI !== 'cli' || ! isset($argv) || ! is_array($argv)) {
    http_response_code(404);
    exit;
}

ini_set('display_errors', '0');
error_reporting(E_ALL);

/** Root prefix every --root value must live under. Defense in depth: even if
 * the calling Laravel service is compromised and passes an arbitrary path,
 * the worker refuses anything outside /var/www/vhosts/. */
const ALLOWED_ROOT_PREFIX = '/var/www/vhosts/';

function fail(string $message, int $code = 1): never
{
    fwrite(STDERR, $message);
    exit($code);
}

function parseArgs(array $argv): array
{
    $out = [];
    foreach (array_slice($argv, 1) as $arg) {
        if (! str_starts_with($arg, '--')) {
            continue;
        }
        $kv = substr($arg, 2);
        $pos = strpos($kv, '=');
        if ($pos === false) {
            $out[$kv] = true;
        } else {
            $out[substr($kv, 0, $pos)] = substr($kv, $pos + 1);
        }
    }

    return $out;
}

function normalizeRelative(string $path): string
{
    $path = str_replace('\\', '/', $path);
    $path = preg_replace('#/+#', '/', $path) ?? $path;

    $parts = explode('/', $path);
    $out = [];
    foreach ($parts as $p) {
        if ($p === '' || $p === '.' || $p === '..') {
            continue;
        }
        $out[] = $p;
    }

    return implode('/', $out);
}

function realpathNorm(string $path): false|string
{
    $r = realpath($path);

    return $r === false ? false : str_replace('\\', '/', $r);
}

function resolvePath(string $root, string $realRoot, string $relative, bool $allowMissing = true): string
{
    $relative = normalizeRelative($relative);
    $full = $relative === '' ? $root : $root.'/'.$relative;

    $real = realpathNorm($full);

    if ($real !== false) {
        if (! ($real === $realRoot || str_starts_with($real, $realRoot.'/'))) {
            fail("Path escapes root: {$relative}");
        }

        return $real;
    }

    if (! $allowMissing) {
        fail("Path not found: {$relative}");
    }

    // A link that points at nothing does not resolve either, and writing to it
    // would create the file it names, wherever that is.
    if (is_link($full)) {
        fail("Path is a link: {$relative}");
    }

    $parentReal = realpathNorm(dirname($full));
    if ($parentReal === false || ! ($parentReal === $realRoot || str_starts_with($parentReal, $realRoot.'/'))) {
        fail("Parent path not accessible: {$relative}");
    }

    return $parentReal.'/'.basename($full);
}

function permissionsString(int $mode): string
{
    $perms = '';
    $map = [
        [0400, 'r'], [0200, 'w'], [0100, 'x'],
        [0040, 'r'], [0020, 'w'], [0010, 'x'],
        [0004, 'r'], [0002, 'w'], [0001, 'x'],
    ];
    foreach ($map as [$bit, $char]) {
        $perms .= ($mode & $bit) ? $char : '-';
    }
    if ($mode & 04000) {
        $perms[2] = ($mode & 0100) ? 's' : 'S';
    }
    if ($mode & 02000) {
        $perms[5] = ($mode & 0010) ? 's' : 'S';
    }
    if ($mode & 01000) {
        $perms[8] = ($mode & 0001) ? 't' : 'T';
    }

    return $perms;
}

function statEntry(string $name, string $fullPath, string $relativePath): array
{
    $isLink = is_link($fullPath);
    $isDir = is_dir($fullPath);
    $stat = @lstat($fullPath);
    $mode = $stat['mode'] ?? 0;
    $size = ($isDir || $isLink) ? null : (is_file($fullPath) ? @filesize($fullPath) : null);
    if ($size === false) {
        $size = null;
    }

    return [
        'name' => $name,
        'path' => $relativePath,
        'type' => ($isDir || ($isLink && is_dir($fullPath))) ? 'directory' : 'file',
        'size' => $size,
        'lastModified' => $stat['mtime'] ?? null,
        'permissions' => permissionsString($mode),
        'permissionsOctal' => sprintf('%04o', $mode & 07777),
    ];
}

function deleteRecursive(string $fullPath): void
{
    if (is_dir($fullPath) && ! is_link($fullPath)) {
        $entries = @scandir($fullPath) ?: [];
        foreach ($entries as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            deleteRecursive($fullPath.'/'.$e);
        }
        if (! @rmdir($fullPath)) {
            fail("Failed to remove directory: {$fullPath}");
        }

        return;
    }

    if (! @unlink($fullPath)) {
        fail("Failed to delete: {$fullPath}");
    }
}

/**
 * Like resolvePath(), for an entry that is itself removed or renamed: a link
 * is the link, not what it points to. Deleting public/storage must not empty
 * the directory behind it, and a link that points at nothing or out of the
 * site can still be removed.
 */
function resolveEntry(string $root, string $realRoot, string $relative): string
{
    $relative = normalizeRelative($relative);

    if ($relative !== '') {
        $parent = dirname($relative);
        $parentFull = resolvePath($root, $realRoot, $parent === '.' ? '' : $parent, allowMissing: false);
        $full = $parentFull.'/'.basename($relative);

        if (is_link($full)) {
            return $full;
        }
    }

    return resolvePath($root, $realRoot, $relative, allowMissing: false);
}

/**
 * Creates $relative and the missing directories above it one level at a time,
 * so that each of them is checked against the root like any other path.
 * Returns the directory's real path.
 */
function ensureDirectories(string $root, string $realRoot, string $relative): string
{
    $walk = '';
    $full = $realRoot;

    foreach (array_filter(explode('/', normalizeRelative($relative)), static fn (string $part): bool => $part !== '') as $part) {
        $walk = $walk === '' ? $part : $walk.'/'.$part;
        $full = resolvePath($root, $realRoot, $walk);

        if (! is_dir($full) && ! @mkdir($full, 0755) && ! is_dir($full)) {
            fail("Failed to create directory: {$walk}");
        }
    }

    return $full;
}

/** Whether the archive entry is a symbolic link, the way addPathToZip() stores one. */
function isLinkEntry(ZipArchive $zip, int $index): bool
{
    $system = 0;
    $attributes = 0;

    return $zip->getExternalAttributesIndex($index, $system, $attributes)
        && $system === ZipArchive::OPSYS_UNIX
        && (($attributes >> 16) & 0170000) === 0120000;
}

/**
 * Where a link at $linkFull with the given target would point, without asking
 * the filesystem: "." and ".." are taken at face value.
 */
function linkDestination(string $linkFull, string $target): string
{
    $path = str_starts_with($target, '/') ? $target : dirname($linkFull).'/'.$target;
    $out = [];

    foreach (explode('/', $path) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            array_pop($out);

            continue;
        }
        $out[] = $part;
    }

    return '/'.implode('/', $out);
}

/**
 * Puts a link from an archive back, but only one that stays inside the site's
 * directory. Returns false when the link was left out.
 */
function restoreLink(string $root, string $realRoot, string $relative, string $target): bool
{
    $relative = normalizeRelative($relative);
    if ($relative === '' || $target === '' || strlen($target) > 4096 || str_contains($target, "\0")) {
        return false;
    }

    $parentRelative = dirname($relative);
    $parentFull = resolvePath($root, $realRoot, $parentRelative === '.' ? '' : $parentRelative, allowMissing: false);
    $linkFull = $parentFull.'/'.basename($relative);

    $destination = linkDestination($linkFull, $target);
    if (! ($destination === $realRoot || str_starts_with($destination, $realRoot.'/'))) {
        return false;
    }

    if (is_link($linkFull) || is_file($linkFull)) {
        @unlink($linkFull);
    } elseif (file_exists($linkFull)) {
        return false;
    }

    if (! @symlink($target, $linkFull)) {
        return false;
    }

    // Lexically inside, but an existing link on the way may still lead out.
    $real = realpathNorm($linkFull);
    if ($real !== false && ! ($real === $realRoot || str_starts_with($real, $realRoot.'/'))) {
        @unlink($linkFull);

        return false;
    }

    return true;
}

function addPathToZip(ZipArchive $zip, string $fullPath, string $entryPath): void
{
    // A link goes into the archive as a link. Followed, it would put the file
    // it points to into the archive, from wherever on this machine that file is.
    if (is_link($fullPath)) {
        $target = @readlink($fullPath);
        if ($target !== false && $zip->addFromString($entryPath, $target)) {
            $zip->setExternalAttributesName($entryPath, ZipArchive::OPSYS_UNIX, 0120777 << 16);
        }

        return;
    }

    if (is_dir($fullPath)) {
        $zip->addEmptyDir($entryPath);
        $entries = @scandir($fullPath) ?: [];
        foreach ($entries as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            addPathToZip($zip, $fullPath.'/'.$e, $entryPath.'/'.$e);
        }

        return;
    }

    // Regular files only: a pipe or a socket would be read without end.
    if (is_file($fullPath)) {
        $zip->addFile($fullPath, $entryPath);
    }
}

$args = parseArgs($argv);
$root = $args['root'] ?? null;
$action = $args['action'] ?? null;

if (! is_string($root) || $root === '' || ! is_dir($root)) {
    fail("Invalid --root: {$root}");
}
$root = str_replace('\\', '/', $root);
$realRoot = realpathNorm($root);
if ($realRoot === false) {
    fail("Failed to resolve --root: {$root}");
}

/*
 * Tenant isolation guard. On a Linux production container the allowed prefix
 * is /var/www/vhosts/ — every FTP user homedir is provisioned under it. We
 * refuse anything outside this tree (e.g. /etc, /root, /var/www/AlphaPanel)
 * so a compromised caller cannot pivot the worker against other paths.
 *
 * The realpath check uses the resolved root, blocking symlink-based escape
 * attempts where $root itself is a symlink pointing outside the vhosts tree.
 */
if (PHP_OS_FAMILY !== 'Windows'
    && ! str_starts_with($realRoot, ALLOWED_ROOT_PREFIX)) {
    fail('Root outside allowed prefix.');
}

if (! is_string($action) || $action === '') {
    fail('Missing --action');
}

switch ($action) {
    case 'list':
        $path = $args['path'] ?? '';
        $full = resolvePath($root, $realRoot, $path, allowMissing: false);
        if (! is_dir($full)) {
            fail("Not a directory: {$path}");
        }

        $entries = @scandir($full);
        if ($entries === false) {
            fail("Failed to read directory: {$path}");
        }

        $relBase = normalizeRelative($path);
        $items = [];
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $childFull = $full.'/'.$name;
            $childRel = $relBase === '' ? $name : $relBase.'/'.$name;
            $items[] = statEntry($name, $childFull, $childRel);
        }

        usort($items, function (array $a, array $b): int {
            if ($a['type'] !== $b['type']) {
                return $a['type'] === 'directory' ? -1 : 1;
            }

            return strcasecmp($a['name'], $b['name']);
        });

        echo json_encode($items, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit(0);

    case 'stat':
        $path = $args['path'] ?? '';
        $full = resolvePath($root, $realRoot, $path, allowMissing: false);
        $rel = normalizeRelative($path);
        echo json_encode(statEntry(basename($full), $full, $rel), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit(0);

    case 'read':
        $path = $args['path'] ?? '';
        $full = resolvePath($root, $realRoot, $path, allowMissing: false);
        if (! is_file($full)) {
            fail("Not a file: {$path}");
        }
        $fp = @fopen($full, 'rb');
        if ($fp === false) {
            fail("Failed to open: {$path}");
        }
        while (! feof($fp)) {
            $chunk = fread($fp, 65536);
            if ($chunk === false) {
                break;
            }
            echo $chunk;
        }
        fclose($fp);
        exit(0);

    case 'write':
        $path = $args['path'] ?? '';
        $full = resolvePath($root, $realRoot, $path);
        $fp = @fopen($full, 'wb');
        if ($fp === false) {
            fail("Failed to open for write: {$path}");
        }
        while (! feof(STDIN)) {
            $chunk = fread(STDIN, 65536);
            if ($chunk === false || $chunk === '') {
                break;
            }
            if (@fwrite($fp, $chunk) === false) {
                fclose($fp);
                fail("Failed to write: {$path}");
            }
        }
        fclose($fp);
        exit(0);

    case 'mkdir':
        ensureDirectories($root, $realRoot, (string) ($args['path'] ?? ''));
        exit(0);

    case 'delete':
        $pathsJson = $args['paths'] ?? '[]';
        $paths = json_decode($pathsJson, true);
        if (! is_array($paths)) {
            fail('Invalid --paths JSON');
        }
        foreach ($paths as $p) {
            if (! is_string($p)) {
                continue;
            }
            deleteRecursive(resolveEntry($root, $realRoot, $p));
        }
        exit(0);

    case 'rename':
        $from = $args['from'] ?? '';
        $to = $args['to'] ?? '';
        $fromFull = resolveEntry($root, $realRoot, (string) $from);
        $toFull = resolvePath($root, $realRoot, $to);
        if (! @rename($fromFull, $toFull)) {
            fail("Failed to rename: {$from} → {$to}");
        }
        exit(0);

    case 'chmod':
        $path = $args['path'] ?? '';
        $mode = $args['mode'] ?? '';
        if (! preg_match('/^[0-7]{3,4}$/', (string) $mode)) {
            fail("Invalid mode: {$mode}");
        }
        $full = resolvePath($root, $realRoot, $path, allowMissing: false);
        $octal = octdec((string) $mode);
        if (! is_int($octal) || ! @chmod($full, $octal)) {
            fail("chmod failed: {$path}");
        }
        exit(0);

    case 'compress':
        $pathsJson = $args['paths'] ?? '[]';
        $paths = json_decode($pathsJson, true);
        if (! is_array($paths)) {
            fail('Invalid --paths JSON');
        }
        $zipPath = $args['zip'] ?? '';
        $zipFull = resolvePath($root, $realRoot, $zipPath);

        $zip = new ZipArchive;
        if ($zip->open($zipFull, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            fail("Failed to create zip: {$zipPath}");
        }

        foreach ($paths as $p) {
            if (! is_string($p)) {
                continue;
            }
            $itemFull = resolvePath($root, $realRoot, $p, allowMissing: false);
            addPathToZip($zip, $itemFull, basename($itemFull));
        }
        if (! $zip->close()) {
            fail("Failed to write zip: {$zipPath}");
        }
        exit(0);

    case 'decompress':
        $zipPath = $args['zip'] ?? '';
        $destDir = normalizeRelative($args['dest'] ?? '');
        $zipFull = resolvePath($root, $realRoot, $zipPath, allowMissing: false);

        ensureDirectories($root, $realRoot, $destDir);

        $zip = new ZipArchive;
        if ($zip->open($zipFull) !== true) {
            fail("Failed to open zip: {$zipPath}");
        }

        $linksLeftOut = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entryName = $zip->getNameIndex($i);
            if ($entryName === false || str_contains($entryName, '..')) {
                continue;
            }
            $targetRel = ($destDir === '' ? '' : $destDir.'/').$entryName;

            if (str_ends_with($entryName, '/')) {
                ensureDirectories($root, $realRoot, $targetRel);

                continue;
            }

            // Archives do not have to list the directories their files are in.
            $parentRel = dirname(normalizeRelative($targetRel));
            ensureDirectories($root, $realRoot, $parentRel === '.' ? '' : $parentRel);

            // A link comes back as a link (public/storage, node_modules/.bin, ...)
            // when it points inside the site's directory, and is left out otherwise.
            if (isLinkEntry($zip, $i)) {
                $linkTarget = $zip->getFromIndex($i);
                if ($linkTarget === false || ! restoreLink($root, $realRoot, $targetRel, $linkTarget)) {
                    $linksLeftOut[] = $entryName;
                }

                continue;
            }

            $targetFull = resolvePath($root, $realRoot, $targetRel);

            $contents = $zip->getFromIndex($i);
            if ($contents === false) {
                continue;
            }
            if (@file_put_contents($targetFull, $contents) === false) {
                fail("Failed to extract: {$entryName}");
            }
        }
        $zip->close();

        // One short line, whatever the archive holds: the caller reads this
        // pipe only after the other one is closed.
        if ($linksLeftOut !== []) {
            $names = array_map(
                static fn (string $name): string => substr((string) preg_replace('/[^\x20-\x7E]/', '?', $name), 0, 120),
                array_slice($linksLeftOut, 0, 5),
            );
            fwrite(STDERR, sprintf(
                '%d link(s) pointing outside the site were left out: %s%s',
                count($linksLeftOut),
                implode(', ', $names),
                count($linksLeftOut) > 5 ? ', ...' : '',
            ));
        }
        exit(0);

    case 'move-uploaded':
        $tmpSrc = $args['src'] ?? '';
        $destPath = $args['dest'] ?? '';
        if (! is_string($tmpSrc) || ! is_file($tmpSrc) || ! is_readable($tmpSrc)) {
            fail("Source not readable: {$tmpSrc}");
        }
        $destFull = resolvePath($root, $realRoot, $destPath);

        // copy + unlink (cross-filesystem-safe; rename fails between mounts)
        if (! @copy($tmpSrc, $destFull)) {
            fail("Failed to copy upload to: {$destPath}");
        }
        @unlink($tmpSrc);
        exit(0);

    case 'exists':
        $path = $args['path'] ?? '';
        $full = resolvePath($root, $realRoot, $path, allowMissing: true);
        echo file_exists($full) ? '1' : '0';
        exit(0);

    default:
        fail("Unknown action: {$action}");
}
