<?php

namespace App\Services\Domain;

use App\Models\Domain;
use App\Services\ReloadService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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
     *
     * SafeCaddyDirectives decides what a tenant may configure, not whether Caddy
     * can load it: an unknown directive or a broken regular expression passes
     * it. A file Caddy refuses must not stay on disk, because every later
     * reload and restart reads it again, for all domains. The previous content
     * is put back and the save is reported as a validation error.
     *
     * @throws ValidationException
     */
    public function save(Domain $domain, string $content): void
    {
        $path = $this->path($domain);
        File::ensureDirectoryExists(dirname($path), 0755, true);

        $previous = File::exists($path) ? File::get($path) : '';
        File::put($path, $content);

        if ($this->reloadService->reloadCaddy()) {
            return;
        }

        $error = $this->reloadService->lastCaddyConfigError();

        // The reload failed for another reason than the configuration.
        if ($error === null) {
            return;
        }

        File::put($path, $previous);

        throw ValidationException::withMessages([
            'content' => [$this->rejectionMessage($domain, $error)],
        ]);
    }

    public function path(Domain $domain): string
    {
        return config('panel.caddy_sites_base').'/'.$domain->fqdn.'/custom.conf';
    }

    /**
     * Caddy's error, when it points at this domain's custom.conf, without the
     * server's directory layout and the files that import it. An error that
     * names no place in this file is either a value Caddy only checks while
     * loading (a regular expression, a password hash) or a problem in another
     * part of the configuration, which is not this user's to see.
     */
    private function rejectionMessage(Domain $domain, string $error): string
    {
        $file = '/'.$domain->fqdn.'/custom.conf';

        if (! str_contains($error, $file.':')) {
            return __('Caddy rejected the configuration, so the previous version was kept. Check the values of the directives; if they are correct, the cause is in the panel log.');
        }

        $detail = preg_replace('/[^\s\'"\[(]*'.preg_quote($file, '/').'/', 'custom.conf', $error) ?? $error;
        $detail = preg_replace('/,? import chain \[.*\z/s', '', $detail) ?? $detail;
        $detail = preg_replace('/\Aadapting config using caddyfile: /', '', $detail) ?? $detail;

        return __('Caddy rejected the configuration, so the previous version was kept: :error', [
            'error' => Str::limit(trim($detail), 300),
        ]);
    }
}
