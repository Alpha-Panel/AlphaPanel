<?php

namespace App\Services\Backup;

use App\Events\BackupProgress;
use App\Jobs\BackupUploadJob;
use App\Models\AuditLog;
use App\Models\BackupRun;
use App\Models\BackupSetting;
use App\Models\User;
use RuntimeException;

/**
 * Google Drive disconnect and backup restart, shared by the web and API controllers.
 */
class BackupControlService
{
    public function disconnect(User $user): void
    {
        $settings = BackupSetting::instance();
        $previousEmail = $settings->connected_email;

        $settings->update([
            'google_access_token' => null,
            'google_refresh_token' => null,
            'google_token_expires_at' => null,
            'connected_email' => null,
            'drive_folder_id' => null,
            'drive_folder_name' => null,
        ]);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'backup_google_disconnected',
            'summary' => 'Disconnected Google Drive: '.($previousEmail ?? 'unknown'),
        ]);
    }

    /**
     * Cancel active runs and start a new manual backup.
     *
     * @throws RuntimeException when Drive is not connected or no folder is selected (translated message)
     */
    public function restart(User $user): BackupRun
    {
        $settings = BackupSetting::instance();

        if (! $settings->isConnected()) {
            throw new RuntimeException(__('Google Drive is not connected.'));
        }

        if (! $settings->drive_folder_id) {
            throw new RuntimeException(__('No backup folder selected.'));
        }

        BackupRun::whereIn('status', ['uploading', 'running'])
            ->each(function (BackupRun $run): void {
                $run->update([
                    'status' => 'cancelled',
                    'finished_at' => now(),
                    'error_message' => __('Cancelled for restart'),
                ]);

                BackupProgress::dispatch($run->id, $run->progress_percent, __('Backup cancelled for restart'), 'cancelled');
            });

        $run = BackupRun::create([
            'type' => 'manual',
            'status' => 'running',
            'started_at' => now(),
            'triggered_by' => $user->id,
        ]);

        BackupUploadJob::dispatch(backupRunId: $run->id);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'backup_restarted',
            'summary' => 'Backup restarted by user',
        ]);

        return $run;
    }
}
