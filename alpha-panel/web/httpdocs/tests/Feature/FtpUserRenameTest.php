<?php

namespace Tests\Feature;

use App\Enums\DomainType;
use App\Models\Domain;
use App\Models\FtpUser;
use App\Models\PhpVersion;
use App\Services\DjangoAppService;
use App\Services\FtpUserService;
use App\Services\Portainer\ExecResult;
use App\Services\PortainerService;
use App\Services\SupervisorConfigService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Mockery;
use Tests\TestCase;

/**
 * A renamed FTP user is a renamed Linux account. Every generated file that
 * names the account has to follow before the containers restart: php-fpm loads
 * no pool of a PHP version and supervisord no program once one of them names
 * an account that does not exist.
 */
class FtpUserRenameTest extends TestCase
{
    use DatabaseTransactions;

    private string $dir;

    private PhpVersion $php;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/ap-rename-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/pool.d', 0755, true);
        config(['panel.ftp_users_env_path' => $this->dir.'/users.env']);

        $this->php = PhpVersion::create([
            'slug' => '9.'.random_int(10, 99),
            'fpm_pool_dir' => $this->dir.'/pool.d',
            'fpm_service_name' => 'php9-test-fpm',
            'is_enabled' => true,
            'sort_order' => 999,
        ]);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));

        parent::tearDown();
    }

    private function domain(string $fqdn, ?int $parentId = null): Domain
    {
        return Domain::factory()->create([
            'fqdn' => $fqdn,
            'parent_domain_id' => $parentId,
            'type' => DomainType::ApacheReverseProxy,
            'php_version_id' => $this->php->id,
        ]);
    }

    private function ftpUser(Domain $domain, string $username): FtpUser
    {
        $uid = random_int(40000, 59000);

        return FtpUser::create([
            'domain_id' => $domain->id,
            'username' => $username,
            'homedir' => $domain->getBasePath(),
            'password' => 'x',
            'uid' => $uid,
            'gid' => $uid,
            'shell' => '/bin/bash',
        ]);
    }

    private function pool(string $fqdn): string
    {
        return (string) @file_get_contents("{$this->dir}/pool.d/{$fqdn}.conf");
    }

    public function test_pools_and_programs_follow_the_new_name_before_the_containers_restart(): void
    {
        $tag = bin2hex(random_bytes(4));
        $site = $this->domain("rename-{$tag}.test");
        $inheriting = $this->domain("app.rename-{$tag}.test", $site->id);
        $separate = $this->domain("own.rename-{$tag}.test", $site->id);
        $ftpUser = $this->ftpUser($site, "old{$tag}");
        $this->ftpUser($separate, "sep{$tag}");

        foreach ([$site, $inheriting] as $domain) {
            file_put_contents("{$this->dir}/pool.d/{$domain->fqdn}.conf", "[{$domain->fqdn}]\nuser = old{$tag}\n");
        }
        file_put_contents("{$this->dir}/pool.d/{$separate->fqdn}.conf", "[{$separate->fqdn}]\nuser = sep{$tag}\n");

        $poolsAtRestart = null;
        $portainer = Mockery::mock(PortainerService::class);
        $portainer->shouldReceive('execInContainer')->andReturn(new ExecResult(0, 'GONE', ''));
        $portainer->shouldReceive('restartContainer')->andReturnUsing(function () use (&$poolsAtRestart, $site, $inheriting): bool {
            $poolsAtRestart ??= $this->pool($site->fqdn).$this->pool($inheriting->fqdn);

            return true;
        });
        $this->app->instance(PortainerService::class, $portainer);

        $programs = Mockery::mock(SupervisorConfigService::class);
        $programs->shouldReceive('resyncAll')->once()->with($site->fqdn, false)->andReturn(['written' => 0, 'failed' => []]);
        $programs->shouldReceive('resyncAll')->once()->with($inheriting->fqdn, false)->andReturn(['written' => 0, 'failed' => []]);
        $this->app->instance(SupervisorConfigService::class, $programs);

        $django = Mockery::mock(DjangoAppService::class);
        $django->shouldNotReceive('rewriteForRenamedAccount');
        $this->app->instance(DjangoAppService::class, $django);

        (new FtpUserService($portainer))->updateUser($ftpUser, null, "new{$tag}");

        $this->assertStringContainsString("user = new{$tag}\n", $this->pool($site->fqdn));
        $this->assertStringContainsString("user = new{$tag}\n", $this->pool($inheriting->fqdn));
        $this->assertStringNotContainsString("old{$tag}", $this->pool($site->fqdn).$this->pool($inheriting->fqdn));
        // A subdomain with an FTP user of its own runs as that account.
        $this->assertSame("[{$separate->fqdn}]\nuser = sep{$tag}\n", $this->pool($separate->fqdn));

        $this->assertNotNull($poolsAtRestart, 'The containers were not restarted.');
        $this->assertStringNotContainsString("old{$tag}", $poolsAtRestart);
        $this->assertStringContainsString("new{$tag}|", (string) file_get_contents($this->dir.'/users.env'));
    }

    public function test_a_password_change_rewrites_and_restarts_nothing(): void
    {
        $tag = bin2hex(random_bytes(4));
        $site = $this->domain("rename-{$tag}.test");
        $ftpUser = $this->ftpUser($site, "keep{$tag}");

        $portainer = Mockery::mock(PortainerService::class);
        $portainer->shouldNotReceive('restartContainer');
        $portainer->shouldNotReceive('execInContainer');
        $this->app->instance(PortainerService::class, $portainer);

        $programs = Mockery::mock(SupervisorConfigService::class);
        $programs->shouldNotReceive('resyncAll');
        $this->app->instance(SupervisorConfigService::class, $programs);

        (new FtpUserService($portainer))->updateUser($ftpUser, 'a-new-password-1', "keep{$tag}");

        $this->assertFileDoesNotExist("{$this->dir}/pool.d/{$site->fqdn}.conf");
    }
}
