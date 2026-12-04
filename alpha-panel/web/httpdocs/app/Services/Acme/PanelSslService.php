<?php

namespace App\Services\Acme;

use App\Enums\DnsProvider;
use App\Enums\DomainStatus;
use App\Enums\DomainType;
use App\Enums\SslMethod;
use App\Jobs\SslActivateJob;
use App\Models\Domain;
use App\Models\User;
use App\Services\ReloadService;
use App\Services\SslCertificateService;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * The panel's own certificate: the active certificate of the base-domain record.
 * Failures are reported as RuntimeException carrying a translated message.
 */
class PanelSslService
{
    public const SSL_METHODS = ['cloudflare_dns', 'local_dns', 'webroot_http'];

    public function __construct(
        private readonly SslCertificateService $sslCertificateService,
        private readonly ReloadService $reloadService,
    ) {}

    /**
     * @return array{base_domain: string|null, cert: array<string, mixed>|null, ssl_methods: list<array{value: string, label: string}>}
     */
    public function status(): array
    {
        $baseDomain = config('panel.base_domain');
        $domain = $baseDomain ? Domain::where('fqdn', $baseDomain)->first() : null;
        $activeCert = $domain?->activeSslCertificate;

        return [
            'base_domain' => $baseDomain,
            'cert' => $activeCert ? [
                'id' => $activeCert->id,
                'type' => $activeCert->type->value,
                'type_label' => $activeCert->type->label(),
                'common_name' => $activeCert->common_name,
                'issuer' => $activeCert->issuer,
                'not_after' => $activeCert->not_after?->toDateString(),
                'is_wildcard' => $activeCert->is_wildcard,
                'is_live_synced' => $this->isLiveSynced($baseDomain),
            ] : null,
            'ssl_methods' => [
                ['value' => 'cloudflare_dns', 'label' => 'Cloudflare DNS-01'],
                ['value' => 'local_dns', 'label' => 'Local DNS-01'],
                ['value' => 'webroot_http', 'label' => 'HTTP-01 (Webroot)'],
            ],
        ];
    }

    /**
     * Queue issuance for the base domain, creating its domain record on first use.
     */
    public function issue(string $method, int $triggeredBy, ?string $actorIpAddress): Domain
    {
        $baseDomain = config('panel.base_domain');

        if (! $baseDomain) {
            throw new RuntimeException(__('Base domain is not configured.'));
        }

        $sslMethod = match ($method) {
            'cloudflare_dns' => SslMethod::CloudflareDns,
            'local_dns' => SslMethod::LocalDns,
            'webroot_http' => SslMethod::WebrootHttp,
        };

        $domain = Domain::firstOrCreate(
            ['fqdn' => $baseDomain],
            [
                'type' => DomainType::CaddyWebServer,
                'status' => DomainStatus::PendingCert,
                'dns_provider' => DnsProvider::Cloudflare,
                'ssl_method' => $sslMethod,
                'owner_user_id' => User::query()->orderBy('id')->value('id'),
            ],
        );

        $domain->ssl_method = $sslMethod;
        $domain->save();

        SslActivateJob::dispatch(
            domain: $domain,
            triggeredBy: $triggeredBy,
            locale: app()->getLocale(),
            actorIpAddress: $actorIpAddress,
        );

        return $domain;
    }

    /**
     * Copy the base domain's active certificate to the live path Caddy serves the panel from.
     */
    public function sync(): void
    {
        $baseDomain = config('panel.base_domain');

        if (! $baseDomain) {
            throw new RuntimeException(__('Base domain is not configured.'));
        }

        $domain = Domain::where('fqdn', $baseDomain)->first();

        if (! $domain) {
            throw new RuntimeException(__('Base domain not found in panel.'));
        }

        $cert = $domain->activeSslCertificate;

        if (! $cert) {
            throw new RuntimeException(__('No active certificate found for the base domain.'));
        }

        $this->sslCertificateService->syncToLivePath($domain, $cert);
        $this->reloadService->restartCaddy();
    }

    private function isLiveSynced(?string $baseDomain): bool
    {
        if (! $baseDomain) {
            return false;
        }

        $liveDir = config('panel.letsencrypt_base').'/'.$baseDomain;

        return File::exists("{$liveDir}/fullchain.pem") && File::exists("{$liveDir}/privkey.pem");
    }
}
