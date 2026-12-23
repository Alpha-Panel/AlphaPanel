<?php

namespace Tests\Feature;

use App\Enums\DnsProvider;
use App\Enums\DomainType;
use App\Models\Domain;
use App\Models\User;
use App\Services\ReloadService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Hand-written Caddy directives and WAF rules configure the web server that all
 * sites share, so only panel administrators may change them.
 */
class DomainAdminOnlySettingsTest extends TestCase
{
    use DatabaseTransactions;

    private const DIRECTIVES = "root * /var/www/vhosts/example.com/httpdocs/public\nphp_server";

    private const RULES = 'SecRule REQUEST_URI "@beginsWith /private" "id:200001,phase:1,deny,status:403"';

    private string $composeRoot;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->composeRoot = sys_get_temp_dir().'/admin-only-test-'.bin2hex(random_bytes(6));
        config(['panel.compose_project_root' => $this->composeRoot]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->composeRoot);

        parent::tearDown();
    }

    // ── Reverse proxy bypass and custom Caddy directives ─────────────────

    public function test_a_domain_manager_cannot_switch_on_custom_directives(): void
    {
        $manager = $this->manager();
        $domain = $this->domainOf($manager);

        $response = $this->actingAs($manager)->put(route('domains.update', $domain), $this->updatePayload($domain, [
            'bypass_reverse_proxy' => true,
            'custom_caddy_directives' => 'reverse_proxy docker-socket-proxy:2375',
        ]));

        $response->assertSessionHasErrors(['bypass_reverse_proxy', 'custom_caddy_directives']);
        $this->assertFalse($domain->fresh()->bypass_reverse_proxy);
        $this->assertNull($domain->fresh()->custom_caddy_directives);
    }

    public function test_a_domain_manager_cannot_change_directives_an_administrator_wrote(): void
    {
        $manager = $this->manager();
        $domain = $this->domainOf($manager, ['bypass_reverse_proxy' => true, 'custom_caddy_directives' => self::DIRECTIVES]);

        $response = $this->actingAs($manager)->put(route('domains.update', $domain), $this->updatePayload($domain, [
            'bypass_reverse_proxy' => true,
            'custom_caddy_directives' => 'reverse_proxy docker-socket-proxy:2375',
        ]));

        $response->assertSessionHasErrors(['custom_caddy_directives']);
        $this->assertSame(self::DIRECTIVES, $domain->fresh()->custom_caddy_directives);
    }

    public function test_a_domain_manager_can_still_save_the_form_of_such_a_domain(): void
    {
        $manager = $this->manager();
        $domain = $this->domainOf($manager, ['bypass_reverse_proxy' => true, 'custom_caddy_directives' => self::DIRECTIVES]);

        // The browser sends the stored values back, with its own line endings.
        $response = $this->actingAs($manager)->put(route('domains.update', $domain), $this->updatePayload($domain, [
            'bypass_reverse_proxy' => true,
            'custom_caddy_directives' => str_replace("\n", "\r\n", self::DIRECTIVES),
            'enable_www_redirect' => true,
        ]));

        $response->assertSessionHasNoErrors();
        $this->assertTrue($domain->fresh()->enable_www_redirect);
        $this->assertTrue($domain->fresh()->bypass_reverse_proxy);
    }

    public function test_an_administrator_can_write_custom_directives(): void
    {
        $domain = $this->domainOf($this->manager());

        $response = $this->actingAs($this->admin())->put(route('domains.update', $domain), $this->updatePayload($domain, [
            'bypass_reverse_proxy' => true,
            'custom_caddy_directives' => self::DIRECTIVES,
        ]));

        $response->assertSessionHasNoErrors();
        $this->assertTrue($domain->fresh()->bypass_reverse_proxy);
        $this->assertSame(self::DIRECTIVES, $domain->fresh()->custom_caddy_directives);
    }

    public function test_directives_from_an_older_policy_do_not_stand_in_the_way_of_switching_the_bypass_off(): void
    {
        $refused = "import /etc/frankenphp/Caddyfile\nphp_server";
        $domain = $this->domainOf($this->manager(), [
            'bypass_reverse_proxy' => true,
            'custom_caddy_directives' => $refused,
        ]);

        // Left on, the stored text has to pass today's policy.
        $this->actingAs($this->admin())
            ->put(route('domains.update', $domain), $this->updatePayload($domain, [
                'bypass_reverse_proxy' => true,
                'custom_caddy_directives' => $refused,
            ]))
            ->assertSessionHasErrors('custom_caddy_directives');

        // Switched off, it is not rendered and is kept as text.
        $this->actingAs($this->admin())
            ->put(route('domains.update', $domain), $this->updatePayload($domain, [
                'bypass_reverse_proxy' => false,
                'custom_caddy_directives' => $refused,
            ]))
            ->assertSessionHasNoErrors();

        $this->assertFalse($domain->fresh()->bypass_reverse_proxy);
        $this->assertSame($refused, $domain->fresh()->custom_caddy_directives);
    }

    public function test_the_api_checks_directives_whenever_the_bypass_is_or_stays_on(): void
    {
        $admin = $this->admin();
        $token = $admin->createToken('t', ['domains:write'])->plainTextToken;
        $off = $this->domainOf($admin, ['bypass_reverse_proxy' => false]);
        $on = $this->domainOf($admin, ['bypass_reverse_proxy' => true, 'custom_caddy_directives' => self::DIRECTIVES]);

        // Stays on: the request does not have to say so.
        $this->withToken($token)
            ->putJson("/api/domains/{$on->id}", ['custom_caddy_directives' => 'import /etc/frankenphp/Caddyfile'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['custom_caddy_directives']);

        // Switched on with the same request.
        $this->withToken($token)
            ->putJson("/api/domains/{$off->id}", [
                'bypass_reverse_proxy' => true,
                'custom_caddy_directives' => 'import /etc/frankenphp/Caddyfile',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['custom_caddy_directives']);

        $this->assertSame(self::DIRECTIVES, $on->fresh()->custom_caddy_directives);
        $this->assertFalse($off->fresh()->bypass_reverse_proxy);
        $this->assertNull($off->fresh()->custom_caddy_directives);
    }

    public function test_the_api_applies_the_same_policy(): void
    {
        $manager = $this->manager();
        $domain = $this->domainOf($manager);

        $this->withToken($manager->createToken('t', ['domains:write'])->plainTextToken)
            ->putJson("/api/domains/{$domain->id}", [
                'bypass_reverse_proxy' => true,
                'custom_caddy_directives' => 'reverse_proxy docker-socket-proxy:2375',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['bypass_reverse_proxy', 'custom_caddy_directives']);

        $this->assertFalse($domain->fresh()->bypass_reverse_proxy);
    }

    public function test_a_domain_manager_cannot_empty_directives_an_administrator_wrote(): void
    {
        $manager = $this->manager();
        $domain = $this->domainOf($manager, ['bypass_reverse_proxy' => true, 'custom_caddy_directives' => self::DIRECTIVES]);

        // Sent without the switch, an empty field is not turned down by the rules.
        $this->actingAs($manager)->put(route('domains.update', $domain), $this->updatePayload($domain, [
            'custom_caddy_directives' => '',
        ]));

        $this->withToken($manager->createToken('t', ['domains:write'])->plainTextToken)
            ->putJson("/api/domains/{$domain->id}", ['custom_caddy_directives' => null]);

        $this->assertTrue($domain->fresh()->bypass_reverse_proxy);
        $this->assertSame(self::DIRECTIVES, $domain->fresh()->custom_caddy_directives);
    }

    // ── DNS provider ─────────────────────────────────────────────────────

    public function test_the_api_does_not_let_a_domain_manager_switch_the_dns_provider(): void
    {
        $manager = $this->manager();
        $domain = $this->domainOf($manager, ['dns_provider' => DnsProvider::Local]);
        $token = $manager->createToken('t', ['domains:write'])->plainTextToken;
        $update = fn (array $data) => $this->withToken($token)->putJson("/api/domains/{$domain->id}", $data);

        // Marked as being on Cloudflare, the domain is given the zone of its name.
        $update(['dns_provider' => 'cloudflare'])->assertStatus(422)->assertJsonValidationErrors(['dns_provider']);
        $update(['dns_provider' => 'none'])->assertStatus(422)->assertJsonValidationErrors(['dns_provider']);
        $update(['dns_provider' => null])->assertOk();
        $update(['dns_provider' => 'local', 'enable_www_redirect' => true])->assertOk();

        $this->assertSame(DnsProvider::Local, $domain->fresh()->dns_provider);
        $this->assertTrue($domain->fresh()->enable_www_redirect);
    }

    public function test_the_api_lets_an_administrator_switch_the_dns_provider(): void
    {
        $domain = $this->domainOf($this->manager(), ['dns_provider' => DnsProvider::Local]);

        $this->withToken($this->admin()->createToken('t', ['domains:write'])->plainTextToken)
            ->putJson("/api/domains/{$domain->id}", ['dns_provider' => 'cloudflare'])
            ->assertOk();

        $this->assertSame(DnsProvider::Cloudflare, $domain->fresh()->dns_provider);
    }

    public function test_cors_origins_must_be_origins(): void
    {
        $manager = $this->manager();
        $domain = $this->domainOf($manager);

        $response = $this->actingAs($manager)->put(route('domains.update', $domain), $this->updatePayload($domain, [
            'cors_enabled' => true,
            'cors_allowed_origins' => "https://app.example.com, https://x') || true || ('",
        ]));

        $response->assertSessionHasErrors(['cors_allowed_origins']);
    }

    public function test_the_api_checks_cors_origins_while_cors_is_or_stays_on(): void
    {
        $manager = $this->manager();
        $token = $manager->createToken('t', ['domains:write'])->plainTextToken;
        $notAnOrigin = "https://x') || true || ('";
        $on = $this->domainOf($manager, ['cors_enabled' => true, 'cors_allowed_origins' => 'https://app.example.com']);
        $off = $this->domainOf($manager, ['cors_enabled' => false, 'cors_allowed_origins' => $notAnOrigin]);
        $update = fn (Domain $domain, array $data) => $this->withToken($token)->putJson("/api/domains/{$domain->id}", $data);

        // Stays on, or is switched on with the same request.
        $update($on, ['cors_allowed_origins' => $notAnOrigin])->assertStatus(422)->assertJsonValidationErrors(['cors_allowed_origins']);
        $update($off, ['cors_enabled' => true, 'cors_allowed_origins' => $notAnOrigin])->assertStatus(422)->assertJsonValidationErrors(['cors_allowed_origins']);

        // A client that sends the whole domain back is not stopped by a value from before the check.
        $update($off, ['cors_allowed_origins' => $notAnOrigin, 'enable_www_redirect' => true])->assertOk();
        $update($on, ['cors_enabled' => false, 'cors_allowed_origins' => $notAnOrigin])->assertOk();

        $this->assertTrue($off->fresh()->enable_www_redirect);
        $this->assertFalse($on->fresh()->cors_enabled);
    }

    // ── Custom WAF rules ─────────────────────────────────────────────────

    public function test_a_domain_manager_cannot_write_waf_rules(): void
    {
        $this->reloadSucceeds();
        $manager = $this->manager();
        $domain = $this->domainOf($manager, ['modsecurity_enabled' => true, 'modsecurity_mode' => 'active']);

        $response = $this->actingAs($manager)->put(route('domains.modsecurity.update', $domain), [
            'modsecurity_enabled' => true,
            'modsecurity_mode' => 'active',
            'modsecurity_custom_rules' => self::RULES,
        ]);

        $response->assertSessionHasErrors(['modsecurity_custom_rules']);
        $this->assertNull($domain->fresh()->modsecurity_custom_rules);
    }

    public function test_a_domain_manager_keeps_the_rules_an_administrator_wrote(): void
    {
        $this->reloadSucceeds();
        $manager = $this->manager();
        $domain = $this->domainOf($manager, [
            'modsecurity_enabled' => true,
            'modsecurity_mode' => 'active',
            'modsecurity_custom_rules' => self::RULES,
        ]);

        // Changing the block list with the stored rules sent back.
        $this->actingAs($manager)->put(route('domains.modsecurity.update', $domain), [
            'modsecurity_enabled' => true,
            'modsecurity_mode' => 'active',
            'modsecurity_ip_blocklist' => ['203.0.113.7'],
            'modsecurity_custom_rules' => self::RULES,
        ])->assertSessionHasNoErrors();

        $this->assertSame(['203.0.113.7'], $domain->fresh()->modsecurity_ip_blocklist);
        $this->assertSame(self::RULES, $domain->fresh()->modsecurity_custom_rules);

        // Switching the WAF off, as the form does it: with the rules emptied.
        $this->actingAs($manager)->put(route('domains.modsecurity.update', $domain), [
            'modsecurity_enabled' => false,
            'modsecurity_custom_rules' => '',
        ])->assertSessionHasNoErrors();

        $this->assertFalse($domain->fresh()->modsecurity_enabled);
        $this->assertSame(self::RULES, $domain->fresh()->modsecurity_custom_rules);
    }

    public function test_an_administrator_can_write_waf_rules_and_they_end_with_a_marker(): void
    {
        $this->reloadSucceeds();
        $domain = $this->domainOf($this->manager(), ['modsecurity_enabled' => true, 'modsecurity_mode' => 'active']);

        $this->actingAs($this->admin())->put(route('domains.modsecurity.update', $domain), [
            'modsecurity_enabled' => true,
            'modsecurity_mode' => 'active',
            'modsecurity_custom_rules' => self::RULES,
        ])->assertSessionHasNoErrors();

        $this->assertSame(self::RULES, $domain->fresh()->modsecurity_custom_rules);
        $this->assertStringContainsString(
            self::RULES."\nSecMarker \"END_CUSTOM_RULES_{$domain->id}\"\n",
            File::get($this->rulesFile($domain)),
        );
    }

    public function test_an_administrator_cannot_write_a_rule_that_runs_a_program(): void
    {
        $this->reloadSucceeds();
        $domain = $this->domainOf($this->manager(), ['modsecurity_enabled' => true, 'modsecurity_mode' => 'active']);

        $response = $this->actingAs($this->admin())->put(route('domains.modsecurity.update', $domain), [
            'modsecurity_enabled' => true,
            'modsecurity_mode' => 'active',
            'modsecurity_custom_rules' => 'SecRule REQUEST_URI "@inspectFile /var/www/vhosts/example.com/httpdocs/x.sh" "id:200002,phase:1,pass"',
        ]);

        $response->assertSessionHasErrors(['modsecurity_custom_rules']);
    }

    public function test_stored_rules_that_fail_the_policy_are_not_rendered(): void
    {
        $this->reloadSucceeds();
        $manager = $this->manager();
        // Saved before the rule was tightened: the form feed hid the directive from it.
        $legacy = "SecAction \"id:200003,phase:1,pass,nolog\"\n\fSecAuditLog /var/www/vhosts/example.com/httpdocs/x.php";
        $domain = $this->domainOf($manager, [
            'modsecurity_enabled' => true,
            'modsecurity_mode' => 'active',
            'modsecurity_custom_rules' => $legacy,
        ]);

        $this->actingAs($manager)->put(route('domains.modsecurity.update', $domain), [
            'modsecurity_enabled' => true,
            'modsecurity_mode' => 'active',
            'modsecurity_ip_blocklist' => ['203.0.113.7'],
            'modsecurity_custom_rules' => $legacy,
        ])->assertSessionHasNoErrors();

        $rendered = File::get($this->rulesFile($domain));

        $this->assertStringNotContainsString('SecAuditLog', $rendered);
        $this->assertStringContainsString('# Custom rules blocked due to security policy', $rendered);
        $this->assertStringContainsString('203.0.113.7', $rendered);
    }

    public function test_a_waf_change_that_caddy_rejects_is_taken_back(): void
    {
        $this->mock(ReloadService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('reloadCaddy')->once()->andReturn(false);
            $mock->shouldReceive('lastCaddyConfigError')->andReturn('failed to parse string: duplicated rule id 200001');
        });

        $admin = $this->admin();
        $domain = $this->domainOf($admin, [
            'modsecurity_enabled' => true,
            'modsecurity_mode' => 'active',
            'modsecurity_custom_rules' => self::RULES,
        ]);
        $duplicate = self::RULES."\n".self::RULES;

        $response = $this->actingAs($admin)->put(route('domains.modsecurity.update', $domain), [
            'modsecurity_enabled' => true,
            'modsecurity_mode' => 'active',
            'modsecurity_custom_rules' => $duplicate,
        ]);

        $response->assertSessionHasErrors(['modsecurity_custom_rules']);
        $this->assertStringContainsString('duplicated rule id 200001', session('errors')->first('modsecurity_custom_rules'));
        $this->assertSame(self::RULES, $domain->fresh()->modsecurity_custom_rules);
        $this->assertStringNotContainsString($duplicate, File::get($this->rulesFile($domain)));
    }

    public function test_the_api_does_not_let_a_domain_manager_write_waf_rules(): void
    {
        $manager = $this->manager();
        $domain = $this->domainOf($manager, ['modsecurity_enabled' => true, 'modsecurity_mode' => 'active']);

        $this->withToken($manager->createToken('t', ['security:write'])->plainTextToken)
            ->putJson("/api/domains/{$domain->id}/modsecurity", ['modsecurity_custom_rules' => self::RULES])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['modsecurity_custom_rules']);

        $this->assertNull($domain->fresh()->modsecurity_custom_rules);
    }

    public function test_the_api_checks_the_waf_rules_of_an_administrator(): void
    {
        $admin = $this->admin();
        $domain = $this->domainOf($admin, ['modsecurity_enabled' => true, 'modsecurity_mode' => 'active']);
        $token = $admin->createToken('t', ['security:write'])->plainTextToken;

        $this->withToken($token)
            ->putJson("/api/domains/{$domain->id}/modsecurity", ['modsecurity_custom_rules' => "SecAction \"id:1,pass\"\n\fSecRuleEngine Off"])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['modsecurity_custom_rules']);

        $this->withToken($token)
            ->putJson("/api/domains/{$domain->id}/modsecurity", ['modsecurity_custom_rules' => self::RULES])
            ->assertOk();

        $this->assertSame(self::RULES, $domain->fresh()->modsecurity_custom_rules);
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function admin(): User
    {
        return $this->user(['admin' => true]);
    }

    /** A user who is not an administrator and holds the domain permissions of the "Domain Manager" role. */
    private function manager(): User
    {
        $user = $this->user();

        foreach (['domain.view', 'domain.edit', 'domain.modsecurity.view', 'domain.modsecurity.manage'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    /**
     * Names of its own instead of the factory's: the test schema is kept between
     * runs, where a generated name can repeat.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function user(array $attributes = []): User
    {
        $name = 'admin-only-'.bin2hex(random_bytes(5));

        return User::factory()->create(['username' => $name, 'email' => "{$name}@example.com", ...$attributes]);
    }

    /** @param array<string, mixed> $attributes */
    private function domainOf(User $owner, array $attributes = []): Domain
    {
        return Domain::factory()->create([
            'fqdn' => 'admin-only-'.bin2hex(random_bytes(5)).'.example',
            'owner_user_id' => $owner->id,
            'type' => DomainType::CaddyWebServer,
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function updatePayload(Domain $domain, array $changes): array
    {
        return [
            'fqdn' => $domain->fqdn,
            'type' => $domain->type->value,
            'enable_www_redirect' => (bool) $domain->enable_www_redirect,
            'enable_worker' => (bool) $domain->enable_worker,
            'worker_watch' => (bool) $domain->worker_watch,
            ...$changes,
        ];
    }

    private function reloadSucceeds(): void
    {
        $this->mock(ReloadService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('reloadCaddy')->andReturn(true);
            $mock->shouldReceive('lastCaddyConfigError')->andReturn(null);
        });
    }

    private function rulesFile(Domain $domain): string
    {
        return "{$this->composeRoot}/frankenphp/waf/generated/domains/{$domain->fqdn}.conf";
    }
}
