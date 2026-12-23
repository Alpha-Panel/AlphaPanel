<?php

namespace Tests\Unit;

use App\Services\Domain\DomainDirectoryService;
use PHPUnit\Framework\TestCase;

/**
 * Runs the directory script for real: what it creates depends on how the shell
 * and realpath treat the path, which a mocked exec call cannot show.
 */
class SafeOwnershipScriptTest extends TestCase
{
    private string $dir;

    private string $owner;

    protected function setUp(): void
    {
        parent::setUp();

        if (PHP_OS_FAMILY !== 'Linux' || ! is_executable('/bin/sh') || trim((string) shell_exec('command -v realpath 2>/dev/null')) === '') {
            $this->markTestSkipped('Needs a Linux shell with realpath.');
        }

        $this->owner = trim((string) shell_exec('id -un')).':'.trim((string) shell_exec('id -gn'));
        $this->dir = realpath(sys_get_temp_dir()).'/ap-own-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/site', 0755, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir) && is_dir($this->dir)) {
            exec('rm -rf '.escapeshellarg($this->dir));
        }

        parent::tearDown();
    }

    public function test_a_web_root_written_with_extra_slashes_is_created(): void
    {
        $base = $this->dir.'/site';

        [$code, $output] = $this->run_script($base, [
            $base.'/httpdocs/public/',
            $base.'//httpdocs//double',
            $base.'/./httpdocs/dot',
            $base.'/logs',
        ]);

        $this->assertSame(0, $code, $output);
        $this->assertDirectoryExists($base.'/httpdocs/public');
        $this->assertDirectoryExists($base.'/httpdocs/double');
        $this->assertDirectoryExists($base.'/httpdocs/dot');
        $this->assertDirectoryExists($base.'/logs');
    }

    public function test_a_directory_behind_a_symlink_is_not_created(): void
    {
        $base = $this->dir.'/site';
        mkdir($this->dir.'/elsewhere');
        symlink($this->dir.'/elsewhere', $base.'/httpdocs');

        [$code, $output] = $this->run_script($base, [$base.'/httpdocs/public', $base.'/httpdocs//public/']);

        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('a path component is a symlink', $output);
        $this->assertDirectoryDoesNotExist($this->dir.'/elsewhere/public');
    }

    public function test_ownership_is_not_changed_through_a_symlinked_base(): void
    {
        mkdir($this->dir.'/real');
        symlink($this->dir.'/real', $this->dir.'/linked');

        [$code, $output] = $this->run_script($this->dir.'/linked', []);

        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('not a canonical directory', $output);
    }

    /**
     * @param  list<string>  $targets
     * @return array{0: int, 1: string}
     */
    private function run_script(string $base, array $targets): array
    {
        $process = proc_open(
            ['/bin/sh', '-c', DomainDirectoryService::SAFE_OWNERSHIP_SCRIPT, 'sh', $base, $this->owner, ...$targets],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);

        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }
}
