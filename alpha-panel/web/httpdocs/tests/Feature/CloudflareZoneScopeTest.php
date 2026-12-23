<?php

namespace Tests\Feature;

use App\Enums\DnsProvider;
use App\Enums\DomainMode;
use App\Enums\DomainType;
use App\Exceptions\CloudflareException;
use App\Models\Domain;
use App\Models\User;
use App\Services\CloudflareClient;
use App\Services\CloudflareDnsService;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * The panel reaches every zone of the Cloudflare account with one token and
 * finds a zone by the name of a domain. So what a user may do to a zone has to
 * be decided by the panel: whose zone it is, which records in it are theirs and
 * which object an id names.
 */
class CloudflareZoneScopeTest extends TestCase
{
    use DatabaseTransactions;

    private const RECORD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const SUBDOMAIN_RECORD = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';

    private const OTHER_ZONE = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /** @var list<string> "METHOD path" of every call made to Cloudflare */
    private array $calls = [];

    /** @var array<string, string> zone name => zone id */
    private array $zones = [];

    /** @var array<string, list<array<string, mixed>>> zone id => records */
    private array $records = [];

    /** Whether Cloudflare refuses to create DNS records. */
    private bool $recordsCannotBeCreated = false;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config([
            'panel.cloudflare_api_token' => 'not-a-real-token',
            'panel.cloudflare_account_id' => str_repeat('c', 32),
            'panel.system_reserved_domains' => [],
            'panel.mail.hostname' => '',
            'panel.server_public_ips' => ['203.0.113.10'],
            'panel.server_private_ips' => [],
        ]);

