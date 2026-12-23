<?php

namespace Tests\Unit;

use App\Services\FtpBanService;
use App\Services\Portainer\ExecResult;
use App\Services\PortainerService;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;

/**
 * The fixtures are what ProFTPD 1.3.9g prints: `ftpdctl` puts its own name in
 * front of every line. No database is touched. The ban list parser is called
 * directly, because `getActiveBans()` reads the whitelist table as soon as
 * there is a ban.
 */
class FtpBanServiceTest extends TestCase
{
    /**
     * @return array<int, array{ip: string, since: string|null, rule: string|null, expires: string|null}>
     */
    private function parseBanInfo(string $output): array
    {
        $service = new FtpBanService(Mockery::mock(PortainerService::class));

        return (new ReflectionMethod($service, 'parseBanInfo'))->invoke($service, $output);
    }

    public function test_active_bans_are_read_from_the_verbose_ban_list(): void
    {
        config(['panel.ftp_container' => 'ftp-server']);

        $portainer = Mockery::mock(PortainerService::class);
        $portainer->shouldReceive('execInContainer')
            ->once()
            ->with('ftp-server', ['ftpdctl', 'ban', 'info', '-v'])
            ->andReturn(new ExecResult(0, "ftpdctl: No bans\n", ''));

        $this->assertSame([], (new FtpBanService($portainer))->getActiveBans());
    }

    public function test_banned_hosts_are_parsed_with_rule_time_and_expiry(): void
    {
        // A banned user that looks like an address and a banned class around the hosts.
        $output = implode("\n", [
            'ftpdctl: Banned Users:',
            'ftpdctl:   203.0.113.99',
            "ftpdctl:     Reason: requested by 'root' on Tue Dec 22 16:56:06 2026",
            'ftpdctl:     Expires: never',
            'ftpdctl: ',
            'ftpdctl: Banned Hosts:',
            'ftpdctl:   192.0.2.44',
            'ftpdctl:     Reason: MaxLoginAttempts autoban at Tue Dec 22 16:48:26 2026',
            'ftpdctl:     Expires: Tue Dec 22 17:48:26 2026 (in 3130 seconds)',
            'ftpdctl:     <VirtualHost>: FTP Server (0.0.0.0#21)',
            'ftpdctl:   203.0.113.7',
            "ftpdctl:     Reason: requested by 'root' on Tue Dec 22 16:48:36 2026",
            'ftpdctl:     Expires: never',
            'ftpdctl: ',
            'ftpdctl: Banned Classes:',
            'ftpdctl:   testclass',
            "ftpdctl:     Reason: requested by 'root' on Tue Dec 22 16:49:06 2026",
            'ftpdctl:     Expires: never',
            '',
        ]);

        $this->assertSame([
            [
                'ip' => '192.0.2.44',
                'since' => '2026-12-22T16:48:26+00:00',
                'rule' => 'MaxLoginAttempts',
                'expires' => '2026-12-22T17:48:26+00:00',
            ],
            [
                'ip' => '203.0.113.7',
                'since' => '2026-12-22T16:48:36+00:00',
                'rule' => null,
                'expires' => null,
            ],
        ], $this->parseBanInfo($output));
    }

    public function test_banned_users_and_classes_are_not_listed_as_hosts(): void
    {
        $output = implode("\n", [
            'ftpdctl: Banned Users:',
            'ftpdctl:   203.0.113.99',
            'ftpdctl: Banned Classes:',
            'ftpdctl:   testclass',
            '',
        ]);

        $this->assertSame([], $this->parseBanInfo($output));
    }

    public function test_the_ban_list_without_details_still_gives_the_hosts(): void
    {
        $output = implode("\n", [
            'ftpdctl: Banned Hosts:',
            'ftpdctl:   192.0.2.44',
            'ftpdctl:   203.0.113.7',
            '',
        ]);

        $this->assertSame([
            ['ip' => '192.0.2.44', 'since' => null, 'rule' => null, 'expires' => null],
            ['ip' => '203.0.113.7', 'since' => null, 'rule' => null, 'expires' => null],
        ], $this->parseBanInfo($output));
    }

    public function test_ban_log_leaves_out_the_list_requests_and_splits_off_the_timestamp(): void
    {
        config(['panel.ftp_container' => 'ftp-server']);

        $log = implode("\n", [
            "2026-12-22 16:48:26,034 mod_ban/0.8[43]: added MaxLoginAttempts-triggered autoban for host '192.0.2.44'",
            "2026-12-22 16:48:36,128 mod_ban/0.8[1]: added '203.0.113.7' to banned hosts list",
            '',
        ]);

        $portainer = Mockery::mock(PortainerService::class);
        $portainer->shouldReceive('execInContainer')
            ->once()
            ->with('ftp-server', [
                'sh', '-c', 'grep -vF ": showing ban lists" /var/log/proftpd/ban.log | tail -n "$1"', 'sh', '50',
            ])
            ->andReturn(new ExecResult(0, $log, ''));

        $this->assertSame([
            [
                'timestamp' => '2026-12-22 16:48:26',
                'message' => "mod_ban/0.8[43]: added MaxLoginAttempts-triggered autoban for host '192.0.2.44'",
            ],
            [
                'timestamp' => '2026-12-22 16:48:36',
                'message' => "mod_ban/0.8[1]: added '203.0.113.7' to banned hosts list",
            ],
        ], (new FtpBanService($portainer))->getBanLog(50));
    }
}
