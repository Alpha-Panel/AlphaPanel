<?php

namespace Tests\Unit;

use App\Services\MysqlAdminService;
use InvalidArgumentException;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A grant at database level takes the database name as a pattern: "_" stands
 * for any one character. A database called "_____" would give its account the
 * "mysql" database, one called like the panel's database with a character
 * swapped for "_" the panel's database. The name has to be escaped.
 */
class MysqlAdminServiceGrantTest extends TestCase
{
    public function test_a_grant_names_exactly_the_database(): void
    {
        [$service, $pdo] = $this->service();

        $service->grantPrivileges('shop_db_1', 'shop_user');

        $this->assertSame(
            "GRANT ALL PRIVILEGES ON `shop\\_db\\_1`.* TO 'shop_user'@'%'",
            $pdo->statements[0],
        );
    }

    public function test_a_name_made_of_underscores_is_no_pattern(): void
    {
        [$service, $pdo] = $this->service();

        $service->grantPrivileges('_____', 'u');

        $this->assertSame("GRANT ALL PRIVILEGES ON `\\_\\_\\_\\_\\_`.* TO 'u'@'%'", $pdo->statements[0]);
    }

    public function test_a_name_without_underscore_is_left_as_it_is(): void
    {
        [$service, $pdo] = $this->service();

        $service->grantPrivileges('shop', 'u');

        $this->assertSame("GRANT ALL PRIVILEGES ON `shop`.* TO 'u'@'%'", $pdo->statements[0]);
    }

    /** @return array<string, array{string}> */
    public static function badIdentifiers(): array
    {
        return [
            'percent' => ['shop%'],
            'backtick' => ['shop`'],
            'quote' => ["shop'"],
            'backslash' => ['shop\\_x'],
            'dot' => ['shop.x'],
            'space' => ['shop x'],
            'trailing line break' => ["shop\n"],
            'leading digit' => ['1shop'],
            'empty' => [''],
            'too long' => [str_repeat('a', 65)],
        ];
    }

    #[DataProvider('badIdentifiers')]
    public function test_other_characters_never_reach_a_statement(string $name): void
    {
        [$service, $pdo] = $this->service();

        foreach ([
            fn () => $service->grantPrivileges($name, 'u'),
            fn () => $service->grantPrivileges('db', $name),
            fn () => $service->createDatabase($name),
            fn () => $service->dropDatabase($name),
            fn () => $service->createUser($name, 'secret-password'),
            fn () => $service->dropUser($name),
            fn () => $service->changePassword($name, 'secret-password'),
            fn () => $service->hasWildcardGrant($name, 'u'),
            fn () => $service->hasWildcardGrant('a_b', $name),
            fn () => $service->narrowGrant($name, 'u'),
            fn () => $service->narrowGrant('a_b', $name),
        ] as $call) {
            try {
                $call();
                $this->fail('An identifier with other characters was used.');
            } catch (InvalidArgumentException) {
                // expected
            }
        }

        $this->assertSame([], $pdo->statements);
    }

    public function test_an_old_grant_on_the_bare_name_is_found(): void
    {
        [$service] = $this->service([
            'GRANT USAGE ON *.* TO `shop_user`@`%`',
            'GRANT ALL PRIVILEGES ON `shop_db`.* TO `shop_user`@`%`',
        ]);

        $this->assertTrue($service->hasWildcardGrant('shop_db', 'shop_user'));
    }

    public function test_a_grant_on_the_exact_name_is_not_an_old_grant(): void
    {
        [$service] = $this->service([
            'GRANT USAGE ON *.* TO `shop_user`@`%`',
            'GRANT ALL PRIVILEGES ON `shop\\_db`.* TO `shop_user`@`%`',
        ]);

        $this->assertFalse($service->hasWildcardGrant('shop_db', 'shop_user'));
    }

    public function test_grants_the_panel_did_not_make_are_left_alone(): void
    {
        [$service] = $this->service([
            'GRANT USAGE ON *.* TO `shop_user`@`%`',
            'GRANT SELECT, INSERT ON `shop_db`.* TO `shop_user`@`%`',
            'GRANT ALL PRIVILEGES ON `shop_db_2`.* TO `shop_user`@`%`',
            'GRANT ALL PRIVILEGES ON `shop_db`.`orders` TO `shop_user`@`%`',
        ]);

        $this->assertFalse($service->hasWildcardGrant('shop_db', 'shop_user'));
    }

