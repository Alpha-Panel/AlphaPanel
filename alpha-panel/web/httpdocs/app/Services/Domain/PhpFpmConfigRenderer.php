<?php

namespace App\Services\Domain;

use App\Enums\DomainType;
use App\Models\Domain;
use App\Models\PhpVersion;
use App\Services\PortainerService;
use App\Support\SystemAccount;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

class PhpFpmConfigRenderer
{
    private const FLAG = '/\A(?:On|Off|0|1)\z/i';

    private const SIZE = '/\A-?[0-9]{1,10}[KMG]?\z/i';

    private const NUMBER = '/\A-?[0-9]{1,10}\z/';

    private const TIMEZONE = '/\A[A-Za-z0-9_+\-\/]{1,64}\z/';

    private const ERROR_REPORTING = '/\A[A-Z0-9_~&|^() ]{1,255}\z/';

    public function __construct(private DomainDirectoryService $directoryService) {}

    /**
     * Generate the PHP-FPM pool config for a legacy domain.
     * Always includes php_value lines (from PhpSetting or defaults).
     */
    public function writePhpFpmConfig(Domain $domain): void
    {
        $supportedTypes = [DomainType::ApacheReverseProxy, DomainType::CaddyFastCgi];
        if (! in_array($domain->type, $supportedTypes, true) || ! $domain->phpVersion) {
            return;
        }

        $fqdn = $domain->fqdn;
        $phpVersion = $domain->phpVersion;
        $fpmPoolDir = $phpVersion->fpm_pool_dir;
        $poolUser = $domain->getEffectiveFtpUsername();
        $webRoot = $domain->getWebRootPath();

        $this->assertPoolAccount($domain);

        $poolFile = "{$fpmPoolDir}/{$fqdn}.conf";

        // php-fpm starts no pool at all once one of them names no account, so a
        // domain without an FTP user gets none (and loses one written earlier).
        if ($poolUser === null || $poolUser === '') {
            File::delete([$poolFile, $poolFile.'.disabled']);
            Log::warning("No PHP-FPM pool for {$fqdn}: the domain has no FTP user to run it as.");

            return;
        }

        $lines = [];
        $lines[] = "[{$fqdn}]";
        $lines[] = "user = {$poolUser}";
        $lines[] = 'group = www-data';
        $lines[] = "listen = /run/php/{$fqdn}.sock";
        $lines[] = 'listen.owner = www-data';
        $lines[] = 'listen.group = www-data';
        $lines[] = 'pm = dynamic';
        $lines[] = 'pm.max_children = 5';
        $lines[] = 'pm.start_servers = 2';
        $lines[] = 'pm.min_spare_servers = 1';
        $lines[] = 'pm.max_spare_servers = 3';
        $lines[] = "chdir = {$webRoot}";

        // Filesystem isolation — restrict PHP to domain root + essential paths
        $basePath = $domain->getBasePath();
        $openBasedir = implode(':', [$basePath, '/tmp', '/dev/urandom']);
        $lines[] = "php_admin_value[open_basedir] = {$openBasedir}";

        // PHP settings — use PhpSetting record or defaults
        $setting = $domain->phpSetting;
        $lines[] = 'php_value[display_errors] = '.self::iniValue($setting?->display_errors, 'On', self::FLAG);
        $lines[] = 'php_value[memory_limit] = '.self::iniValue($setting?->memory_limit, '256M', self::SIZE);
        $lines[] = 'php_value[post_max_size] = '.self::iniValue($setting?->post_max_size, '256M', self::SIZE);
        $lines[] = 'php_value[upload_max_filesize] = '.self::iniValue($setting?->upload_max_filesize, '256M', self::SIZE);
        $lines[] = 'php_value[max_execution_time] = '.self::iniValue($setting?->max_execution_time, '3000', self::NUMBER);
        $lines[] = 'php_value[max_input_time] = '.self::iniValue($setting?->max_input_time, '3000', self::NUMBER);
        $lines[] = 'php_value[max_input_vars] = '.self::iniValue($setting?->max_input_vars, '3000', self::NUMBER);
        $lines[] = 'php_value[session.gc_maxlifetime] = '.self::iniValue($setting?->session_gc_maxlifetime, '1440', self::NUMBER);
        $lines[] = 'php_value[session.cookie_lifetime] = '.self::iniValue($setting?->session_cookie_lifetime, '1440', self::NUMBER);
        $lines[] = 'php_value[date.timezone] = '.self::iniValue($setting?->date_timezone, 'Europe/Istanbul', self::TIMEZONE);
        $lines[] = 'php_value[opcache.enable] = '.self::iniValue($setting?->opcache_enable, 'On', self::FLAG);
        $lines[] = 'php_value[error_reporting] = '.self::iniValue($setting?->error_reporting, 'E_ALL', self::ERROR_REPORTING);
        $lines[] = 'php_value[allow_url_fopen] = '.self::iniValue($setting?->allow_url_fopen, 'On', self::FLAG);

        $disabledFunctions = self::functionList($setting?->disable_functions);
        if ($disabledFunctions !== '') {
            $lines[] = "php_admin_value[disable_functions] = {$disabledFunctions}";
        }

        $content = implode("\n", $lines)."\n";
        $this->directoryService->writeConfigFile($poolFile, $content);
        // Written again, so no longer set aside by the pool guard.
        File::delete($poolFile.'.disabled');
    }

