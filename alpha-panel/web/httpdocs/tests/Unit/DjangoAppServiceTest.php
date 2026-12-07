<?php

namespace Tests\Unit;

use App\Http\Requests\UpdateDjangoAppRequest;
use App\Models\Domain;
use App\Models\DomainDjangoApp;
use App\Models\FtpUser;
use App\Services\DjangoAppService;
use App\Services\PortainerService;
use Illuminate\Support\Facades\Validator;
use Mockery;
use Tests\TestCase;

class DjangoAppServiceTest extends TestCase
{
    private function makeApp(string $serverType = 'wsgi'): DomainDjangoApp
    {
        $domain = new Domain(['fqdn' => 'example.com']);
        $domain->setRelation('ftpUser', new FtpUser(['username' => 'exampleuser']));

        $app = new DomainDjangoApp([
            'enabled' => true,
            'server_type' => $serverType,
            'app_module' => 'mysite.wsgi:application',
            'workers' => 3,
            'timeout' => 30,
            'project_dir' => 'httpdocs',
            'venv_dir' => 'venv',
        ]);
        $app->setRelation('domain', $domain);

        return $app;
    }

    private function service(): DjangoAppService
    {
        return new DjangoAppService(Mockery::mock(PortainerService::class));
    }

    public function test_wsgi_conf_runs_as_tenant_and_binds_unix_socket(): void
    {
        $conf = $this->service()->buildConf($this->makeApp());

        $this->assertStringContainsString('[program:django-example-com]', $conf);
        $this->assertStringContainsString("'/var/www/vhosts/example.com/venv/bin/gunicorn'", $conf);
        $this->assertStringContainsString("--bind 'unix:/run/php/django/example.com/gunicorn.sock'", $conf);
        // Supervisor itself drops to the tenant: gunicorn master must never run as root.
        $this->assertMatchesRegularExpression('/^\s*user=exampleuser$/m', $conf);
        $this->assertStringNotContainsString('--user', $conf);
        $this->assertStringContainsString("--umask '007'", $conf);
        $this->assertStringNotContainsString('UvicornWorker', $conf);
        $this->assertStringContainsString('stdout_logfile=/var/log/django-example-com.log', $conf);
    }

    public function test_gunicorn_always_gets_panel_owned_config(): void
    {
        $conf = $this->service()->buildConf($this->makeApp());

        $this->assertStringContainsString("'-c' '/etc/supervisor/conf.d/django-example-com.gunicorn.py'", $conf);
        // -c must come before the app module so it is a real option, not tenant-influenced.
        $this->assertLessThan(strpos($conf, "'mysite.wsgi:application'"), strpos($conf, "'-c'"));
    }

    public function test_asgi_conf_uses_uvicorn_worker(): void
    {
        $conf = $this->service()->buildConf($this->makeApp('asgi'));

        $this->assertStringContainsString("--worker-class 'uvicorn.workers.UvicornWorker'", $conf);
    }

    public function test_conf_requires_ftp_user(): void
    {
        $app = $this->makeApp();
        $app->domain->setRelation('ftpUser', null);

        $this->expectException(\RuntimeException::class);
        $this->service()->buildConf($app);
    }

    public function test_unknown_action_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service()->actionScript($this->makeApp(), 'rm -rf /');
    }

    public function test_request_rejects_traversal_and_shell_metacharacters(): void
    {
        $rules = (new UpdateDjangoAppRequest)->rules();
        $base = [
            'enabled' => true, 'server_type' => 'wsgi', 'app_module' => 'mysite.wsgi:application',
            'workers' => 3, 'timeout' => 30, 'project_dir' => 'httpdocs', 'venv_dir' => 'venv',
            'static_url' => '/static/', 'static_dir' => 'httpdocs/staticfiles', 'media_url' => '/media/', 'media_dir' => null,
        ];

        $this->assertFalse(Validator::make($base, $rules)->fails());

        foreach ([
            ['project_dir' => '../other'],
            ['project_dir' => '/etc'],
            ['venv_dir' => 'venv; rm -rf /'],
            ['app_module' => 'x.wsgi:application; id'],
            ['static_url' => '/static'],
            ['static_url' => "/a b/"],
            ['server_type' => 'cgi'],
        ] as $override) {
            $this->assertTrue(Validator::make([...$base, ...$override], $rules)->fails(), json_encode($override));
        }
    }
}
