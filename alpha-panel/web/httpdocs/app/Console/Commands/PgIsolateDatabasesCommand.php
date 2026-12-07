<?php

namespace App\Console\Commands;

use App\Models\ManagedPostgresDatabase;
use App\Services\PostgresAdminService;
use Illuminate\Console\Command;
use Throwable;

class PgIsolateDatabasesCommand extends Command
{
    protected $signature = 'panel:pg-isolate {--db= : Only isolate this database name}';

    protected $description = 'Revoke PUBLIC access from panel-managed PostgreSQL databases so each user only reaches its own database (idempotent, non-destructive)';

    public function handle(PostgresAdminService $pgAdmin): int
    {
        $query = ManagedPostgresDatabase::query()->with('pgDatabaseUsers');

        if ($this->option('db')) {
            $query->where('db_name', $this->option('db'));
        }

        $failed = 0;

        foreach ($query->get() as $database) {
            try {
                if (! $pgAdmin->databaseExists($database->db_name)) {
                    $this->warn("{$database->db_name}: not found in PostgreSQL, skipped.");

                    continue;
                }

                $pgAdmin->isolateDatabase($database->db_name);

                foreach ($database->pgDatabaseUsers as $user) {
                    if ($pgAdmin->roleExists($user->pg_user)) {
                        $pgAdmin->grantPrivileges($database->db_name, $user->pg_user);
                    }
                }

                $this->info("{$database->db_name}: isolated.");
            } catch (Throwable $e) {
                $failed++;
                $this->error("{$database->db_name}: {$e->getMessage()}");
            }
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
