<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateDjangoAppRequest;
use App\Models\AuditLog;
use App\Models\Domain;
use App\Models\DomainDjangoApp;
use App\Services\DjangoAppService;
use App\Services\DomainConfigService;
use App\Services\ReloadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

class DomainDjangoController extends Controller
{
    private const MAX_OUTPUT_LENGTH = 50000;

    public function index(Request $request, Domain $domain): Response
    {
        $this->authorize('viewSupervisor', $domain);

        $app = $domain->djangoApp ?? new DomainDjangoApp($this->defaults());
        $app->setRelation('domain', $domain);

        // Env values are secrets: only users who may manage the supervisor get them back.
        $canManage = $request->user()?->can('manageSupervisor', $domain) ?? false;
        $env = [];
        foreach ((array) ($app->env ?? []) as $k => $v) {
            $env[] = ['key' => $k, 'value' => $canManage ? (string) $v : ''];
        }

        return Inertia::render('Domains/Django', [
            'domain' => ['id' => $domain->id, 'fqdn' => $domain->fqdn],
            'app' => [
                'enabled' => (bool) $app->enabled,
                'server_type' => $app->server_type,
                'python_version' => $app->python_version ?: DomainDjangoApp::PYTHON_SYSTEM,
                'package_manager' => $app->package_manager ?: DomainDjangoApp::PM_AUTO,
                'settings_module' => $app->settings_module,
                'env' => $env,
                'allow_migrate' => (bool) ($app->allow_migrate ?? true),
                'max_requests' => $app->max_requests,
                'health_path' => $app->health_path,
                'app_module' => $app->app_module,
                'workers' => $app->workers,
                'timeout' => $app->timeout,
                'project_dir' => $app->project_dir,
                'venv_dir' => $app->venv_dir,
                'static_url' => $app->static_url,
                'static_dir' => $app->static_dir,
                'media_url' => $app->media_url,
                'media_dir' => $app->media_dir,
            ],
            'configured' => $app->exists,
            'python_versions' => DomainDjangoApp::pythonVersions(),
            'has_ftp_user' => $domain->ftpUser !== null,
            'can_manage' => $canManage,
            'actions' => DjangoAppService::ACTIONS,
        ]);
    }

    /** Runtime state is fetched separately: it needs a few container execs, the page itself must stay fast. */
    public function status(Domain $domain, DjangoAppService $service): JsonResponse
    {
        $this->authorize('viewSupervisor', $domain);

        $app = $domain->djangoApp;
        if ($app === null) {
            return response()->json(['status' => 'NOT_CONFIGURED', 'python' => null, 'gunicorn' => null, 'health' => null]);
        }
        $app->setRelation('domain', $domain);

        try {
            $status = $service->status($app);
            $venv = $status === 'CONF_MISSING' ? ['python' => null, 'gunicorn' => null] : $service->venvInfo($app);
            $health = $status === 'RUNNING' ? $service->healthCode($app) : null;
        } catch (\Throwable $e) {
            Log::warning("Django status failed for {$domain->fqdn}: {$e->getMessage()}");
            $status = 'UNKNOWN';
            $venv = ['python' => null, 'gunicorn' => null];
            $health = null;
        }

        return response()->json([
            'status' => $status,
            'python' => $venv['python'] ?? null,
            'gunicorn' => $venv['gunicorn'] ?? null,
            'health' => $health,
        ]);
    }

    public function update(UpdateDjangoAppRequest $request, Domain $domain, DjangoAppService $service): JsonResponse
    {
        $this->authorize('manageSupervisor', $domain);

        $data = $request->validatedForStorage();
        $domain->loadMissing('ftpUser');

        if ($data['enabled'] && $domain->ftpUser === null) {
            return response()->json([
                'status' => 'error',
                'message' => __('This domain has no FTP user, which is required to run Django as an isolated user.'),
            ], 422);
        }

        $app = $domain->djangoApp()->updateOrCreate(['domain_id' => $domain->id], $data);
        $app->setRelation('domain', $domain);

        try {
            $service->sync($app);

            // Caddy must know about the socket / static roots before traffic arrives.
            app(DomainConfigService::class)->regenerateCaddyConfig($domain->refresh());
            app(ReloadService::class)->reloadCaddy();
        } catch (\Throwable $e) {
            Log::error("Django sync failed for {$domain->fqdn}: {$e->getMessage()}");

            return response()->json([
                'status' => 'error',
                'message' => __('Failed to update Django configuration: :error', ['error' => $e->getMessage()]),
            ], 500);
        }

        $this->audit($request, $domain, 'django_updated', 'Django app configuration updated.');

        return response()->json([
            'status' => 'success',
            'message' => __('Django configuration saved.'),
            'process_status' => $service->status($app),
        ]);
    }

