<?php

namespace App\Services;

use App\Enums\UpdateStatus;
use App\Enums\UpdateType;
use App\Models\SystemUpdate;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class UpdateService
{
    private string $agentUrl;

    private string $agentSecret;

    public function __construct()
    {
        $this->agentUrl = rtrim((string) config('panel.update.agent_url'), '/');
        $this->agentSecret = (string) config('panel.update.agent_secret');
    }

    private function request(int $timeout = 30): PendingRequest
    {
        return Http::withToken($this->agentSecret)
            ->baseUrl($this->agentUrl)
            ->timeout($timeout)
            ->throw();
    }

    public function isAgentHealthy(): bool
    {
        try {
            $response = Http::baseUrl($this->agentUrl)
                ->timeout(5)
                ->get('/health');

            return $response->ok() && ($response->json('status') === 'ok');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return array{panel_update: array|null, mysql_update: array|null}
     */
    public function checkForUpdates(): array
    {
        $response = $this->request(60)->get('/check');

        $raw = $response->json();

        $data = $this->normalizeCheckResult($raw);

        Cache::put('system:latest_version_check', $data, now()->addHours(6));

        $hasUpdate = ! empty($data['panel_update']) || ! empty($data['mysql_update']);
        Cache::put('system:update_available', $hasUpdate, now()->addHours(6));

        return $data;
    }

    /**
     * Transform raw agent response to the format the frontend expects.
     *
     * @return array{panel_update: array|null, mysql_update: array|null}
     */
    private function normalizeCheckResult(array $raw): array
    {
        $panel = $raw['panel'] ?? [];
        $mysql = $raw['mysql'] ?? [];

        $panelUpdate = null;
        if (! empty($panel['update_available'])) {
            $panelUpdate = [
                'latest_version' => $panel['latest'] ?? $panel['latest_version'] ?? 'unknown',
                'release_notes' => $panel['release_notes'] ?? null,
                'release_url' => $panel['release_url'] ?? null,
            ];
        }

        $mysqlUpdate = null;
        if (! empty($mysql['minor_update_available']) || ! empty($mysql['major_upgrade_available'])) {
            $targetVersion = ! empty($mysql['major_upgrade_available'])
                ? ($mysql['latest_major'] ?? $mysql['latest_minor'] ?? 'unknown')
                : ($mysql['latest_minor'] ?? 'unknown');

            $mysqlUpdate = [
                'current_version' => $mysql['current'] ?? 'unknown',
                'target_version' => $targetVersion,
                'is_major' => ! empty($mysql['major_upgrade_available']),
            ];
        }

        return [
            'panel_update' => $panelUpdate,
            'mysql_update' => $mysqlUpdate,
        ];
    }

    /**
     * Read version.json from project root (mounted volume).
     *
     * @return array{version: string, channel: string, services: array}
     */
    public function getCurrentVersion(): array
    {
        $path = config('panel.compose_project_root').'/version.json';

        if (! file_exists($path)) {
            return ['version' => 'unknown', 'channel' => 'stable', 'services' => []];
        }

        return json_decode(file_get_contents($path), true) ?? [];
    }

    /**
     * Return the cached update check reconciled against the live version.json.
     *
     * A manual update (operator pulls + rebuilds outside the panel flow) changes
     * version.json but leaves the 6h cache untouched, so the panel keeps warning about
     * an update that is already applied. Drop any cached update whose target the current
     * version already meets, and self-correct the cache so the badge clears without
     * waiting for the TTL or a manual re-check.
     *
     * @return array{panel_update: array|null, mysql_update: array|null}|null
     */
    public function reconciledCheck(): ?array
    {
        $cached = Cache::get('system:latest_version_check');

        if (! is_array($cached)) {
            return null;
        }

        $current = $this->getCurrentVersion();
        $currentPanel = (string) ($current['version'] ?? '0.0.0');
        $currentMysql = (string) ($current['services']['mysql'] ?? '0.0.0');

        $panelUpdate = $cached['panel_update'] ?? null;
        if (is_array($panelUpdate) && $this->versionGte($currentPanel, (string) ($panelUpdate['latest_version'] ?? '0.0.0'))) {
            $panelUpdate = null;
        }

        $mysqlUpdate = $cached['mysql_update'] ?? null;
        if (is_array($mysqlUpdate) && $this->versionGte($currentMysql, (string) ($mysqlUpdate['target_version'] ?? '0.0.0'))) {
            $mysqlUpdate = null;
        }

        $reconciled = ['panel_update' => $panelUpdate, 'mysql_update' => $mysqlUpdate];

        if ($panelUpdate === null && $mysqlUpdate === null) {
            Cache::forget('system:update_available');
            Cache::forget('system:latest_version_check');

            return null;
        }

        if ($reconciled !== $cached) {
            Cache::put('system:update_available', true, now()->addHours(6));
            Cache::put('system:latest_version_check', $reconciled, now()->addHours(6));
        }

        return $reconciled;
    }

    /**
     * Whether a real, still-outstanding update exists (reconciled against version.json).
     */
    public function hasOutstandingUpdate(): bool
    {
        $reconciled = $this->reconciledCheck();

        return is_array($reconciled) && (! empty($reconciled['panel_update']) || ! empty($reconciled['mysql_update']));
    }

    /**
     * Semver-style "current >= target" comparison. Returns false when either side is
     * not a plain numeric version, so an unknown value never falsely clears a warning.
     */
    private function versionGte(string $current, string $target): bool
    {
        $current = ltrim(trim($current), 'vV');
        $target = ltrim(trim($target), 'vV');

        if (! preg_match('/^\d+(\.\d+)*$/', $current) || ! preg_match('/^\d+(\.\d+)*$/', $target)) {
            return false;
        }

        return version_compare($current, $target, '>=');
    }

    /**
     * Trigger panel code update. Returns task_id.
     */
    public function updatePanel(): string
    {
        $response = $this->request(10)->post('/update/panel');

        return $response->json('task_id');
    }

    /**
     * Trigger MySQL upgrade preparation (dump + test container).
     */
    public function prepareMysqlUpgrade(string $targetVersion): string
    {
        $response = $this->request(10)->post('/upgrade/mysql/prepare', [
            'target_version' => $targetVersion,
        ]);

        return $response->json('task_id');
    }

    /**
     * Apply the MySQL upgrade (swap data dirs, update .env).
     */
    public function applyMysqlUpgrade(): string
    {
        $response = $this->request(10)->post('/upgrade/mysql/apply');

        return $response->json('task_id');
    }

    /**
     * Rollback a failed MySQL upgrade.
     */
    public function rollbackMysqlUpgrade(): string
    {
        $response = $this->request(10)->post('/upgrade/mysql/rollback');

        return $response->json('task_id');
    }

    /**
     * Delete the MySQL data backup after successful upgrade.
     */
    public function cleanupMysqlBackup(): bool
    {
        try {
            $response = $this->request(30)->post('/upgrade/mysql/cleanup');

            return $response->json('status') === 'ok';
        } catch (\Throwable $e) {
            Log::error('Failed to cleanup MySQL backup', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * @return array{task_id: string, percent: int, message: string, status: string}
     */
    public function getTaskStatus(string $taskId): array
    {
        $response = $this->request(10)->get("/status/{$taskId}/current");

        return $response->json();
    }

    /**
     * Read a mysql/conf.d file via the update agent.
     */
    public function getMysqlConfigFile(string $filename): string
    {
        $response = $this->request(10)->get("/mysql/config/{$filename}");

        return $response->json('content', '');
    }

    /**
     * Write a mysql/conf.d file via the update agent.
     */
    public function putMysqlConfigFile(string $filename, string $content): void
    {
        $this->request(10)->put("/mysql/config/{$filename}", ['content' => $content]);
    }

    /**
     * Restart the MySQL container via the update agent. Returns task_id.
     */
    public function restartMysql(): string
    {
        $response = $this->request(10)->post('/mysql/config/restart');

        return $response->json('task_id');
    }

    /**
     * Update page state: versions, agent health, MySQL upgrade stage and recent runs.
     *
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        $latestMysqlUpdate = SystemUpdate::query()
            ->where('type', UpdateType::MysqlUpgrade)
            ->latest()
            ->first();

        $mysqlStage = 'idle';
        $activeProgress = null;

        if ($latestMysqlUpdate) {
            $operation = $latestMysqlUpdate->rollback_info['operation'] ?? 'prepare';

            $mysqlStage = match ($latestMysqlUpdate->status) {
                UpdateStatus::InProgress => match ($operation) {
                    'apply' => 'applying',
                    'rollback' => 'rolling_back',
                    default => 'preparing',
                },
                UpdateStatus::Completed => match ($operation) {
                    'apply' => 'applied',
                    default => 'prepared',
                },
                UpdateStatus::Failed, UpdateStatus::RolledBack => 'idle',
                default => 'idle',
            };

            if ($latestMysqlUpdate->status === UpdateStatus::InProgress) {
                $activeProgress = [
                    'percent' => $latestMysqlUpdate->progress_percent,
                    'message' => $latestMysqlUpdate->message,
                ];
            }
        }

        return [
            'current_version' => $this->getCurrentVersion(),
            'agent_healthy' => $this->isAgentHealthy(),
            'cached_check' => $this->reconciledCheck(),
            'mysql_stage' => $mysqlStage,
            'active_progress' => $activeProgress,
            'recent_updates' => SystemUpdate::query()
                ->with('triggeredByUser:id,name')
                ->latest()
                ->limit(20)
                ->get()
                ->map(fn (SystemUpdate $u) => [
                    'id' => $u->id,
                    'type' => $u->type,
                    'status' => $u->status,
                    'from_version' => $u->from_version,
                    'to_version' => $u->to_version,
                    'progress_percent' => $u->progress_percent,
                    'message' => $u->message,
                    'error_message' => $u->error_message,
                    'triggered_by' => $u->triggeredByUser?->name,
                    'started_at' => $u->started_at?->toIso8601String(),
                    'finished_at' => $u->finished_at?->toIso8601String(),
                ]),
        ];
    }
}
