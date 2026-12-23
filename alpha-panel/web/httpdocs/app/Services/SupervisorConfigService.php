<?php

namespace App\Services;

use App\Enums\SupervisorType;
use App\Models\Domain;
use App\Models\DomainSupervisor;
use App\Support\TenantExec;
use Illuminate\Support\Facades\Log;

class SupervisorConfigService
{
    private const CONF_DIR = '/etc/frankenphp-supervisor';

    private const FRANKENPHP_CONTAINER = 'frankenphp';

    /**
     * Starts a program with its output appended to a log in the site's own
     * storage/logs, opened by the program's account.
     *
     * supervisord runs as root and opens a `stdout_logfile` itself, following
     * symlinks: with the log inside the tenant's tree, a link in its place made
     * root append the program's output to any file in the container, and a
     * removed storage/logs made supervisord refuse the programs of every site.
     *
     * $0 is the log, "$@" the command. Above 50 MB the log is set aside once
     * at start. No whitespace before ";" and no "#": supervisord reads those as
     * the start of a comment.
     */
    public const LOGGING_LAUNCHER = 'f=$0; if [ -L "$f" ] || ! { true >>"$f"; } 2>/dev/null; then echo "Cannot write the log $f" >&2; sleep 10; exit 1; fi; if [ "$(wc -c <"$f")" -gt 52428800 ]; then mv -f -- "$f" "$f.1"; fi; exec "$@" >>"$f" 2>&1';

    public function sync(Domain $domain): void
    {
        $supervisors = $domain->supervisors()->get();

        foreach (SupervisorType::cases() as $type) {
            $supervisor = $supervisors->firstWhere('type', $type);
            $confPath = $this->confPath($domain, $type);

            if ($supervisor && $supervisor->enabled) {
                $this->writeConf($domain, $supervisor);
            } else {
                $this->removeConf($confPath);
            }
        }

        $this->reloadSupervisord();
    }

    public function syncSingle(DomainSupervisor $supervisor): void
    {
        $supervisor->loadMissing('domain');
        $confPath = $this->confPath($supervisor->domain, $supervisor->type);

        if ($supervisor->enabled) {
            $this->writeConf($supervisor->domain, $supervisor);
        } else {
            $this->removeConf($confPath);
        }

        $this->reloadSupervisord();
    }

    /**
     * Rewrites the definition of every enabled site program (or those of one
     * domain) and applies them in one go. For a panel update that changes what
     * a definition contains, and for a renamed tenant account ($apply false:
     * the caller restarts the container itself).
     *
     * @return array{written: int, failed: array<string, string>}
     */
    public function resyncAll(?string $fqdn = null, bool $apply = true): array
    {
        $query = DomainSupervisor::query()->where('enabled', true)->with(['domain.ftpUser', 'domain.parentDomain.ftpUser']);

        if ($fqdn !== null && $fqdn !== '') {
            $query->whereHas('domain', fn ($domains) => $domains->where('fqdn', $fqdn));
        }

        $written = 0;
        $changed = false;
        $failed = [];

        foreach ($query->get() as $supervisor) {
            $domain = $supervisor->domain;

            if ($domain === null) {
                continue;
            }

            try {
                $confPath = $this->confPath($domain, $supervisor->type);

                // Written for a tenant account that is gone: nobody decided that
                // this program may run as root, and with the old name in it
                // supervisord would load no program at all.
                if (TenantExec::accountOf($domain) === null && $this->namesAnAccount($confPath)) {
                    $this->removeConf($confPath);
                    $changed = true;
                    $failed[$supervisor->confFileName()] = 'The account it ran as no longer exists; the program was stopped.';
                    Log::warning("Supervisor program {$domain->fqdn}/{$supervisor->type->value} stopped: its account no longer exists.");

                    continue;
                }

                $this->writeConf($domain, $supervisor);
                $written++;
            } catch (\Throwable $e) {
                $failed[$supervisor->confFileName()] = $e->getMessage();
                Log::error("Supervisor conf of {$domain->fqdn}/{$supervisor->type->value} not rewritten: {$e->getMessage()}");
            }
        }

        if ($apply && ($written > 0 || $changed)) {
            $this->reloadSupervisord();
        }

        return ['written' => $written, 'failed' => $failed];
    }

    private function namesAnAccount(string $confPath): bool
    {
        return is_file($confPath) && preg_match('/^\s*user\s*=\s*\S/m', (string) file_get_contents($confPath)) === 1;
    }

    public function removeAll(Domain $domain): void
    {
        foreach (SupervisorType::cases() as $type) {
            $this->removeConf($this->confPath($domain, $type));
        }

        $this->reloadSupervisord();
    }

