<?php

namespace App\Services;

use App\Enums\DomainType;
use App\Models\Domain;
use App\Models\FtpUser;
use App\Services\Domain\DomainDirectoryService;
use App\Services\Domain\PhpFpmConfigRenderer;
use App\Support\SystemAccount;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

class FtpUserService
{
    /**
     * Placeholder for the second users.env field. FTP authenticates against
     * MySQL and the container entrypoints create the Linux accounts locked, so
     * this value is never a credential and must never be handed to chpasswd.
     */
    private const DUMMY_PASSWORD = '12345';

    /**
     * Uid/gid range of tenant accounts inside the PHP containers. Everything
     * below belongs to the image (root, www-data, ...); 65534 is nobody.
     * The container entrypoints enforce the same range.
     */
    private const MIN_TENANT_UID = 1000;

    private const MAX_TENANT_UID = 59999;

    public function __construct(
        private PortainerService $portainer,
    ) {}

    /**
     * Create an FTP user for a domain and sync the users.env file.
     *
     * ProFTPD authenticates via MySQL (password column).
     * The users.env file is only used for system user creation in PHP containers.
     */
    public function addUser(Domain $domain, string $username, string $password): FtpUser
    {
        $this->assertNewUsername($username);

        $uid = $this->getNextUid();

        $ftpUser = FtpUser::create([
            'domain_id' => $domain->id,
            'username' => $username,
            'homedir' => $domain->getBasePath(),
            'encrypted_password' => $password,
            'password' => $this->hashPasswordForFtp($password),
            'uid' => $uid,
            'gid' => $uid,
            'shell' => '/bin/bash',
        ]);

        $this->syncUsersEnv(targetUsername: $ftpUser->username, oldUsername: null);
        $this->restartPhpContainers();

        return $ftpUser;
    }

    /**
     * Update an FTP user's password and/or username.
     *
     * Password changes update MySQL only — ProFTPD reads live, no restart needed.
     * Username changes require PHP container restart for system user rename.
     */
    public function updateUser(FtpUser $ftpUser, ?string $password = null, ?string $username = null): void
    {
        $oldUsername = $ftpUser->username;
        $usernameChanged = $username && $username !== $oldUsername;

        if ($usernameChanged) {
            $this->assertNewUsername($username);
            $ftpUser->update(['username' => $username]);
        }

        if ($password) {
            $ftpUser->update([
                'encrypted_password' => $password,
                'password' => $this->hashPasswordForFtp($password),
            ]);
        }

        $this->syncUsersEnv(
            targetUsername: $ftpUser->username,
            oldUsername: $usernameChanged ? $oldUsername : null,
        );

        if ($usernameChanged) {
            // PHP-FPM pools and supervisor programs name the account. Left with
            // the old name, php-fpm would start none of the pools of that PHP
            // version after the restart and supervisord none of its programs.
            $this->rewriteAccountReferences($ftpUser);

            // The renamed account keeps its UID. Drop the old name from the running
            // containers first: an entrypoint that still finds the UID taken cannot
            // create the new account (images built before the entrypoint handled
            // this abort on it and never come back up).
            $this->removeSystemUser($oldUsername, $ftpUser->uid !== null ? (int) $ftpUser->uid : null);
            $this->restartPhpContainers();
        }
    }

    /**
     * Write again every generated file that carries the account name of this
     * FTP user: the PHP-FPM pool and the site programs of its domain and of the
     * subdomains that run as the same account, and the Django program.
     * Nothing is reloaded here; the caller restarts the containers.
     */
    private function rewriteAccountReferences(FtpUser $ftpUser): void
    {
        $domain = Domain::query()->with(['ftpUser', 'phpVersion', 'phpSetting', 'djangoApp'])->find($ftpUser->domain_id);

        if ($domain === null) {
            return;
        }

        $inheriting = Domain::query()
            ->where('parent_domain_id', $domain->id)
            ->whereDoesntHave('ftpUser')
            ->with(['parentDomain.ftpUser', 'phpVersion', 'phpSetting'])
            ->get();

        foreach ([$domain, ...$inheriting] as $affected) {
            try {
                app(PhpFpmConfigRenderer::class)->writePhpFpmConfig($affected);
            } catch (\Throwable $e) {
                Log::error("PHP-FPM pool of {$affected->fqdn} not rewritten for the renamed FTP user: {$e->getMessage()}");
            }

            try {
                app(SupervisorConfigService::class)->resyncAll($affected->fqdn, apply: false);
            } catch (\Throwable $e) {
                Log::error("Site programs of {$affected->fqdn} not rewritten for the renamed FTP user: {$e->getMessage()}");
            }
        }

        if ($domain->djangoApp !== null) {
            try {
                app(DjangoAppService::class)->rewriteForRenamedAccount($domain->djangoApp);
            } catch (\Throwable $e) {
                Log::error("Django program of {$domain->fqdn} not rewritten for the renamed FTP user: {$e->getMessage()}");
            }
        }
    }

