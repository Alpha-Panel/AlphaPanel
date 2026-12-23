<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\PhpVersion;
use App\Services\Domain\PhpFpmPoolGuard;
use App\Services\Portainer\PortainerContainerClient;
use App\Services\Portainer\PortainerHttpClient;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ReloadService
{
    /**
     * What Caddy said about the configuration on disk when the last
     * reloadCaddy() or restartCaddy() found it invalid, null otherwise.
     */
    private ?string $lastCaddyConfigError = null;

    public function __construct(
        private PortainerService $portainer,
    ) {}

    /**
     * Set when the last reloadCaddy() or restartCaddy() returned false because
     * Caddy refuses the configuration on disk. The running server was left
     * alone in that case and still serves the previous configuration.
     */
    public function lastCaddyConfigError(): ?string
    {
        return $this->lastCaddyConfigError;
    }

    /**
     * Reload Caddy by executing frankenphp reload inside the frankenphp container.
     *
     * Synchronous: waits for the reload command to finish and checks its exit code.
     * Detached mode hides WAF/CRS compile failures, leaving the panel reporting
     * success while Caddy continues serving stale config. Timeout is generous to
     * accommodate Coraza WAF + OWASP CRS compilation.
     *
     * A failed reload falls back to a restart, except when Caddy refuses the
     * configuration on disk: the restarted server would refuse it as well and
     * not come up for any site, while the running one still serves the last
     * good configuration. lastCaddyConfigError() then has the reason.
     */
    public function reloadCaddy(): bool
    {
        $this->lastCaddyConfigError = null;

        $container = (string) config('panel.frankenphp_container', 'frankenphp');
        $configPath = (string) config('panel.caddy_reload_config', '/etc/frankenphp/Caddyfile');
        $proxyUrl = rtrim((string) config('panel.docker_socket_proxy_url', 'http://docker-socket-proxy:2375'), '/');
        $reloadTimeout = (int) config('panel.caddy_reload_timeout', 300);

        try {
            $client = $this->dockerClient($reloadTimeout);

            $listResp = $client->get("{$proxyUrl}/containers/json", [
                'query' => ['filters' => json_encode(['name' => [PortainerContainerClient::exactNameFilter($container)]])],
            ]);
            $containers = json_decode($listResp->getBody()->getContents(), true);
            $containerId = $containers[0]['Id'] ?? null;

            if (! $containerId) {
                Log::error("Caddy reload: container '{$container}' not found.");

                return false;
            }

            $createResp = $client->post("{$proxyUrl}/containers/{$containerId}/exec", [
                'json' => [
                    'AttachStdout' => true,
                    'AttachStderr' => true,
                    'Cmd' => ['frankenphp', 'reload', '--config', $configPath],
                ],
            ]);
            $execId = json_decode($createResp->getBody()->getContents(), true)['Id'] ?? null;

            if (! $execId) {
                Log::error('Caddy reload: failed to obtain exec ID.');

                return false;
            }

            $client->post("{$proxyUrl}/exec/{$execId}/start", [
                'json' => ['Detach' => false, 'Tty' => false],
            ]);

            $inspectResp = $client->get("{$proxyUrl}/exec/{$execId}/json");
            $inspect = json_decode($inspectResp->getBody()->getContents(), true);
            $exitCode = $inspect['ExitCode'] ?? null;

            if ($exitCode !== 0) {
                $configError = $this->caddyConfigError($client, $proxyUrl, $containerId, $configPath);

                if ($configError !== null) {
                    $this->lastCaddyConfigError = $configError;
                    Log::error("Caddy reload exited with code {$exitCode}: the configuration is invalid, the running server keeps the previous one. {$configError}");
                    $this->reportRefusedConfiguration($configError);

                    return false;
                }

                Log::error("Caddy reload exited with code {$exitCode}; falling back to restart.");

                return $this->restartFrankenphp(validate: false);
            }

            Log::info('Caddy reload completed successfully.');

            return true;
        } catch (\Exception $e) {
            Log::error("Caddy reload failed: {$e->getMessage()}; falling back to restart.");

            return $this->restartCaddy();
        }
    }

    /**
     * Restart the frankenphp container synchronously.
     *
     * Uses Docker Engine API (via docker-socket-proxy) to issue a container restart.
     * Waits for the restart to complete before returning. This is more reliable than
     * `frankenphp reload` because it guarantees the container re-reads all Caddyfile
     * imports (sites-enabled/*) from disk — reload can miss newly created site files
     * in some edge cases, and its detached execution makes failures invisible.
     *
     * The frankenphp container is separate from alpha_panel_web, so restarting it
     * does not affect the panel UI itself.
     *
     * A running server is first asked whether it accepts the configuration on
     * disk. If it does not, the restart is skipped and false is returned with
     * lastCaddyConfigError() set: Caddy would not start again, and every site
     * on the server would be down instead of one change not being applied.
     * PANEL_CADDY_VALIDATE_BEFORE_RESTART=false turns the check off.
     */
    public function restartCaddy(): bool
    {
        $this->lastCaddyConfigError = null;

        return $this->restartFrankenphp(validate: (bool) config('panel.caddy_validate_before_restart', true));
    }

    private function restartFrankenphp(bool $validate): bool
    {
        $container = (string) config('panel.frankenphp_container', 'frankenphp');
        $proxyUrl = rtrim((string) config('panel.docker_socket_proxy_url', 'http://docker-socket-proxy:2375'), '/');
        $stopTimeout = (int) config('panel.frankenphp_restart_timeout', 30);

        try {
            $client = $this->dockerClient(60);

            $listResp = $client->get("{$proxyUrl}/containers/json", [
                'query' => [
                    'all' => 'true',
                    'filters' => json_encode(['name' => [PortainerContainerClient::exactNameFilter($container)]]),
                ],
            ]);
            $containers = json_decode($listResp->getBody()->getContents(), true);
            $containerId = $containers[0]['Id'] ?? null;

            if (! $containerId) {
                Log::error("Caddy restart: container '{$container}' not found.");

                return false;
            }

            // A stopped or crash-looping container cannot be asked and has
            // nothing to lose from a restart.
            if ($validate && ($containers[0]['State'] ?? null) === 'running') {
                $configError = $this->caddyConfigError(
                    $this->dockerClient((int) config('panel.caddy_reload_timeout', 300)),
                    $proxyUrl,
                    $containerId,
                    (string) config('panel.caddy_reload_config', '/etc/frankenphp/Caddyfile'),
                );

                if ($configError !== null) {
                    $this->lastCaddyConfigError = $configError;
                    Log::error("Caddy restart skipped: the configuration is invalid, the running server keeps the previous one. {$configError}");
                    $this->reportRefusedConfiguration($configError);

                    return false;
                }
            }

            $client->post("{$proxyUrl}/containers/{$containerId}/restart", [
                'query' => ['t' => $stopTimeout],
            ]);

            Log::info("Caddy restart completed (container={$container}).");

            return true;
        } catch (\Exception $e) {
            Log::error("Caddy restart failed: {$e->getMessage()}");

            return false;
        }
    }

    /**
     * Most callers do not look at what a reload returns, and until the file is
     * corrected no change to any site is applied. The audit log is where an
     * administrator sees that; one entry per error and half hour, because
     * every further reload fails the same way.
     */
    private function reportRefusedConfiguration(string $error): void
    {
        try {
            if (! Cache::add('caddy-config-refused:'.sha1($error), true, now()->addMinutes(30))) {
                return;
            }

            AuditLog::create([
                'action' => 'caddy_config_rejected',
                'summary' => Str::limit('Caddy refused the configuration on disk. The web server keeps running the previous one, and no site change is applied until this is corrected: '.$error, 1000),
            ]);
        } catch (\Throwable $e) {
            Log::warning("Could not record the refused Caddy configuration: {$e->getMessage()}");
        }
    }

    /**
     * Ask Caddy whether it accepts the configuration on disk, with the binary
     * and the environment that will load it. Returns Caddy's error when it
     * does not. Returns null when it does, and also when the question could
     * not be asked or answered, so that a broken container is still restarted
     * as before.
     */
    private function caddyConfigError(Client $client, string $proxyUrl, string $containerId, string $configPath): ?string
    {
        try {
            $createResp = $client->post("{$proxyUrl}/containers/{$containerId}/exec", [
                'json' => [
                    'AttachStdout' => true,
                    'AttachStderr' => true,
                    'Cmd' => ['frankenphp', 'validate', '--config', $configPath],
                ],
            ]);
            $execId = json_decode($createResp->getBody()->getContents(), true)['Id'] ?? null;

            if (! $execId) {
                return null;
            }

            $startResp = $client->post("{$proxyUrl}/exec/{$execId}/start", [
                'json' => ['Detach' => false, 'Tty' => false],
            ]);
            $output = $startResp->getBody()->getContents();

            $inspectResp = $client->get("{$proxyUrl}/exec/{$execId}/json");
            $exitCode = json_decode($inspectResp->getBody()->getContents(), true)['ExitCode'] ?? null;
        } catch (\Exception $e) {
            Log::warning("Caddy configuration check could not run: {$e->getMessage()}");

            return null;
        }

        // Caddy exits with 1 when it refuses a configuration. Any other code
        // (0, killed, command missing) says nothing against the configuration.
        if ($exitCode !== 1 || str_contains($output, 'unknown command')) {
            return null;
        }

        return self::caddyErrorMessage($output);
    }

    /**
     * The reason Caddy gave, from the output of "validate". Caddy logs JSON
     * lines when it is not attached to a terminal; the Docker stream wraps
     * them in binary frame headers, which is why the output is searched and
     * not split into lines.
     */
    private static function caddyErrorMessage(string $output): string
    {
        if (preg_match_all('/\{"level":"error"[^\n]*?"msg":"((?:[^"\\\\]|\\\\.)*)"/', $output, $matches) > 0) {
            $message = json_decode('"'.end($matches[1]).'"');

            if (is_string($message) && $message !== '') {
                return Str::limit($message, 600);
            }
        }

        $printable = preg_replace('/[^\x20-\x7E\n]+/', ' ', $output) ?? '';
        $lines = array_values(array_filter(array_map(trim(...), explode("\n", $printable))));

        return Str::limit($lines === [] ? 'Caddy rejected the configuration.' : end($lines), 600);
    }

    /**
     * Graceful reload of Apache (in php-code-server container).
     */
    public function reloadApache(): bool
    {
        return $this->execInContainer(
            config('panel.php_code_server_container', 'php-code-server'),
            ['apachectl', 'graceful'],
            timeout: 90,
        );
    }

    /**
     * Reload a specific PHP-FPM service.
     *
     * The reload makes the master start over with the pools on disk. If it
     * cannot load them it ends, and every site of this PHP version with it, so
     * the pools are checked first and nothing is reloaded while php-fpm would
     * refuse them.
     */
    public function reloadPhpFpm(PhpVersion $phpVersion): bool
    {
        if (! app(PhpFpmPoolGuard::class)->ensureLoadable($phpVersion)) {
            return false;
        }

        return $this->execInContainer(
            config('panel.php_code_server_container', 'php-code-server'),
            ['service', $phpVersion->fpm_service_name, 'reload'],
            timeout: 90,
        );
    }

    /**
     * HTTP client for the Docker API, resolved through the container so tests can
     * replace it instead of reaching the real docker-socket-proxy.
     */
    private function dockerClient(int $timeout): Client
    {
        return app()->makeWith(Client::class, [
            'config' => ['connect_timeout' => 5, 'timeout' => $timeout] + PortainerHttpClient::directDockerOptions(),
        ]);
    }

    /**
     * Execute a command inside a Docker container via Portainer.
     *
     * @param  array<int, string>  $command
     */
    private function execInContainer(string $container, array $command, int $timeout = 60): bool
    {
        try {
            $result = $this->portainer->execInContainer($container, $command, $timeout);

            if ($result->isSuccessful()) {
                Log::info('Portainer exec succeeded: '.implode(' ', $command));

                return true;
            }

            Log::error('Portainer exec failed: '.$result->errorOutput);

            return false;
        } catch (\Exception $e) {
            Log::error("Portainer exec exception: {$e->getMessage()}");

            return false;
        }
    }
}
