<?php

namespace App\Console\Commands;

use App\Enums\DomainType;
use App\Models\DockerProjectDomainBinding;
use App\Models\DockerServiceDomainBinding;
use App\Models\Domain;
use App\Models\FtpUser;
use App\Rules\CorsOrigins;
use App\Rules\SafeCaddyDirectives;
use App\Rules\SafeModSecurityRules;
use App\Rules\ValidDomainRootPath;
use App\Rules\ValidHostname;
use App\Services\Domain\CaddyConfigRenderer;
use App\Services\Domain\DomainCustomConfService;
use App\Support\SystemAccount;
use Illuminate\Console\Command;
use Illuminate\Contracts\Validation\ValidationRule;

class PanelPreflightCommand extends Command
{
    protected $signature = 'panel:preflight';

    protected $description = 'List stored settings that the current rules refuse or leave out when configuration is written (reads only, changes nothing)';

    /** @var list<array{0: string, 1: string, 2: string}> */
    private array $findings = [];

    public function handle(DomainCustomConfService $customConf): int
    {
        FtpUser::query()->with('domain:id,fqdn')->orderBy('id')->each(function (FtpUser $ftpUser): void {
            if (SystemAccount::isPrivilegedOrAmbiguous((string) $ftpUser->username)) {
                $this->found('FTP user', "{$ftpUser->username} ({$ftpUser->domain?->fqdn})", 'The name is read as a system account: no PHP-FPM pool is written and commands, cron jobs and programs of the domain are refused. Rename the FTP user.');
            }
        });

        Domain::query()
            ->with(['ftpUser', 'parentDomain.ftpUser', 'phpVersion'])
            ->withCount(['cronJobs', 'supervisors'])
            ->orderBy('fqdn')
            ->each(fn (Domain $domain) => $this->checkDomain($domain, $customConf));

        foreach ([DockerServiceDomainBinding::class, DockerProjectDomainBinding::class] as $model) {
            $model::query()->with('domain:id,fqdn')->orderBy('id')->each(function ($binding): void {
                if (! CaddyConfigRenderer::isRenderablePathPrefix($binding->path_prefix)) {
                    $this->found('Docker binding', (string) $binding->domain?->fqdn, 'The path prefix holds characters that are not written to the site file: the binding is left out. Save it again with a plain path.');
                }
            });
        }

        if ($this->findings === []) {
            $this->info('Nothing stored is refused or left out by the current rules.');

            return self::SUCCESS;
        }

        $this->table(['What', 'Where', 'Effect and what to do'], $this->findings);
        $this->warn(count($this->findings).' stored setting(s) need attention. Nothing was changed.');

        return self::FAILURE;
    }

    private function checkDomain(Domain $domain, DomainCustomConfService $customConf): void
    {
        $fqdn = (string) $domain->fqdn;
        $account = (string) $domain->getEffectiveFtpUsername();

        if ($account === '' && $domain->phpVersion && in_array($domain->type, [DomainType::ApacheReverseProxy, DomainType::CaddyFastCgi], true)) {
            $this->found('PHP-FPM pool', $fqdn, 'The domain has no FTP user to run PHP as, so no pool is written and PHP does not answer. Create an FTP user.');
        }

        if ($account === '' && ($domain->cron_jobs_count > 0 || $domain->supervisors_count > 0)) {
            $this->found('Cron jobs and programs', $fqdn, 'The domain has no FTP user. Only what an administrator started keeps running, as root; everything else is refused. Create an FTP user.');
        }

        if ($domain->bypass_reverse_proxy && $this->refuses(new SafeCaddyDirectives(strict: false), $domain->custom_caddy_directives)) {
            $this->found('Custom Caddy directives', $fqdn, 'Refused by the policy: the site file is written without them and the site answers with nothing. Correct them on the domain form.');
        }

        try {
            $content = $customConf->read($domain);
        } catch (\Throwable) {
            $content = '';
        }
        if ($this->refuses(new SafeCaddyDirectives(strict: true), $content)) {
            $this->found('custom.conf', $fqdn, 'Refused by the policy, but still loaded by Caddy as it is on disk. Review the file; it cannot be saved from the panel until it passes.');
        }

        if ($domain->modsecurity_enabled && ! SafeModSecurityRules::isSafe($domain->modsecurity_custom_rules)) {
            $this->found('Custom WAF rules', $fqdn, 'Refused by the policy: the rules are not written. Correct them on the WAF page.');
        }

        if ($domain->cors_enabled) {
            $origins = array_filter(array_map(trim(...), explode(',', (string) $domain->cors_allowed_origins)), static fn (string $origin): bool => $origin !== '' && $origin !== '*');

            if (array_filter($origins, static fn (string $origin): bool => ! CorsOrigins::isValidOrigin($origin)) !== []) {
                $this->found('CORS origins', $fqdn, 'Not all of them are origins: those are left out of the site file. Correct them on the domain form.');
            }
        }

        if ($domain->root_path !== null && $domain->root_path !== '' && $this->refuses(new ValidDomainRootPath(fn (): ?string => $domain->getApexDomain()), $domain->root_path)) {
            $this->found('Root path', $fqdn, 'Refused by the policy: the domain form cannot be saved until the path is corrected.');
        }

        foreach ((array) $domain->additional_hostnames as $hostname) {
            if (! ValidHostname::matches($hostname)) {
                $this->found('Additional hostname', $fqdn, 'Not a hostname: the domain form cannot be saved until it is removed or corrected.');

                break;
            }
        }
    }

    private function refuses(ValidationRule $rule, mixed $value): bool
    {
        if ($value === null || $value === '') {
            return false;
        }

        $refused = false;
        $rule->validate('value', $value, function () use (&$refused) {
            $refused = true;

            // Rules chain ->translate() on what $fail returns.
            return new class
            {
                public function translate(): void {}
            };
        });

        return $refused;
    }

    private function found(string $what, string $where, string $effect): void
    {
        $this->findings[] = [$what, $where, $effect];
    }
}
