<?php

namespace Tests\Feature;

use App\Enums\DomainType;
use App\Models\Domain;
use App\Models\User;
use App\Services\DomainRequestLogService;
use App\Services\Portainer\ExecResult;
use App\Services\PortainerService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\File;
use Mockery\MockInterface;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DomainLogsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_owner_can_open_domain_logs_page(): void
    {
        $owner = User::factory()->create();
        $domain = Domain::factory()->create([
            'owner_user_id' => $owner->id,
            'type' => DomainType::CaddyWebServer,
        ]);

        $response = $this->actingAs($owner)->get(route('domains.logs.index', $domain));

        $response->assertOk();
    }

    public function test_owner_can_fetch_domain_logs_entries_json(): void
    {
        $owner = User::factory()->create();
        $domain = Domain::factory()->create([
            'owner_user_id' => $owner->id,
            'type' => DomainType::CaddyWebServer,
        ]);

        $this->mock(DomainRequestLogService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getDomainEntries')
                ->once()
                ->andReturn([
                    [
                        'ts' => now()->toIso8601String(),
                        'type' => 'access',
                        'level' => 'info',
                        'ip' => '127.0.0.1',
                        'request' => 'GET /',
                        'status' => '200',
                        'message' => 'sample',
                        'source' => '/var/log/caddy/example.com.log',
                    ],
                ]);
        });

        $response = $this->actingAs($owner)->get(route('domains.logs.entries', $domain));

        $response->assertOk();
        $response->assertJsonStructure([
            'entries' => [
                ['ts', 'type', 'level', 'ip', 'request', 'status', 'message', 'source'],
            ],
            'server_time',
        ]);
    }

    public function test_domain_request_log_service_prefers_client_ip_from_caddy_json_line(): void
    {
        $domain = Domain::factory()->create([
            'type' => DomainType::CaddyWebServer,
            'fqdn' => 'client-ip-priority.test',
        ]);

        $logLine = json_encode([
            'ts' => '2026-03-08T12:34:56Z',
            'request' => [
                'client_ip' => '198.51.100.77',
                'remote_ip' => '172.64.0.10',
                'method' => 'GET',
                'uri' => '/',
            ],
            'status' => 200,
            'msg' => 'handled request',
        ], JSON_THROW_ON_ERROR);

        $portainer = $this->mock(PortainerService::class, function (MockInterface $mock) use ($logLine): void {
            $mock->shouldReceive('execInContainer')
                ->once()
                ->andReturn(new ExecResult(0, $logLine, ''));
        });

        $service = new DomainRequestLogService($portainer);

        $entries = $service->getDomainEntries($domain, ['limit' => 100]);

        $this->assertCount(1, $entries);
        $this->assertSame('198.51.100.77', $entries[0]['ip']);
    }

    public function test_domain_request_log_service_falls_back_to_remote_ip_when_client_ip_missing(): void
    {
        $domain = Domain::factory()->create([
            'type' => DomainType::CaddyWebServer,
            'fqdn' => 'remote-ip-fallback.test',
        ]);

        $logLine = json_encode([
            'ts' => '2026-03-08T12:34:56Z',
            'request' => [
                'remote_ip' => '172.64.0.11',
                'method' => 'GET',
                'uri' => '/health',
            ],
            'status' => 200,
            'msg' => 'handled request',
        ], JSON_THROW_ON_ERROR);

        $portainer = $this->mock(PortainerService::class, function (MockInterface $mock) use ($logLine): void {
            $mock->shouldReceive('execInContainer')
                ->once()
                ->andReturn(new ExecResult(0, $logLine, ''));
        });

        $service = new DomainRequestLogService($portainer);

        $entries = $service->getDomainEntries($domain, ['limit' => 100]);

        $this->assertCount(1, $entries);
        $this->assertSame('172.64.0.11', $entries[0]['ip']);
    }

    // ── Logs in the directory of the site ────────────────────────────────

    public function test_apache_logs_are_read_as_the_account_of_the_site_and_not_through_a_link(): void
    {
        $domain = $this->apacheDomain(ftpUsername: 'logsite_'.bin2hex(random_bytes(3)));
        $account = $domain->ftpUser->username;

        $portainer = $this->mock(PortainerService::class, function (MockInterface $mock) use ($domain, $account): void {
            foreach (['access', 'error'] as $log) {
                $mock->shouldReceive('execInContainer')
                    ->once()
                    ->withArgs(fn (string $container, array $command, int $timeout, ?string $user): bool => $container === 'php-code-server'
                        && $user === $account
                        && $command[0] === 'sh'
                        && str_contains($command[2], '[ ! -L "$1" ]')
                        && $command[4] === $domain->getBasePath()."/logs/{$log}.log")
                    ->andReturn(new ExecResult(0, '', ''));
            }
        });

        (new DomainRequestLogService($portainer))->getDomainEntries($domain->fresh(), ['limit' => 100]);
    }

    public function test_the_script_that_reads_a_log_prints_a_file_and_not_what_a_link_leads_to(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Runs a POSIX shell.');
        }

        $script = (new \ReflectionClassConstant(DomainRequestLogService::class, 'TAIL_OF_A_FILE'))->getValue();
        $directory = sys_get_temp_dir().'/log-link-test-'.bin2hex(random_bytes(6));
        mkdir($directory.'/site/logs', 0755, true);
        mkdir($directory.'/elsewhere');
        file_put_contents($directory.'/site/logs/access.log', "first\nsecond\nthird\n");
        file_put_contents($directory.'/elsewhere/secret.log', "kept-elsewhere\n");
        symlink($directory.'/elsewhere/secret.log', $directory.'/site/logs/error.log');
        symlink($directory.'/elsewhere', $directory.'/site/linked-logs');

        $read = function (string $path) use ($script): array {
            exec('sh -c '.escapeshellarg($script).' sh '.escapeshellarg($path).' 2 2>&1', $output, $status);

            return [$status, implode("\n", $output)];
        };

        try {
            $this->assertSame([0, "second\nthird"], $read($directory.'/site/logs/access.log'));
            $this->assertSame([1, ''], $read($directory.'/site/logs/error.log'));
            $this->assertSame([1, ''], $read($directory.'/site/linked-logs/secret.log'));
            $this->assertSame([1, ''], $read($directory.'/site/logs/missing.log'));
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_caddy_logs_are_read_from_the_log_directory_of_the_server(): void
    {
        $domain = Domain::factory()->create(['type' => DomainType::CaddyWebServer, 'fqdn' => 'log-'.bin2hex(random_bytes(5)).'.example']);

        $portainer = $this->mock(PortainerService::class, function (MockInterface $mock) use ($domain): void {
            $mock->shouldReceive('execInContainer')
                ->once()
                ->withArgs(fn (string $container, array $command, int $timeout, ?string $user = null): bool => $container === 'frankenphp'
                    && $user === null
                    && $command === ['tail', '-n', '3000', "/var/log/caddy/{$domain->fqdn}.log"])
                ->andReturn(new ExecResult(0, '', ''));
        });

        (new DomainRequestLogService($portainer))->getDomainEntries($domain, ['limit' => 100]);
    }

    public function test_the_live_log_of_an_apache_site_is_followed_as_its_account(): void
    {
        $owner = $this->logViewer();
        $domain = $this->apacheDomain($owner, ftpUsername: 'logsite_'.bin2hex(random_bytes(3)));

        $this->mock(PortainerService::class, function (MockInterface $mock) use ($domain): void {
            $mock->shouldReceive('findContainerByName')->andReturn(['Id' => 'container-id']);
            $mock->shouldReceive('createInteractiveExec')
                ->once()
                ->withArgs(fn (string $containerId, array $command, ?string $user = null): bool => $user === $domain->ftpUser->username
                    && str_contains($command[2], $domain->getBasePath().'/logs/access.log'))
                ->andReturn(['Id' => 'exec-id']);
            $mock->shouldReceive('getExecWebSocketUrl')->andReturn('ws://portainer/exec');
            $mock->shouldReceive('getExecWebSocketHeaders')->andReturn(['X-API-Key' => 'not-a-real-key']);
        });

        $this->actingAs($owner)->postJson(route('domains.logs.stream.start', $domain))->assertOk();
    }

    public function test_the_live_log_of_an_apache_site_without_an_account_is_for_administrators(): void
    {
        $owner = $this->logViewer();
        $domain = $this->apacheDomain($owner);

        $this->mock(PortainerService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('findContainerByName')->andReturn(['Id' => 'container-id']);
            $mock->shouldReceive('createInteractiveExec')
                ->once()
                ->withArgs(fn (string $containerId, array $command, ?string $user = null): bool => $user === null)
                ->andReturn(['Id' => 'exec-id']);
            $mock->shouldReceive('getExecWebSocketUrl')->andReturn('ws://portainer/exec');
            $mock->shouldReceive('getExecWebSocketHeaders')->andReturn(['X-API-Key' => 'not-a-real-key']);
        });

        // Followed as root, the log would show whatever the owner links it to.
        $this->actingAs($owner)->postJson(route('domains.logs.stream.start', $domain))->assertStatus(422);

        $admin = User::factory()->create(['username' => 'log-admin-'.bin2hex(random_bytes(5)), 'email' => 'log-admin-'.bin2hex(random_bytes(5)).'@example.com', 'admin' => true]);
        $this->actingAs($admin)->postJson(route('domains.logs.stream.start', $domain))->assertOk();
    }

    private function logViewer(): User
    {
        $name = 'log-viewer-'.bin2hex(random_bytes(5));
        $user = User::factory()->create(['username' => $name, 'email' => "{$name}@example.com"]);
        $user->givePermissionTo(Permission::findOrCreate('domain.logs.view', 'web'));

        return $user;
    }

    private function apacheDomain(?User $owner = null, ?string $ftpUsername = null): Domain
    {
        $domain = Domain::factory()->create([
            'fqdn' => 'log-'.bin2hex(random_bytes(5)).'.example',
            'type' => DomainType::ApacheReverseProxy,
            ...($owner === null ? [] : ['owner_user_id' => $owner->id]),
        ]);

        if ($ftpUsername !== null) {
            $domain->ftpUser()->create([
                'username' => $ftpUsername,
                'homedir' => $domain->getBasePath(),
                'uid' => 20000 + $domain->id,
                'gid' => 33,
                'encrypted_password' => 'not-a-real-password',
            ]);
        }

        return $domain->fresh();
    }
}
