<?php

namespace Tests\Feature;

use App\Enums\DomainType;
use App\Models\Domain;
use App\Models\FtpUser;
use App\Models\User;
use App\Support\TenantExec;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * What the panel starts for a site (composer, npm, artisan, cron jobs,
 * programs) runs as the account of that site, and as the container's root
 * only when a panel admin works on a domain that has no account yet.
 */
class TenantExecTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_domain_runs_as_its_own_ftp_user(): void
    {
        $domain = $this->domain('own');
        $this->ftpUser($domain, 'tenant_own');

        $this->assertSame('tenant_own', TenantExec::accountOf($domain));
        $this->assertSame('tenant_own', TenantExec::userFor($domain, User::factory()->create()));
        $this->assertSame('tenant_own', TenantExec::userFor($domain, User::factory()->admin()->create()));
    }

    public function test_a_subdomain_runs_as_the_account_of_its_parent(): void
    {
        $parent = $this->domain('parent');
        $this->ftpUser($parent, 'tenant_parent');
        $subdomain = $this->domain('sub', ['parent_domain_id' => $parent->id]);

        $this->assertSame('tenant_parent', TenantExec::accountOf($subdomain));
        $this->assertSame('tenant_parent', TenantExec::userFor($subdomain, User::factory()->create()));
    }

    public function test_without_an_ftp_user_only_an_admin_gets_the_container_default(): void
    {
        $domain = $this->domain('nouser');

        $this->assertNull(TenantExec::accountOf($domain));
        $this->assertNull(TenantExec::userFor($domain, User::factory()->admin()->create()));

        foreach ([User::factory()->create(), null] as $actor) {
            $this->assertSame(422, $this->statusOf(fn () => TenantExec::userFor($domain, $actor)));
        }
    }

    public function test_a_system_account_name_is_used_for_nobody(): void
    {
        foreach (['root', 'www-data', '0', '+0', '33:33', '-u'] as $index => $name) {
            $domain = $this->domain("system{$index}");
            $this->ftpUser($domain, $name);

            foreach ([User::factory()->create(), User::factory()->admin()->create()] as $actor) {
                $this->assertSame(422, $this->statusOf(fn () => TenantExec::userFor($domain, $actor)), "\"{$name}\" was handed out as the exec user.");
            }

            try {
                TenantExec::accountOf($domain);
                $this->fail("\"{$name}\" was returned as a tenant account.");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('system account name', $e->getMessage());
            }
        }
    }

    private function statusOf(callable $call): ?int
    {
        try {
            $call();
        } catch (HttpException $e) {
            return $e->getStatusCode();
        }

        return null;
    }

    private function domain(string $label, array $attributes = []): Domain
    {
        return Domain::factory()->create([
            'fqdn' => "tenantexec-{$label}-".bin2hex(random_bytes(4)).'.example',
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