    public function restart(Request $request, Domain $domain, DjangoAppService $service): JsonResponse
    {
        $this->authorize('manageSupervisor', $domain);

        $app = $domain->djangoApp;
        if ($app === null || ! $app->enabled) {
            return response()->json(['status' => 'error', 'message' => __('Django is not enabled for this domain.')], 422);
        }

        try {
            $service->restart($app);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('Failed to restart Django process: :error', ['error' => $e->getMessage()]),
            ], 500);
        }

        $this->audit($request, $domain, 'django_restarted', 'Django process restarted.');

        return response()->json(['status' => 'success', 'message' => __('Django process restarted.')]);
    }

    public function logs(Domain $domain, DjangoAppService $service): JsonResponse
    {
        $this->authorize('viewSupervisor', $domain);

        $app = $domain->djangoApp;
        if ($app === null) {
            return response()->json(['status' => 'success', 'output' => '']);
        }

        return response()->json(['status' => 'success', 'output' => $service->tailLog($app)]);
    }

    public function runAction(Request $request, Domain $domain, DjangoAppService $service): JsonResponse
    {
        $this->authorize('manageSupervisor', $domain);

        $validated = $request->validate([
            'action' => ['required', 'string', 'in:'.implode(',', DjangoAppService::ACTIONS)],
            'migrate' => ['sometimes', 'boolean'],
        ]);
        $action = $validated['action'];

        $app = $domain->djangoApp;
        $domain->loadMissing('ftpUser');

        if ($app === null || $domain->ftpUser === null) {
            return response()->json(['status' => 'error', 'message' => __('Save the Django configuration first.')], 422);
        }

        $app->setRelation('domain', $domain);

        $migrates = $action === 'migrate' || ($action === 'deploy' && ! empty($validated['migrate']));
        if ($migrates && ! $app->allow_migrate) {
            return response()->json([
                'status' => 'error',
                'message' => __('Running migrations from the panel is disabled for this domain.'),
                'output' => '',
            ], 422);
        }

        // deploy can take several minutes (Python download + dependency install).
        @set_time_limit(1800);

        try {
            $result = $action === 'deploy'
                ? $service->deploy($app, ! empty($validated['migrate']))
                : $service->runAction($app, $action);

            $output = $result['output'];
            if (strlen($output) > self::MAX_OUTPUT_LENGTH) {
                $output = '... (truncated)'."\n".substr($output, -self::MAX_OUTPUT_LENGTH);
            }

            $this->audit($request, $domain, 'django_action', "Django action: {$action}");

            return response()->json([
                'status' => $result['success'] ? 'success' : 'error',
                'message' => $result['success'] ? __('Command completed.') : __('Command failed.'),
                'output' => $output,
            ], $result['success'] ? 200 : 422);
        } catch (\Throwable $e) {
            Log::error("Django action failed for {$domain->fqdn}: {$e->getMessage()}");

            return response()->json(['status' => 'error', 'message' => $e->getMessage(), 'output' => ''], 500);
        }
    }

    /** @return array<string, mixed> */
    private function defaults(): array
    {
        return [
            'enabled' => false,
            'server_type' => DomainDjangoApp::SERVER_WSGI,
            'python_version' => DomainDjangoApp::PYTHON_SYSTEM,
            'package_manager' => DomainDjangoApp::PM_AUTO,
            'settings_module' => null,
            'env' => [],
            'allow_migrate' => true,
            'max_requests' => null,
            'health_path' => null,
            'app_module' => 'config.wsgi:application',
            'workers' => 3,
            'timeout' => 30,
            'project_dir' => 'httpdocs',
            'venv_dir' => 'venv',
            'static_url' => '/static/',
            'static_dir' => 'httpdocs/staticfiles',
            'media_url' => '/media/',
            'media_dir' => 'httpdocs/media',
        ];
    }

    private function audit(Request $request, Domain $domain, string $action, string $summary): void
    {
        AuditLog::create([
            'user_id' => $request->user()?->id,
            'action' => $action,
            'domain_id' => $domain->id,
            'summary' => $summary,
            'details' => null,
        ]);
    }
}
