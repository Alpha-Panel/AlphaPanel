<?php

namespace Tests\Unit;

use Tests\TestCase;
use ZipArchive;

/**
 * Exercises the standalone fm-worker.php script directly via the PHP CLI,
 * without runuser. This proves the worker logic (path traversal, list, read,
 * write, mkdir, delete, rename, chmod, compress, decompress) is correct
 * independently of the LocalDomainFileManagerService wrapper.
 */
class FileManagerWorkerTest extends TestCase
{
    private string $tmpRoot;

    private string $workerPath;

    private string $phpBin;

    private ?string $outside = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workerPath = base_path('scripts/fm-worker.php');
        $this->assertFileExists($this->workerPath);

        $this->phpBin = $this->resolvePhpBinary();
        $this->tmpRoot = $this->workerRootParent().'/fm-worker-test-'.bin2hex(random_bytes(6));

        if (! mkdir($this->tmpRoot, 0755, true)) {
            $this->fail("Failed to create tmp root: {$this->tmpRoot}");
        }
    }

    /**
     * Where the worker agrees to work: anywhere on Windows, and only below
     * /var/www/vhosts/ elsewhere.
     */
    private function workerRootParent(): string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return sys_get_temp_dir();
        }

        if (! is_dir('/var/www/vhosts') || ! is_writable('/var/www/vhosts')) {
            $this->markTestSkipped('The worker only serves /var/www/vhosts/, which is not available here.');
        }

        return '/var/www/vhosts';
    }

    protected function tearDown(): void
    {
        $this->rmrf($this->tmpRoot);
        if ($this->outside !== null) {
            $this->rmrf($this->outside);
        }

        parent::tearDown();
    }

    public function test_list_returns_sorted_entries(): void
    {
        file_put_contents($this->tmpRoot.'/b.txt', 'b');
        file_put_contents($this->tmpRoot.'/a.txt', 'a');
        mkdir($this->tmpRoot.'/sub');

        $out = $this->invoke(['--action=list', '--path=']);
        $items = json_decode($out['stdout'], true);

        $this->assertSame(0, $out['exit']);
        $this->assertIsArray($items);
        $this->assertCount(3, $items);
        // Directories first, then files alphabetically.
        $this->assertSame('sub', $items[0]['name']);
        $this->assertSame('directory', $items[0]['type']);
        $this->assertSame('a.txt', $items[1]['name']);
        $this->assertSame('b.txt', $items[2]['name']);
    }

    public function test_write_then_read_roundtrip(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('proc_open pipes do CRLF translation on Windows — production target is Linux.');
        }

        $payload = "hello\nworld";

        $w = $this->invoke(['--action=write', '--path=hello.txt'], $payload);
        $this->assertSame(0, $w['exit'], $w['stderr']);

        $r = $this->invoke(['--action=read', '--path=hello.txt']);
        $this->assertSame(0, $r['exit']);
        $this->assertSame($payload, $r['stdout']);
    }

    public function test_mkdir_and_delete(): void
    {
        $m = $this->invoke(['--action=mkdir', '--path=nested/inner']);
        $this->assertSame(0, $m['exit'], $m['stderr']);
        $this->assertDirectoryExists($this->tmpRoot.'/nested/inner');

        $d = $this->invoke(['--action=delete', '--paths='.json_encode(['nested'])]);
        $this->assertSame(0, $d['exit'], $d['stderr']);
        $this->assertDirectoryDoesNotExist($this->tmpRoot.'/nested');
    }

    public function test_rename(): void
    {
        file_put_contents($this->tmpRoot.'/old.txt', 'x');

        $r = $this->invoke(['--action=rename', '--from=old.txt', '--to=new.txt']);
        $this->assertSame(0, $r['exit'], $r['stderr']);
        $this->assertFileDoesNotExist($this->tmpRoot.'/old.txt');
        $this->assertFileExists($this->tmpRoot.'/new.txt');
    }

    public function test_chmod_changes_mode(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('PHP chmod on Windows only toggles read-only bit; Unix perms not supported.');
        }

        file_put_contents($this->tmpRoot.'/f.txt', 'x');
        chmod($this->tmpRoot.'/f.txt', 0644);

        $r = $this->invoke(['--action=chmod', '--path=f.txt', '--mode=600']);
        $this->assertSame(0, $r['exit'], $r['stderr']);
        $this->assertSame('0600', sprintf('%04o', fileperms($this->tmpRoot.'/f.txt') & 07777));
    }

    public function test_compress_then_decompress_roundtrip(): void
    {
        mkdir($this->tmpRoot.'/src');
        file_put_contents($this->tmpRoot.'/src/one.txt', 'one');
        file_put_contents($this->tmpRoot.'/src/two.txt', 'two');

        $c = $this->invoke([
            '--action=compress',
            '--paths='.json_encode(['src']),
            '--zip=archive.zip',
        ]);
        $this->assertSame(0, $c['exit'], $c['stderr']);
        $this->assertFileExists($this->tmpRoot.'/archive.zip');

        mkdir($this->tmpRoot.'/out');
        $d = $this->invoke([
            '--action=decompress',
            '--zip=archive.zip',
            '--dest=out',
        ]);
        $this->assertSame(0, $d['exit'], $d['stderr']);
        $this->assertFileExists($this->tmpRoot.'/out/src/one.txt');
        $this->assertSame('one', file_get_contents($this->tmpRoot.'/out/src/one.txt'));
        $this->assertSame('two', file_get_contents($this->tmpRoot.'/out/src/two.txt'));
    }

    public function test_path_traversal_is_rejected(): void
    {
        $r = $this->invoke(['--action=read', '--path=../etc/passwd']);
        // Normalized to "etc/passwd" → not found.
        $this->assertNotSame(0, $r['exit']);
    }

    public function test_zip_slip_entries_are_skipped(): void
    {
        $maliciousZip = $this->tmpRoot.'/evil.zip';
        $zip = new ZipArchive;
        $zip->open($maliciousZip, ZipArchive::CREATE);
        $zip->addFromString('../escape.txt', 'pwned');
        $zip->addFromString('safe.txt', 'fine');
        $zip->close();

        mkdir($this->tmpRoot.'/extract');
        $r = $this->invoke([
            '--action=decompress',
            '--zip=evil.zip',
            '--dest=extract',
        ]);
        $this->assertSame(0, $r['exit'], $r['stderr']);
        $this->assertFileExists($this->tmpRoot.'/extract/safe.txt');
        $this->assertFileDoesNotExist($this->tmpRoot.'/escape.txt');
    }

    public function test_compress_stores_a_link_as_a_link(): void
    {
        $outside = $this->outsideFile('kept-outside-the-site');

        mkdir($this->tmpRoot.'/site');
        file_put_contents($this->tmpRoot.'/site/index.html', 'page');
        symlink($outside, $this->tmpRoot.'/site/to-file');
        symlink('/proc/self/environ', $this->tmpRoot.'/site/to-environment');
        symlink(dirname($outside), $this->tmpRoot.'/site/to-directory');

        $c = $this->invoke(
            ['--action=compress', '--paths='.json_encode(['site']), '--zip=site.zip'],
            environment: ['WORKER_TEST_SECRET' => 'kept-in-the-environment'],
        );
        $this->assertSame(0, $c['exit'], $c['stderr']);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->tmpRoot.'/site.zip'));
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();

        $this->assertSame('page', $entries['site/index.html']);
        // What the link says, not what it leads to.
        $this->assertSame($outside, $entries['site/to-file']);
        $this->assertSame('/proc/self/environ', $entries['site/to-environment']);
        $this->assertSame(dirname($outside), $entries['site/to-directory']);
        $this->assertStringNotContainsString('kept-outside-the-site', implode('', $entries));
        $this->assertStringNotContainsString('kept-in-the-environment', implode('', $entries));
    }

    public function test_decompress_puts_back_links_that_stay_inside_the_site(): void
    {
        mkdir($this->tmpRoot.'/site/public', 0755, true);
        mkdir($this->tmpRoot.'/site/storage/app/public', 0755, true);
        file_put_contents($this->tmpRoot.'/site/storage/app/public/logo.txt', 'logo');
        symlink('../storage/app/public', $this->tmpRoot.'/site/public/storage');
        symlink($this->tmpRoot.'/site/storage', $this->tmpRoot.'/site/absolute');

        $c = $this->invoke(['--action=compress', '--paths='.json_encode(['site']), '--zip=site.zip']);
        $this->assertSame(0, $c['exit'], $c['stderr']);

        $d = $this->invoke(['--action=decompress', '--zip=site.zip', '--dest=copy']);
        $this->assertSame(0, $d['exit'], $d['stderr']);
        $this->assertStringNotContainsString('left out', $d['stderr']);

        $this->assertTrue(is_link($this->tmpRoot.'/copy/site/public/storage'));
        $this->assertSame('../storage/app/public', readlink($this->tmpRoot.'/copy/site/public/storage'));
        $this->assertSame('logo', file_get_contents($this->tmpRoot.'/copy/site/public/storage/logo.txt'));
        $this->assertTrue(is_link($this->tmpRoot.'/copy/site/absolute'));
        $this->assertSame($this->tmpRoot.'/site/storage', readlink($this->tmpRoot.'/copy/site/absolute'));
    }

    public function test_decompress_leaves_out_links_that_leave_the_site(): void
    {
        $outside = $this->outsideFile('kept-outside-the-site');

        $archive = new ZipArchive;
        $archive->open($this->tmpRoot.'/links.zip', ZipArchive::CREATE);
        $archive->addFromString('page.txt', 'page');
        $links = [
            'to-file' => $outside,
            'to-directory' => dirname($outside),
            'to-environment' => '/proc/self/environ',
            'climbing' => '../../../etc/passwd',
            // Each of these two stays inside when read as text; followed one
            // after the other they end up above the site.
            'a/b/c/up' => '../../..',
            'above' => 'a/b/c/up/../..',
        ];
        foreach ($links as $name => $target) {
            $archive->addFromString($name, $target);
            $archive->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0120777 << 16);
        }
        // A file below a link that was left out lands in the site.
        $archive->addFromString('to-directory/planted.txt', 'planted');
        $archive->close();

        $d = $this->invoke(['--action=decompress', '--zip=links.zip', '--dest=out']);

        $this->assertSame(0, $d['exit'], $d['stderr']);
        $this->assertStringContainsString('5 link(s) pointing outside the site were left out', $d['stderr']);
        $this->assertSame('page', file_get_contents($this->tmpRoot.'/out/page.txt'));

        foreach (['to-file', 'to-environment', 'climbing', 'above'] as $name) {
            $this->assertFalse(is_link($this->tmpRoot.'/out/'.$name), $name);
            $this->assertFileDoesNotExist($this->tmpRoot.'/out/'.$name);
        }
        $this->assertTrue(is_link($this->tmpRoot.'/out/a/b/c/up'));
        $this->assertFalse(is_link($this->tmpRoot.'/out/to-directory'));
        $this->assertSame('planted', file_get_contents($this->tmpRoot.'/out/to-directory/planted.txt'));
        $this->assertFileDoesNotExist(dirname($outside).'/planted.txt');
        $this->assertSame('kept-outside-the-site', file_get_contents($outside));
    }

    public function test_decompress_reports_many_left_out_links_in_one_short_line(): void
    {
        $archive = new ZipArchive;
        $archive->open($this->tmpRoot.'/many.zip', ZipArchive::CREATE);
        for ($i = 0; $i < 3000; $i++) {
            $name = 'link-'.$i.'-'.str_repeat('x', 200);
            $archive->addFromString($name, '/etc/passwd');
            $archive->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0120777 << 16);
        }
        $archive->close();

        $d = $this->invoke(['--action=decompress', '--zip=many.zip', '--dest=out']);

        $this->assertSame(0, $d['exit'], $d['stderr']);
        $this->assertSame(1, preg_match('/^3000 link\(s\).*$/m', $d['stderr'], $line), $d['stderr']);
        $this->assertLessThan(800, strlen($line[0]));
        $this->assertSame(['.', '..'], scandir($this->tmpRoot.'/out'));
    }

    public function test_decompress_creates_the_directories_an_archive_does_not_list(): void
    {
        $archive = new ZipArchive;
        $archive->open($this->tmpRoot.'/flat.zip', ZipArchive::CREATE);
        $archive->addFromString('one/two/three.txt', 'three');
        $archive->close();

        $d = $this->invoke(['--action=decompress', '--zip=flat.zip', '--dest=new/place']);

        $this->assertSame(0, $d['exit'], $d['stderr']);
        $this->assertSame('three', file_get_contents($this->tmpRoot.'/new/place/one/two/three.txt'));
    }

    public function test_decompress_does_not_write_below_a_link_that_leaves_the_site(): void
    {
        $outside = $this->outsideFile('kept-outside-the-site');
        mkdir($this->tmpRoot.'/out');
        symlink(dirname($outside), $this->tmpRoot.'/out/elsewhere');

        $archive = new ZipArchive;
        $archive->open($this->tmpRoot.'/below.zip', ZipArchive::CREATE);
        $archive->addFromString('elsewhere/sub/planted.txt', 'planted');
        $archive->addFromString('elsewhere/planted.txt', 'planted');
        $archive->close();

        $d = $this->invoke(['--action=decompress', '--zip=below.zip', '--dest=out']);

        $this->assertNotSame(0, $d['exit']);
        $this->assertFileDoesNotExist(dirname($outside).'/planted.txt');
        $this->assertDirectoryDoesNotExist(dirname($outside).'/sub');
    }

    public function test_deleting_or_renaming_a_link_leaves_what_it_points_to(): void
    {
        $outside = $this->outsideFile('kept-outside-the-site');

        mkdir($this->tmpRoot.'/storage/app/public', 0755, true);
        mkdir($this->tmpRoot.'/public');
        file_put_contents($this->tmpRoot.'/storage/app/public/upload.txt', 'upload');
        symlink('../storage/app/public', $this->tmpRoot.'/public/storage');
        symlink('../storage/app/public', $this->tmpRoot.'/public/media');
        symlink($outside, $this->tmpRoot.'/public/leaving');
        symlink('nowhere', $this->tmpRoot.'/public/dangling');

        $rename = $this->invoke(['--action=rename', '--from=public/media', '--to=public/files']);
        $delete = $this->invoke([
            '--action=delete',
            '--paths='.json_encode(['public/storage', 'public/leaving', 'public/dangling']),
        ]);

        $this->assertSame(0, $rename['exit'], $rename['stderr']);
        $this->assertSame(0, $delete['exit'], $delete['stderr']);

        $this->assertTrue(is_link($this->tmpRoot.'/public/files'));
        $this->assertSame('../storage/app/public', readlink($this->tmpRoot.'/public/files'));
        $this->assertFalse(is_link($this->tmpRoot.'/public/media'));
        foreach (['storage', 'leaving', 'dangling'] as $name) {
            $this->assertFalse(is_link($this->tmpRoot.'/public/'.$name), $name);
        }
        $this->assertSame('upload', file_get_contents($this->tmpRoot.'/storage/app/public/upload.txt'));
        $this->assertSame('kept-outside-the-site', file_get_contents($outside));
    }

    public function test_nothing_is_deleted_or_renamed_below_a_link_that_leaves_the_site(): void
    {
        $outside = $this->outsideFile('kept-outside-the-site');
        symlink(dirname($outside), $this->tmpRoot.'/elsewhere');

        $delete = $this->invoke(['--action=delete', '--paths='.json_encode(['elsewhere/secret.txt'])]);
        $rename = $this->invoke(['--action=rename', '--from=elsewhere/secret.txt', '--to=taken.txt']);

        $this->assertNotSame(0, $delete['exit']);
        $this->assertNotSame(0, $rename['exit']);
        $this->assertSame('kept-outside-the-site', file_get_contents($outside));
        $this->assertFileDoesNotExist($this->tmpRoot.'/taken.txt');
    }

    public function test_nothing_is_written_through_a_link_that_points_at_nothing(): void
    {
        $outside = $this->outsideFile(null);

        symlink($outside, $this->tmpRoot.'/new.txt');
        file_put_contents($this->tmpRoot.'/upload.tmp', 'uploaded');
        $archive = new ZipArchive;
        $archive->open($this->tmpRoot.'/archive.zip', ZipArchive::CREATE);
        $archive->addFromString('new.txt', 'extracted');
        $archive->close();

        $write = $this->invoke(['--action=write', '--path=new.txt'], 'written');
        $upload = $this->invoke(['--action=move-uploaded', '--src='.$this->tmpRoot.'/upload.tmp', '--dest=new.txt']);
        $extract = $this->invoke(['--action=decompress', '--zip=archive.zip', '--dest=']);

        $this->assertNotSame(0, $write['exit']);
        $this->assertNotSame(0, $upload['exit']);
        $this->assertNotSame(0, $extract['exit']);
        $this->assertFileDoesNotExist($outside);
    }

    public function test_nothing_is_read_or_written_through_a_link_that_leaves_the_site(): void
    {
        $outside = $this->outsideFile('kept-outside-the-site');
        symlink($outside, $this->tmpRoot.'/link.txt');
        symlink(dirname($outside), $this->tmpRoot.'/link-dir');

        $read = $this->invoke(['--action=read', '--path=link.txt']);
        $write = $this->invoke(['--action=write', '--path=link.txt'], 'overwritten');
        $below = $this->invoke(['--action=write', '--path=link-dir/planted.txt'], 'planted');
        $list = $this->invoke(['--action=list', '--path=link-dir']);

        $this->assertNotSame(0, $read['exit']);
        $this->assertStringNotContainsString('kept-outside-the-site', $read['stdout']);
        $this->assertNotSame(0, $write['exit']);
        $this->assertNotSame(0, $below['exit']);
        $this->assertNotSame(0, $list['exit']);
        $this->assertSame('kept-outside-the-site', file_get_contents($outside));
        $this->assertFileDoesNotExist(dirname($outside).'/planted.txt');
    }

    public function test_exists_returns_correct_flag(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Windows dirname/realpath path quirks; production target is Linux.');
        }

        file_put_contents($this->tmpRoot.'/yes.txt', 'x');

        $r1 = $this->invoke(['--action=exists', '--path=yes.txt']);
        $this->assertSame('1', $r1['stdout']);

        $r2 = $this->invoke(['--action=exists', '--path=nope.txt']);
        $this->assertSame('0', $r2['stdout']);
    }

    /**
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function invoke(array $extraArgs, ?string $stdin = null, array $environment = []): array
    {
        $cmd = [
            $this->phpBin,
            $this->workerPath,
            '--root='.$this->tmpRoot,
        ];

        foreach ($extraArgs as $a) {
            $cmd[] = $a;
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($cmd, $descriptors, $pipes, null, $environment === [] ? null : [...getenv(), ...$environment]);
        $this->assertIsResource($process);

        if ($stdin !== null) {
            fwrite($pipes[0], $stdin);
        }
        fclose($pipes[0]);

        // Not "?:", which also turns the answer "0" into an empty string.
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exit = proc_close($process);

        return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /**
     * A path next to the site, not in it: a file with the given content, or a
     * name that nothing has when the content is null. Removed with the test.
     */
    private function outsideFile(?string $content): string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Links need extra rights on Windows; the worker runs on Linux.');
        }

        $directory = $this->tmpRoot.'-outside';
        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }
        $this->outside = $directory;

        $path = $directory.'/'.($content === null ? 'missing.txt' : 'secret.txt');
        if ($content !== null) {
            file_put_contents($path, $content);
        }

        return $path;
    }

    private function resolvePhpBinary(): string
    {
        foreach (['/usr/local/bin/php', '/usr/bin/php', PHP_BINARY] as $candidate) {
            if ($candidate && is_executable($candidate)) {
                return $candidate;
            }
        }

        $this->markTestSkipped('PHP CLI binary not found.');
    }

    private function rmrf(string $path): void
    {
        if (! file_exists($path) && ! is_link($path)) {
            return;
        }

        if (is_dir($path) && ! is_link($path)) {
            foreach (scandir($path) ?: [] as $e) {
                if ($e === '.' || $e === '..') {
                    continue;
                }
                $this->rmrf($path.'/'.$e);
            }
            @rmdir($path);

            return;
        }

        @unlink($path);
    }
}
