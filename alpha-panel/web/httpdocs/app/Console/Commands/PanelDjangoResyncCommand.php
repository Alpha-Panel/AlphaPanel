<?php

namespace App\Console\Commands;

use App\Models\DomainDjangoApp;
use App\Services\DjangoAppService;
use App\Services\DomainConfigService;
use App\Services\ReloadService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class PanelDjangoResyncCommand extends Command
{
    protected $signature = 'panel:django-resync
                            {--domain= : Only this domain (FQDN)}
                            {--no-caddy : Only rewrite supervisor configs (panel:apply regenerates Caddy itself)}';

    protected $description = 'Regenerate supervisor + Caddy config for all enabled Django apps (e.g. after a socket path or conf format change)';

    public function handle(DjangoAppService $service, DomainConfigService $configService, ReloadService $reloadService): int
    {
        if (! Schema::hasTable('domain_django_apps')) {
            $this->line('domain_django_apps does not exist yet; nothing to do.');

            return self::SUCCESS;
        }

        $query = DomainDjangoApp::query()->where('enabled', true)->with('domain.ftpUser');
        if ($fqdn = $this->option('domain')) {
            $query->whereHas('domain', fn ($q) => $q->where('fqdn', $fqdn));
        }

        $apps = $query->get();
        if ($apps->isEmpty()) {
            $this->line('No enabled Django apps.');

            return self::SUCCESS;
        }

        $failed = 0;
        foreach ($apps as $app) {
            $fqdn = $app->domain->fqdn;
            try {
                $service->resync($app);
                if (! $this->option('no-caddy')) {
                    $configService->regenerateCaddyConfig($app->domain);
                }
                $this->line("  OK  {$fqdn}");
            } catch (\Throwable $e) {
                $this->error("  FAIL  {$fqdn}: {$e->getMessage()}");
                $failed++;
            }
        }

        if (! $this->option('no-caddy') && $failed < $apps->count()) {
            $reloadService->reloadCaddy();
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