    /**
     * Pick a free, valid username derived from the domain name.
     */
    public function suggestUsername(string $fqdn): string
    {
        $base = SystemAccount::suggestFromFqdn($fqdn);
        $candidate = $base;
        $suffix = 1;

        while (! SystemAccount::isValidNewUsername($candidate) || FtpUser::where('username', $candidate)->exists()) {
            $candidate = substr($base, 0, 28).$suffix;
            $suffix++;
        }

        return $candidate;
    }

    /**
     * The username becomes a Linux account and the identity of everything the
     * tenant runs, so new names are checked here as well as in the requests.
     *
     * @throws \InvalidArgumentException When the name may not be used for a new account.
     */
    private function assertNewUsername(string $username): void
    {
        if (! SystemAccount::isValidNewUsername($username)) {
            throw new \InvalidArgumentException('Invalid FTP username.');
        }
    }

    /**
     * Update FTP user's homedir (used during domain rename).
     */
    public function updateHomedir(FtpUser $ftpUser, string $newPath): void
    {
        $ftpUser->update(['homedir' => $newPath]);
        $this->syncUsersEnv();
        $this->restartPhpContainers();
    }

    /**
     * Remove an FTP user and sync the users.env file.
     */
    public function removeUser(FtpUser $ftpUser): void
    {
        $username = $ftpUser->username;
        $uid = $ftpUser->uid !== null ? (int) $ftpUser->uid : null;

        $ftpUser->delete();
        $this->syncUsersEnv();
        $this->removeSystemUser($username, $uid);
    }

    /**
     * Fix file ownership (chown) for a domain's base directory.
     *
     * Runs inside the PHP container that serves the domain. The .user.ini is
     * immutable, so the flag is cleared before the bulk chown and restored
     * (root-owned, 444, +i) afterwards so the site owner cannot tamper with it.
     *
     * @return string Audit summary of the command that ran.
     *
     * @throws \RuntimeException When the domain has no FTP user, or the chown fails.
     */
    public function fixPermissions(Domain $domain): string
    {
        $domain->loadMissing('ftpUser');

        if (! $domain->ftpUser) {
            throw new \RuntimeException('No FTP user exists for this domain.');
        }

        $username = (string) $domain->ftpUser->username;

        if (SystemAccount::isPrivilegedOrAmbiguous($username)) {
            throw new \RuntimeException('The FTP username of this domain is a system account name.');
        }

        $basePath = escapeshellarg($domain->getBasePath());
        $userIniPath = escapeshellarg("{$domain->getWebRootPath()}/.user.ini");

        $container = $domain->type === DomainType::ApacheReverseProxy
            ? 'php-code-server'
            : 'frankenphp';

        // Unlock .user.ini before bulk chown (immutable flag prevents ownership change)
        $this->portainer->execInContainer(
            $container,
            ['sh', '-c', "chattr -i {$userIniPath} 2>/dev/null || true"],
        );

        $result = $this->portainer->execInContainer(
            $container,
            // Everything below the base path is tenant-writable, so the recursive
            // chown runs from inside the directory after `cd -P` confirmed it is the
            // canonical path. A symlinked component (e.g. "subdomains" pointing at
            // another tenant or /etc) can therefore not redirect it.
            ['sh', '-c', "cd -P -- {$basePath} 2>/dev/null && [ \"\$(pwd -P)\" = {$basePath} ] || { echo 'Refusing to change ownership: the base path is not a canonical directory.' >&2; exit 1; }; chown ".escapeshellarg($username).':www-data -R .'],
            300,
        );

        if (! $result->isSuccessful()) {
            $error = trim($result->errorOutput) !== '' ? trim($result->errorOutput) : trim($result->output);

            throw new \RuntimeException($error !== '' ? $error : 'Unknown error.');
        }

        // Relock .user.ini — recreated root-owned and read-only. It is rebuilt and
        // renamed into place instead of chown/chmod-ed by path, because the tenant
        // could swap the file for a symlink to somebody else's file in between.
        $this->portainer->execInContainer(
            $container,
            ['sh', '-c', DomainDirectoryService::userIniScript($domain)],
        );

        return "chown {$username}:www-data -R on {$domain->getBasePath()}";
    }

    /**
     * Generate a ProFTPD-compatible SHA256 password hash.
     *
     * Format: {sha256} + base64(raw_sha256_bytes)
     */
    public function hashPasswordForFtp(string $password): string
    {
        return '{sha256}'.base64_encode(hex2bin(hash('sha256', $password)));
    }

