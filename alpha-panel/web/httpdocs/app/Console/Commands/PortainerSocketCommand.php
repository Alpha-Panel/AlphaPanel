<?php

namespace App\Console\Commands;

use App\Services\Portainer\PortainerHttpClient;
use Illuminate\Console\Command;
use Throwable;

class PortainerSocketCommand extends Command
{
    /**
     * Where docker-compose.yaml mounts the docker_api volume in the portainer
     * service; its DOCKER_HOST there names the same socket.
     */
    public const SOCKET_URL = 'unix:///run/docker-api/docker.sock';

    protected $signature = 'panel:portainer-socket
        {--dry-run : Report which Docker endpoint the environment uses, change nothing}';

    protected $description = 'Move the Portainer environment of the panel from tcp://docker-socket-proxy:2375, which no longer listens, to the Unix socket of the proxy (an agent environment is left as it is)';

    public function handle(PortainerHttpClient $http): int
    {
        $id = $http->endpointId();
        $environment = $http->portainerApiUrl("/api/endpoints/{$id}");

        try {
            $response = $http->request()->get($environment);
        } catch (Throwable $e) {
            $this->error("Portainer did not answer: {$e->getMessage()}");

            return self::FAILURE;
        }

        if (! $response->successful()) {
            $this->error("Portainer answered {$response->status()} for environment {$id}. Check PORTAINER_API_KEY and PORTAINER_ENDPOINT_ID.");

            return self::FAILURE;
        }

        $current = (string) $response->json('URL');

        if (! self::isSocketProxyTcpUrl($current)) {
            $this->info("Environment {$id} uses {$current}: nothing to change.");

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->line("Environment {$id} uses {$current}, where nothing listens any more. Run again without --dry-run to move it to ".self::SOCKET_URL.'.');

            return self::SUCCESS;
        }

        try {
            $update = $http->request()->put($environment, ['URL' => self::SOCKET_URL]);

            if (! $update->successful()) {
                $this->error("Portainer refused the change: {$update->status()} {$update->body()}");

                return self::FAILURE;
            }

            if ($this->answers($http)) {
                $this->info("Environment {$id} now uses ".self::SOCKET_URL.'.');

                return self::SUCCESS;
            }

            $http->request()->put($environment, ['URL' => $current]);
        } catch (Throwable $e) {
            $this->error("The change was interrupted, check the URL of environment {$id} in Portainer: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->error("Portainer cannot reach the socket, environment {$id} was set back to {$current}. Run `docker compose up -d` first: the portainer container needs the docker_api volume.");

        return self::FAILURE;
    }

    /**
     * The address the proxy used to listen on, as Portainer stores it.
     */
    public static function isSocketProxyTcpUrl(string $url): bool
    {
        return preg_match('#\Atcp://docker-socket-proxy(:\d+)?/?\z#i', $url) === 1;
    }

    /**
     * Whether Docker answers through the environment as it is configured now.
     */
    private function answers(PortainerHttpClient $http): bool
    {
        try {
            return $http->request(15)->get($http->dockerApiUrl('/version'))->successful();
        } catch (Throwable) {
            return false;
        }
    }
}
