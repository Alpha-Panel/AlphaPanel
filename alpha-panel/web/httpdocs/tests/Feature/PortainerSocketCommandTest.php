<?php

namespace Tests\Feature;

use App\Console\Commands\PortainerSocketCommand;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * panel:portainer-socket moves an environment that still points at the TCP
 * address of docker-socket-proxy, and nothing else.
 */
class PortainerSocketCommandTest extends TestCase
{
    private const ENVIRONMENT = 'http://portainer:9000/api/endpoints/3';

    private const DOCKER = 'http://portainer:9000/api/endpoints/3/docker/version';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'panel.portainer_url' => 'http://portainer:9000',
            'panel.portainer_api_key' => 'test-key',
            'panel.portainer_endpoint_id' => 3,
        ]);
    }

    public function test_an_agent_environment_is_left_as_it_is(): void
    {
        Http::fake([self::ENVIRONMENT => Http::response(['Id' => 3, 'Type' => 2, 'URL' => 'tcp://portainer_agent:9001'])]);

        $this->artisan('panel:portainer-socket')
            ->expectsOutputToContain('tcp://portainer_agent:9001: nothing to change')
            ->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    }

    public function test_dry_run_reports_the_tcp_endpoint_and_changes_nothing(): void
    {
        Http::fake([self::ENVIRONMENT => Http::response(['Id' => 3, 'Type' => 1, 'URL' => 'tcp://docker-socket-proxy:2375'])]);

        $this->artisan('panel:portainer-socket', ['--dry-run' => true])
            ->expectsOutputToContain('Run again without --dry-run')
            ->assertSuccessful();

        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    }

    public function test_the_tcp_endpoint_is_moved_to_the_socket(): void
    {
        Http::fake([
            self::DOCKER => Http::response(['Version' => '29.0.0']),
            self::ENVIRONMENT => Http::sequence()
                ->push(['Id' => 3, 'Type' => 1, 'URL' => 'tcp://docker-socket-proxy:2375'])
                ->push(['Id' => 3, 'Type' => 1, 'URL' => PortainerSocketCommand::SOCKET_URL]),
        ]);

        $this->artisan('panel:portainer-socket')
            ->expectsOutputToContain('now uses unix:///run/docker-api/docker.sock')
            ->assertSuccessful();

        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && $request->url() === self::ENVIRONMENT
            && $request->hasHeader('X-API-Key', 'test-key')
            && $request->data() === ['URL' => 'unix:///run/docker-api/docker.sock']);
        Http::assertSentCount(3);
    }

    public function test_the_endpoint_is_set_back_when_portainer_cannot_reach_the_socket(): void
    {
        Http::fake([
            self::DOCKER => Http::response(['message' => 'Proxy failure'], 502),
            self::ENVIRONMENT => Http::sequence()
                ->push(['Id' => 3, 'Type' => 1, 'URL' => 'tcp://docker-socket-proxy:2375'])
                ->push(['Id' => 3])
                ->push(['Id' => 3]),
        ]);

        $this->artisan('panel:portainer-socket')
            ->expectsOutputToContain('was set back to tcp://docker-socket-proxy:2375')
            ->assertFailed();

        $written = [];
        Http::assertSent(function (Request $request) use (&$written): bool {
            if ($request->method() === 'PUT') {
                $written[] = $request->data()['URL'];
            }

            return true;
        });
        $this->assertSame(['unix:///run/docker-api/docker.sock', 'tcp://docker-socket-proxy:2375'], $written);
    }

    public function test_it_fails_without_writing_when_portainer_does_not_answer(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        $this->artisan('panel:portainer-socket')
            ->expectsOutputToContain('Portainer did not answer')
            ->assertFailed();
    }

    public function test_it_fails_when_the_environment_is_unknown(): void
    {
        Http::fake([self::ENVIRONMENT => Http::response(['message' => 'not found'], 404)]);

        $this->artisan('panel:portainer-socket')
            ->expectsOutputToContain('answered 404 for environment 3')
            ->assertFailed();

        Http::assertSentCount(1);
    }

    public function test_only_the_address_of_the_socket_proxy_counts_as_the_old_endpoint(): void
    {
        $this->assertTrue(PortainerSocketCommand::isSocketProxyTcpUrl('tcp://docker-socket-proxy:2375'));
        $this->assertTrue(PortainerSocketCommand::isSocketProxyTcpUrl('tcp://docker-socket-proxy'));
        $this->assertTrue(PortainerSocketCommand::isSocketProxyTcpUrl('TCP://Docker-Socket-Proxy:2375/'));

        $this->assertFalse(PortainerSocketCommand::isSocketProxyTcpUrl('tcp://portainer_agent:9001'));
        $this->assertFalse(PortainerSocketCommand::isSocketProxyTcpUrl('unix:///var/run/docker.sock'));
        $this->assertFalse(PortainerSocketCommand::isSocketProxyTcpUrl('unix:///run/docker-api/docker.sock'));
        $this->assertFalse(PortainerSocketCommand::isSocketProxyTcpUrl('tcp://docker-socket-proxy.example.com:2375'));
        $this->assertFalse(PortainerSocketCommand::isSocketProxyTcpUrl("tcp://docker-socket-proxy:2375\n"));
        $this->assertFalse(PortainerSocketCommand::isSocketProxyTcpUrl(''));
    }
}
