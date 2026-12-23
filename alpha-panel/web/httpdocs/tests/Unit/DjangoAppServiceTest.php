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
    private function makeApp(string $serverType = 'wsgi', array $extra = []): DomainDjangoApp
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
            'python_version' => 'system',
            'package_manager' => 'auto',
            'allow_migrate' => true,
            ...$extra,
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

    public function test_a_renamed_account_is_written_without_asking_the_container(): void
    {
        $root = sys_get_temp_dir().'/ap-dj-'.bin2hex(random_bytes(6));
        mkdir($root.'/php-code-server/supervisor.d', 0755, true);
        config(['panel.compose_project_root' => $root]);

        try {
            $portainer = Mockery::mock(PortainerService::class);
            // The account does not exist under its new name yet: nothing may run as it.
            $portainer->shouldNotReceive('execInContainer');
            $service = new DjangoAppService($portainer);

            $app = $this->makeApp('asgi');
            $path = $service->confPath($app);

            // What the last look at the venv decided, with the old account name.
            file_put_contents($path.'.disabled', "[program:django-example-com]\ncommand='gunicorn' '--worker-class' 'uvicorn.workers.UvicornWorker'\nuser=oldname\nautostart=false\n");

            $service->rewriteForRenamedAccount($app);

            $conf = (string) file_get_contents($path);
            $this->assertMatchesRegularExpression('/^\s*user=exampleuser$/m', $conf);
            $this->assertStringNotContainsString('oldname', $conf);
            $this->assertMatchesRegularExpression('/^\s*autostart=false$/m', $conf);
            $this->assertStringContainsString("'--worker-class' 'uvicorn.workers.UvicornWorker'", $conf);
            $this->assertFileDoesNotExist($path.'.disabled');

            // Nothing to rewrite for an app that has no program file.
            unlink($path);
            $service->rewriteForRenamedAccount($app);
            $this->assertFileDoesNotExist($path);
        } finally {
            exec('rm -rf '.escapeshellarg($root));
        }
    }

    public function test_gunicorn_always_gets_panel_owned_config(): void
    {
        $conf = $this->service()->buildConf($this->makeApp());

        $this->assertStringContainsString("'-c' '/etc/alphapanel/gunicorn.conf.py'", $conf);
        // -c must come before the app module so it is a real option, not tenant-influenced.
        $this->assertLessThan(strpos($conf, "'mysite.wsgi:application'"), strpos($conf, "'-c'"));
    }

    public function test_asgi_conf_uses_uvicorn_worker(): void
    {
        $conf = $this->service()->buildConf($this->makeApp('asgi'));

        $this->assertStringContainsString("--worker-class 'uvicorn_worker.UvicornWorker'", $conf);

        $legacy = $this->service()->buildConf($this->makeApp('asgi'), true, 'uvicorn.workers.UvicornWorker');
        $this->assertStringContainsString("--worker-class 'uvicorn.workers.UvicornWorker'", $legacy);
    }

    public function test_environment_line_carries_settings_module_and_escapes_values(): void
    {
        $app = $this->makeApp('wsgi', [
            'settings_module' => 'alphapanel_settings',
            'env' => ['SECRET_KEY' => 'a"b%c', 'DJANGO_SETTINGS_MODULE' => 'ignored.module', 'PATH' => '/evil'],
        ]);
        $conf = $this->service()->buildConf($app);

        $this->assertStringContainsString('DJANGO_SETTINGS_MODULE="alphapanel_settings"', $conf);
        $this->assertStringNotContainsString('ignored.module', $conf);
        // supervisord knows no escape for a quote: the value goes between the other kind.
        $this->assertStringContainsString('SECRET_KEY=\'a"b%%c\'', $conf);
        $this->assertStringContainsString('PYTHONUNBUFFERED="1"', $conf);
        $this->assertStringNotContainsString('/evil', $conf);
    }

    public function test_missing_venv_writes_conf_without_autostart(): void
    {
        $this->assertStringContainsString('autostart=false', $this->service()->buildConf($this->makeApp(), false));
        $this->assertStringContainsString('autostart=true', $this->service()->buildConf($this->makeApp(), true));
    }

    public function test_max_requests_adds_jitter(): void
    {
        $conf = $this->service()->buildConf($this->makeApp('wsgi', ['max_requests' => 1000]));

        $this->assertStringContainsString("--max-requests '1000' --max-requests-jitter '100'", $conf);
        $this->assertStringNotContainsString('--max-requests', $this->service()->buildConf($this->makeApp()));
    }

    public function test_uv_python_setup_and_install_scripts(): void
    {
        $app = $this->makeApp('wsgi', ['python_version' => '3.12', 'package_manager' => 'uv']);

        $setup = $this->service()->actionScript($app, 'setup_venv');
        $this->assertStringContainsString("\"\$UV\" venv --clear --seed --python '3.12' '/var/www/vhosts/example.com/venv'", $setup);
        $this->assertStringContainsString("export UV_PYTHON_INSTALL_DIR='/var/www/vhosts/example.com/.python'", $setup);
        $this->assertStringContainsString('is not a virtualenv', $setup);

        $deps = $this->service()->actionScript($app, 'install_deps');
        $this->assertStringContainsString('USE_UV=1', $deps);
        $this->assertStringContainsString("UV='/usr/local/bin/uv'", $deps);
        $this->assertStringContainsString('need_uv', $deps);
        $this->assertStringNotContainsString(' uv pip', $deps);
        $this->assertStringContainsString('sync --frozen --no-dev --inexact --python "$PY"', $deps);
        $this->assertStringContainsString('UV_PYTHON_DOWNLOADS=never', $deps);
        $this->assertStringContainsString('requirements.txt', $deps);
        $this->assertStringContainsString('pyproject.toml', $deps);
    }

    public function test_latest_python_resolves_newest_stable_at_setup_only(): void
    {
        $app = $this->makeApp('wsgi', ['python_version' => 'latest']);

        $setup = $this->service()->actionScript($app, 'setup_venv');
        $this->assertStringContainsString('LATEST_PY=$(python3 -', $setup);
        $this->assertStringContainsString('requires-python', $setup);
        $this->assertStringContainsString('"$UV" venv --clear --seed --python "$LATEST_PY"', $setup);

        // install_deps always syncs against the venv's own interpreter, never a fresh download.
        $deps = $this->service()->actionScript($app, 'install_deps');
        $this->assertStringContainsString('--python "$PY"', $deps);
        $this->assertStringContainsString('UV_PYTHON_DOWNLOADS=never', $deps);
        $this->assertContains('latest', DomainDjangoApp::pythonVersions());
    }

    public function test_system_python_keeps_pip_behaviour(): void
    {
        $app = $this->makeApp();

        $this->assertStringContainsString('python3 -m venv --clear', $this->service()->actionScript($app, 'setup_venv'));
        $this->assertStringContainsString('USE_UV=0; if [ -f uv.lock ]', $this->service()->actionScript($app, 'install_deps'));
    }

    public function test_asgi_setup_installs_uvicorn_worker(): void
    {
        $script = $this->service()->actionScript($this->makeApp('asgi'), 'setup_venv');

        $this->assertStringContainsString("'uvicorn[standard]' uvicorn-worker", $script);
    }

    public function test_actions_run_manage_py_with_deploy_checks_and_env(): void
    {
        $app = $this->makeApp('wsgi', ['settings_module' => 'alphapanel_settings', 'env' => ['API_KEY' => "it's"]]);

        $check = $this->service()->actionScript($app, 'check');
        $this->assertStringContainsString("manage.py check --deploy", $check);
        $this->assertStringContainsString('echo "DJANGO_SETTINGS_MODULE=', $check);
        $this->assertStringContainsString("export DJANGO_SETTINGS_MODULE='alphapanel_settings'", $check);
        $this->assertStringContainsString("export API_KEY='it'\\''s'", $check);
        $this->assertStringContainsString('manage.py migrate --plan', $this->service()->actionScript($app, 'migrate_plan'));
        $this->assertStringContainsString('manage.py collectstatic --noinput', $this->service()->actionScript($app, 'collectstatic'));
    }

    public function test_migrate_is_refused_when_disabled(): void
    {
        $app = $this->makeApp('wsgi', ['allow_migrate' => false]);

        $this->expectException(\RuntimeException::class);
        $this->service()->actionScript($app, 'migrate');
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
            'python_version' => '3.12', 'package_manager' => 'uv', 'settings_module' => 'alphapanel_settings',
            'allow_migrate' => false, 'max_requests' => 1000, 'health_path' => '/api/health',
            'env' => [['key' => 'SECRET_KEY', 'value' => 'x']],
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
            ['python_version' => '2.7'],
            ['package_manager' => 'poetry'],
            ['settings_module' => 'a.b; id'],
            ['health_path' => 'api/health'],
            ['env' => [['key' => 'lower', 'value' => 'x']]],
            ['env' => [['key' => 'PATH', 'value' => '/x']]],
            ['env' => [['key' => 'PYTHONPATH', 'value' => '/x']]],
            ['env' => [['key' => 'LD_PRELOAD', 'value' => '/x']]],
            ['env' => [['key' => 'GUNICORN_CMD_ARGS', 'value' => '--user root']]],
            ['env' => [['key' => 'OK', 'value' => "a\nb"]]],
            ['env' => [['key' => 'OK', 'value' => str_repeat('x', 4097)]]],
        ] as $override) {
            $this->assertTrue(Validator::make([...$base, ...$override], $rules)->fails(), json_encode($override));
        }
    }
}
