<?php

namespace App\Services\Domain;

use App\Enums\DomainType;
use App\Models\Domain;
use App\Services\PortainerService;
use App\Support\SystemAccount;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

class DomainDirectoryService
{
    /**
     * Ensure domain directories exist inside the php-code-server container.
     * Creates httpdocs, logs dirs and sets ownership to the FTP/pool user.
     */
    public function ensureDirectories(Domain $domain): void
    {
        $basePath = $domain->getBasePath();
        $webRoot = $domain->getWebRootPath();
        $logsPath = "{$basePath}/logs";
        $poolUser = $domain->getEffectiveFtpUsername();

        if ($poolUser !== null && SystemAccount::isPrivilegedOrAmbiguous($poolUser)) {
            throw new \RuntimeException("Refusing to provision {$domain->fqdn}: its FTP username is a system account name.");
        }

        // Owner: pool/FTP user. Group: www-data so Apache can read static
        // assets and traverse directories without per-file chown after every
        // PHP-generated upload. Group gets read+execute on every file/dir so
        // Apache www-data can serve static content the FPM pool generates.
        $result = app(PortainerService::class)->execInContainer('php-code-server', [
            'sh', '-c', self::SAFE_OWNERSHIP_SCRIPT, 'sh', $basePath, "{$poolUser}:www-data", $webRoot, $logsPath,
        ], 300);

        if ($result->isSuccessful()) {
            Log::info("Ensured directories for {$domain->fqdn}: {$webRoot}, {$logsPath} (owner: {$poolUser}:www-data)");
        } else {
            Log::warning("Directory setup incomplete for {$domain->fqdn}: ".trim($result->errorOutput.' '.$result->output));
        }

        $this->writeUserIni($domain);
    }

    /**
     * Write a .user.ini with open_basedir restriction to the domain's web root.
     * The file is owned by root and made immutable with chattr +i so site owners cannot modify or delete it.
     */
    public function writeUserIni(Domain $domain): void
    {
        $openBasedir = implode(':', [$domain->getBasePath(), '/tmp', '/dev/urandom']);

        $container = $domain->type === DomainType::CaddyWebServer
            ? 'frankenphp'
            : 'php-code-server';

        $result = app(PortainerService::class)->execInContainer($container, [
            'sh', '-c', self::userIniScript($domain),
        ]);

        if (! $result->isSuccessful()) {
            Log::error("Failed to write .user.ini for {$domain->fqdn}: {$result->errorOutput} {$result->output}");

            return;
        }

        Log::info("Wrote .user.ini for {$domain->fqdn} (open_basedir: {$openBasedir})");
    }

    /**
     * Shell script that (re)creates the root-owned, read-only .user.ini of a
     * domain without following tenant-controlled symlinks.
     *
     * The web root is writable by the tenant, so `.user.ini` (or a directory on
     * the way to it) can be a symlink to another tenant's file or to /etc. The
     * script therefore pins the working directory with `cd -P`, refuses a web
     * root that resolves outside the domain's own tree, builds the file in a
     * root-only temp location and renames it into place. No chown or chmod is
     * ever applied to a path the tenant can swap.
     */
    public static function userIniScript(Domain $domain): string
    {
        $basePath = $domain->getBasePath();
        // A subdomain lives in {apex}/subdomains/{slug} and may share the apex web root.
        $jail = $domain->isSubdomain() ? dirname($basePath, 2) : $basePath;

        $webRoot = escapeshellarg($domain->getWebRootPath());
        $jail = escapeshellarg($jail);
        $openBasedir = escapeshellarg(implode(':', [$basePath, '/tmp', '/dev/urandom']));

        return implode('; ', [
            "cd -P -- {$webRoot} 2>/dev/null || { echo 'Web root not found.' >&2; exit 1; }",
            "case \"\$(pwd -P)/\" in {$jail}/*) ;; *) echo 'Refusing to write .user.ini: the web root resolves outside the domain directory.' >&2; exit 1 ;; esac",
            't=$(mktemp) || exit 1',
            // printf with %s: the open_basedir value is an argument, never part of the format string.
            "printf '; AlphaPanel -- DO NOT MODIFY\\nopen_basedir = %s\\n' {$openBasedir} > \"\$t\" && chmod 444 \"\$t\" || { rm -f \"\$t\"; exit 1; }",
            'chattr -i ./.user.ini 2>/dev/null || true',
            'mv -f -T "$t" ./.user.ini || { rm -f "$t"; exit 1; }',
            '[ -L ./.user.ini ] || chattr +i ./.user.ini 2>/dev/null || true',
        ]);
    }

    /**
     * Creates directories and fixes ownership as root without being redirected
     * by symlinks. Everything below a domain's base directory is writable by its
     * tenant, so a path component (for example "subdomains") can be replaced by
     * a link to another tenant's tree or to /etc at any time.
     *
     * - A missing directory is only created when no existing component of its
     *   path is a symlink. The path is first reduced to its plain form: a web
     *   root saved as "/httpdocs/public/" or "/httpdocs//public" names the same
     *   directory and has to be created like any other.
     * - The recursive chown/chmod only runs from inside the base directory after
     *   `cd -P` confirmed that it is the canonical path.
     *
     * argv: base path, "owner:group", directories to create...
     */
    public const SAFE_OWNERSHIP_SCRIPT = <<<'SH'
base=$1; owner=$2; shift 2
status=0
for target in "$@"; do
  [ -d "$target" ] && continue
  plain=$(realpath -m -s -- "$target" 2>/dev/null)
  if [ -n "$plain" ] && [ "$(realpath -m -- "$target" 2>/dev/null)" = "$plain" ]; then
    mkdir -p -- "$plain" || status=1
  else
    echo "Not creating $target: a path component is a symlink." >&2
    status=1
  fi
done
if cd -P -- "$base" 2>/dev/null && [ "$(pwd -P)" = "$base" ]; then
  chown -R -- "$owner" . || status=1
  chmod -R g+rX . || status=1
else
  echo "Not changing ownership of $base: it is not a canonical directory." >&2
  status=1
fi
exit $status
SH;

    /**
     * Atomically write a config file. fsync ensures the bytes hit the disk
     * before rename, so Caddy never sees a half-written file under high I/O.
     */
    public function writeConfigFile(string $filePath, string $content): void
    {
        $dir = dirname($filePath);
        if (! File::isDirectory($dir)) {
            File::makeDirectory($dir, 0755, true);
        }

        $tempPath = $filePath.'.tmp.'.uniqid();

        $handle = @fopen($tempPath, 'wb');
        if ($handle === false) {
            throw new \RuntimeException("Failed to open temp config file: {$tempPath}");
        }

        try {
            if (@fwrite($handle, $content) === false) {
                throw new \RuntimeException("Failed to write temp config file: {$tempPath}");
            }
            @fflush($handle);
            if (function_exists('fsync')) {
                @fsync($handle);
            }
        } finally {
            @fclose($handle);
        }

        if (! @rename($tempPath, $filePath)) {
            @unlink($tempPath);
            throw new \RuntimeException("Failed to move temp config file into place: {$filePath}");
        }

        Log::info("Configuration file written: {$filePath}");
    }
}
