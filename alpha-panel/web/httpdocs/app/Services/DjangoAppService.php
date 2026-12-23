<?php

namespace App\Services;

use App\Models\Domain;
use App\Models\DomainDjangoApp;
use App\Rules\SupervisorEnvValue;
use App\Support\SystemAccount;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * Runs Django sites as gunicorn programs inside the php-code-server container.
 *
 * SECURITY: the whole gunicorn process tree (master included) is started by supervisor
 * directly as the domain's FTP user (`user=`), never as root. The master loads code the
 * tenant controls (venv python/gunicorn, sitecustomize, .pth, ./gunicorn.conf.py, the app
 * module), so running it as root would be tenant -> root code execution. Additionally
 * gunicorn is always given `-c /etc/alphapanel/gunicorn.conf.py` (root-owned, baked into
 * the image) so the cwd gunicorn.conf.py is never auto-loaded. The socket lives in a per-domain dir under /run/php (shared with
 * frankenphp, where Caddy reverse-proxies to it) created by the panel as root and
 * chowned to the FTP user.
 */
class DjangoAppService
{
    /** Management actions the panel may run, keyed by action name. */
    public const ACTIONS = [
        'deploy',
        'setup_venv',
        'install_deps',
        'collectstatic',
        'check',
        'migrate_plan',
        'migrate',
    ];

    /** Panel-owned, empty gunicorn config baked into the php-code-server image (root:root 0644). */
    public const GUNICORN_CONF = '/etc/alphapanel/gunicorn.conf.py';


    /**
     * Python snippet (run with the image's python3) that prints the newest stable CPython
     * major.minor uv can download which satisfies the project's `requires-python`
     * (pyproject.toml), e.g. "3.15". Prerelease and free-threaded builds are ignored.
     */
    private const LATEST_PYTHON_RESOLVER = <<<'PY'
import json, os, re, subprocess, sys

def vt(v):
    return tuple(int(x) for x in re.findall(r"\d+", v)[:3])

def ok(cand, spec):
    c = vt(cand)
    for part in [p.strip() for p in spec.split(",") if p.strip()]:
        m = re.match(r"(>=|<=|==|!=|~=|>|<)\s*([0-9][0-9.]*)(\.\*)?$", part)
        if not m:
            continue
        op, ver, wild = m.group(1), m.group(2), m.group(3)
        n = len(vt(ver))
        t = vt(ver)
        cc = c[:n] if wild or op in ("==", "!=") else c
        if op == ">=" and not c >= t + (0,) * (3 - len(t)): return False
        if op == ">" and not c > t + (0,) * (3 - len(t)): return False
        if op == "<=" and not c[:len(t)] <= t: return False
        if op == "<" and not c[:len(t)] < t: return False
        if op == "==" and not cc == t: return False
        if op == "!=" and cc == t: return False
        if op == "~=" and not (c >= t + (0,) * (3 - len(t)) and c[:len(t) - 1] == t[:-1]): return False
    return True

spec = ""
try:
    import tomllib
    with open("pyproject.toml", "rb") as fh:
        spec = tomllib.load(fh).get("project", {}).get("requires-python", "") or ""
except Exception:
    pass

out = subprocess.run([sys.argv[1], "python", "list", "--only-downloads", "--output-format", "json"],
                     capture_output=True, text=True, check=True).stdout
best = None
for e in json.loads(out[out.index("["):]):
    v = e.get("version", "")
    if e.get("implementation") != "cpython" or e.get("variant") != "default":
        continue
    if not re.fullmatch(r"\d+\.\d+\.\d+", v) or not ok(v, spec):
        continue
    if best is None or vt(v) > vt(best):
        best = v
if best is None:
    sys.stderr.write("No stable CPython satisfies requires-python '%s'.\n" % spec)
    sys.exit(1)
print("%d.%d" % vt(best)[:2])
PY;

    /** Where the php-code-server Dockerfile installs uv (tar --strip-components=1 into /usr/local/bin). */
    public const UV_BIN = '/usr/local/bin/uv';

    private const TIMEOUT_LONG = 900;

    private const TIMEOUT_SHORT = 600;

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

    /** Legacy per-app gunicorn config written by an earlier revision; only ever deleted now. */
    private function legacyGunicornConfPath(DomainDjangoApp $app): string
    {
        $root = config('panel.compose_project_root');

        return "{$root}/php-code-server/supervisor.d/{$app->programName()}.gunicorn.py";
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
            $this->prepareSocketDir($app);
            $this->writeConf($app);
        } else {
            $this->removeConf($app);
        }