    /**
     * Parse the current users.env file into an array of entries.
     *
     * @return array<int, array{username: string, password: string, path: string, uid: string}>
     */
    public function parseUsersEnv(): array
    {
        $path = config('panel.ftp_users_env_path');

        if (! File::exists($path)) {
            return [];
        }

        $content = File::get($path);

        preg_match('/USERS="(.*)"/s', $content, $matches);

        if (empty($matches[1])) {
            return [];
        }

        $raw = $matches[1];
        $raw = str_replace("\\\n", '', $raw);
        $raw = trim($raw);

        $entries = preg_split('/\s+/', $raw);
        $users = [];

        foreach ($entries as $entry) {
            $entry = trim($entry);
            if (empty($entry)) {
                continue;
            }

            $parts = explode('|', $entry);
            if (count($parts) === 4) {
                $users[] = [
                    'username' => $parts[0],
                    'password' => $parts[1],
                    'path' => $parts[2],
                    'uid' => $parts[3],
                ];
            }
        }

        return $users;
    }

    /**
     * Sync the users.env file preserving existing entries not managed by the panel.
     *
     * DB-managed entries use a dummy password since ProFTPD authenticates via MySQL.
     * The users.env file is only used for system user creation in PHP containers.
     */
    public function syncUsersEnv(
        ?string $targetUsername = null,
        ?string $oldUsername = null,
    ): void {
        $existingEntries = $this->parseUsersEnv();

        $fileMap = [];
        foreach ($existingEntries as $entry) {
            $fileMap[$entry['username']] = $entry;
        }

        if ($oldUsername && $targetUsername && isset($fileMap[$oldUsername])) {
            $renamed = $fileMap[$oldUsername];
            $renamed['username'] = $targetUsername;
            unset($fileMap[$oldUsername]);
            $fileMap[$targetUsername] = $renamed;
        }

        $dbUsers = FtpUser::all();
        $dbUsernames = $dbUsers->pluck('username')->all();

        $merged = [];

        // Every field ends up in a file the container entrypoints read as root.
        // Entries whose name, home or uid could break the format (or be expanded
        // by an entrypoint that still sources the file) are left out.
        foreach ($fileMap as $username => $entry) {
            if (in_array($username, $dbUsernames)) {
                continue;
            }

            if (! $this->isWritableEntry((string) $entry['username'], (string) $entry['path'], (string) $entry['uid'])) {
                Log::warning('FTP users.env: dropped an unmanaged entry with unsafe fields.');

                continue;
            }

            $merged[$username] = "{$entry['username']}|{$entry['password']}|{$entry['path']}|{$entry['uid']}";
        }

        foreach ($dbUsers as $ftpUser) {
            if (! $this->isWritableEntry((string) $ftpUser->username, (string) $ftpUser->homedir, (string) $ftpUser->uid)) {
                Log::warning("FTP users.env: skipped FTP user #{$ftpUser->id} because its username, home directory or uid is unsafe.");

                continue;
            }

            $merged[$ftpUser->username] = "{$ftpUser->username}|".self::DUMMY_PASSWORD."|{$ftpUser->homedir}|{$ftpUser->uid}";
        }

        $lines = array_values($merged);

        if (empty($lines)) {
            $content = 'USERS=""'."\n";
        } else {
            $first = array_shift($lines);
            $content = 'USERS="'.$first;

            foreach ($lines as $line) {
                $content .= " \\\n       {$line}";
            }

            $content .= ' "'."\n";
        }

        $path = config('panel.ftp_users_env_path');
        $dir = dirname($path);

        if (! File::isDirectory($dir)) {
            File::makeDirectory($dir, 0755, true);
        }

        File::put($path, $content);
        Log::info('FTP users.env synced: '.count($merged).' total entries ('.count($dbUsernames).' managed by panel).');
    }

    /**
     * Whether a user/home/uid triple may be written to users.env.
     */
    private function isWritableEntry(string $username, string $homedir, string $uid): bool
    {
        return SystemAccount::isUsersEnvSafe($username)
            && SystemAccount::isSafeHomePath($homedir)
            && preg_match('/\A[0-9]{1,9}\z/', $uid) === 1;
    }

    /**
     * Get the next available UID by checking both DB and the users.env file.
     */
    public function getNextUid(): int
    {
        $dbMax = FtpUser::max('uid') ?? 0;

        $fileMax = 0;
        foreach ($this->parseUsersEnv() as $entry) {
            $uid = (int) $entry['uid'];
            if ($uid > $fileMax) {
                $fileMax = $uid;
            }
        }

        $max = max($dbMax, $fileMax);

        return $max >= 1002 ? $max + 1 : 1002;
    }

