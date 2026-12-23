<?php

namespace Tests\Feature;

use App\Enums\DomainType;
use App\Models\Domain;
use App\Models\FtpUser;
use App\Models\PhpVersion;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * panel:preflight names what is stored and no longer written as stored.
 */
class PanelPreflightCommandTest extends TestCase
{
    use DatabaseTransactions;

    private string $sitesBase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sitesBase = sys_get_temp_dir().'/preflight-'.bin2hex(random_bytes(6));
        config(['panel.caddy_sites_base' => $this->sitesBase]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->sitesBase);

        parent::tearDown();
    }

    public function test_it_lists_stored_settings_the_rules_refuse_and_changes_nothing(): void
    {
        $php = PhpVersion::factory()->create(['is_enabled' => true]);

        $systemAccount = $this->domain('sysname');
        $this->ftpUser($systemAccount, 'www-data');

        $withoutAccount = $this->domain('nouser', ['type' => DomainType::CaddyFastCgi, 'php_version_id' => $php->id]);

        $directives = $this->domain('directives', [
            'bypass_reverse_proxy' => true,
            'custom_caddy_directives' => "import /etc/frankenphp/Caddyfile\nphp_server",
        ]);

        $customConf = $this->domain('customconf');
        File::ensureDirectoryExists("{$this->sitesBase}/{$customConf->fqdn}");
        File::put("{$this->sitesBase}/{$customConf->fqdn}/custom.conf", "reverse_proxy docker-socket-proxy:2375\n");

        $waf = $this->domain('waf', ['modsecurity_enabled' => true, 'modsecurity_custom_rules' => 'SecRule ARGS "@rx x" "id:1,exec:/bin/sh"']);
        $cors = $this->domain('cors', ['cors_enabled' => true, 'cors_allowed_origins' => "https://app.example.com, https://x') || ('"]);
        $rootPath = $this->domain('rootpath', ['root_path' => '/etc']);
        $hostnames = $this->domain('hostnames', ['additional_hostnames' => ['ok.example', 'not a host {']]);

        $clean = $this->domain('clean', [
            'bypass_reverse_proxy' => true,
            'custom_caddy_directives' => "root * /var/www/vhosts/example.com/httpdocs/public\nphp_server",
            'cors_enabled' => true,
            'cors_allowed_origins' => 'https://app.example.com',
        ]);
        $this->ftpUser($clean, 'cleanacct'.bin2hex(random_bytes(3)));
        File::ensureDirectoryExists("{$this->sitesBase}/{$clean->fqdn}");
        File::put("{$this->sitesBase}/{$clean->fqdn}/custom.conf", "# Custom Caddy directives — imported into this domain's server block.\n# The panel never overwrites this file.\nheader X-Frame-Options DENY\n");

        $before = Domain::whereIn('id', [$directives->id, $cors->id, $rootPath->id])->get()->toArray();

        $exit = Artisan::call('panel:preflight');
        $output = Artisan::output();

        $this->assertSame(1, $exit);
        foreach ([
            'FTP user' => 'www-data',
            'PHP-FPM pool' => $withoutAccount->fqdn,
            'Custom Caddy directives' => $directives->fqdn,
            'custom.conf' => $customConf->fqdn,
            'Custom WAF rules' => $waf->fqdn,
            'CORS origins' => $cors->fqdn,
            'Root path' => $rootPath->fqdn,
            'Additional hostname' => $hostnames->fqdn,
        ] as $what => $where) {
            $this->assertMatchesRegularExpression('/'.preg_quote($what, '/').'\s*\|[^\n]*'.preg_quote($where, '/').'/', $output, $what);
        }
        $this->assertStringNotContainsString($clean->fqdn, $output);
        $this->assertStringContainsString('Nothing was changed.', $output);

        $this->assertSame($before, Domain::whereIn('id', [$directives->id, $cors->id, $rootPath->id])->get()->toArray());
        $this->assertSame("reverse_proxy docker-socket-proxy:2375\n", File::get("{$this->sitesBase}/{$customConf->fqdn}/custom.conf"));
    }

    /** @param array<string, mixed> $attributes */
    private function domain(string $label, array $attributes = []): Domain
    {
        return Domain::factory()->create([
            'fqdn' => "preflight-{$label}-".bin2hex(random_bytes(4)).'.example',
            'type' => DomainType::CaddyWebServer,
            ...$attributes,
        ]);
    }

    private function ftpUser(Domain $domain, string $username): FtpUser
    {
        return FtpUser::create([
            'domain_id' => $domain->id,
            'username' => $username,
            'homedir' => "/var/www/vhosts/{$domain->fqdn}",
            'password' => 'not-used',
            'uid' => 33000 + random_int(1, 20000),
            'gid' => 33,
            'shell' => '/bin/false',
        ]);
    }
}
