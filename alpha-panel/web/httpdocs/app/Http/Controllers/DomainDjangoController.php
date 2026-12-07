<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateDjangoAppRequest;
use App\Models\AuditLog;
use App\Models\Domain;
use App\Models\DomainDjangoApp;
use App\Services\DjangoAppService;
use App\Services\DomainConfigService;
use App\Services\PortainerService;
use App\Services\ReloadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

class DomainDjangoController extends Controller
{
    private const MAX_OUTPUT_LENGTH = 50000;

    public function index(Domain $domain, DjangoAppService $service): Response
    {
        $this->authorize('viewSupervisor', $domain);

        $app = $domain->djangoApp ?? new DomainDjangoApp($this->defaults());
        $app->setRelation('domain', $domain);

        return Inertia::render('Domains/Django', [
            'domain' => ['id' => $domain->id, 'fqdn' => $domain->fqdn],
            'app' => [
                'enabled' => (bool) $app->enabled,
                'server_type' => $app->server_type,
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
            'status' => $app->exists ? $service->status($app) : 'NOT_CONFIGURED',
            'has_ftp_user' => $domain->ftpUser !== null,
            'actions' => DjangoAppService::ACTIONS,
        ]);
    }

    public function update(UpdateDjangoAppRequest $request, Domain $domain, DjangoAppService $service): JsonResponse
    {
        $this->authorize('manageSupervisor', $domain);

        $data = $request->validated();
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

    public function runAction(Request $request, Domain $domain, DjangoAppService $service, PortainerService $portainer): JsonResponse
    {
        $this->authorize('manageSupervisor', $domain);

        $validated = $request->validate(['action' => ['required', 'string', 'in:'.implode(',', DjangoAppService::ACTIONS)]]);

        $app = $domain->djangoApp;
        $domain->loadMissing('ftpUser');

        if ($app === null || $domain->ftpUser === null) {
            return response()->json(['status' => 'error', 'message' => __('Save the Django configuration first.')], 422);
        }

        $app->setRelation('domain', $domain);

        try {
            $result = $portainer->execInContainer(
                $service->container(),
                ['sh', '-lc', $service->actionScript($app, $validated['action'])],
                600,
                $domain->ftpUser->username,
            );

            $output = trim($result->output);
            if (trim($result->errorOutput) !== '') {
                $output .= "\n--- STDERR ---\n".trim($result->errorOutput);
            }
            if (strlen($output) > self::MAX_OUTPUT_LENGTH) {
                $output = substr($output, 0, self::MAX_OUTPUT_LENGTH)."\n... (truncated)";
            }

            $this->audit($request, $domain, 'django_action', "Django action: {$validated['action']}");

            return response()->json([
                'status' => $result->isSuccessful() ? 'success' : 'error',
                'message' => $result->isSuccessful() ? __('Command completed.') : __('Command failed.'),
                'output' => $output,
            ], $result->isSuccessful() ? 200 : 422);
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