    public function restartProcess(Domain $domain, SupervisorType $type): void
    {
        $programName = $this->programName($domain, $type);

        /** @var PortainerService $portainer */
        $portainer = app(PortainerService::class);
        $result = $portainer->execInContainer(
            self::FRANKENPHP_CONTAINER,
            ['supervisorctl', 'restart', "{$programName}:*"],
        );

        if (! $result->isSuccessful()) {
            $errorMessage = trim($result->errorOutput);
            if ($errorMessage === '') {
                $errorMessage = trim($result->output);
            }
            if ($errorMessage === '') {
                $errorMessage = 'Unknown error while restarting supervisor process.';
            }

            throw new \RuntimeException($errorMessage);
        }

        Log::info("Supervisor process restarted for {$domain->fqdn}/{$type->value}");
    }

    private function writeConf(Domain $domain, DomainSupervisor $supervisor): void
    {
        $confPath = $this->confPath($domain, $supervisor->type);
        file_put_contents($confPath, $this->buildConf($domain, $supervisor));

        Log::info("Supervisor conf written: {$confPath}");
    }

    /**
     * The supervisord program definition of one site program.
     */
    public function buildConf(Domain $domain, DomainSupervisor $supervisor): string
    {
        $type = $supervisor->type;
        $httpdocs = $domain->getBasePath().'/httpdocs';

        $programName = $this->programName($domain, $type);

        if ($type === SupervisorType::Ssr) {
            $program = ['/usr/bin/env', 'node', "{$httpdocs}/bootstrap/ssr/ssr.js"];
        } else {
            $program = ['/usr/local/bin/php', "{$httpdocs}/artisan", ...explode(' ', $type->artisanCommand())];

            if ($type === SupervisorType::Queue && $supervisor->queue_names !== null && $supervisor->queue_names !== '') {
                // Part of the program's command line: anything but plain queue
                // names could add supervisor directives or %(ENV_*)s expansions.
                if (preg_match('/\A[A-Za-z0-9_,\-]+\z/', (string) $supervisor->queue_names) !== 1) {
                    throw new \RuntimeException('Queue names may only contain letters, digits, commas, dashes and underscores.');
                }

                $program[] = '--queue='.$supervisor->queue_names;
            }

            if ($type === SupervisorType::Reverb && $supervisor->reverb_port !== null) {
                $program[] = '--host=127.0.0.1';
                $program[] = '--port='.(int) $supervisor->reverb_port;
            }
        }

        $logFile = "{$httpdocs}/storage/logs/{$type->logFile()}";
        $command = $this->commandLine(['/bin/sh', '-c', self::LOGGING_LAUNCHER, $logFile, ...$program]);
        $numProcs = $type->supportsNumProcs() ? max(1, (int) $supervisor->num_procs) : 1;

        // The program runs the site's own code, so it runs as the tenant account
        // (the parent's for a subdomain). Without one it runs as root, which the
        // controllers only allow for a panel admin.
        $ftpUsername = TenantExec::accountOf($domain);

        // No stdout_logfile: what the launcher itself prints goes to a log that
        // supervisord creates under its own, root-only name.
        $conf = <<<CONF
        [program:{$programName}]
        process_name=%(program_name)s_%(process_num)02d
        command={$command}
        autostart=true
        autorestart=true
        stopasgroup=true
        killasgroup=true
        numprocs={$numProcs}
        redirect_stderr=true
        stopwaitsecs=3600
        startsecs=0
        CONF;

        if ($ftpUsername !== null) {
            $conf .= "\nuser={$ftpUsername}";
        }

        return $conf;
    }

    /**
     * One `command=` value from separate arguments. supervisord splits it like
     * a shell would and expands %(name)s first, so every argument is quoted and
     * a literal percent sign is doubled.
     *
     * @param  list<string>  $arguments
     */
    private function commandLine(array $arguments): string
    {
        foreach ($arguments as $argument) {
            if (preg_match('/[\x00-\x1f\x7f]/', $argument) === 1) {
                throw new \RuntimeException('A supervisor command argument contains a control character.');
            }
        }

        return str_replace('%', '%%', implode(' ', array_map('escapeshellarg', $arguments)));
    }

    private function programName(Domain $domain, SupervisorType $type): string
    {
        $slug = str_replace('.', '-', $domain->fqdn);

        return $slug.'-'.$type->programSuffix();
    }

    private function removeConf(string $confPath): void
    {
        if (file_exists($confPath)) {
            unlink($confPath);
            Log::info("Supervisor conf removed: {$confPath}");
        }
    }

    private function confPath(Domain $domain, SupervisorType $type): string
    {
        return $this->confDir().'/'.$domain->fqdn.'-'.$type->value.'.conf';
    }

    /** Where the program definitions live (the frankenphp container mounts it as its conf.d). */
    protected function confDir(): string
    {
        return self::CONF_DIR;
    }

    private function reloadSupervisord(): void
    {
        try {
            /** @var PortainerService $portainer */
            $portainer = app(PortainerService::class);
            $portainer->execInContainer(self::FRANKENPHP_CONTAINER, ['supervisorctl', 'reread']);
            $portainer->execInContainer(self::FRANKENPHP_CONTAINER, ['supervisorctl', 'update']);

            Log::info('Supervisord reloaded in frankenphp container');
        } catch (\Throwable $e) {
            Log::error("Failed to reload supervisord: {$e->getMessage()}");
        }
    }
}
