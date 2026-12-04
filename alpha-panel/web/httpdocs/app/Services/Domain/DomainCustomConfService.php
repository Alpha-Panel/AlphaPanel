<?php

namespace App\Services\Domain;

use App\Models\Domain;
use App\Services\ReloadService;
use Illuminate\Support\Facades\File;

/**
 * Per-domain custom Caddy directives (custom.conf imported by the domain's Caddyfile).
 */
class DomainCustomConfService
{
    public function __construct(private readonly ReloadService $reloadService) {}

    public function read(Domain $domain): string
    {
        $path = $this->path($domain);

        return File::exists($path) ? File::get($path) : '';
    }

    /**
     * Write the directives and reload Caddy. Validation (SafeCaddyDirectives) is the caller's job.
     */
    public function save(Domain $domain, string $content): void
    {
        $path = $this->path($domain);
        File::ensureDirectoryExists(dirname($path), 0755, true);
        File::put($path, $content);

        $this->reloadService->reloadCaddy();
    }

    public function path(Domain $domain): string
    {
        return config('panel.caddy_sites_base').'/'.$domain->fqdn.'/custom.conf';
    }
}
