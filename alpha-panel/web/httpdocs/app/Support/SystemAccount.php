<?php

namespace App\Support;

/**
 * Naming rules for the Linux accounts the panel creates for FTP users.
 *
 * An FTP username is written to users.env, handed to useradd by the container
 * entrypoints and later used as the identity of everything the tenant runs
 * (docker exec, runuser, supervisor `user=`, PHP-FPM `user =`). A name that
 * resolves to an existing system account, or that Docker, PHP-FPM or
 * supervisor read as a numeric uid, would select somebody else's identity.
 */
final class SystemAccount
{
    /**
     * Accounts shipped by the base images of the PHP containers. An FTP user
     * with one of these names never gets an account of its own.
     *
     * @var list<string>
     */
    private const SYSTEM_ACCOUNTS = [
        'root', 'daemon', 'bin', 'sys', 'sync', 'games', 'man', 'lp', 'mail', 'news', 'uucp', 'proxy',
        'www-data', 'backup', 'list', 'irc', 'gnats', 'nobody', '_apt', 'systemd-network', 'systemd-resolve',
        'systemd-timesync', 'messagebus', 'sshd', 'tss', 'mysql', 'postgres', 'redis',
    ];

    /**
     * Further names that are not handed out to new FTP users: standard groups
     * (useradd would adopt an existing group as the primary group) and service
     * accounts that images commonly ship.
     *
     * @var list<string>
     */
    private const RESERVED_NAMES = [
        'adm', 'tty', 'disk', 'kmem', 'dialout', 'fax', 'voice', 'cdrom', 'floppy', 'tape', 'sudo', 'audio',
        'dip', 'operator', 'src', 'shadow', 'utmp', 'video', 'sasl', 'plugdev', 'staff', 'users', 'nogroup',
        'input', 'kvm', 'render', 'crontab', 'netdev', 'wheel', 'docker', 'ssl-cert', 'systemd-journal',
        'admin', 'administrator', 'ftp', 'proftpd', 'caddy', 'frankenphp', 'apache', 'apache2', 'httpd',
        'nginx', 'php', 'php-fpm', 'supervisor', 'memcache', 'memcached', 'jenkins', 'node', 'coder',
        'ubuntu', 'debian', 'git', 'syslog', 'ssh',
    ];

    /**
     * Format every username created or renamed from now on has to follow.
     */
    public static function isValidNewUsername(string $name): bool
    {
        if (preg_match('/\A[a-z][a-z0-9_-]{2,31}\z/', $name) !== 1) {
            return false;
        }

        return ! in_array($name, self::SYSTEM_ACCOUNTS, true)
            && ! in_array($name, self::RESERVED_NAMES, true);
    }

    /**
     * True when the name must not be used as the identity of a tenant process:
     * it is empty, looks like an option, is read as a uid (`0`, `+0`, `33:33`)
     * or belongs to a system account. Accounts created before the naming rule
     * existed are checked with this at every place that runs something as them.
     */
    public static function isPrivilegedOrAmbiguous(string $name): bool
    {
        if ($name === '' || $name !== trim($name) || $name[0] === '-' || str_contains($name, ':')) {
            return true;
        }

        if (preg_match('/\A[+-]?[0-9]+\z/', $name) === 1) {
            return true;
        }

        return in_array(strtolower($name), self::SYSTEM_ACCOUNTS, true);
    }

    /**
     * True when the value can be stored in a users.env field: no whitespace or
     * control characters, no field separator and nothing a shell would expand.
     * Images built before the entrypoints stopped sourcing the file still
     * evaluate it, so quotes, `$`, backticks and backslashes are refused too.
     */
    public static function isUsersEnvSafe(string $value): bool
    {
        if ($value === '' || $value[0] === '-') {
            return false;
        }

        return preg_match('/[\x00-\x20\x7F|"\'$`\\\\]/', $value) !== 1;
    }

    /**
     * Home directories are absolute, traversal-free and users.env-safe.
     */
    public static function isSafeHomePath(string $path): bool
    {
        if (! str_starts_with($path, '/') || ! self::isUsersEnvSafe($path)) {
            return false;
        }

        return ! in_array('..', explode('/', $path), true);
    }

    /**
     * Derive a valid username from a hostname (example.com => examplecom).
     */
    public static function suggestFromFqdn(string $fqdn): string
    {
        $name = preg_replace('/[^a-z0-9_-]+/', '', strtolower($fqdn)) ?? '';
        $name = ltrim($name, '-_');

        if ($name === '' || ! ctype_alpha($name[0])) {
            $name = 'u'.$name;
        }

        $name = rtrim(substr($name, 0, 28), '-_');

        return strlen($name) < 3 ? str_pad($name, 3, 'x') : $name;
    }
}
