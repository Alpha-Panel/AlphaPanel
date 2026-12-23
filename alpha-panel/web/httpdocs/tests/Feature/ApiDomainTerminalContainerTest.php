<?php

namespace Tests\Feature;

use App\Enums\DomainType;
use App\Models\Domain;
use App\Models\User;
use App\Services\PortainerService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Mockery\MockInterface;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * A site owner's shell belongs in the container where site owners work. The
 * public web server holds the configuration and the keys of every site.
 */
class ApiDomainTerminalContainerTest extends TestCase
{
    use DatabaseTransactions;

    public function test_the_api_opens_the_terminal_of_a_site_in_the_container_of_the_sites(): void
    {
        $name = 'terminal-'.bin2hex(random_bytes(5));
        $owner = User::factory()->create(['username' => $name, 'email' => "{$name}@example.com"]);
        foreach (['domain.terminal.access', 'domain.supervisor.manage'] as $permission) {
            $owner->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        $domain = Domain::factory()->create([
            'fqdn' => "{$name}.example",
            'owner_user_id' => $owner->id,
            'type' => DomainType::CaddyWebServer,
        ]);
        $account = 'term_'.bin2hex(random_bytes(3));
        $domain->ftpUser()->create([
            'username' => $account,
            'homedir' => "/var/www/vhosts/{$domain->fqdn}",
            'uid' => 20000 + $domain->id,
            'gid' => 33,
            'encrypted_password' => 'not-a-real-password',
        ]);

        $this->mock(PortainerService::class, function (MockInterface $portainer) use ($account, $domain): void {
            $portainer->shouldReceive('findContainerByName')->once()->with('php-code-server')->andReturn(['Id' => 'sites-container']);
            $portainer->shouldReceive('createInteractiveExec')
                ->once()
                ->withArgs(fn (string $containerId, array $command, ?string $user, ?string $directory): bool => $containerId === 'sites-container'
                    && $user === $account
                    && $directory === "/var/www/vhosts/{$domain->fqdn}")
                ->andReturn(['Id' => 'exec-id']);
            $portainer->shouldReceive('getExecWebSocketUrl')->andReturn('ws://portainer/exec');
            $portainer->shouldReceive('getExecWebSocketHeaders')->andReturn(['X-API-Key' => 'not-a-real-key']);
        });

        $this->withToken($owner->createToken('t', ['terminal:access'])->plainTextToken)
            ->postJson("/api/domains/{$domain->id}/terminal/start")
            ->assertOk()
            ->assertJsonStructure(['session_id', 'ws_token']);
    }
}
