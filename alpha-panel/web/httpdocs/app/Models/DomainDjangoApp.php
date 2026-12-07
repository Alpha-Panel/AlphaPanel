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
            'workers' => 'integer',
            'timeout' => 'integer',
        ];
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