    public function test_a_name_without_underscore_needs_no_look_at_the_server(): void
    {
        [$service, $pdo] = $this->service(['GRANT ALL PRIVILEGES ON `shop`.* TO `u`@`%`']);

        $this->assertFalse($service->hasWildcardGrant('shop', 'u'));
        $this->assertSame([], $pdo->statements);
    }

    public function test_an_account_the_server_does_not_know_has_no_old_grant(): void
    {
        $missing = new PDOException('There is no such grant defined for user');
        $missing->errorInfo = ['42000', 1141, 'There is no such grant defined for user'];
        [$service] = $this->service([], $missing);

        $this->assertFalse($service->hasWildcardGrant('shop_db', 'gone_user'));
    }

    public function test_another_error_of_the_server_is_not_swallowed(): void
    {
        $denied = new PDOException('Access denied');
        $denied->errorInfo = ['42000', 1044, 'Access denied'];
        [$service] = $this->service([], $denied);

        $this->expectException(PDOException::class);
        $service->hasWildcardGrant('shop_db', 'shop_user');
    }

    public function test_narrowing_grants_the_exact_name_before_it_takes_the_old_grant_away(): void
    {
        [$service, $pdo] = $this->service();

        $service->narrowGrant('shop_db', 'shop_user');

        $this->assertSame([
            "GRANT ALL PRIVILEGES ON `shop\\_db`.* TO 'shop_user'@'%'",
            "REVOKE ALL PRIVILEGES ON `shop_db`.* FROM 'shop_user'@'%'",
        ], $pdo->statements);
    }

    public function test_a_name_too_long_to_escape_completely_is_escaped_as_far_as_64_characters_go(): void
    {
        [$service, $pdo] = $this->service();

        // 60 characters with 6 underscores: four of them can be escaped.
        $name = 'a_b_c_d_e_f_'.str_repeat('x', 48);
        $this->assertFalse(MysqlAdminService::canBeGrantedExactly($name));
        $this->assertTrue(MysqlAdminService::canBeGrantedExactly(substr($name, 0, 58)));

        $service->grantPrivileges($name, 'u');

        $pattern = 'a\\_b\\_c\\_d\\_e_f_'.str_repeat('x', 48);
        $this->assertSame(64, strlen($pattern));
        $this->assertSame("GRANT ALL PRIVILEGES ON `{$pattern}`.* TO 'u'@'%'", $pdo->statements[0]);
    }

    public function test_narrowing_leaves_a_grant_alone_when_nothing_narrower_can_be_written(): void
    {
        [$service, $pdo] = $this->service();

        // 64 characters: there is no room to escape anything.
        $name = str_repeat('a_', 32);

        $this->assertFalse($service->hasWildcardGrant($name, 'u'));
        $service->narrowGrant($name, 'u');

        $this->assertSame([], $pdo->statements);
    }

    /**
     * The service with a connection that records the statements instead of running them.
     *
     * @param  list<string>  $grants  what SHOW GRANTS answers
     * @return array{MysqlAdminService, object}
     */
    private function service(array $grants = [], ?PDOException $showGrantsError = null): array
    {
        $statement = new class($grants, $showGrantsError) extends PDOStatement
        {
            /** @param list<string> $grants */
            public function __construct(private array $grants, private ?PDOException $error) {}

            public function execute(?array $params = null): bool
            {
                if ($this->error !== null) {
                    throw $this->error;
                }

                return true;
            }

            public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
            {
                return $this->grants;
            }
        };

        $pdo = new class($statement) extends PDO
        {
            /** @var list<string> */
            public array $statements = [];

            public function __construct(private PDOStatement $statement) {}

            public function exec(string $statement): int|false
            {
                $this->statements[] = $statement;

                return 0;
            }

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                $this->statements[] = $query;

                return $this->statement;
            }
        };

        $service = new class($pdo) extends MysqlAdminService
        {
            public function __construct(private PDO $connection) {}

            protected function connect(): PDO
            {
                return $this->connection;
            }
        };

        return [$service, $pdo];
    }
}
