<?php

namespace App\Console\Commands;

use App\Models\ManagedDatabase;
use App\Services\MysqlAdminService;
use Illuminate\Console\Command;
use Throwable;

class MysqlExactGrantsCommand extends Command
{
    protected $signature = 'panel:mysql-exact-grants
        {--db= : Only this database name}
        {--dry-run : List the grants that would be replaced, change nothing}';

    protected $description = 'Re-issue the grants of panel-managed MySQL databases for the exact database name; an "_" in the name used to be read as a wildcard (idempotent, no data is touched)';

    public function handle(MysqlAdminService $mysqlAdmin): int
    {
        $query = ManagedDatabase::query()
            ->with('databaseUsers')
            ->where('db_name', 'like', '%\_%')
            ->orderBy('db_name');

        if ($this->option('db')) {
            $query->where('db_name', $this->option('db'));
        }

        $dryRun = (bool) $this->option('dry-run');
        $replaced = 0;
        $failed = 0;

        foreach ($query->get() as $database) {
            if (! MysqlAdminService::canBeGrantedExactly($database->db_name)) {
                $this->warn("{$database->db_name}: the name is too long for a grant on exactly this database; it is narrowed as far as MySQL's 64 characters allow.");
            }

            foreach ($database->databaseUsers as $user) {
                try {
                    if (! $mysqlAdmin->hasWildcardGrant($database->db_name, $user->db_user)) {
                        continue;
                    }

                    if ($dryRun) {
                        $this->line("{$database->db_name}: grant of {$user->db_user} would be replaced.");
                    } else {
                        $mysqlAdmin->narrowGrant($database->db_name, $user->db_user);
                        $this->info("{$database->db_name}: grant of {$user->db_user} replaced.");
                    }

                    $replaced++;
                } catch (Throwable $e) {
                    $failed++;
                    $this->error("{$database->db_name}: {$user->db_user}: {$e->getMessage()}");
                }
            }
        }

        $this->line($dryRun
            ? "{$replaced} grant(s) to replace. Run again without --dry-run to replace them."
            : "{$replaced} grant(s) replaced.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
