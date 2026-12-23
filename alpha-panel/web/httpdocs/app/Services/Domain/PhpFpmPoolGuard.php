<?php

namespace App\Services\Domain;

use App\Models\AuditLog;
use App\Models\PhpVersion;
use App\Services\PortainerService;
use Illuminate\Support\Facades\Log;

/**
 * Keeps the pool of one site from stopping PHP-FPM for every site that uses
 * the same PHP version.
 *
 * php-fpm loads all pools of a version or none of them. A pool whose web root
 * is gone (the tenant deleted the directory or is replacing it), whose account
 * no longer exists or that names no account makes the master refuse its whole
 * configuration: a reload then ends the running master, and a restart does not
 * come back up.
 *
 * The script below runs before the panel reloads or restarts a version and
 * when the php-code-server container starts (its entrypoint carries the same
 * text). It recreates a web root that is merely missing, as the site's own
 * account, and sets aside ("<name>.conf.disabled") a pool that php-fpm still
 * refuses, so that only that site stays down. Writing the pool again brings it
 * back.
 */
class PhpFpmPoolGuard
{
    /** php-fpm's exit status for a configuration it refuses. */
    private const REFUSED = 78;

    /**
     * argv: php-fpm binary, its main configuration file, the pool directory.
     * Prints "REPAIRED <file> <directory>" and "DISABLED <file> <reason>".
     * Exits 78 when php-fpm still refuses the configuration, otherwise 0.
     */
    public const SCRIPT = <<<'SH'
bin=$1; conf=$2; pools=$3
[ -x "$bin" ] && [ -f "$conf" ] && [ -d "$pools" ] || exit 0

set_aside() {
  if mv -f -- "$1" "$1.disabled"; then
    echo "DISABLED ${1##*/} $2"
  else
    echo "Could not set $1 aside." >&2
    exit 78
  fi
}

# A pool that names no account, an unknown one or root. The configuration test
# does not report all of these in every PHP version; the start always fails.
set -- "$pools"/*.conf
if [ -f "$1" ]; then
  awk -F: '
    function report() {
      if (file == "" || !pool) return
      if (user == "") print file "|it names no account"
      else if (user ~ /^[0-9]+$/) { if (user + 0 == 0) print file "|it runs as root" }
      else if (!(user in uid)) print file "|its account " user " does not exist"
      else if (uid[user] + 0 == 0) print file "|it runs as root"
    }
    FILENAME == "/etc/passwd" { uid[$1] = $3; next }
    FNR == 1 { report(); file = FILENAME; user = ""; pool = 0 }
    /^[ \t]*\[/ { pool = 1 }
    /^[ \t]*user[ \t]*=/ { user = $0; sub(/^[ \t]*user[ \t]*=[ \t]*/, "", user); sub(/[ \t]*(;.*)?$/, "", user) }
    END { report() }
  ' /etc/passwd "$@" | while IFS='|' read -r file reason; do
    if [ -f "$file" ] && [ ! -L "$file" ]; then set_aside "$file" "$reason"; fi
  done
fi

round=0
while :; do
  out=$("$bin" --test --fpm-config "$conf" 2>&1)
  [ $? -eq 78 ] || exit 0
  round=$((round + 1))
  line=$(printf '%s\n' "$out" | grep -m 1 'ERROR: \[pool ')
  pool=$(printf '%s\n' "$line" | sed -n 's/^.*ERROR: \[pool \([^]]*\)\] .*$/\1/p')
  case "$pool" in ''|.*|*/*) pool= ;; esac
  file="$pools/$pool.conf"
  if [ -z "$pool" ] || [ ! -f "$file" ] || [ -L "$file" ] || [ "$round" -gt 50 ]; then
    printf '%s\n' "$out" | grep 'ERROR' >&2
    exit 78
  fi
  dir=$(printf '%s\n' "$line" | sed -n "s/^.*the chdir path '\(.*\)' does not exist or is not a directory.*$/\1/p")
  user=$(sed -n 's/^[[:space:]]*user[[:space:]]*=[[:space:]]*\([^[:space:];]*\).*$/\1/p' "$file" | tail -n 1)
  if [ -n "$dir" ] && [ ! -e "$dir" ] && [ ! -L "$dir" ] \
    && uid=$(id -u -- "$user" 2>/dev/null) && [ "$uid" -ge 1000 ] && [ "$uid" -lt 60000 ] \
    && runuser -u "$user" -- mkdir -p -- "$dir" 2>/dev/null && [ -d "$dir" ]; then
    echo "REPAIRED ${file##*/} $dir"
    continue
  fi
  set_aside "$file" "${line#*ERROR: }"
done
SH;

    public function __construct(private PortainerService $portainer) {}

    /**
     * Whether php-fpm of this version can load its configuration, after the
     * repairs described above. When that cannot be found out (no such binary,
     * the container cannot be reached) the answer is true: the caller then
     * behaves as it did before this check existed.
     */
    public function ensureLoadable(PhpVersion $version): bool
    {
        $slug = (string) $version->slug;
        $pools = rtrim((string) $version->fpm_pool_dir, '/');

        if (preg_match('/\A[0-9]{1,2}\.[0-9]{1,2}\z/', $slug) !== 1 || ! str_starts_with($pools, '/')) {
            return true;
        }

        try {
            $result = $this->portainer->execInContainer(
                (string) config('panel.php_code_server_container', 'php-code-server'),
                ['sh', '-c', self::SCRIPT, 'sh', "/usr/sbin/php-fpm{$slug}", dirname($pools).'/php-fpm.conf', $pools],
                120,
            );
        } catch (\Throwable $e) {
            Log::warning("PHP-FPM {$slug}: the configuration could not be checked: {$e->getMessage()}");

            return true;
        }

        foreach (preg_split('/\R/', (string) $result->output) ?: [] as $line) {
            if (preg_match('/\A(DISABLED|REPAIRED) (\S+) (.+)\z/', trim($line), $match) !== 1) {
                continue;
            }

            if ($match[1] === 'REPAIRED') {
                Log::warning("PHP-FPM {$slug}: the web root {$match[3]} of {$match[2]} was missing and has been created again.");

                continue;
            }

            Log::critical("PHP-FPM {$slug}: pool {$match[2]} was disabled, php-fpm would not start with it: {$match[3]}");
            $this->audit("PHP-FPM {$slug}: pool {$match[2]} disabled ({$match[3]}). Save the domain or run panel:apply for it once the cause is fixed.");
        }

        if ($result->exitCode === self::REFUSED) {
            $reason = trim((string) $result->errorOutput) ?: 'no reason given';
            Log::critical("PHP-FPM {$slug} refuses its configuration and was not reloaded: {$reason}");
            $this->audit("PHP-FPM {$slug} refuses its configuration and was not reloaded: ".mb_substr($reason, 0, 400));

            return false;
        }

        return true;
    }

    private function audit(string $summary): void
    {
        try {
            AuditLog::create(['action' => 'php_fpm_pool_guard', 'summary' => $summary]);
        } catch (\Throwable $e) {
            Log::warning("Could not record the audit entry: {$e->getMessage()}");
        }
    }
}
