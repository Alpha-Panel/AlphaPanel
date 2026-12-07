<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DomainDjangoApp extends Model
{
    public const SERVER_WSGI = 'wsgi';

    public const SERVER_ASGI = 'asgi';

    protected $fillable = [
        'domain_id',
        'enabled',
        'server_type',
        'python_version',
        'package_manager',
        'settings_module',
        'env',
        'allow_migrate',
        'max_requests',
        'health_path',
        'app_module',
        'workers',
        'timeout',
        'project_dir',
        'venv_dir',
        'static_url',
        'static_dir',
        'media_url',
        'media_dir',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'allow_migrate' => 'boolean',
            'max_requests' => 'integer',
            // Secrets live here; encrypted at rest (APP_KEY), JSON map of NAME => value.
            'env' => 'encrypted:array',
            'workers' => 'integer',
            'timeout' => 'integer',
        ];
    }

    public const PYTHON_SYSTEM = 'system';

    public const PYTHON_LATEST = 'latest';

    public const PM_AUTO = 'auto';

    public const PM_PIP = 'pip';

    public const PM_UV = 'uv';

    /** Env names tenants may never set (they would change how the interpreter/gunicorn loads code). */
    public const FORBIDDEN_ENV = ['PATH', 'PYTHONPATH', 'PYTHONSTARTUP', 'PYTHONHOME', 'GUNICORN_CMD_ARGS'];

    /** @return list<string> selectable Python versions, `system` first. */
    public static function pythonVersions(): array
    {
        $versions = config('panel.django_python_versions', ['3.11', '3.12', '3.13', '3.14', '3.15']);

        return [self::PYTHON_LATEST, self::PYTHON_SYSTEM, ...array_values(array_map('strval', $versions))];
    }

    public static function isForbiddenEnvName(string $name): bool
    {
        return in_array($name, self::FORBIDDEN_ENV, true) || str_starts_with($name, 'LD_');
    }

    /** `latest`: newest stable CPython satisfying requires-python, resolved when the venv is created. */
    public function isLatestPython(): bool
    {
        return $this->python_version === self::PYTHON_LATEST;
    }

    public function usesSystemPython(): bool
    {
        return ($this->python_version ?: self::PYTHON_SYSTEM) === self::PYTHON_SYSTEM;
    }

    /**
     * Environment handed to gunicorn (supervisor) and to management commands.
     * settings_module always wins over a user-supplied DJANGO_SETTINGS_MODULE.
     *
     * @return array<string, string>
     */
    public function runtimeEnv(): array
    {
        $env = ['PYTHONUNBUFFERED' => '1'];

        foreach ((array) ($this->env ?? []) as $k => $v) {
            if (is_string($k) && ! self::isForbiddenEnvName($k)) {
                $env[$k] = (string) $v;
            }
        }

        if ($this->settings_module) {
            $env['DJANGO_SETTINGS_MODULE'] = $this->settings_module;
        }

        return $env;
    }

    /** Python/uv state lives in the domain dir so image rebuilds never break venv symlinks. */
    public function pythonInstallDir(): string
    {
        return $this->domain->getBasePath().'/.python';
    }

    public function uvCacheDir(): string
    {
        return $this->domain->getBasePath().'/.cache/uv';
    }

    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    public function programName(): string
    {
        return 'django-'.str_replace('.', '-', $this->domain->fqdn);
    }

    /**
     * Per-domain directory under the shared /run/php volume. The panel creates it
     * (root) and hands it to the domain's FTP user, so gunicorn can bind as that user
     * without /run/php itself ever being tenant-writable.
     */
    public function socketDir(): string
    {
        return '/run/php/django/'.$this->domain->fqdn;
    }

    /** Unix socket path, shared between php-code-server (gunicorn) and frankenphp (Caddy). */
    public function socketPath(): string
    {
        return $this->socketDir().'/gunicorn.sock';
    }

    public function projectPath(): string
    {
        return $this->domain->getBasePath().'/'.trim($this->project_dir, '/');
    }

    public function venvPath(): string
    {
        return $this->domain->getBasePath().'/'.trim($this->venv_dir, '/');
    }

    public function staticPath(): ?string
    {
        return $this->static_dir ? $this->domain->getBasePath().'/'.trim($this->static_dir, '/') : null;
    }

    public function mediaPath(): ?string
    {
        return $this->media_dir ? $this->domain->getBasePath().'/'.trim($this->media_dir, '/') : null;
    }
}
