<?php

namespace Tests\Unit;

use App\Services\ServerNetworkInfoService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ServerNetworkInfoServiceTest extends TestCase
{
    /**
     * @return array<string, array{0: string|null, 1: array<int, string>, 2: array<int, string>, 3: string}>
     */
    public static function sftpHosts(): array
    {
        return [
            'published on one address' => ['10.0.0.5', ['203.0.113.7'], ['10.0.0.1'], '10.0.0.5'],
            'every interface: public address' => ['0.0.0.0', ['203.0.113.7'], ['10.0.0.1'], '203.0.113.7'],
            'every interface, public address unknown' => ['0.0.0.0', ['0.0.0.0'], ['10.0.0.1'], '10.0.0.1'],
            'variable not passed yet: private address' => [null, ['203.0.113.7'], ['10.0.0.1'], '10.0.0.1'],
        ];
    }

    /**
     * @param  array<int, string>  $public
     * @param  array<int, string>  $private
     */
    #[DataProvider('sftpHosts')]
    public function test_sftp_endpoint_is_the_address_clients_reach(?string $bindIp, array $public, array $private, string $expected): void
    {
        config([
            'panel.sftp_bind_ip' => $bindIp,
            'panel.sftp_port' => 2022,
            'panel.server_public_ips' => $public,
            'panel.server_private_ips' => $private,
        ]);

        $this->assertSame(
            ['host' => $expected, 'port' => 2022],
            app(ServerNetworkInfoService::class)->getSftpEndpoint(),
        );
    }

    public function test_sftp_endpoint_is_null_without_a_known_address(): void
    {
        config([
            'panel.sftp_bind_ip' => '0.0.0.0',
            'panel.server_public_ips' => ['0.0.0.0'],
            'panel.server_private_ips' => [],
        ]);

        $this->assertNull(app(ServerNetworkInfoService::class)->getSftpEndpoint());
    }
}
