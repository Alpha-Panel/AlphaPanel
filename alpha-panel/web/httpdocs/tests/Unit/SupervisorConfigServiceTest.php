<?php

namespace Tests\Unit;

use App\Enums\SupervisorType;
use App\Models\Domain;
use App\Models\DomainSupervisor;
use App\Models\FtpUser;
use App\Services\PortainerService;
use App\Services\SupervisorConfigService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class SupervisorConfigServiceTest extends TestCase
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

    private function domain(string $fqdn = 'example.com', ?string $username = 'exampleuser'): Domain
    {
        $domain = new Domain(['fqdn' => $fqdn]);
        $domain->setRelation('ftpUser', $username === null ? null : new FtpUser(['username' => $username]));
        $domain->setRelation('parentDomain', null);

        return $domain;
    }

    private function program(SupervisorType $type, array $extra = []): DomainSupervisor
    {
        return new DomainSupervisor(['type' => $type, 'enabled' => true, 'num_procs' => 1, ...$extra]);
    }

    private function command(string $conf): string
    {
        $this->assertSame(1, preg_match('/^command=(.*)$/m', $conf, $match));

        return $match[1];
    }

    public function test_supervisord_opens_no_file_in_the_site_directory(): void
    {
        $conf = (new SupervisorConfigService)->buildConf($this->domain(), $this->program(SupervisorType::Queue));

        // supervisord opens a stdout_logfile as root and follows symlinks.
        $this->assertStringNotContainsString('stdout_logfile', $conf);
        $this->assertStringNotContainsString('stderr_logfile', $conf);
        $this->assertMatchesRegularExpression('/^user=exampleuser$/m', $conf);
        $this->assertStringContainsString("'/var/www/vhosts/example.com/httpdocs/storage/logs/worker.log'", $this->command($conf));
    }

    public function test_a_program_of_a_domain_without_an_account_has_no_user_line(): void
    {
        $conf = (new SupervisorConfigService)->buildConf($this->domain(username: null), $this->program(SupervisorType::Ssr));

        $this->assertStringNotContainsString('user=', $conf);
        $this->assertStringContainsString("'/usr/bin/env' 'node' '/var/www/vhosts/example.com/httpdocs/bootstrap/ssr/ssr.js'", $conf);
    }

    public function test_the_command_holds_nothing_supervisord_reads_as_a_comment_or_expands(): void
    {
        foreach (SupervisorType::cases() as $type) {
            $command = $this->command((new SupervisorConfigService)->buildConf(
                $this->domain(),
                $this->program($type, ['queue_names' => 'high,default', 'reverb_port' => 6001]),
            ));

            // A ";" or "#" after whitespace starts a comment, %(name)s is expanded.
            $this->assertDoesNotMatchRegularExpression('/\s[;#]/', $command, $type->value);
            $this->assertDoesNotMatchRegularExpression('/%(?!%)/', str_replace('%%', '', $command), $type->value);
        }
    }

    public function test_the_command_splits_back_into_the_launcher_the_log_and_the_program(): void
    {
        $this->needsShell();

        $command = $this->command((new SupervisorConfigService)->buildConf(
            $this->domain(),
            $this->program(SupervisorType::Queue, ['queue_names' => 'high,default']),
        ));

        // supervisord splits the value the way a shell splits a command line.
        $split = shell_exec('set -- '.$command.'; for a in "$@"; do printf "%s\\0" "$a"; done');
        $arguments = explode("\0", rtrim((string) $split, "\0"));

        $this->assertSame([
            '/bin/sh',
            '-c',
            SupervisorConfigService::LOGGING_LAUNCHER,
            '/var/www/vhosts/example.com/httpdocs/storage/logs/worker.log',
            '/usr/local/bin/php',
            '/var/www/vhosts/example.com/httpdocs/artisan',
            'queue:work',
            '--daemon',
            '--queue=high,default',
        ], $arguments);
    }

    public function test_reverb_listens_on_loopback_and_its_port(): void
    {
        $conf = (new SupervisorConfigService)->buildConf($this->domain(), $this->program(SupervisorType::Reverb, ['reverb_port' => 6001]));

        $this->assertStringContainsString("'reverb:start' '--host=127.0.0.1' '--port=6001'", $conf);
    }

    public function test_queue_names_with_other_characters_are_refused(): void
    {
        $this->expectException(\RuntimeException::class);

        (new SupervisorConfigService)->buildConf(
            $this->domain(),
            $this->program(SupervisorType::Queue, ['queue_names' => "default\nuser=root"]),
        );
    }

    public function test_the_launcher_appends_the_output_of_the_program_to_the_log(): void
    {
        $this->needsShell();
        $log = $this->scratch().'/worker.log';
        file_put_contents($log, "earlier\n");

        [$code] = $this->launch($log, ['/bin/sh', '-c', 'echo out; echo err >&2; exit 7']);

        $this->assertSame(7, $code);
        $this->assertSame("earlier\nout\nerr\n", file_get_contents($log));
    }

    public function test_the_launcher_does_not_write_through_a_link(): void
    {
        $this->needsShell();
        $dir = $this->scratch();
        file_put_contents($dir.'/other-file', "untouched\n");
        symlink($dir.'/other-file', $dir.'/worker.log');

        [$code, $output] = $this->launch($dir.'/worker.log', ['/bin/sh', '-c', 'echo injected']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Cannot write the log', $output);
        $this->assertSame("untouched\n", file_get_contents($dir.'/other-file'));
    }

    public function test_the_launcher_fails_on_its_own_when_the_log_directory_is_gone(): void
    {
        $this->needsShell();

        [$code, $output] = $this->launch($this->scratch().'/missing/worker.log', ['/bin/sh', '-c', 'echo never']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Cannot write the log', $output);
    }

    public function test_the_launcher_sets_a_large_log_aside(): void
    {
        $this->needsShell();
        $log = $this->scratch().'/worker.log';
        $handle = fopen($log, 'w');
        ftruncate($handle, 52428801);
        fclose($handle);

        [$code] = $this->launch($log, ['/bin/sh', '-c', 'echo fresh']);

        $this->assertSame(0, $code);
        $this->assertSame(52428801, filesize($log.'.1'));
        $this->assertSame("fresh\n", file_get_contents($log));
    }

    public function test_a_resync_rewrites_programs_and_stops_one_whose_account_is_gone(): void
    {
        $dir = $this->scratch();
        $tag = bin2hex(random_bytes(4));

        $withAccount = Domain::factory()->create(['fqdn' => "sup-a-{$tag}.test"]);
        FtpUser::create(['domain_id' => $withAccount->id, 'username' => "sup{$tag}", 'homedir' => $withAccount->getBasePath(), 'password' => 'x', 'uid' => random_int(40000, 59000), 'gid' => 40000, 'shell' => '/bin/bash']);
        $accountGone = Domain::factory()->create(['fqdn' => "sup-b-{$tag}.test"]);
        $rootProgram = Domain::factory()->create(['fqdn' => "sup-c-{$tag}.test"]);

        foreach ([$withAccount, $accountGone, $rootProgram] as $domain) {
            DomainSupervisor::create(['domain_id' => $domain->id, 'type' => SupervisorType::Queue, 'enabled' => true, 'num_procs' => 1]);
        }

        // As written by an earlier panel version: supervisord opens the log itself.
        file_put_contents("{$dir}/{$withAccount->fqdn}-queue.conf", "[program:a]\nstdout_logfile=/var/www/vhosts/x/storage/logs/worker.log\nuser=sup{$tag}");
        file_put_contents("{$dir}/{$accountGone->fqdn}-queue.conf", "[program:b]\nstdout_logfile=/x.log\nuser=removed{$tag}");
        file_put_contents("{$dir}/{$rootProgram->fqdn}-queue.conf", "[program:c]\nstdout_logfile=/x.log");

        $portainer = \Mockery::mock(PortainerService::class);
        $portainer->shouldNotReceive('execInContainer');
        $this->app->instance(PortainerService::class, $portainer);

        $service = new class($dir) extends SupervisorConfigService
        {
            public function __construct(private string $dir) {}

            protected function confDir(): string
            {
                return $this->dir;
            }
        };

        $result = ['written' => 0, 'failed' => []];
        foreach ([$withAccount, $accountGone, $rootProgram] as $domain) {
            $one = $service->resyncAll($domain->fqdn, apply: false);
            $result = ['written' => $result['written'] + $one['written'], 'failed' => $result['failed'] + $one['failed']];
        }

        $this->assertSame(2, $result['written']);
        $this->assertSame(["{$accountGone->fqdn}-queue.conf"], array_keys($result['failed']));

        $rewritten = (string) file_get_contents("{$dir}/{$withAccount->fqdn}-queue.conf");
        $this->assertStringNotContainsString('stdout_logfile', $rewritten);
        $this->assertMatchesRegularExpression("/^user=sup{$tag}$/m", $rewritten);

        // Not turned into a program that runs as root.
        $this->assertFileDoesNotExist("{$dir}/{$accountGone->fqdn}-queue.conf");

        $asRoot = (string) file_get_contents("{$dir}/{$rootProgram->fqdn}-queue.conf");
        $this->assertStringNotContainsString('stdout_logfile', $asRoot);
        $this->assertStringNotContainsString('user=', $asRoot);
    }

    private function needsShell(): void
    {
        if (PHP_OS_FAMILY !== 'Linux' || ! is_executable('/bin/sh')) {
            $this->markTestSkipped('Needs a Linux shell.');
        }
    }

    private function scratch(): string
    {
        $this->dir = realpath(sys_get_temp_dir()).'/ap-sup-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/bin', 0755, true);
        // The launcher waits before it gives up; the test does not have to.
        file_put_contents($this->dir.'/bin/sleep', "#!/bin/sh\nexit 0\n");
        chmod($this->dir.'/bin/sleep', 0755);

        return $this->dir;
    }

    /**
     * @param  list<string>  $program
     * @return array{0: int, 1: string}
     */
    private function launch(string $log, array $program): array
    {
        $process = proc_open(
            ['/bin/sh', '-c', SupervisorConfigService::LOGGING_LAUNCHER, $log, ...$program],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['PATH' => $this->dir.'/bin:'.getenv('PATH')],
        );
        $this->assertIsResource($process);

        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }
}
