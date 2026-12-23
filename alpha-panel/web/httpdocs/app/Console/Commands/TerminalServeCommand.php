<?php

namespace App\Console\Commands;

use App\Services\Terminal\TerminalProxyServer;
use Illuminate\Console\Command;

class TerminalServeCommand extends Command
{
    protected $signature = 'terminal:serve
        {--port=2999 : Port to listen on}
        {--host=127.0.0.1 : Address to listen on; the web server of the panel connects over loopback}';

    protected $description = 'Start the terminal WebSocket proxy server (run persistently via supervisor)';

    public function handle(TerminalProxyServer $server): int
    {
        $port = (int) $this->option('port');

        $server->setInfoLogger(function (string $message): void {
            $this->info($message);
        });

        $host = (string) $this->option('host');

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            $this->error('--host must be an IPv4 address.');

            return self::FAILURE;
        }

        return $server->run($port, $host);
    }
}