        $this->reloadSupervisord();
    }

    /**
     * Rewrite the program definition after the tenant account was renamed.
     *
     * The account does not exist under its new name until the container has
     * restarted, so nothing can be asked of the venv here: what the last probe
     * found (autostart, the ASGI worker class) is taken from the current file.
     * With the old name left in it, supervisord, the main process of the
     * container, would not start at all.
     */
    public function rewriteForRenamedAccount(DomainDjangoApp $app): void
    {
        $app->loadMissing('domain.ftpUser');

        $path = $this->confPath($app);

        foreach ([$path, $path.'.disabled'] as $current) {
            if (! File::exists($current)) {
                continue;
            }

            $text = (string) File::get($current);
            $ready = preg_match('/^\s*autostart=false\s*$/m', $text) !== 1;
            $worker = preg_match("/'--worker-class' '([A-Za-z0-9_.]+)'/", $text, $match) === 1 ? $match[1] : 'uvicorn_worker.UvicornWorker';

            File::put($path, $this->buildConf($app, $ready, $worker)."\n");
            @chmod($path, 0600);
            File::delete($path.'.disabled');

            Log::info("Django supervisor conf rewritten for the renamed account: {$path}");

            return;
        }
    }

    /** Re-generate conf for an existing app and drop leftovers of older layouts (socket path moves). */
    public function resync(DomainDjangoApp $app): void
    {
        $app->loadMissing('domain.ftpUser');
        $this->sync($app);

        try {
            $this->portainer->execInContainer(
                $this->container(),
                ['rm', '-f', '/run/php/'.$app->domain->fqdn.'-django.sock'],
                15,
            );
        } catch (\Throwable $e) {
            Log::warning("Legacy Django socket cleanup failed for {$app->domain->fqdn}: {$e->getMessage()}");
        }
    }

    public function remove(DomainDjangoApp $app): void
    {
        $app->loadMissing('domain');
        $this->removeConf($app);
        $this->reloadSupervisord();
        $this->removeSocketDir($app);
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

    /** @return string RUNNING|STOPPED|FATAL|STARTING|UNKNOWN|CONF_MISSING|VENV_MISSING */
    public function status(DomainDjangoApp $app): string
    {
        $app->loadMissing('domain.ftpUser');

        if (! File::exists($this->confPath($app))) {
            return 'CONF_MISSING';
        }

        try {
            if (! $this->venvInfo($app)['ready']) {
                return 'VENV_MISSING';
            }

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
     * What the venv looks like right now. Runs as the FTP user: the venv is tenant code.
     *
     * @return array{ready: bool, python: ?string, gunicorn: ?string}
     */
    public function venvInfo(DomainDjangoApp $app): array
    {
        $username = $app->domain->ftpUser?->username;
        $none = ['ready' => false, 'python' => null, 'gunicorn' => null];
        if ($username === null) {
            return $none;
        }

        $venv = escapeshellarg($app->venvPath());
        $script = "V={$venv}; [ -x \"\$V/bin/gunicorn\" ] || exit 3; "
            .'"$V/bin/python" -c \'import sys;print("%d.%d.%d"%sys.version_info[:3])\' 2>/dev/null; '
            .'"$V/bin/python" -c \'import gunicorn;print(gunicorn.__version__)\' 2>/dev/null';

        $result = $this->portainer->execInContainer($this->container(), ['sh', '-c', $script], 20, $username);
        if (! $result->isSuccessful()) {
            return $none;
        }

        $lines = preg_split('/\R/', trim($result->output)) ?: [];

        return ['ready' => true, 'python' => $lines[0] ?? null, 'gunicorn' => $lines[1] ?? null];
    }

    /** HTTP status of health_path, requested over the unix socket exactly like Caddy would. */
    public function healthCode(DomainDjangoApp $app): ?int
    {
        if (! $app->health_path) {
            return null;
        }

        $app->loadMissing('domain');
        $url = 'http://localhost'.$app->health_path;
        $result = $this->portainer->execInContainer($this->container(), [
            'curl', '-s', '-o', '/dev/null', '-m', '8', '-w', '%{http_code}',
            '--unix-socket', $app->socketPath(),
            '-H', 'Host: '.$app->domain->fqdn,
            '-H', 'X-Forwarded-Proto: https',
            $url,
        ], 15);

        $code = (int) trim($result->output);

        return $code > 0 ? $code : null;
    }

    /**
     * Build the supervisor program definition.
     *
     * @param  bool  $venvReady  false → written with autostart=false (no FATAL spawn loop before the first deploy)
     * @param  string  $asgiWorker  uvicorn_worker.UvicornWorker, or the deprecated uvicorn.workers.UvicornWorker
     */
    public function buildConf(
        DomainDjangoApp $app,
        bool $venvReady = true,
        string $asgiWorker = 'uvicorn_worker.UvicornWorker',
    ): string {
        $domain = $app->domain;
        $username = $domain->ftpUser?->username;

        if ($username === null) {
            throw new \RuntimeException('Domain has no FTP user; Django needs one for process isolation.');
        }

        if (SystemAccount::isPrivilegedOrAmbiguous($username)) {
            throw new \RuntimeException('The FTP username of this domain is a system account name; Django needs a tenant account.');
        }

        $socket = $app->socketPath();
        $project = $app->projectPath();
        $venv = $app->venvPath();
        // Log lives outside the tenant's tree: supervisord writes it as root, so a
        // user-controlled path could be symlinked onto an arbitrary file.
        $logFile = $this->logPath($app);
        $home = $domain->getBasePath();

        $args = [
            "{$venv}/bin/gunicorn",
            // Root-owned config baked into the image: stops gunicorn auto-loading ./gunicorn.conf.py.
            '-c', self::GUNICORN_CONF,
            $app->app_module,
            '--chdir', $project,
            '--bind', "unix:{$socket}",
            '--workers', (string) $app->workers,
            '--timeout', (string) $app->timeout,
            '--umask', '007',
            '--access-logfile', '-',
            '--error-logfile', '-',
        ];

        if ($app->max_requests) {
            array_push($args, '--max-requests', (string) $app->max_requests, '--max-requests-jitter', (string) max(1, intdiv($app->max_requests, 10)));
        }

        if ($app->server_type === DomainDjangoApp::SERVER_ASGI) {
            array_push($args, '--worker-class', $asgiWorker);
        }

        $command = implode(' ', array_map('escapeshellarg', $args));
        $autostart = $venvReady ? 'true' : 'false';

        $pairs = [];

        foreach (['HOME' => $home, 'USER' => $username, 'LOGNAME' => $username] + $app->runtimeEnv() as $name => $value) {
            $quoted = SupervisorEnvValue::quote($value);

            // Only a value saved before such values were refused. Left out, the
            // app misses one variable; written, no program of any site would load.
            if ($quoted === null) {
                Log::warning("Django environment variable {$name} of {$domain->fqdn} cannot be written to supervisord and was left out.");

                continue;
            }

            $pairs[] = $name.'='.$quoted;
        }

        $environment = implode(',', $pairs);

        return <<<CONF
        [program:{$app->programName()}]
        command={$command}
        directory={$project}
        user={$username}
        umask=007
        environment={$environment}
        autostart={$autostart}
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

    /** Variables exported in front of every management script (always escapeshellarg'd). */
    private function exportBlock(DomainDjangoApp $app): string
    {
        $vars = [
            'UV_PYTHON_INSTALL_DIR' => $app->pythonInstallDir(),
            'UV_CACHE_DIR' => $app->uvCacheDir(),
            'UV_PYTHON_DOWNLOADS' => 'automatic',
            'UV_LINK_MODE' => 'copy',
            'HOME' => $app->domain->getBasePath(),
        ] + $app->runtimeEnv();

        $lines = [];
        foreach ($vars as $k => $v) {
            $lines[] = 'export '.$k.'='.escapeshellarg($v);
        }

        return implode("\n", $lines);
    }

    /** Management steps print the effective settings module so wrong-settings problems are visible in the log. */
    private function settingsEcho(): string
    {
        return 'echo "DJANGO_SETTINGS_MODULE=${DJANGO_SETTINGS_MODULE:-<unset: manage.py default>}"'."\n";
    }

    private function scriptPrefix(DomainDjangoApp $app): string
    {
        $uv = escapeshellarg(self::UV_BIN);

        return "set -e\nUV={$uv}\n"
            .'need_uv() { if [ ! -x "$UV" ]; then echo "uv is not installed in php-code-server ('.self::UV_BIN.' missing) - rebuild the image: docker compose build php-code-server && docker compose up -d php-code-server" >&2; exit 1; fi; }'."\n"
            .$this->exportBlock($app)."\ncd ".escapeshellarg($app->projectPath())."\n";
    }

    /** Packages gunicorn needs on top of the project's own dependencies. */
    private function serverPackages(DomainDjangoApp $app): string
    {
        return 'gunicorn'.($app->server_type === DomainDjangoApp::SERVER_ASGI ? " 'uvicorn[standard]' uvicorn-worker" : '');
    }

    /**
     * Shell script for a management action, run inside php-code-server as the FTP user.
     * `deploy` is orchestrated by deploy() and has no single script.
     */
    public function actionScript(DomainDjangoApp $app, string $action): string
    {
        $app->loadMissing('domain');
        $venv = escapeshellarg($app->venvPath());
        $py = escapeshellarg($app->venvPath().'/bin/python');
        $project = escapeshellarg($app->projectPath());
        $pkgs = $this->serverPackages($app);
        $prefix = $this->scriptPrefix($app);

        switch ($action) {
            case 'setup_venv':
                // --clear wipes the target directory: never aim it at anything that is not a venv.
                $guard = "V={$venv}; if [ -e \"\$V\" ] && [ -n \"\$(ls -A \"\$V\" 2>/dev/null)\" ] && [ ! -f \"\$V/pyvenv.cfg\" ]; then "
                    .'echo "Refusing to recreate $V: it exists and is not a virtualenv." >&2; exit 1; fi';

                if ($app->usesSystemPython()) {
                    return $prefix.$guard."\n"
                        ."python3 -m venv --clear {$venv}\n"
                        ."{$py} -m pip install --upgrade pip {$pkgs}\n";
                }

                if ($app->isLatestPython()) {
                    // Resolved once, at setup time (downloads allowed). install_deps never changes the interpreter.
                    $resolve = "need_uv\n"
                        ."LATEST_PY=\$(python3 - \"\$UV\" <<'PYEOF'\n".self::LATEST_PYTHON_RESOLVER."\nPYEOF\n)\n"
                        .'echo "==> newest stable Python satisfying requires-python: $LATEST_PY"'."\n";

                    return $prefix.$guard."\n".$resolve
                        .'"$UV" venv --clear --seed --python "$LATEST_PY" '."{$venv}\n"
                        .'"$UV" pip install --python '."{$py} {$pkgs}\n";
                }

                $ver = escapeshellarg((string) $app->python_version);

                return $prefix.$guard."\n"
                    ."need_uv\n"
                    .'"$UV" venv --clear --seed --python '."{$ver} {$venv}\n"
                    .'"$UV" pip install --python '."{$py} {$pkgs}\n";

            case 'install_deps':
                return $prefix.$this->installDepsScript($app, $venv, $py, $project, $pkgs);

            case 'collectstatic':
                return $prefix.$this->settingsEcho()."{$py} manage.py collectstatic --noinput\n";

            case 'check':
                return $prefix.$this->settingsEcho()."{$py} manage.py check --deploy\n";

            case 'migrate_plan':
                return $prefix.$this->settingsEcho()."{$py} manage.py migrate --plan\n";

            case 'migrate':
                if (! $app->allow_migrate) {
                    throw new \RuntimeException('Running migrations from the panel is disabled for this domain.');
                }

                return $prefix.$this->settingsEcho()."{$py} manage.py migrate --noinput\n";

            default:
                throw new \InvalidArgumentException("Unknown Django action: {$action}");
        }
    }

    private function installDepsScript(DomainDjangoApp $app, string $venv, string $py, string $project, string $pkgs): string
    {
        // package_manager: uv → always uv; pip → always pip; auto → uv when a uv.lock exists or a
        // uv-managed Python was selected, otherwise the classic pip behaviour.
        $useUv = match ($app->package_manager) {
            DomainDjangoApp::PM_UV => 'USE_UV=1',
            DomainDjangoApp::PM_PIP => 'USE_UV=0',
            default => $app->usesSystemPython()
                ? 'USE_UV=0; if [ -f uv.lock ]; then USE_UV=1; fi'
                : 'USE_UV=1',
        };

        return <<<SH
        {$useUv}
        if [ "\$USE_UV" = 1 ]; then need_uv; fi
        PY={$py}
        if [ ! -x "\$PY" ]; then echo "Virtualenv is missing: run 'Create virtualenv' (or Deploy) first." >&2; exit 1; fi
        export VIRTUAL_ENV={$venv}
        if [ "\$USE_UV" = 1 ] && [ -f uv.lock ]; then
          echo "==> uv sync --frozen --no-dev --inexact --python \$PY (uv.lock)"
          UV_PROJECT_ENVIRONMENT={$venv} UV_PYTHON_DOWNLOADS=never "\$UV" sync --frozen --no-dev --inexact --python "\$PY"
        elif [ -f requirements.txt ]; then
          echo "==> installing requirements.txt"
          if [ "\$USE_UV" = 1 ]; then "\$UV" pip install --python "\$PY" -r requirements.txt; else "\$PY" -m pip install -r requirements.txt; fi
        elif [ -f pyproject.toml ]; then
          echo "==> installing pyproject.toml"
          if [ "\$USE_UV" = 1 ]; then "\$UV" pip install --python "\$PY" .; else "\$PY" -m pip install .; fi
        else
          echo "No uv.lock, requirements.txt or pyproject.toml found in the project directory - nothing to install." >&2
          exit 1
        fi
        NEED=0
        [ -x {$venv}/bin/gunicorn ] || NEED=1
        if [ "{$this->asgiFlag($app)}" = 1 ] && ! "\$PY" -c 'import uvicorn_worker' 2>/dev/null; then NEED=1; fi
        if [ "\$NEED" = 1 ]; then
          echo "==> ensuring server packages"
          if [ "\$USE_UV" = 1 ]; then "\$UV" pip install --python "\$PY" {$pkgs}; else "\$PY" -m pip install {$pkgs}; fi
        fi

        SH;
    }

    private function asgiFlag(DomainDjangoApp $app): string
    {
        return $app->server_type === DomainDjangoApp::SERVER_ASGI ? '1' : '0';
    }

    /**
     * Run one action as the FTP user.
     *
     * @return array{success: bool, output: string}
     */
    public function runAction(DomainDjangoApp $app, string $action): array
    {
        $app->loadMissing('domain.ftpUser');
        $username = $app->domain->ftpUser?->username;
        if ($username === null) {
            throw new \RuntimeException('Domain has no FTP user.');
        }

        $timeout = in_array($action, ['setup_venv', 'install_deps'], true) ? self::TIMEOUT_LONG : self::TIMEOUT_SHORT;

        return $this->exec($this->actionScript($app, $action), $timeout, $username);
    }

    /** @return array{success: bool, output: string} */
    private function exec(string $script, int $timeout, string $username): array
    {
        $result = $this->portainer->execInContainer($this->container(), ['sh', '-lc', $script], $timeout, $username);

        $output = trim($result->output);
        if (trim($result->errorOutput) !== '') {
            $output .= "\n--- STDERR ---\n".trim($result->errorOutput);
        }

        return ['success' => $result->isSuccessful(), 'output' => trim($output)];
    }

    /**
     * One-button deploy: (re)create venv when missing or on the wrong Python, install deps,
     * collectstatic, check --deploy, optionally migrate, then (re)write the conf and restart.
     *
     * @return array{success: bool, output: string}
     */
    public function deploy(DomainDjangoApp $app, bool $migrate = false): array
    {
        $app->loadMissing('domain.ftpUser');
        $username = $app->domain->ftpUser?->username;
        if ($username === null) {
            throw new \RuntimeException('Domain has no FTP user.');
        }

        $log = [];
        $run = function (string $label, string $action) use ($app, &$log): bool {
            $log[] = "##### {$label}";
            $r = $this->runAction($app, $action);
            $log[] = $r['output'] === '' ? '(no output)' : $r['output'];
            if (! $r['success']) {
                $log[] = "##### {$label} FAILED - deploy stopped.";
            }

            return $r['success'];
        };

        $info = $this->venvInfo($app);
        $needsVenv = ! $info['ready'];
        if (! $needsVenv && ! $app->usesSystemPython() && ! $app->isLatestPython()) {
            $have = implode('.', array_slice(explode('.', (string) $info['python']), 0, 2));
            $needsVenv = $have !== (string) $app->python_version;
            if ($needsVenv) {
                $log[] = "##### Python {$have} in venv, {$app->python_version} requested: recreating virtualenv";
            }
        }

        $steps = [];
        if ($needsVenv) {
            $steps[] = ['Create virtualenv', 'setup_venv'];
        }
        $steps[] = ['Install dependencies', 'install_deps'];
        $steps[] = ['collectstatic', 'collectstatic'];
        $steps[] = ['check --deploy', 'check'];
        if ($migrate && $app->allow_migrate) {
            $steps[] = ['migrate', 'migrate'];
        }

        foreach ($steps as [$label, $action]) {
            if (! $run($label, $action)) {
                return ['success' => false, 'output' => implode("\n", $log)];
            }

            // The venv must still be on the requested interpreter after dependencies were installed.
            if ($action === 'install_deps' && ! $app->usesSystemPython() && ! $app->isLatestPython()) {
                $after = $this->venvInfo($app);
                $have = implode('.', array_slice(explode('.', (string) $after['python']), 0, 2));
                if ($have !== (string) $app->python_version) {
                    $log[] = "##### Virtualenv is on Python {$have}, but {$app->python_version} was requested - deploy stopped.";

                    return ['success' => false, 'output' => implode("\n", $log)];
                }
                $log[] = "Virtualenv Python: {$after['python']}";
            }
        }

        $log[] = '##### Writing supervisor config and restarting';
        $this->sync($app);
        $this->restart($app);
        $log[] = 'Done.';

        return ['success' => true, 'output' => implode("\n", $log)];
    }

    /**
     * Content written next to the program conf is secrets-bearing (env), so it is 0600.
     * supervisord reads it as root inside the container.
     */
    private function writeConf(DomainDjangoApp $app): void
    {
        $info = $this->venvInfo($app);
        $asgiWorker = 'uvicorn_worker.UvicornWorker';

        if ($app->server_type === DomainDjangoApp::SERVER_ASGI && $info['ready']) {
            $username = $app->domain->ftpUser->username;
            $probe = $this->portainer->execInContainer(
                $this->container(),
                ['sh', '-c', escapeshellarg($app->venvPath().'/bin/python').' -c "import uvicorn_worker" 2>/dev/null'],
                15,
                $username,
            );
            if (! $probe->isSuccessful()) {
                $asgiWorker = 'uvicorn.workers.UvicornWorker';
            }
        }

        $conf = $this->buildConf($app, $info['ready'], $asgiWorker);
        $path = $this->confPath($app);

        File::put($path, $conf."\n");
        @chmod($path, 0600);
        // Written again, so no longer set aside by the container's entrypoint.
        if (File::exists($path.'.disabled')) {
            File::delete($path.'.disabled');
        }

        $legacy = $this->legacyGunicornConfPath($app);
        if (File::exists($legacy)) {
            File::delete($legacy);
        }

        Log::info("Django supervisor conf written: {$path}".($info['ready'] ? '' : ' (venv missing, autostart=false)'));
    }

    private function removeConf(DomainDjangoApp $app): void
    {
        $path = $this->confPath($app);

        if (File::exists($path)) {
            File::delete($path);
            Log::info("Django supervisor conf removed: {$path}");
        }

        if (File::exists($path.'.disabled')) {
            File::delete($path.'.disabled');
        }

        $legacy = $this->legacyGunicornConfPath($app);
        if (File::exists($legacy)) {
            File::delete($legacy);
        }
    }

    /**
     * Create /run/php/django/<fqdn> as root inside php-code-server, owned by the FTP user.
     * /run/php/django itself stays root:root 0755 so tenants cannot touch each other's sockets.
     */
    private function prepareSocketDir(DomainDjangoApp $app): void
    {
        $username = $app->domain->ftpUser?->username;
        if ($username === null) {
            throw new \RuntimeException('Domain has no FTP user; Django needs one for process isolation.');
        }

        $dir = $app->socketDir();
        $script = 'set -e; install -d -m 0755 -o root -g root /run/php/django; '
            .'install -d -m 0750 -o '.escapeshellarg($username).' -g '.escapeshellarg($username).' '.escapeshellarg($dir);

        $result = $this->portainer->execInContainer($this->container(), ['sh', '-c', $script], 15);
        if (! $result->isSuccessful()) {
            throw new \RuntimeException('Failed to prepare Django socket directory: '.(trim($result->errorOutput) ?: trim($result->output)));
        }
    }

    private function removeSocketDir(DomainDjangoApp $app): void
    {
        try {
            $this->portainer->execInContainer($this->container(), ['rm', '-rf', $app->socketDir()], 15);
        } catch (\Throwable $e) {
            Log::warning("Django socket dir cleanup failed: {$e->getMessage()}");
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
