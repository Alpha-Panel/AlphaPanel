<?php

namespace Tests\Feature;

use App\Enums\DomainStatus;
use App\Enums\DomainType;
use App\Enums\SslMethod;
use App\Jobs\ProvisionDomainJob;
use App\Models\ApplyRun;
use App\Models\Domain;
use App\Services\Acme\AcmeService;
use App\Services\Domain\DomainDirectoryService;
use App\Services\ReloadService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * A site file Caddy refuses must not stay on disk: the next restart, for any
 * domain, would read it again.
 */
class ProvisionDomainJobSiteConfigTest extends TestCase
{
    use DatabaseTransactions;

    private string $sitesBase;

    private Domain $domain;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sitesBase = sys_get_temp_dir().'/provision-site-config-'.bin2hex(random_bytes(6));
        config(['panel.caddy_sites_base' => $this->sitesBase]);

        Event::fake();
        Notification::fake();

        // No container to create directories in; the files are written for real.
        $this->partialMock(DomainDirectoryService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('ensureDirectories')->andReturnNull();
            $mock->shouldReceive('writeUserIni')->andReturnNull();
        });
        $this->mock(AcmeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('ensurePanelDefaultSelfSigned')->andReturnNull();
        });

        $this->domain = Domain::factory()->create([
            'fqdn' => 'refused-'.bin2hex(random_bytes(5)).'.example',
            'type' => DomainType::CaddyWebServer,
            'ssl_method' => SslMethod::None,
            'status' => DomainStatus::PendingCert,
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->sitesBase);

        parent::tearDown();
    }

    public function test_a_first_site_file_caddy_refuses_is_removed_again(): void
    {
        $this->caddyAnswers(restarted: false, configError: 'adapting config using caddyfile: ambiguous site definition');

        $this->provision();

        $this->assertFileDoesNotExist($this->caddyfile());
        $this->assertSame(DomainStatus::Failed, $this->domain->fresh()->status);

        $run = ApplyRun::where('domain_id', $this->domain->id)->latest('id')->first();
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('put back the way it was', $run->message);
    }

    public function test_the_previous_site_file_is_put_back_when_caddy_refuses_the_new_one(): void
    {
        File::ensureDirectoryExists(dirname($this->caddyfile()));
        File::put($this->caddyfile(), "# the configuration the server is running\n");
        $this->caddyAnswers(restarted: false, configError: 'adapting config using caddyfile: ambiguous site definition');

        $this->provision();

        $this->assertSame("# the configuration the server is running\n", File::get($this->caddyfile()));
        $this->assertSame(DomainStatus::Failed, $this->domain->fresh()->status);
        // Nothing of the write is left behind for the import of */Caddyfile.
        $this->assertSame([], glob(dirname($this->caddyfile()).'/Caddyfile.tmp.*'));
    }

    public function test_the_new_site_file_stays_when_caddy_accepts_it(): void
    {
        File::ensureDirectoryExists(dirname($this->caddyfile()));
        File::put($this->caddyfile(), "# the configuration the server is running\n");
        $this->caddyAnswers(restarted: true, configError: null);

        $this->provision();

        $this->assertStringContainsString($this->domain->fqdn, File::get($this->caddyfile()));
        $this->assertSame(DomainStatus::Active, $this->domain->fresh()->status);
    }

    public function test_the_new_site_file_stays_when_the_restart_fails_for_another_reason(): void
    {
        // The container could not be reached: nothing says the file is wrong,
        // and the next restart is meant to pick it up.
        $this->caddyAnswers(restarted: false, configError: null);

        $this->provision();

        $this->assertStringContainsString($this->domain->fqdn, File::get($this->caddyfile()));
    }

    private function provision(): void
    {
        app()->call([new ProvisionDomainJob($this->domain), 'handle']);
    }

    private function caddyfile(): string
    {
        return $this->sitesBase.'/'.$this->domain->fqdn.'/Caddyfile';
    }

    private function caddyAnswers(bool $restarted, ?string $configError): void
    {
        $this->mock(ReloadService::class, function (MockInterface $mock) use ($restarted, $configError): void {
            $mock->shouldReceive('restartCaddy')->andReturn($restarted);
            $mock->shouldReceive('lastCaddyConfigError')->andReturn($configError);
        });
    }
}
