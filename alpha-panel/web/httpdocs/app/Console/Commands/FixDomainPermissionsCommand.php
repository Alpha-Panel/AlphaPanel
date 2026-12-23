<?php

namespace App\Console\Commands;

use App\Enums\DomainType;
use App\Models\Domain;
use App\Services\Domain\DomainDirectoryService;
use App\Services\PortainerService;
use App\Support\SystemAccount;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class FixDomainPermissionsCommand extends Command
{
    protected $signature = 'domains:fix-perms
                            {--domain= : Fix only a specific domain (FQDN)}
                            {--dry-run : Show what would run without executing}';

    protected $description = 'Backfill ownership (user:www-data) and group read/execute permissions across all domain base paths';

    public function handle(PortainerService $portainer): int
    {
        $query = Domain::query()->with('ftpUser', 'parentDomain.ftpUser');

        if ($fqdn = $this->option('domain')) {
            $query->where('fqdn', $fqdn);
        }

        $domains = $query->get();

        if ($domains->isEmpty()) {
            $this->warn('No domains found.');

            return self::SUCCESS;
        }

        $this->info("Fixing permissions for {$domains->count()} domain(s)...");
        $this->newLine();

        $success = 0;
        $failed = 0;
        $skipped = 0;

        foreach ($domains as $domain) {
            $username = $domain->getEffectiveFtpUsername();

            if (! $username) {
                $this->line("  <fg=yellow>SKIP</> {$domain->fqdn} — no FTP/pool user");
                $skipped++;

                continue;
            }

            // The name becomes the owner of the whole tree: never a system account.
            if (SystemAccount::isPrivilegedOrAmbiguous((string) $username)) {
                $this->line("  <fg=yellow>SKIP</> {$domain->fqdn} — the FTP username is a system account name");
                $skipped++;

                continue;
            }

            $userIniPath = escapeshellarg("{$domain->getWebRootPath()}/.user.ini");
            $container = $domain->type === DomainType::ApacheReverseProxy
                ? 'php-code-server'
                : 'frankenphp';

            if ($this->option('dry-run')) {
                $this->line("  [DRY-RUN] {$domain->fqdn} — chown {$username}:www-data + chmod g+rX on {$domain->getBasePath()}");
                $success++;

                continue;
            }

            try {
                // Unlock immutable .user.ini before bulk chown so it doesn't fail
                $portainer->execInContainer($container, [
                    'sh', '-c', "chattr -i {$userIniPath} 2>/dev/null || true",
                ]);

                // chown + chmod run from inside the canonical base directory, and the
                // values are passed as arguments: a symlinked path component (the tree
                // is tenant-writable) cannot redirect them and nothing is spliced into
                // the script.
                $ownershipResult = $portainer->execInContainer(
                    $container,
                    ['sh', '-c', DomainDirectoryService::SAFE_OWNERSHIP_SCRIPT, 'sh', $domain->getBasePath(), "{$username}:www-data"],
                    300,
                );

                if (! $ownershipResult->isSuccessful()) {
                    throw new \RuntimeException(trim($ownershipResult->errorOutput) ?: trim($ownershipResult->output) ?: 'chown/chmod failed');
                }

                // Re-lock .user.ini (root-owned, immutable): rebuilt and renamed into
                // place instead of chown/chmod-ed by path.
                $portainer->execInContainer($container, [
                    'sh', '-c', DomainDirectoryService::userIniScript($domain),
                ]);

                $this->line("  <fg=green>OK</>   {$domain->fqdn}");
                $success++;
            } catch (\Throwable $e) {
                $this->line("  <fg=red>FAIL</> {$domain->fqdn} — {$e->getMessage()}");
                Log::error("domains:fix-perms failed for {$domain->fqdn}: {$e->getMessage()}");
                $failed++;
            }
        }

        $this->newLine();
        $this->info("Done. Success: {$success}, Failed: {$failed}, Skipped: {$skipped}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
