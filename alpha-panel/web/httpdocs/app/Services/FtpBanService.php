<?php

namespace App\Services;

use App\Models\FtpBanWhitelist;
use App\Services\Portainer\ExecResult;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class FtpBanService
{
    private const CACHE_KEY = 'ftp:active_bans';

    private const CACHE_TTL = 30;

    public function __construct(
        private readonly PortainerService $portainer,
    ) {}

    /**
     * Get currently active FTP bans, enforcing the whitelist automatically.
     *
     * @return array<int, array{ip: string, since: string|null, rule: string|null, expires: string|null}>
     */
    public function getActiveBans(): array
    {
        /** @var array<int, array{ip: string, since: string|null, rule: string|null, expires: string|null}> $bans */
        $bans = Cache::remember(self::CACHE_KEY, self::CACHE_TTL, function (): array {
            // -v adds the reason and the expiry of every ban.
            $result = $this->execInFtpContainer(['ftpdctl', 'ban', 'info', '-v']);

            if (! $result->isSuccessful()) {
                Log::warning('FtpBanService: ftpdctl ban info failed', [
                    'exitCode' => $result->exitCode,
                    'error' => $result->errorOutput,
                ]);

                return [];
            }

            return $this->parseBanInfo($result->output);
        });

        $this->enforceWhitelist($bans);

        return $bans;
    }

    /**
     * Ban a host IP via ftpdctl. Throws if the IP is whitelisted.
     *
     * @throws \RuntimeException
     */
    public function banHost(string $ip): ExecResult
    {
        if (FtpBanWhitelist::isWhitelisted($ip)) {
            throw new \RuntimeException("Cannot ban whitelisted IP: {$ip}");
        }

        $result = $this->execInFtpContainer(['ftpdctl', 'ban', 'host', $ip]);

        $this->clearCache();

        Log::info('FtpBanService: banned host', ['ip' => $ip, 'exitCode' => $result->exitCode]);

        app(WebhookService::class)->dispatch('ftp.banned', ['ip' => $ip]);

        return $result;
    }

    /**
     * Permit (unban) a host IP via ftpdctl.
     */
    public function permitHost(string $ip): ExecResult
    {
        $result = $this->execInFtpContainer(['ftpdctl', 'permit', 'host', $ip]);

        $this->clearCache();

        Log::info('FtpBanService: permitted host', ['ip' => $ip, 'exitCode' => $result->exitCode]);

        return $result;
    }

    /**
     * Read the FTP ban log file.
     *
     * @return array<int, array{timestamp: string|null, message: string}>
     */
    public function getBanLog(int $lines = 100): array
    {
        // mod_ban logs "showing ban lists" for every `ftpdctl ban info`, which the
        // bans page runs twice a minute. They are dropped before the tail, or they
        // would push the real entries out of it.
        $result = $this->execInFtpContainer([
            'sh', '-c', 'grep -vF ": showing ban lists" /var/log/proftpd/ban.log | tail -n "$1"', 'sh', (string) $lines,
        ]);

        if (! $result->isSuccessful()) {
            Log::warning('FtpBanService: failed to read ban log', [
                'exitCode' => $result->exitCode,
                'error' => $result->errorOutput,
            ]);

            return [];
        }

        return $this->parseBanLog($result->output);
    }

    /**
     * Compare active bans against the whitelist and auto-permit any matches.
     *
     * @param  array<int, array{ip: string, since: string|null, rule: string|null, expires: string|null}>  &$bans
     */
    public function enforceWhitelist(array &$bans): int
    {
        if (empty($bans)) {
            return 0;
        }

        $whitelistedIps = FtpBanWhitelist::pluck('ip_address')->all();

        if (empty($whitelistedIps)) {
            return 0;
        }

        $permitted = 0;

        foreach ($bans as $index => $ban) {
            if (in_array($ban['ip'], $whitelistedIps, true)) {
                try {
                    $this->execInFtpContainer(['ftpdctl', 'permit', 'host', $ban['ip']]);
                    unset($bans[$index]);
                    $permitted++;

                    Log::info('FtpBanService: auto-permitted whitelisted IP', ['ip' => $ban['ip']]);
                } catch (\Throwable $e) {
                    Log::warning('FtpBanService: failed to auto-permit whitelisted IP', [
                        'ip' => $ban['ip'],
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        if ($permitted > 0) {
            $bans = array_values($bans);
            $this->clearCache();
        }

        return $permitted;
    }

    /**
     * Get all whitelist entries with their creators.
     *
     * @return Collection<int, FtpBanWhitelist>
     */
    public function getWhitelist(): Collection
    {
        return FtpBanWhitelist::with('creator')->get();
    }

    /**
     * Add an IP to the whitelist and auto-permit if currently banned.
     */
    public function addToWhitelist(string $ip, ?string $note, int $userId): FtpBanWhitelist
    {
        $entry = FtpBanWhitelist::create([
            'ip_address' => $ip,
            'note' => $note,
            'created_by' => $userId,
        ]);

        // Auto-permit if the IP is currently banned
        try {
            $this->execInFtpContainer(['ftpdctl', 'permit', 'host', $ip]);
            $this->clearCache();
        } catch (\Throwable $e) {
            Log::warning('FtpBanService: failed to auto-permit newly whitelisted IP', [
                'ip' => $ip,
                'error' => $e->getMessage(),
            ]);
        }

        Log::info('FtpBanService: added to whitelist', ['ip' => $ip, 'userId' => $userId]);

        return $entry;
    }

    /**
     * Remove an IP from the whitelist.
     */
    public function removeFromWhitelist(string $ip): void
    {
        FtpBanWhitelist::where('ip_address', $ip)->delete();

        Log::info('FtpBanService: removed from whitelist', ['ip' => $ip]);
    }

    /**
     * Parse the output of `ftpdctl ban info -v` into structured data.
     *
     * ftpdctl puts its own name in front of every line the server sends:
     *
     *     ftpdctl: Banned Hosts:
     *     ftpdctl:   203.0.113.7
     *     ftpdctl:     Reason: MaxLoginAttempts autoban at Tue Dec 22 16:48:26 2026
     *     ftpdctl:     Expires: Tue Dec 22 17:48:26 2026 (in 3540 seconds)
     *     ftpdctl:   198.51.100.23
     *     ftpdctl:     Reason: requested by 'root' on Tue Dec 22 16:48:46 2026
     *     ftpdctl:     Expires: never
     *
     * "Banned Users:" and "Banned Classes:" look the same and are left out. A ban
     * set by hand has no rule and never expires.
     *
     * @return array<int, array{ip: string, since: string|null, rule: string|null, expires: string|null}>
     */
    private function parseBanInfo(string $output): array
    {
        $bans = [];
        $inHostSection = false;
        $ip = null;

        foreach (explode("\n", $output) as $line) {
            $line = rtrim(Str::chopStart($line, 'ftpdctl: '));

            // Section titles start in the first column, their entries are indented.
            if (! str_starts_with($line, ' ')) {
                $inHostSection = $line === 'Banned Hosts:';

                continue;
            }

            if (! $inHostSection) {
                continue;
            }

            $text = ltrim($line);

            if (filter_var($text, FILTER_VALIDATE_IP) !== false) {
                $ip = $text;
                $bans[$ip] = ['ip' => $ip, 'since' => null, 'rule' => null, 'expires' => null];
            } elseif ($ip === null) {
                continue;
            } elseif (preg_match('/^Reason: (\S+) autoban at (.+)$/', $text, $matches) === 1) {
                $bans[$ip]['rule'] = $matches[1];
                $bans[$ip]['since'] = $this->toIso8601($matches[2]);
            } elseif (preg_match('/^Reason: requested by .+ on (.+)$/', $text, $matches) === 1) {
                $bans[$ip]['since'] = $this->toIso8601($matches[1]);
            } elseif (preg_match('/^Expires: (.+) \(in \d+ seconds\)$/', $text, $matches) === 1) {
                $bans[$ip]['expires'] = $this->toIso8601($matches[1]);
            }
        }

        return array_values($bans);
    }

    /**
     * ProFTPD prints times as "Tue Dec 22 16:48:26 2026", in the local time of the
     * FTP container. That is UTC: the image has no time zone data.
     */
    private function toIso8601(string $time): ?string
    {
        $date = \DateTimeImmutable::createFromFormat('!* M d H:i:s Y', $time, new \DateTimeZone('UTC'));

        return $date === false ? null : $date->format(DATE_ATOM);
    }

    /**
     * Parse ban log lines into structured entries.
     *
     * @return array<int, array{timestamp: string|null, message: string}>
     */
    private function parseBanLog(string $output): array
    {
        $entries = [];
        $lines = array_filter(explode("\n", $output), fn (string $line): bool => trim($line) !== '');

        foreach ($lines as $line) {
            $timestamp = null;
            $message = trim($line);

            // ProFTPD's own format, "2026-03-20 12:34:56,789 mod_ban/0.8[42]: ...",
            // or syslog style, "Mar 20 12:34:56 ..."
            if (preg_match('/^(\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}:\d{2})(?:,\d+)?\s+(.*)$/', $message, $matches)) {
                $timestamp = $matches[1];
                $message = $matches[2];
            } elseif (preg_match('/^([A-Z][a-z]{2}\s+\d{1,2}\s+\d{2}:\d{2}:\d{2})\s+(.*)$/', $message, $matches)) {
                $timestamp = $matches[1];
                $message = $matches[2];
            }

            $entries[] = [
                'timestamp' => $timestamp,
                'message' => $message,
            ];
        }

        return $entries;
    }

    /**
     * Run a command inside the FTP server container via Portainer.
     *
     * @param  array<int, string>  $command
     */
    private function execInFtpContainer(array $command): ExecResult
    {
        return $this->portainer->execInContainer(
            $this->containerName(),
            $command,
        );
    }

    private function containerName(): string
    {
        return (string) config('panel.ftp_container', 'ftp-server');
    }

    private function clearCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