    /**
     * The pool user is the tenant's Linux account. A system account name would
     * run the site as www-data or as another service's uid.
     *
     * @throws \RuntimeException
     */
    private function assertPoolAccount(Domain $domain): void
    {
        $poolUser = $domain->getEffectiveFtpUsername();

        if ($poolUser !== null && SystemAccount::isPrivilegedOrAmbiguous($poolUser)) {
            throw new \RuntimeException("Refusing to write the PHP-FPM pool of {$domain->fqdn}: its FTP username is a system account name.");
        }
    }

    /**
     * Restart the php-fpm master of one version, unless it would not come back
     * up with the pools that are on disk.
     */
    private function restartFpm(PhpVersion $version): void
    {
        try {
            if (! app(PhpFpmPoolGuard::class)->ensureLoadable($version)) {
                return;
            }

            app(PortainerService::class)->execInContainer('php-code-server', [
                'supervisorctl', 'restart', $version->fpm_service_name,
            ]);
        } catch (\Throwable $e) {
            Log::warning("Failed to restart FPM {$version->fpm_service_name}: {$e->getMessage()}");
        }
    }

    /**
     * A value for one pool directive. Pool files are line based, so a value that
     * is not of the expected kind (a line break above all) is replaced by the
     * default instead of being written: it could add directives such as `user`,
     * `php_admin_value[open_basedir]`, `access.log` or a whole new pool.
     */
    private static function iniValue(mixed $value, string $default, string $pattern): string
    {
        if (is_bool($value)) {
            $value = $value ? 'On' : 'Off';
        }

        if (is_scalar($value) && preg_match($pattern, (string) $value) === 1) {
            return (string) $value;
        }

        return $default;
    }

    /**
     * disable_functions as a clean comma separated list. Tokens that are not
     * function names are dropped; the valid ones are kept so that a sloppy value
     * never silently re-enables everything.
     */
    private static function functionList(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            return '';
        }

        $names = preg_split('/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $names = array_filter($names, static fn (string $name): bool => preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name) === 1);

        return implode(',', array_values(array_unique($names)));
    }

    /**
     * Remove the PHP-FPM pool config for a domain from a specific PHP version's pool directory.
     * Also restarts the FPM service so the removed pool is unloaded.
     */
    public function removePhpFpmConfig(string $fqdn, PhpVersion $version): void
    {
        $confPath = "{$version->fpm_pool_dir}/{$fqdn}.conf";
        if (File::isFile($confPath)) {
            File::delete($confPath);
            Log::info("Removed FPM pool config: {$confPath}");
        }
        File::delete($confPath.'.disabled');

        $this->restartFpm($version);
    }

    /**
     * Change the PHP version for a legacy domain.
     * Removes conf from old version dir, writes to new, restarts both FPM services.
     */
    public function changePhpVersion(Domain $domain, PhpVersion $newVersion): void
    {
        $oldVersion = $domain->phpVersion;
        $fqdn = $domain->fqdn;

        // Before anything is removed: the new pool would be refused below, with
        // the old one already gone and the new version already saved.
        $this->assertPoolAccount($domain);

        // Remove conf from old version directory
        if ($oldVersion && $oldVersion->id !== $newVersion->id) {
            $this->removePhpFpmConfig($fqdn, $oldVersion);
        }

        // Update domain's PHP version
        $domain->php_version_id = $newVersion->id;
        $domain->save();
        $domain->load('phpVersion');

        // Write new FPM conf to new version directory
        $this->writePhpFpmConfig($domain);

        // Restart new FPM service (old one already restarted by removePhpFpmConfig)
        $this->restartFpm($newVersion);

        Log::info("PHP version changed for {$fqdn}: {$oldVersion?->slug} → {$newVersion->slug}");
    }
}
