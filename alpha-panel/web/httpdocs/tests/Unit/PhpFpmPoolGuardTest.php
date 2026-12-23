<?php

namespace Tests\Unit;

use App\Models\AuditLog;
use App\Models\PhpVersion;
use App\Services\Domain\PhpFpmPoolGuard;
use App\Services\Portainer\ExecResult;
use App\Services\PortainerService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Mockery;
use Tests\TestCase;

class PhpFpmPoolGuardTest extends TestCase
{
    use DatabaseTransactions;

    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null && is_dir($this->dir)) {
            exec('rm -rf '.escapeshellarg($this->dir));
        }

        parent::tearDown();
    }

    private function version(string $slug = '8.3'): PhpVersion
    {
        return new PhpVersion(['slug' => $slug, 'fpm_pool_dir' => "/etc/php/{$slug}/fpm/pool.d", 'fpm_service_name' => "php{$slug}-fpm"]);
    }

    private function guardAnswering(ExecResult|\Throwable $answer, ?array &$command = null): PhpFpmPoolGuard
    {
        $portainer = Mockery::mock(PortainerService::class);
        $expectation = $portainer->shouldReceive('execInContainer')->once()->withArgs(function (string $container, array $argv) use (&$command): bool {
            $command = $argv;

            return $container === 'php-code-server';
        });

        $answer instanceof \Throwable ? $expectation->andThrow($answer) : $expectation->andReturn($answer);

        return new PhpFpmPoolGuard($portainer);
    }

    public function test_it_checks_the_pools_of_that_php_version(): void
    {
        $guard = $this->guardAnswering(new ExecResult(0, '', ''), $command);

        $this->assertTrue($guard->ensureLoadable($this->version('8.3')));
        $this->assertSame(
            ['sh', '-c', PhpFpmPoolGuard::SCRIPT, 'sh', '/usr/sbin/php-fpm8.3', '/etc/php/8.3/fpm/php-fpm.conf', '/etc/php/8.3/fpm/pool.d'],
            $command,
        );
    }

    public function test_a_refused_configuration_is_reported_and_recorded(): void
    {
        $guard = $this->guardAnswering(new ExecResult(78, '', "ERROR: [/etc/php/8.3/fpm/php-fpm.conf:3] unknown entry 'nope'\n"));

        $this->assertFalse($guard->ensureLoadable($this->version()));
        $this->assertTrue(AuditLog::where('action', 'php_fpm_pool_guard')->where('summary', 'like', '%was not reloaded%')->exists());
    }

    public function test_a_disabled_pool_is_recorded_and_the_rest_may_be_loaded(): void
    {
        $guard = $this->guardAnswering(new ExecResult(
            0,
            "REPAIRED shop.example.conf /var/www/vhosts/shop.example/httpdocs/public\nDISABLED old.example.conf [pool old.example] cannot get uid for user 'gone'\n",
            '',
        ));

        $this->assertTrue($guard->ensureLoadable($this->version()));
        $this->assertSame(1, AuditLog::where('action', 'php_fpm_pool_guard')->where('summary', 'like', '%old.example.conf disabled%')->count());
        $this->assertFalse(AuditLog::where('action', 'php_fpm_pool_guard')->where('summary', 'like', '%shop.example%')->exists());
    }

    public function test_it_does_not_stand_in_the_way_when_nothing_can_be_checked(): void
    {
        $this->assertTrue($this->guardAnswering(new \RuntimeException('container not running'))->ensureLoadable($this->version()));
        // Not php-fpm's verdict: a missing shell, a signal, ...
        $this->assertTrue($this->guardAnswering(new ExecResult(127, '', 'sh: not found'))->ensureLoadable($this->version()));
    }

    public function test_a_version_with_an_unusual_name_or_pool_directory_is_not_checked(): void
    {
        $portainer = Mockery::mock(PortainerService::class);
        $portainer->shouldNotReceive('execInContainer');
        $guard = new PhpFpmPoolGuard($portainer);

        $this->assertTrue($guard->ensureLoadable(new PhpVersion(['slug' => '8.3; id', 'fpm_pool_dir' => '/etc/php/8.3/fpm/pool.d'])));
        $this->assertTrue($guard->ensureLoadable(new PhpVersion(['slug' => '8.3', 'fpm_pool_dir' => 'pool.d'])));
    }

    public function test_the_container_entrypoint_carries_the_same_script(): void
    {
        $entrypoint = base_path('../../../php-code-server/user-entrypoint.sh');
        if (! is_file($entrypoint)) {
            $this->markTestSkipped('The entrypoint is not part of this checkout.');
        }

        $this->assertSame(
            1,
            preg_match("/^FPM_POOL_GUARD=\\$\\(cat <<'GUARD'\\n(.*?)\\nGUARD\\n\\)\$/ms", (string) file_get_contents($entrypoint), $match),
            'The entrypoint no longer holds the pool guard.',
        );
        $this->assertSame(PhpFpmPoolGuard::SCRIPT, $match[1]);
    }

    /**
     * The script against a real php-fpm. Needs root, a php-fpm binary and an
     * unprivileged account with a uid between 1000 and 59999:
     *   ALPHAPANEL_TEST_PHP_FPM=/usr/sbin/php-fpm8.3 ALPHAPANEL_TEST_TENANT=someuser
     */
    public function test_with_a_real_php_fpm_one_bad_pool_no_longer_blocks_the_others(): void
    {
        $fpm = (string) getenv('ALPHAPANEL_TEST_PHP_FPM');
        $tenant = (string) getenv('ALPHAPANEL_TEST_TENANT');
        if ($fpm === '' || $tenant === '' || ! is_executable($fpm) || ! function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            $this->markTestSkipped('Needs root, ALPHAPANEL_TEST_PHP_FPM and ALPHAPANEL_TEST_TENANT.');
        }

        $dir = $this->dir = realpath(sys_get_temp_dir()).'/ap-fpm-'.bin2hex(random_bytes(6));
        mkdir($dir.'/pool.d', 0755, true);
        mkdir($dir.'/web/good/public', 0755, true);
        mkdir($dir.'/web/gone', 0755, true);
        mkdir($dir.'/web/linked', 0755, true);
        symlink($dir.'/web/nowhere', $dir.'/web/linked/httpdocs');
        exec('chown -R -h '.escapeshellarg($tenant).' '.escapeshellarg($dir.'/web'));
        chmod($dir, 0755);

        file_put_contents($dir.'/fpm.conf', "[global]\npid = {$dir}/fpm.pid\nerror_log = {$dir}/fpm.log\ninclude={$dir}/pool.d/*.conf\n");
        $pool = fn (string $name, string $user, string $chdir): int|false => file_put_contents(
            "{$dir}/pool.d/{$name}.conf",
            "[{$name}]\nuser = {$user}\ngroup = www-data\nlisten = {$dir}/{$name}.sock\npm = ondemand\npm.max_children = 2\nchdir = {$chdir}\n",
        );
        $pool('good.example', $tenant, "{$dir}/web/good/public");
        $pool('gone.example', $tenant, "{$dir}/web/gone/httpdocs/public");
        $pool('linked.example', $tenant, "{$dir}/web/linked/httpdocs/public");
        $pool('stale.example', 'ap_no_such_account', "{$dir}/web/good/public");
        $pool('nouser.example', '', "{$dir}/web/good/public");
        $pool('root.example', 'root', "{$dir}/web/good/public");
        $pool('system.example', 'www-data', "{$dir}/web/not-there");

        [$code, $output] = $this->run_script($fpm, "{$dir}/fpm.conf", "{$dir}/pool.d");

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString("REPAIRED gone.example.conf {$dir}/web/gone/httpdocs/public", $output);
        $this->assertSame($tenant, posix_getpwuid(fileowner("{$dir}/web/gone/httpdocs/public"))['name']);
        $this->assertDirectoryDoesNotExist("{$dir}/web/nowhere");

        $left = array_map('basename', glob("{$dir}/pool.d/*.conf") ?: []);
        sort($left);
        $this->assertSame(['gone.example.conf', 'good.example.conf'], $left);
        foreach (['linked', 'stale', 'nouser', 'root', 'system'] as $name) {
            $this->assertFileExists("{$dir}/pool.d/{$name}.example.conf.disabled");
            $this->assertStringContainsString("DISABLED {$name}.example.conf ", $output);
        }

        // php-fpm really starts with what is left.
        exec('timeout 3 '.escapeshellarg($fpm).' --nodaemonize --fpm-config '.escapeshellarg("{$dir}/fpm.conf").' 2>&1', $lines, $status);
        $this->assertSame(124, $status, implode("\n", $lines));
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function run_script(string ...$arguments): array
    {
        $process = proc_open(['/bin/sh', '-c', PhpFpmPoolGuard::SCRIPT, 'sh', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);

        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }
}
