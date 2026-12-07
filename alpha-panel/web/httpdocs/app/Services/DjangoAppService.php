<?php

namespace App\Services;

use App\Models\Domain;
use App\Models\DomainDjangoApp;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * Runs Django sites as gunicorn programs inside the php-code-server container.
 *
 * gunicorn starts as root (supervisor), binds a unix socket in /run/php (shared with
 * the frankenphp container, where Caddy reverse-proxies to it) and then drops
 * privileges to the domain's FTP user, mirroring the PHP-FPM pool isolation.
 */
class DjangoAppService
{
    /** Management actions the panel may run, keyed by action name. */
    public const ACTIONS = [
        'setup_venv',
        'install_requirements',
        'collectstatic',
        'migrate',
        'check',
    ];

    public function __construct(private PortainerService $portainer) {}

    public function container(): string
    {
        return (string) config('panel.php_code_server_container', 'php-code-server');
    }

    public function confPath(DomainDjangoApp $app): string
    {
        $root = config('panel.compose_project_root');

        return "{$root}/php-code-server/supervisor.d/{$app->programName()}.conf";
    }

    public function logPath(DomainDjangoApp $app): string
    {
        return '/var/log/'.$app->programName().'.log';
    }

    public function tailLog(DomainDjangoApp $app, int $lines = 200): string
    {
        $app->loadMissing('domain');
        $result = $this->portainer->execInContainer(
            $this->container(),
            ['sh', '-c', 'tail -n '.(int) $lines.' '.escapeshellarg($this->logPath($app)).' 2>&1'],
            15,
        );

        return trim($result->output);
    }

    public function sync(DomainDjangoApp $app): void
    {
        $app->loadMissing('domain.ftpUser');

        if ($app->enabled) {
            $this->writeConf($app);
        } else {
            $this->removeConf($app);
        }

        $this->reloadSupervisord();
    }

    public function remove(DomainDjangoApp $app): void
    {
        $app->loadMissing('domain');
        $this->removeConf($app);
        $this->reloadSupervisord();
    }

    public function restart(DomainDjangoApp $app): void
    {
        $app->loadMissing('domain');
        $result = $this->portainer->execInContainer($this->container(), ['supervisorctl', 'restart', $app->programName()]);

        if (! $result->isSuccessful()) {
            $error = trim($result->errorOutput) ?: trim($result->output) ?: 'Unknown error while restarting Django process.';

            throw new \RuntimeException($error);
        }
    }

    /** @return string RUNNING|STOPPED|FATAL|STARTING|UNKNOWN|CONF_MISSING */
    public function status(DomainDjangoApp $app): string
    {
        $app->loadMissing('domain');

        if (! File::exists($this->confPath($app))) {
            return 'CONF_MISSING';
        }

        try {
            $result = $this->portainer->execInContainer($this->container(), ['supervisorctl', 'status', $app->programName()], 15);
            if (preg_match('/^'.preg_quote($app->programName(), '/').'\s+(\w+)/', trim($result->output), $m)) {
                return strtoupper($m[1]);
            }
        } catch (\Throwable $e) {
            Log::warning("Django status check failed for {$app->domain->fqdn}: {$e->getMessage()}");
        }

        return 'UNKNOWN';
    }

    /**
     * Build the supervisor program definition.
     */
    public function buildConf(DomainDjangoApp $app): string
    {
        $domain = $app->domain;
        $username = $domain->ftpUser?->username;

        if ($username === null) {
            throw new \RuntimeException('Domain has no FTP user; Django needs one for process isolation.');
        }

        $socket = $app->socketPath();
        $project = $app->projectPath();
        $venv = $app->venvPath();
        // Log lives outside the tenant's tree: supervisord writes it as root, so a
        // user-controlled path could be symlinked onto an arbitrary file.
        $logFile = $this->logPath($app);

        $args = [
            "{$venv}/bin/gunicorn",
            $app->app_module,
            '--chdir', $project,
            '--bind', "unix:{$socket}",
            '--workers', (string) $app->workers,
            '--timeout', (string) $app->timeout,
            '--user', $username,
            '--group', $username,
            '--umask', '007',
            '--access-logfile', '-',
            '--error-logfile', '-',
        ];

        if ($app->server_type === DomainDjangoApp::SERVER_ASGI) {
            array_push($args, '--worker-class', 'uvicorn.workers.UvicornWorker');
        }

        $command = implode(' ', array_map('escapeshellarg', $args));

        return <<<CONF
        [program:{$app->programName()}]
        command={$command}
        directory={$project}
        autostart=true
        autorestart=true
        stopasgroup=true
        killasgroup=true
        startsecs=3
        stopwaitsecs=30
        redirect_stderr=true
        stdout_logfile={$logFile}
        stdout_logfile_maxbytes=20MB
        stdout_logfile_backups=3
        CONF;
    }

    /**
     * Shell script for a management action, run inside php-code-server as the FTP user.
     */
    public function actionScript(DomainDjangoApp $app, string $action): string
    {
        $project = escapeshellarg($app->projectPath());
        $venv = escapeshellarg($app->venvPath());
        $py = escapeshellarg($app->venvPath().'/bin/python');

        return match ($action) {
            'setup_venv' => "set -e; python3 -m venv {$venv}; {$py} -m pip install --upgrade pip gunicorn"
                .($app->server_type === DomainDjangoApp::SERVER_ASGI ? " 'uvicorn[standard]'" : ''),
            'install_requirements' => "set -e; cd {$project}; {$py} -m pip install -r requirements.txt",
            'collectstatic' => "set -e; cd {$project}; {$py} manage.py collectstatic --noinput",
            'migrate' => "set -e; cd {$project}; {$py} manage.py migrate --noinput",
            'check' => "set -e; cd {$project}; {$py} manage.py check",
            default => throw new \InvalidArgumentException("Unknown Django action: {$action}"),
        };
    }

    private function writeConf(DomainDjangoApp $app): void
    {
        $conf = $this->buildConf($app);
        $path = $this->confPath($app);

        File::put($path, $conf."\n");
        Log::info("Django supervisor conf written: {$path}");
    }

    private function removeConf(DomainDjangoApp $app): void
    {
        $path = $this->confPath($app);

        if (File::exists($path)) {
            File::delete($path);
            Log::info("Django supervisor conf removed: {$path}");
        }
    }

    private function reloadSupervisord(): void
    {
        try {
            $this->portainer->execInContainer($this->container(), ['supervisorctl', 'reread']);
            $this->portainer->execInContainer($this->container(), ['supervisorctl', 'update']);
        } catch (\Throwable $e) {
            Log::error("Failed to reload supervisord in php-code-server: {$e->getMessage()}");

            throw $e;
        }
    }
}
