<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use PDO;
use PDOException;

class MysqlAdminService
{
    /** MySQL's error for "no such account" and for "the account has no such grant". */
    private const ER_NONEXISTING_GRANT = 1141;

    private ?PDO $pdo = null;

    protected function connect(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }

        $host = config('panel.db_admin_host');
        $user = config('panel.db_admin_user');
        $pass = config('panel.db_admin_pass');
        $port = config('panel.db_admin_port', 3306);

        $dsn = "mysql:host={$host};port={$port};charset=utf8mb4";

        $this->pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        return $this->pdo;
    }

    /**
     * Validate a MySQL identifier (database name or username) and return it unchanged.
     *
     * Rejects anything that is not a safe identifier instead of silently stripping
     * characters, which previously masked malicious input and returned null on
     * invalid UTF-8. Must match MySQL's unquoted identifier rules and the 64-char
     * length limit. Call sites still wrap the result in backticks/quotes.
     *
     * @throws \InvalidArgumentException when the identifier is empty, too long, or malformed
     */
    protected function sanitizeIdentifier(string $identifier): string
    {
        if (! preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/', $identifier)) {
            throw new \InvalidArgumentException('Invalid MySQL identifier.');
        }

        return $identifier;
    }

    /**
     * Create a MySQL database.
     *
     * @throws PDOException
     */
    public function createDatabase(string $dbName): void
    {
        $db = $this->connect();
        $safe = $this->sanitizeIdentifier($dbName);
        $db->exec("CREATE DATABASE `{$safe}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        Log::info("Created MySQL database: {$safe}");
    }

    /**
     * Create a MySQL user with a password.
     *
     * @throws PDOException
     */
    public function createUser(string $username, string $password): void
    {
        $db = $this->connect();
        $safe = $this->sanitizeIdentifier($username);
        $stmt = $db->prepare("CREATE USER ?@'%' IDENTIFIED BY ?");
        $stmt->execute([$safe, $password]);
        Log::info("Created MySQL user: {$safe}");
    }

    /**
     * Grant all privileges on a single database to a user.
     *
     * WITH GRANT OPTION is intentionally omitted so tenants cannot re-grant or
     * escalate privileges to other accounts. ALL PRIVILEGES scoped to one database
     * is the normal shared-hosting model.
     *
     * Follow-up: the '%' host is overly broad. Scoping new accounts to a known
     * source host (e.g. the app/container subnet) would tighten the blast radius,
     * but is deferred here because it would break existing tenant connections.
     *
     * @throws PDOException
     */
    public function grantPrivileges(string $dbName, string $username): void
    {
        $db = $this->connect();
        $safeDb = $this->sanitizeIdentifier($dbName);
        $safeUser = $this->sanitizeIdentifier($username);
        $db->exec('GRANT ALL PRIVILEGES ON `'.$this->exactName($safeDb)."`.* TO '{$safeUser}'@'%'");
        $db->exec('FLUSH PRIVILEGES');
        Log::info("Granted privileges on {$safeDb} to {$safeUser}");
    }

    /**
     * Whether the account holds the grant the way older versions of the panel
     * made it: on the bare database name, in which MySQL reads "_" as a wildcard.
     *
     * @throws PDOException
     */
    public function hasWildcardGrant(string $dbName, string $username): bool
    {
        $safeDb = $this->sanitizeIdentifier($dbName);
        $safeUser = $this->sanitizeIdentifier($username);

        // No "_" in the name, or no room to escape one: nothing narrower exists.
        if ($this->exactName($safeDb) === $safeDb) {
            return false;
        }

        try {
            $stmt = $this->connect()->prepare("SHOW GRANTS FOR ?@'%'");
            $stmt->execute([$safeUser]);
            $grants = $stmt->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) === self::ER_NONEXISTING_GRANT) {
                return false; // no such account
            }

            throw $e;
        }

        foreach ($grants as $grant) {
            if (str_starts_with((string) $grant, "GRANT ALL PRIVILEGES ON `{$safeDb}`.* TO ")) {
                return true;
            }
        }

        return false;
    }

    /**
     * Replace such a grant by one for exactly this database. The new grant is
     * made first, so the account can use its database throughout.
     *
     * @throws PDOException
     */
    public function narrowGrant(string $dbName, string $username): void
    {
        $db = $this->connect();
        $safeDb = $this->sanitizeIdentifier($dbName);
        $safeUser = $this->sanitizeIdentifier($username);
        $exact = $this->exactName($safeDb);

        // Nothing narrower can be written: taking the old grant away would
        // take the only one.
        if ($exact === $safeDb) {
            return;
        }

        $db->exec("GRANT ALL PRIVILEGES ON `{$exact}`.* TO '{$safeUser}'@'%'");
        $db->exec("REVOKE ALL PRIVILEGES ON `{$safeDb}`.* FROM '{$safeUser}'@'%'");
        Log::info("Narrowed the grant of {$safeUser} to database {$safeDb}");
    }

    /**
     * Whether a grant can name this database and no other. Escaping takes one
     * more character for every "_", and MySQL takes 64 at most (longer is
     * refused with error 1059).
     */
    public static function canBeGrantedExactly(string $dbName): bool
    {
        return strlen($dbName) + substr_count($dbName, '_') <= 64;
    }

    /**
     * A database name the way GRANT ... ON `name`.* has to be given it.
     *
     * At database level MySQL reads "_" in the name as "any one character":
     * a grant on `shop_1` also covers `shopA1`, and one on a name made of
     * underscores covers every database of that length, `mysql` included.
     * Escaped, the name stands for itself.
     *
     * A name that is too long to be escaped completely (canBeGrantedExactly)
     * is escaped from the left as far as 64 characters go, so that a database
     * made before names were checked keeps working; what stays a pattern then
     * only fits names of the same length that agree in every other character.
     */
    private function exactName(string $safeDb): string
    {
        $room = 64 - strlen($safeDb);
        $name = '';

        foreach (str_split($safeDb) as $character) {
            if ($character === '_' && $room > 0) {
                $name .= '\\_';
                $room--;
            } else {
                $name .= $character;
            }
        }

        return $name;
    }

    /**
     * Drop a MySQL user.
     *
     * @throws PDOException
     */
    public function dropUser(string $username): void
    {
        $db = $this->connect();
        $safe = $this->sanitizeIdentifier($username);
        $db->exec("DROP USER IF EXISTS '{$safe}'@'%'");
        $db->exec('FLUSH PRIVILEGES');
        Log::info("Dropped MySQL user: {$safe}");
    }

    /**
     * Drop a MySQL database.
     *
     * @throws PDOException
     */
    public function dropDatabase(string $dbName): void
    {
        $db = $this->connect();
        $safe = $this->sanitizeIdentifier($dbName);
        $db->exec("DROP DATABASE IF EXISTS `{$safe}`");
        Log::info("Dropped MySQL database: {$safe}");
    }

    /**
     * Get current MySQL process list.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getProcessList(): array
    {
        $db = $this->connect();
        $stmt = $db->query('SHOW FULL PROCESSLIST');

        return $stmt->fetchAll();
    }

    /**
     * Change a MySQL user's password.
     *
     * @throws PDOException
     */
    public function changePassword(string $username, string $newPassword): void
    {
        $db = $this->connect();
        $safe = $this->sanitizeIdentifier($username);
        $stmt = $db->prepare("ALTER USER ?@'%' IDENTIFIED BY ?");
        $stmt->execute([$safe, $newPassword]);
        $db->exec('FLUSH PRIVILEGES');
        Log::info("Changed password for MySQL user: {$safe}");
    }

    /**
     * Set a MySQL global variable at runtime (no restart required).
     *
     * @throws PDOException
     */
    public function setGlobal(string $variable, string $value): void
    {
        $db = $this->connect();
        $safe = preg_replace('/[^a-zA-Z0-9_]/', '', $variable);
        $stmt = $db->prepare("SET GLOBAL `{$safe}` = ?");
        $stmt->execute([$value]);
        Log::info("SET GLOBAL {$safe} applied");
    }

    /**
     * Purge binary logs older than the given number of days.
     *
     * @throws PDOException
     */
    public function purgeBinaryLogs(int $days): void
    {
        $db = $this->connect();
        $stmt = $db->prepare('PURGE BINARY LOGS BEFORE DATE_SUB(NOW(), INTERVAL ? DAY)');
        $stmt->execute([$days]);
        Log::info("Purged binary logs older than {$days} day(s)");
    }
}