        $cloudflare = new CloudflareClient;
        $cloudflare->setHttpClient(new Client([
            'base_uri' => 'https://api.cloudflare.com/client/v4/',
            'handler' => HandlerStack::create(fn (RequestInterface $request) => Create::promiseFor($this->answer($request))),
        ]));
        $this->app->instance(CloudflareClient::class, $cloudflare);
    }

    // ── Ids are one path segment ─────────────────────────────────────────

    /** @return array<string, array{string}> */
    public static function notAnId(): array
    {
        return [
            'record of another zone' => ['../../'.self::OTHER_ZONE.'/dns_records/'.self::RECORD],
            'other endpoint' => ['../settings/ssl'],
            'query' => [self::RECORD.'?per_page=1'],
            'fragment' => [self::RECORD.'#'],
            'trailing slash' => [self::RECORD.'/'],
            'encoded slash' => ['..%2f..%2f'.self::OTHER_ZONE],
            'too short' => [substr(self::RECORD, 1)],
            'too long' => [self::RECORD.'a'],
            'not hex' => [str_repeat('g', 32)],
            'empty' => [''],
        ];
    }

    /**
     * Not for request fields: the framework trims those before the panel sees them.
     *
     * @return array<string, array{string}>
     */
    public static function untrimmedId(): array
    {
        return ['line break' => [self::RECORD."\n"]];
    }

    #[DataProvider('notAnId')]
    #[DataProvider('untrimmedId')]
    public function test_the_service_makes_no_call_for_what_is_not_an_id(string $id): void
    {
        $service = app(CloudflareDnsService::class);
        $zone = str_repeat('d', 32);

        $this->assertFalse($service->deleteRecord($zone, $id));
        $this->assertFalse($service->deleteFirewallRule($zone, $id));

        foreach ([
            fn () => $service->getRecordDetails($zone, $id),
            fn () => $service->updateRecord($zone, $id, ['type' => 'A', 'name' => 'www', 'content' => '203.0.113.10']),
        ] as $call) {
            try {
                $call();
                $this->fail('A call was made for something that is not an id.');
            } catch (CloudflareException) {
                // expected
            }
        }

        $this->assertSame([], $this->writes());
        $this->assertSame([], array_filter($this->calls, fn (string $call): bool => str_contains($call, 'dns_records')));
    }

    public function test_the_service_makes_no_call_for_what_is_not_a_setting_name(): void
    {
        $service = app(CloudflareDnsService::class);
        $zone = str_repeat('d', 32);

        foreach (['../dnssec', 'ssl/../../'.self::OTHER_ZONE.'/settings/ssl', 'ssl?x=1', 'SSL', '', "ssl\n"] as $setting) {
            $this->assertNull($service->updateZoneSetting($zone, $setting, 'off'));
            $this->assertNull($service->getZoneSetting($zone, $setting));
        }

        $this->assertSame([], $this->calls);
    }

    public function test_an_id_and_a_setting_name_still_reach_cloudflare(): void
    {
        $service = app(CloudflareDnsService::class);
        $zone = str_repeat('d', 32);

        $this->assertTrue($service->deleteRecord($zone, self::RECORD));
        $this->assertIsArray($service->updateZoneSetting($zone, 'always_use_https', 'on'));

        $this->assertSame([
            "DELETE zones/{$zone}/dns_records/".self::RECORD,
            "PATCH zones/{$zone}/settings/always_use_https",
        ], $this->calls);
    }

    // ── DNS records of a domain ──────────────────────────────────────────

    #[DataProvider('notAnId')]
    public function test_a_record_is_not_changed_or_deleted_by_something_that_is_not_its_id(string $id): void
    {
        $owner = $this->dnsUser();
        $domain = $this->cloudflareDomain($owner);
        $this->zoneWithRecords($domain->fqdn);

        $this->actingAs($owner);

        $this->deleteJson("/domains/{$domain->id}/dns", ['dns_id' => $id])->assertStatus(422);

        if (trim($id) !== '') {
            $this->postJson("/domains/{$domain->id}/dns", [
                'dns_id' => $id,
                'record_type' => 'A',
                'name' => 'www',
                'content' => '203.0.113.99',
            ])->assertStatus(422);
        }

        $this->assertSame([], $this->writes());
    }

    public function test_the_owner_still_changes_and_deletes_a_record_of_the_domain(): void
    {
        $owner = $this->dnsUser();
        $domain = $this->cloudflareDomain($owner);
        $zone = $this->zoneWithRecords($domain->fqdn);

        $this->actingAs($owner);

        $this->postJson("/domains/{$domain->id}/dns", [
            'dns_id' => self::RECORD,
            'record_type' => 'A',
            'name' => "www.{$domain->fqdn}",
            'content' => '203.0.113.99',
        ])->assertOk();
        $this->deleteJson("/domains/{$domain->id}/dns", ['dns_id' => self::RECORD])->assertOk();

        $this->assertSame([
            "PUT zones/{$zone}/dns_records/".self::RECORD,
            "DELETE zones/{$zone}/dns_records/".self::RECORD,
        ], $this->writes());
    }

    public function test_rights_on_a_subdomain_show_its_own_records_only(): void
    {
        [$owner, $guest, $parent, $subdomain] = $this->sharedSubdomain();
        $this->zoneWithRecords($parent->fqdn, $subdomain->fqdn);

        $names = fn () => collect($this->getJson("/domains/{$subdomain->id}/dns/json")->assertOk()->json('data'))
            ->pluck('name')->sort()->values()->all();

        $this->actingAs($guest);
        $this->assertSame([$subdomain->fqdn, "www.{$subdomain->fqdn}"], $names());

        $this->actingAs($owner);
        $this->assertEqualsCanonicalizing(
            [$parent->fqdn, "www.{$parent->fqdn}", "other.{$parent->fqdn}", $subdomain->fqdn, "www.{$subdomain->fqdn}"],
            $names(),
        );
    }

    public function test_rights_on_a_subdomain_change_its_own_records_only(): void
    {
        [, $guest, $parent, $subdomain] = $this->sharedSubdomain();
        $zone = $this->zoneWithRecords($parent->fqdn, $subdomain->fqdn);
        $url = "/domains/{$subdomain->id}/dns";
        $record = fn (array $changes): array => ['record_type' => 'A', 'content' => '203.0.113.99', ...$changes];

        $this->actingAs($guest);

        // New records outside the subdomain, and the kinds that belong to the zone.
        foreach ([
            ['name' => "www.{$parent->fqdn}"],
            ['name' => $parent->fqdn],
            ['name' => '@'],
            ['name' => 'www'],
            ['name' => "evil{$subdomain->fqdn}"],
            ['name' => "{$subdomain->fqdn}.evil"],
            ['name' => $subdomain->fqdn, 'record_type' => 'NS', 'content' => 'ns1.attacker.example'],
        ] as $outside) {
            $this->postJson($url, $record($outside))->assertForbidden();
        }

        // A record of the parent, named by its id, with or without a name of the subdomain's own.
        $this->postJson($url, $record(['dns_id' => self::RECORD, 'name' => "www.{$subdomain->fqdn}"]))->assertForbidden();
        $this->deleteJson($url, ['dns_id' => self::RECORD])->assertForbidden();

        $this->assertSame([], $this->writes());

        $this->postJson($url, $record(['name' => "api.{$subdomain->fqdn}"]))->assertOk();
        $this->postJson($url, $record(['dns_id' => self::SUBDOMAIN_RECORD, 'name' => "www.{$subdomain->fqdn}"]))->assertOk();
        $this->deleteJson($url, ['dns_id' => self::SUBDOMAIN_RECORD])->assertOk();

        $this->assertSame([
            "POST zones/{$zone}/dns_records",
            "PUT zones/{$zone}/dns_records/".self::SUBDOMAIN_RECORD,
            "DELETE zones/{$zone}/dns_records/".self::SUBDOMAIN_RECORD,
        ], $this->writes());
    }

    public function test_the_records_page_of_a_subdomain_is_sent_without_its_parent(): void
    {
        [, $guest, , $subdomain] = $this->sharedSubdomain();

        $this->actingAs($guest)
            ->get("/domains/{$subdomain->id}/dns")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('domain.id', $subdomain->id)
                ->missing('domain.parent_domain'));
    }

    // ── The zone as a whole ──────────────────────────────────────────────

    public function test_rights_on_a_subdomain_do_not_reach_the_zone_of_its_parent(): void
    {
        [, $guest, $parent, $subdomain] = $this->sharedSubdomain();
        $this->zoneWithRecords($parent->fqdn, $subdomain->fqdn);
        $base = "/domains/{$subdomain->id}/cloudflare";

        $this->actingAs($guest);

        $this->get("{$base}/manage")->assertForbidden();
        $this->getJson("{$base}/summary")->assertForbidden();
        $this->getJson("{$base}/settings")->assertForbidden();
        $this->getJson("{$base}/firewall-rules")->assertForbidden();
        $this->getJson("{$base}/dnssec-status")->assertForbidden();
        $this->getJson($base)->assertForbidden();
        $this->postJson("{$base}/setting", ['setting' => 'ssl', 'value' => 'off'])->assertForbidden();
        $this->postJson("{$base}/setting", ['setting' => 'under_attack', 'value' => true])->assertForbidden();
        $this->postJson("{$base}/dnssec", ['status' => 'disabled'])->assertForbidden();
        $this->postJson("{$base}/purge-cache")->assertForbidden();
        $this->postJson("{$base}/sync")->assertForbidden();
        $this->postJson("{$base}/add")->assertForbidden();
        $this->postJson("{$base}/firewall-rules", ['expression' => 'true', 'action' => 'block'])->assertForbidden();
        $this->deleteJson("{$base}/firewall-rules/".self::RECORD)->assertForbidden();

        $this->assertSame([], $this->calls);
        $this->assertSame(DnsProvider::Cloudflare, $parent->fresh()->dns_provider);
    }

    public function test_the_zone_is_managed_through_a_subdomain_by_someone_with_rights_on_the_parent(): void
    {
        [$owner, $guest, $parent, $subdomain] = $this->sharedSubdomain();
        $zone = $this->zoneWithRecords($parent->fqdn, $subdomain->fqdn);
        $base = "/domains/{$subdomain->id}/cloudflare";

        $this->actingAs($owner)
            ->postJson("{$base}/setting", ['setting' => 'always_use_https', 'value' => 'on'])
            ->assertOk();

        $parent->authorizedUsers()->attach($guest->id);
        $this->actingAs($guest)
            ->postJson("{$base}/setting", ['setting' => 'always_use_https', 'value' => 'off'])
            ->assertOk();

        $this->assertSame([
            "PATCH zones/{$zone}/settings/always_use_https",
            "PATCH zones/{$zone}/settings/always_use_https",
        ], $this->writes());
    }

    // ── Attaching a new domain to a zone ─────────────────────────────────

    public function test_a_user_cannot_attach_a_new_domain_to_a_zone_that_is_already_in_the_account(): void
    {
        $creator = $this->creator();
        $fqdn = $this->freeName();
        $this->zoneWithRecords($fqdn);

        $this->actingAs($creator);

        foreach (['add', 'existing'] as $mode) {
            $this->post(route('domains.store'), $this->payload($fqdn, $mode))->assertSessionHasErrors(['cloudflare_mode']);
        }

        // Asking for Cloudflare without a mode would attach the domain as well.
        $this->post(route('domains.store'), $this->payload($fqdn, 'skip', ['dns_provider' => 'cloudflare']))
            ->assertSessionHasErrors(['cloudflare_mode']);

        $this->assertDatabaseMissing('domains', ['fqdn' => $fqdn]);
        $this->assertSame([], $this->writes());
    }

    public function test_a_user_cannot_mark_a_new_domain_as_being_on_cloudflare_without_a_zone_made_for_it(): void
    {
        $creator = $this->creator();
        $fqdn = $this->freeName();

        $this->actingAs($creator)
            ->post(route('domains.store'), $this->payload($fqdn, 'existing'))
            ->assertSessionHasErrors(['cloudflare_mode']);

        $this->assertDatabaseMissing('domains', ['fqdn' => $fqdn]);
    }

    public function test_a_user_gets_a_zone_made_for_a_new_domain(): void
    {
        $creator = $this->creator();
        $fqdn = $this->freeName();

        $this->actingAs($creator)
            ->post(route('domains.store'), $this->payload($fqdn, 'add'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('domains', ['fqdn' => $fqdn, 'owner_user_id' => $creator->id, 'dns_provider' => 'cloudflare']);
        $this->assertContains('POST zones', $this->writes());
    }

    public function test_a_user_can_try_again_after_the_zone_was_made_and_the_records_failed(): void
    {
        $creator = $this->creator();
        $somebodyElse = $this->creator();
        $fqdn = $this->freeName();

        // The zone is made, the records are not, and no domain is stored.
        $this->recordsCannotBeCreated = true;
        $this->actingAs($creator)
            ->post(route('domains.store'), $this->payload($fqdn, 'add', ['create_dns_record' => true]))
            ->assertSessionHasErrors(['dns_target_ip']);
        $this->assertDatabaseMissing('domains', ['fqdn' => $fqdn]);
        $this->assertArrayHasKey($fqdn, $this->zones);
        $this->recordsCannotBeCreated = false;

        // It was made for that user, and for nobody else.
        $this->actingAs($somebodyElse)
            ->post(route('domains.store'), $this->payload($fqdn, 'add', ['create_dns_record' => true]))
            ->assertSessionHasErrors(['cloudflare_mode']);
        $this->assertDatabaseMissing('domains', ['fqdn' => $fqdn]);

        $this->actingAs($creator)
            ->post(route('domains.store'), $this->payload($fqdn, 'add', ['create_dns_record' => true]))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('domains', ['fqdn' => $fqdn, 'owner_user_id' => $creator->id, 'dns_provider' => 'cloudflare']);
    }

    public function test_an_administrator_attaches_a_new_domain_to_an_existing_zone(): void
    {
        $admin = $this->user(['admin' => true]);

        foreach (['add', 'existing'] as $mode) {
            $fqdn = $this->freeName();
            $this->zoneWithRecords($fqdn);

            $this->actingAs($admin)
                ->post(route('domains.store'), $this->payload($fqdn, $mode))
                ->assertSessionHasNoErrors();

            $this->assertDatabaseHas('domains', ['fqdn' => $fqdn, 'dns_provider' => 'cloudflare']);
        }

        $this->assertNotContains('POST zones', $this->writes());
    }

    public function test_a_failing_lookup_is_not_read_as_no_zone(): void
    {
        $creator = $this->creator();
        $fqdn = $this->freeName();
        $this->zones[$fqdn] = 'unavailable';

        $this->actingAs($creator)
            ->post(route('domains.store'), $this->payload($fqdn, 'add'))
            ->assertSessionHasErrors(['cloudflare_mode']);

        $this->assertDatabaseMissing('domains', ['fqdn' => $fqdn]);
        $this->assertSame([], $this->writes());
    }

    // ── The stand-in for the Cloudflare API ──────────────────────────────

    private function answer(RequestInterface $request): Response
    {
        $method = $request->getMethod();
        $path = substr($request->getUri()->getPath(), strlen('/client/v4/'));
        parse_str($request->getUri()->getQuery(), $query);

        $this->calls[] = "{$method} {$path}";

        $result = match (true) {
            $method === 'GET' && $path === 'zones' => $this->zonesNamed((string) ($query['name'] ?? '')),
            $method === 'POST' && $path === 'zones' => $this->newZone((string) (json_decode((string) $request->getBody(), true)['name'] ?? '')),
            $method === 'GET' && preg_match('~\Azones/([a-f0-9]{32})\z~', $path, $m) === 1 => [
                'id' => $m[1],
                'name' => (string) array_search($m[1], $this->zones, true),
                'status' => 'active',
                'name_servers' => ['ns1.example.net', 'ns2.example.net'],
            ],
            $method === 'GET' && preg_match('~\Azones/([a-f0-9]{32})/dns_records\z~', $path, $m) === 1 => $this->records[$m[1]] ?? [],
            $method === 'GET' && preg_match('~\Azones/([a-f0-9]{32})/dns_records/([a-f0-9]{32})\z~', $path, $m) === 1 => collect($this->records[$m[1]] ?? [])->firstWhere('id', $m[2]),
            $method === 'GET' && preg_match('~\Azones/[a-f0-9]{32}/settings/([a-z0-9_]+)\z~', $path, $m) === 1 => ['id' => $m[1], 'value' => 'off'],
            $method === 'PATCH' && preg_match('~\Azones/[a-f0-9]{32}/settings/([a-z0-9_]+)\z~', $path, $m) === 1 => [
                'id' => $m[1],
                'value' => json_decode((string) $request->getBody(), true)['value'] ?? null,
            ],
            $method === 'PUT' && str_contains($path, '/dns_records/') => ['id' => self::RECORD],
            $method === 'POST' && str_ends_with($path, '/dns_records') && $this->recordsCannotBeCreated => 'unavailable',
            default => [],
        };

        if ($result === 'unavailable') {
            return new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => false,
                'errors' => [['code' => 10000, 'message' => 'Authentication error']],
            ]));
        }

        if ($result === null) {
            return new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'success' => false,
                'errors' => [['code' => 81044, 'message' => 'Record does not exist.']],
            ]));
        }

        return new Response(200, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'result' => $result]));
    }

    /** @return list<array<string, mixed>>|string */
    private function zonesNamed(string $name): array|string
    {
        $id = $this->zones[$name] ?? null;

        if ($id === 'unavailable') {
            return 'unavailable';
        }

        return $id === null ? [] : [['id' => $id, 'name' => $name, 'status' => 'active']];
    }

    /** @return array<string, mixed> */
    private function newZone(string $name): array
    {
        $this->zones[$name] = bin2hex(random_bytes(16));

        return ['id' => $this->zones[$name], 'name' => $name, 'status' => 'pending'];
    }

    /**
     * A zone in the account, with records for its own name and, when given,
     * for a subdomain. Returns the zone id.
     */
    private function zoneWithRecords(string $zoneName, ?string $subdomain = null): string
    {
        $zone = bin2hex(random_bytes(16));
        $this->zones[$zoneName] = $zone;

        $record = fn (string $name, ?string $id = null): array => [
            'id' => $id ?? bin2hex(random_bytes(16)),
            'type' => 'A',
            'name' => $name,
            'content' => '203.0.113.10',
            'ttl' => 1,
            'proxied' => false,
            'zone_id' => $zone,
        ];

        $this->records[$zone] = [
            $record($zoneName),
            $record("www.{$zoneName}", self::RECORD),
            $record("other.{$zoneName}"),
        ];

        if ($subdomain !== null) {
            $this->records[$zone][] = $record($subdomain);
            $this->records[$zone][] = $record("www.{$subdomain}", self::SUBDOMAIN_RECORD);
        }

        return $zone;
    }

    /** @return list<string> the calls that change something */
    private function writes(): array
    {
        return array_values(array_filter($this->calls, fn (string $call): bool => ! str_starts_with($call, 'GET ')));
    }

    // ── Users and domains ────────────────────────────────────────────────

    /** @param array<string, mixed> $attributes */
    private function user(array $attributes = []): User
    {
        $name = 'zone-'.bin2hex(random_bytes(5));

        return User::factory()->create(['username' => $name, 'email' => "{$name}@example.com", ...$attributes]);
    }

    /** A user who is not an administrator and holds every DNS and Cloudflare right for the domains they can reach. */
    private function dnsUser(): User
    {
        $user = $this->user();

        foreach ([
            'domain.view', 'domain.edit', 'domain.dns.view', 'domain.dns.manage',
            'domain.cloudflare.view', 'domain.cloudflare.manage',
        ] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    /** Such a user who may also add domains of their own. */
    private function creator(): User
    {
        $user = $this->dnsUser();
        $user->givePermissionTo(Permission::findOrCreate('panel.domains.create', 'web'));

        return $user;
    }

    private function freeName(): string
    {
        return 'zone-'.bin2hex(random_bytes(5)).'.example';
    }

    /** @param array<string, mixed> $attributes */
    private function cloudflareDomain(User $owner, array $attributes = []): Domain
    {
        return Domain::factory()->create([
            'fqdn' => $this->freeName(),
            'owner_user_id' => $owner->id,
            'type' => DomainType::CaddyWebServer,
            'enable_www_redirect' => false,
            'dns_provider' => DnsProvider::Cloudflare,
            ...$attributes,
        ]);
    }

    /**
     * A domain with a subdomain, both on Cloudflare, and a second user who was
     * given the subdomain only.
     *
     * @return array{User, User, Domain, Domain}
     */
    private function sharedSubdomain(): array
    {
        $owner = $this->dnsUser();
        $guest = $this->dnsUser();
        $parent = $this->cloudflareDomain($owner);
        $subdomain = $this->cloudflareDomain($owner, [
            'fqdn' => "shop.{$parent->fqdn}",
            'mode' => DomainMode::Subdomain,
            'parent_domain_id' => $parent->id,
        ]);
        $subdomain->authorizedUsers()->attach($guest->id);

        return [$owner, $guest, $parent, $subdomain];
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function payload(string $fqdn, string $cloudflareMode, array $changes = []): array
    {
        return [
            'mode' => DomainMode::Main->value,
            'fqdn' => $fqdn,
            'type' => DomainType::CaddyWebServer->value,
            'cloudflare_mode' => $cloudflareMode,
            'dns_target_ip' => '203.0.113.10',
            'enable_www_redirect' => false,
            'enable_worker' => false,
            'worker_watch' => false,
            ...$changes,
        ];
    }
}
