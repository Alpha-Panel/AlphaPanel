<?php

namespace Tests\Feature;

use App\Exceptions\PortainerException;
use App\Models\AuditLog;
use App\Models\PhpVersion;
use App\Services\Portainer\ExecResult;
use App\Services\PortainerService;
use App\Services\ReloadService;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Mockery;
use Tests\TestCase;

class ReloadServiceTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * What `frankenphp validate` (Caddy 2.11) writes to stderr for a bad custom.conf,
     * as the Docker API hands it over: each chunk behind an 8-byte stream header.
     */
    private const REJECTED_OUTPUT = "\x02\x00\x00\x00\x00\x00\x00\x66"
        .'{"level":"info","ts":1766404800.74,"msg":"using config from file","file":"/etc/frankenphp/Caddyfile"}'."\n"
        ."\x02\x00\x00\x00\x00\x00\x00\xa5"
        .'{"level":"error","ts":1766404800.75,"msg":"adapting config using caddyfile: /etc/frankenphp/sites-enabled/example.com/custom.conf:1: unrecognized directive: foo"}'."\n";

    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    private array $dockerCalls = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'panel.frankenphp_container' => 'frankenphp',
            'panel.php_code_server_container' => 'php-code-server',
            'panel.caddy_reload_config' => '/etc/frankenphp/Caddyfile',
            'panel.docker_socket_proxy_url' => 'http://docker-socket-proxy:2375',
        ]);
    }

    public function test_reload_caddy_runs_frankenphp_reload_and_checks_its_exit_code(): void
    {
        $this->fakeDockerApi(execExitCode: 0);

        $this->assertTrue(app(ReloadService::class)->reloadCaddy());

        $this->assertSame(
            ['frankenphp', 'reload', '--config', '/etc/frankenphp/Caddyfile'],
            $this->dockerCall('/containers/abc123/exec')['options']['json']['Cmd'],
        );
        $this->assertFalse($this->dockerCall('/exec/execid1/start')['options']['json']['Detach']);
        $this->assertNotNull($this->dockerCall('/exec/execid1/json'));
        $this->assertNull($this->dockerCall('/containers/abc123/restart'));
    }

    public function test_reload_caddy_restarts_the_container_when_reload_exits_non_zero(): void
    {
        $this->fakeDockerApi(execExitCode: 1, validateExitCode: 0);

        $service = app(ReloadService::class);

        $this->assertTrue($service->reloadCaddy());
        $this->assertNull($service->lastCaddyConfigError());

        $this->assertSame(
            ['frankenphp', 'validate', '--config', '/etc/frankenphp/Caddyfile'],
            $this->dockerCalls[$this->dockerCallIndex('/exec/execid2/start') - 1]['options']['json']['Cmd'],
        );
        $this->assertGreaterThan(
            $this->dockerCallIndex('/exec/execid2/json'),
            $this->dockerCallIndex('/containers/abc123/restart'),
        );
    }

    public function test_reload_caddy_does_not_restart_into_a_configuration_caddy_rejects(): void
    {
        $this->fakeDockerApi(execExitCode: 1, validateExitCode: 1, validateOutput: self::REJECTED_OUTPUT);

        $service = app(ReloadService::class);

        $this->assertFalse($service->reloadCaddy());
        $this->assertSame(
            'adapting config using caddyfile: /etc/frankenphp/sites-enabled/example.com/custom.conf:1: unrecognized directive: foo',
            $service->lastCaddyConfigError(),
        );
        $this->assertNull($this->dockerCall('/containers/abc123/restart'));
    }

    public function test_restart_caddy_checks_the_configuration_first(): void
    {
        $this->fakeDockerApi(validateExitCode: 1, validateOutput: self::REJECTED_OUTPUT);

        $service = app(ReloadService::class);

        $this->assertFalse($service->restartCaddy());
        $this->assertNotNull($service->lastCaddyConfigError());
        $this->assertNull($this->dockerCall('/containers/abc123/restart'));
    }

    public function test_a_rejected_configuration_is_recorded_once_in_the_audit_log(): void
    {
        $this->fakeDockerApi(validateExitCode: 1, validateOutput: self::REJECTED_OUTPUT);
        $before = AuditLog::where('action', 'caddy_config_rejected')->count();

        $service = app(ReloadService::class);
        $service->restartCaddy();
        $service->restartCaddy();

        $entries = AuditLog::where('action', 'caddy_config_rejected')->latest('id')->get();
        $this->assertCount($before + 1, $entries);
        $this->assertStringContainsString('custom.conf:1: unrecognized directive: foo', $entries->first()->summary);
        $this->assertStringContainsString('keeps running the previous one', $entries->first()->summary);
    }

    public function test_restart_caddy_restarts_when_the_configuration_is_valid(): void
    {
        $this->fakeDockerApi(validateExitCode: 0);

        $service = app(ReloadService::class);

        $this->assertTrue($service->restartCaddy());
        $this->assertNull($service->lastCaddyConfigError());
        $this->assertNotNull($this->dockerCall('/containers/abc123/restart'));
    }

    public function test_restart_caddy_does_not_ask_a_container_that_is_not_running(): void
    {
        $this->fakeDockerApi(validateExitCode: 1, containers: [['Id' => 'abc123', 'State' => 'restarting']]);

        $this->assertTrue(app(ReloadService::class)->restartCaddy());

        $this->assertNull($this->dockerCall('/containers/abc123/exec'));
        $this->assertNotNull($this->dockerCall('/containers/abc123/restart'));
    }

    public function test_restart_caddy_skips_the_check_when_it_is_switched_off(): void
    {
        config(['panel.caddy_validate_before_restart' => false]);
        $this->fakeDockerApi(validateExitCode: 1);

        $this->assertTrue(app(ReloadService::class)->restartCaddy());

        $this->assertNull($this->dockerCall('/containers/abc123/exec'));
        $this->assertNotNull($this->dockerCall('/containers/abc123/restart'));
    }

    public function test_only_exit_code_one_counts_as_a_rejected_configuration(): void
    {
        // 137: the check was killed. 127 with "unknown command": a binary without it.
        $this->fakeDockerApi(validateExitCode: 137);
        $this->assertTrue(app(ReloadService::class)->restartCaddy());

        $this->dockerCalls = [];
        $this->fakeDockerApi(validateExitCode: 1, validateOutput: 'Error: unknown command "validate" for "frankenphp"');
        $this->assertTrue(app(ReloadService::class)->restartCaddy());
        $this->assertNotNull($this->dockerCall('/containers/abc123/restart'));
    }

    public function test_reload_caddy_returns_false_when_reload_and_restart_both_fail(): void
    {
        $mock = Mockery::mock(Client::class);
        $mock->shouldReceive('get')->twice()->andThrow(new \Exception('Connection refused'));

        $this->app->bind(Client::class, fn () => $mock);

        $this->assertFalse(app(ReloadService::class)->reloadCaddy());
    }

    public function test_reload_caddy_returns_false_when_container_not_found(): void
    {
        $this->fakeDockerApi(containers: []);

        $this->assertFalse(app(ReloadService::class)->reloadCaddy());

        $this->assertCount(1, $this->dockerCalls);
    }

    public function test_reload_caddy_uses_custom_reload_config_path(): void
    {
        config(['panel.caddy_reload_config' => '/custom/path/Caddyfile']);

        $this->fakeDockerApi(execExitCode: 0);

        $this->assertTrue(app(ReloadService::class)->reloadCaddy());

        $this->assertContains(
            '/custom/path/Caddyfile',
            $this->dockerCall('/containers/abc123/exec')['options']['json']['Cmd'],
        );
    }

    public function test_reload_apache(): void
    {
        $mock = $this->mock(PortainerService::class);
        $mock->shouldReceive('execInContainer')
            ->once()
            ->with('php-code-server', ['apachectl', 'graceful'], 90)
            ->andReturn(new ExecResult(exitCode: 0, output: 'OK', errorOutput: ''));

        $service = app(ReloadService::class);
        $result = $service->reloadApache();

        $this->assertTrue($result);
    }

    public function test_reload_apache_returns_false_on_failure(): void
    {
        $mock = $this->mock(PortainerService::class);
        $mock->shouldReceive('execInContainer')
            ->once()
            ->andReturn(new ExecResult(exitCode: 1, output: '', errorOutput: 'Permission denied'));

        $service = app(ReloadService::class);
        $result = $service->reloadApache();

        $this->assertFalse($result);
    }

    public function test_reload_php_fpm(): void
    {
        $phpVersion = new PhpVersion;
        $phpVersion->fpm_service_name = 'php8.5-fpm';

        $mock = $this->mock(PortainerService::class);
        $mock->shouldReceive('execInContainer')
            ->once()
            ->with('php-code-server', ['service', 'php8.5-fpm', 'reload'], 90)
            ->andReturn(new ExecResult(exitCode: 0, output: 'OK', errorOutput: ''));

        $service = app(ReloadService::class);
        $result = $service->reloadPhpFpm($phpVersion);

        $this->assertTrue($result);
    }

    public function test_exec_returns_false_on_portainer_exception(): void
    {
        $mock = $this->mock(PortainerService::class);
        $mock->shouldReceive('execInContainer')
            ->once()
            ->andThrow(new PortainerException('Connection refused'));

        $service = app(ReloadService::class);
        $result = $service->reloadApache();

        $this->assertFalse($result);
    }

    /**
     * Stand in for the Docker API behind docker-socket-proxy and record every call.
     *
     * The reload exec gets the id "execid1" and the configuration check "execid2".
     *
     * @param  list<array<string, string>>  $containers
     */
    private function fakeDockerApi(
        int $execExitCode = 0,
        int $validateExitCode = 0,
        string $validateOutput = 'Valid configuration',
        array $containers = [['Id' => 'abc123', 'State' => 'running']],
    ): void {
        $mock = Mockery::mock(Client::class);

        $mock->shouldReceive('get')->andReturnUsing(function (string $url, array $options = []) use ($execExitCode, $validateExitCode, $containers): Response {
            $this->dockerCalls[] = ['method' => 'GET', 'url' => $url, 'options' => $options];

            return new Response(200, [], json_encode(match (true) {
                str_contains($url, '/exec/execid2/') => ['ExitCode' => $validateExitCode],
                str_contains($url, '/exec/') => ['ExitCode' => $execExitCode],
                default => $containers,
            }));
        });

        $mock->shouldReceive('post')->andReturnUsing(function (string $url, array $options = []) use ($validateOutput): Response {
            $this->dockerCalls[] = ['method' => 'POST', 'url' => $url, 'options' => $options];

            if (str_ends_with($url, '/exec/execid2/start')) {
                return new Response(200, [], $validateOutput);
            }

            $isCheck = ($options['json']['Cmd'][1] ?? null) === 'validate';

            return new Response(200, [], json_encode(['Id' => $isCheck ? 'execid2' : 'execid1']));
        });

        $this->app->bind(Client::class, fn () => $mock);
    }

    private function dockerCallIndex(string $urlSuffix): ?int
    {
        foreach ($this->dockerCalls as $index => $call) {
            if (str_ends_with($call['url'], $urlSuffix)) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @return array{method: string, url: string, options: array<string, mixed>}|null
     */
    private function dockerCall(string $urlSuffix): ?array
    {
        foreach ($this->dockerCalls as $call) {
            if (str_ends_with($call['url'], $urlSuffix)) {
                return $call;
            }
        }

        return null;
    }
}
