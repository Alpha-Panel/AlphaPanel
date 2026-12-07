<?php

namespace Tests\Unit;

use App\Services\PostgresAdminService;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

class PostgresAdminServiceIsolationTest extends TestCase
{
    /**
     * @param  array<int, string>  $adminLog
     * @param  array<int, string>  $dbLog
     */
    private function service(array &$adminLog, array &$dbLog, string $owner = 'owner_user'): PostgresAdminService
    {
        $recorder = function (array &$log): PDO {
            $pdo = $this->createMock(PDO::class);
            $pdo->method('exec')->willReturnCallback(function (string $sql) use (&$log): int {
                $log[] = $sql;

                return 0;
            });

            return $pdo;
        };

        $admin = $recorder($adminLog);
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('fetchColumn')->willReturn($owner);
        $admin->method('prepare')->willReturn($stmt);
        $db = $recorder($dbLog);

        return new class($admin, $db) extends PostgresAdminService
        {
            public function __construct(private PDO $admin, private PDO $db) {}

            protected function connect(): PDO
            {
                return $this->admin;
            }

            protected function connectTo(string $dbName): PDO
            {
                return $this->db;
            }
        };
    }

    public function test_isolate_database_revokes_public_access_and_grants_owner(): void
    {
        $admin = [];
        $db = [];

        $this->service($admin, $db)->isolateDatabase('site_db', 'owner_user');

        $this->assertContains('REVOKE ALL ON DATABASE "site_db" FROM PUBLIC', $admin);
        $this->assertContains('GRANT ALL ON DATABASE "site_db" TO "owner_user"', $admin);
        $this->assertContains('REVOKE ALL ON SCHEMA public FROM PUBLIC', $db);
        $this->assertContains('GRANT ALL ON SCHEMA public TO "owner_user"', $db);
    }

    public function test_grant_privileges_is_scoped_to_one_database_with_default_privileges(): void
    {
        $admin = [];
        $db = [];

        $this->service($admin, $db)->grantPrivileges('site_db', 'extra_user');

        $this->assertSame(['GRANT ALL ON DATABASE "site_db" TO "extra_user"'], $admin);
        $this->assertContains('ALTER DEFAULT PRIVILEGES FOR ROLE "owner_user" IN SCHEMA public GRANT ALL ON TABLES TO "extra_user"', $db);

        foreach (array_merge($admin, $db) as $sql) {
            $this->assertStringNotContainsString('ALL DATABASES', $sql);
        }
    }

    public function test_invalid_identifier_is_rejected(): void
    {
        $admin = [];
        $db = [];

        $this->expectException(\InvalidArgumentException::class);
        $this->service($admin, $db)->isolateDatabase('bad"; DROP', 'x');
    }
}
