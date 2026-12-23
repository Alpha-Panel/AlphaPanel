<?php

namespace Tests\Feature;

use App\Services\Portainer\PortainerContainerClient;
use App\Services\Portainer\PortainerHttpClient;
use App\Services\ReloadService;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * Direct Docker API calls travel over the Unix socket of docker-socket-proxy
 * when the panel container has it, and over TCP to the configured URL only
 * while it does not.
 */
class DockerSocketTransportTest extends TestCase
{
    private string $socketPath;

    /** @var resource|null */
    private $listener = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->socketPath = sys_get_temp_dir().'/dsp-'.bin2hex(random_bytes(6)).'.sock';
        config(['panel.docker_socket_proxy_url' => 'http://docker-socket-proxy:2375']);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->listener)) {
            fclose($this->listener);
        }
        @unlink($this->socketPath);

        parent::tearDown();
    }

    public function test_the_socket_is_used_when_it_exists(): void
    {
        $this->listenOnSocket();

        $this->assertSame(
            ['curl' => [CURLOPT_UNIX_SOCKET_PATH => $this->socketPath]],
            PortainerHttpClient::directDockerOptions(),
        );
    }

    public function test_tcp_is_used_while_the_socket_is_missing(): void
    {
        config(['panel.docker_socket_proxy_socket' => $this->socketPath]);

        $this->assertSame([], PortainerHttpClient::directDockerOptions());
    }

    public function test_a_socket_that_appears_later_is_picked_up_by_the_same_process(): void
    {
        config(['panel.docker_socket_proxy_socket' => $this->socketPath]);
        $this->assertSame([], PortainerHttpClient::directDockerOptions());

        $this->listenOnSocket();

        $this->assertArrayHasKey('curl', PortainerHttpClient::directDockerOptions());
    }

    public function test_a_path_that_is_not_a_socket_is_not_used(): void
    {
        file_put_contents($this->socketPath, 'not a socket');
        config(['panel.docker_socket_proxy_socket' => $this->socketPath]);

        $this->assertSame([], PortainerHttpClient::directDockerOptions());
    }

    public function test_an_empty_setting_keeps_tcp(): void
    {
        config(['panel.docker_socket_proxy_socket' => '']);

        $this->assertSame([], PortainerHttpClient::directDockerOptions());
    }

    public function test_the_container_lookup_goes_through_the_socket(): void
    {
        $this->listenOnSocket();
        $seen = null;

        Http::fake(function (Request $request, array $options) use (&$seen) {
            $seen = ['url' => $request->url(), 'curl' => $options['curl'] ?? null];

            return Http::response([['Id' => 'abc123']]);
        });

        $this->assertSame('abc123', app(PortainerContainerClient::class)->resolveContainerId('frankenphp'));
        $this->assertStringStartsWith('http://docker-socket-proxy:2375/containers/json', $seen['url']);
        $this->assertSame([CURLOPT_UNIX_SOCKET_PATH => $this->socketPath], $seen['curl']);
    }

    public function test_the_container_lookup_uses_tcp_while_the_socket_is_missing(): void
    {
        config(['panel.docker_socket_proxy_socket' => $this->socketPath]);
        $seen = ['curl' => 'unset'];

        Http::fake(function (Request $request, array $options) use (&$seen) {
            $seen = ['curl' => $options['curl'] ?? null];

            return Http::response([['Id' => 'abc123']]);
        });

        app(PortainerContainerClient::class)->resolveContainerId('frankenphp');

        $this->assertNull($seen['curl']);
    }

    public function test_the_reload_service_builds_its_docker_client_for_the_socket(): void
    {
        $this->listenOnSocket();
        $config = null;

        $client = Mockery::mock(Client::class);
        $client->shouldReceive('get')->andReturn(new Response(200, [], '[]'));

        $this->app->bind(Client::class, function ($app, array $parameters) use (&$config, $client) {
            $config = $parameters['config'] ?? [];

            return $client;
        });

        $this->assertFalse(app(ReloadService::class)->reloadCaddy());
        $this->assertSame([CURLOPT_UNIX_SOCKET_PATH => $this->socketPath], $config['curl'] ?? null);
        $this->assertSame(5, $config['connect_timeout']);
    }

    private function listenOnSocket(): void
    {
        $this->listener = stream_socket_server('unix://'.$this->socketPath);
        $this->assertNotFalse($this->listener);

        config(['panel.docker_socket_proxy_socket' => $this->socketPath]);
    }
}