    /**
     * Restart only the PHP containers (not FTP — ProFTPD reads from MySQL).
     */
    public function restartPhpContainers(): void
    {
        foreach ($this->phpContainerNames() as $container) {
            try {
                $this->portainer->restartContainer($container);
            } catch (\Exception $e) {
                Log::error("Failed to restart {$container} container: {$e->getMessage()}");
            }
        }
    }

    /**
     * Drop the Linux account of a removed FTP user inside the PHP containers.
     *
     * The container entrypoints only ever *create* accounts from users.env, so a
     * deleted user lingers in /etc/passwd until the container is rebuilt. That is
     * why this used to run `docker compose rm -f -s -v` plus
     * `up -d --force-recreate`, which also tore down `frankenphp` — the public web
     * server for every hosted site — for the ~5 minutes its two 180s timeouts
     * took. Dropping the account in place reaches the same end state with no
     * downtime for the other domains.
     *
     * The UID is removed as well as the name. Usernames created before
     * normalisation existed can be uppercase, start with a digit, or exceed 32
     * characters, and getNextUid() recycles a freed UID immediately — a leftover
     * account therefore collides with the next FTP user and makes
     * php-code-server's entrypoint (`useradd -u` under `set -e`) abort on restart.
     */
    public function removeSystemUser(string $username, ?int $uid = null): void
    {
        $username = trim($username);

        // A legacy FTP user may be called "www-data", "root" or "33": such a name
        // (or a uid outside the tenant range) must never reach deluser/userdel.
        if ($username !== '' && SystemAccount::isPrivilegedOrAmbiguous($username)) {
            Log::warning('Refusing to drop a system account by name.', ['username' => $username]);
            $username = '';
        }

        if ($uid !== null && ($uid < self::MIN_TENANT_UID || $uid > self::MAX_TENANT_UID)) {
            Log::warning("Refusing to drop the account of uid {$uid}: outside the tenant uid range.");
            $uid = null;
        }

        if ($username === '' && $uid === null) {
            Log::warning('Refusing to drop system user: neither a username nor a uid was given.');

            return;
        }

        $label = $username !== '' ? $username : "uid {$uid}";
        $commands = [];

        if ($username !== '') {
            $name = escapeshellarg($username);
            // Only an account/group whose id is in the tenant range is removed, so a
            // name that collides with an account shipped in the image is left alone.
            $range = '[ "$n" -ge '.self::MIN_TENANT_UID.' ] && [ "$n" -le '.self::MAX_TENANT_UID.' ]';
            $commands[] = 'n=$(id -u '.$name.' 2>/dev/null) && '.$range.' && { deluser '.$name.' >/dev/null 2>&1 || userdel -f '.$name.' >/dev/null 2>&1; }';
            $commands[] = 'n=$(getent group '.$name.' | cut -d: -f3); [ -n "$n" ] && '.$range.' && { delgroup '.$name.' >/dev/null 2>&1 || groupdel '.$name.' >/dev/null 2>&1; }';
        }

        if ($uid !== null) {
            $id = escapeshellarg((string) $uid);
            // Single-quoted PHP strings: $stale and $(...) reach the shell verbatim.
            $commands[] = 'stale=$(getent passwd '.$id.' | cut -d: -f1); [ -n "$stale" ] && { deluser "$stale" >/dev/null 2>&1 || userdel -f "$stale" >/dev/null 2>&1; }';
            $commands[] = 'staleg=$(getent group '.$id.' | cut -d: -f1); [ -n "$staleg" ] && { delgroup "$staleg" >/dev/null 2>&1 || groupdel "$staleg" >/dev/null 2>&1; }';
            $commands[] = 'getent passwd '.$id.' >/dev/null 2>&1 && echo REMAINS || echo GONE';
        } elseif ($username !== '') {
            $commands[] = 'id '.escapeshellarg($username).' >/dev/null 2>&1 && echo REMAINS || echo GONE';
        }

        $script = implode('; ', $commands).'; exit 0';

        foreach ($this->phpContainerNames() as $container) {
            try {
                $result = $this->portainer->execInContainer($container, ['sh', '-c', $script]);
            } catch (\Throwable $e) {
                Log::warning("Failed to drop system user {$label} from {$container}: {$e->getMessage()}");

                continue;
            }

            if (str_contains($result->output, 'REMAINS')) {
                Log::warning("System user {$label} still present in {$container} after removal attempt.");

                continue;
            }

            Log::info("Dropped system user {$label} from {$container}.");
        }
    }

    /**
     * @return array<int, string>
     */
    private function phpContainerNames(): array
    {
        return array_values(array_unique(array_filter([
            trim((string) config('panel.php_code_server_container', 'php-code-server')),
            'frankenphp',
        ])));
    }
}
