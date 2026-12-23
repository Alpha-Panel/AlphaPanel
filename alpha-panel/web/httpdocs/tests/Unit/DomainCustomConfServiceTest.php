<?php

namespace Tests\Unit;

use App\Models\Domain;
use App\Services\Domain\DomainCustomConfService;
use App\Services\ReloadService;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Mockery\MockInterface;
use Tests\TestCase;

class DomainCustomConfServiceTest extends TestCase
{
    private string $sitesBase;

    private Domain $domain;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sitesBase = sys_get_temp_dir().'/custom-conf-test-'.bin2hex(random_bytes(6));
        config(['panel.caddy_sites_base' => $this->sitesBase]);

        $this->domain = new Domain(['fqdn' => 'example.com']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->sitesBase);

        parent::tearDown();
    }

    public function test_it_keeps_the_new_content_when_caddy_accepts_it(): void
    {
        $this->reloadAnswers(reloaded: true);

        $this->service()->save($this->domain, 'header X-Test 1');

        $this->assertSame('header X-Test 1', $this->service()->read($this->domain));
    }

    public function test_it_puts_the_previous_content_back_when_caddy_rejects_the_new_one(): void
    {
        $this->writeExisting('header X-Old 1');
        $this->reloadAnswers(reloaded: false, configError: 'adapting config using caddyfile: /etc/frankenphp/sites-enabled/example.com/custom.conf:1: unrecognized directive: foo, import chain [\'/etc/frankenphp/Caddyfile:120 (import)\']');

        try {
            $this->service()->save($this->domain, 'foo bar');
            $this->fail('The rejected configuration was saved.');
        } catch (ValidationException $e) {
            $message = $e->errors()['content'][0];
        }

        $this->assertSame('header X-Old 1', $this->service()->read($this->domain));
        $this->assertSame('Caddy rejected the configuration, so the previous version was kept: custom.conf:1: unrecognized directive: foo', $message);
    }

    public function test_an_error_that_does_not_name_this_file_is_not_shown(): void
    {
        $this->writeExisting('header X-Old 1');
        $this->reloadAnswers(reloaded: false, configError: 'loading http app module: provision http: server srv0: setting up route handlers: route 12: loading handler modules: compiling matcher regexp [: error parsing regexp');

        try {
            $this->service()->save($this->domain, '@m path_regexp [');
            $this->fail('The rejected configuration was saved.');
        } catch (ValidationException $e) {
            $message = $e->errors()['content'][0];
        }

        $this->assertSame('header X-Old 1', $this->service()->read($this->domain));
        $this->assertStringNotContainsString('srv0', $message);
        $this->assertStringContainsString('the previous version was kept', $message);
    }

    public function test_a_first_save_that_caddy_rejects_leaves_an_empty_file(): void
    {
        $this->reloadAnswers(reloaded: false, configError: 'adapting config using caddyfile: /etc/frankenphp/sites-enabled/example.com/custom.conf:1: unrecognized directive: foo');

        try {
            $this->service()->save($this->domain, 'foo bar');
            $this->fail('The rejected configuration was saved.');
        } catch (ValidationException) {
        }

        $this->assertSame('', $this->service()->read($this->domain));
    }

    public function test_a_reload_that_failed_for_another_reason_does_not_undo_the_save(): void
    {
        $this->reloadAnswers(reloaded: false);

        $this->service()->save($this->domain, 'header X-Test 1');

        $this->assertSame('header X-Test 1', $this->service()->read($this->domain));
    }

    private function service(): DomainCustomConfService
    {
        return app(DomainCustomConfService::class);
    }

    private function writeExisting(string $content): void
    {
        File::ensureDirectoryExists($this->sitesBase.'/example.com');
        File::put($this->sitesBase.'/example.com/custom.conf', $content);
    }

    private function reloadAnswers(bool $reloaded, ?string $configError = null): void
    {
        $this->mock(ReloadService::class, function (MockInterface $mock) use ($reloaded, $configError): void {
            $mock->shouldReceive('reloadCaddy')->once()->andReturn($reloaded);
            $mock->shouldReceive('lastCaddyConfigError')->andReturn($configError);
        });
    }
}
