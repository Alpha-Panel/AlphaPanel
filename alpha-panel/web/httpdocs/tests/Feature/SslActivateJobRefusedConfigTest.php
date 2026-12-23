<?php

namespace Tests\Feature;

use App\Enums\SslMethod;
use App\Jobs\SslActivateJob;
use App\Models\AuditLog;
use App\Models\Domain;
use App\Notifications\DomainNotification;
use App\Services\Acme\AcmeResult;
use App\Services\Acme\AcmeService;
use App\Services\DomainConfigService;
use App\Services\ReloadService;
use App\Services\SslCertificateService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * A certificate the web server does not serve yet is not reported as active.
 */
class SslActivateJobRefusedConfigTest extends TestCase
{
    use DatabaseTransactions;

    private Domain $domain;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake();
        Notification::fake();

        $this->domain = Domain::factory()->create([
            'fqdn' => 'ssl-refused-'.bin2hex(random_bytes(5)).'.example',
            'ssl_method' => SslMethod::SelfSigned,
        ]);

        $this->mock(AcmeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('clearCaddyAcmeLocks')->andReturnNull();
            $mock->shouldReceive('generateSelfSigned')->andReturn(AcmeResult::success('certificate', 'key'));
        });
        $this->mock(SslCertificateService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('parseCertificatePem')->andReturn([
                'common_name' => $this->domain->fqdn,
                'issuer' => $this->domain->fqdn,
                'not_before' => null,
                'not_after' => null,
                'san_domains' => [$this->domain->fqdn],
                'fingerprint_sha256' => str_repeat('ab', 32),
                'is_wildcard' => false,
            ]);
            $mock->shouldReceive('writeCertToDisk')->andReturn('/nonexistent/certificate');
        });
        $this->mock(DomainConfigService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('renderWithTls')->andReturnNull();
        });
    }

    public function test_a_certificate_caddy_does_not_serve_yet_is_reported_as_stored_only(): void
    {
        $this->caddyAnswers(restarted: false, configError: 'adapting config using caddyfile: ambiguous site definition');

        app()->call([new SslActivateJob($this->domain), 'handle']);

        Notification::assertSentTo(
            $this->domain->owner,
            DomainNotification::class,
            fn (DomainNotification $notification): bool => $notification->level === 'info'
                && str_contains($notification->body, 'not in use yet'),
        );
        $this->assertStringContainsString('not in use yet', $this->auditSummary());
    }

    public function test_a_certificate_caddy_serves_is_reported_as_active(): void
    {
        $this->caddyAnswers(restarted: true, configError: null);

        app()->call([new SslActivateJob($this->domain), 'handle']);

        Notification::assertSentTo(
            $this->domain->owner,
            DomainNotification::class,
            fn (DomainNotification $notification): bool => $notification->level === 'success'
                && str_contains($notification->body, 'activated successfully'),
        );
        $this->assertStringContainsString('activated successfully', $this->auditSummary());
    }

    public function test_a_certificate_whose_site_configuration_cannot_be_written_is_a_failure(): void
    {
        $this->caddyAnswers(restarted: true, configError: null);
        $this->mock(DomainConfigService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('renderWithTls')->andThrow(new \RuntimeException('The FTP account of the domain cannot run a PHP-FPM pool.'));
        });

        app()->call([new SslActivateJob($this->domain), 'handle']);

        Notification::assertSentTo(
            $this->domain->owner,
            DomainNotification::class,
            fn (DomainNotification $notification): bool => $notification->level === 'error'
                && str_contains($notification->body, 'cannot run a PHP-FPM pool'),
        );
        $this->assertSame('', $this->auditSummary());
        $this->assertStringContainsString('could not be stored and activated', $this->auditSummary('ssl_operation_failed'));
    }

    private function auditSummary(string $action = 'ssl_activated'): string
    {
        return (string) AuditLog::where('domain_id', $this->domain->id)
            ->where('action', $action)
            ->latest('id')
            ->value('summary');
    }

    private function caddyAnswers(bool $restarted, ?string $configError): void
    {
        $this->mock(ReloadService::class, function (MockInterface $mock) use ($restarted, $configError): void {
            $mock->shouldReceive('restartCaddy')->andReturn($restarted);
            $mock->shouldReceive('lastCaddyConfigError')->andReturn($configError);
        });
    }
}
