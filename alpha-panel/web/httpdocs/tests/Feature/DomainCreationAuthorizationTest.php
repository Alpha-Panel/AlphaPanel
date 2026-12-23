<?php

namespace Tests\Feature;

use App\Enums\DomainMode;
use App\Enums\DomainType;
use App\Enums\MailHosting;
use App\Models\Domain;
use App\Models\User;
use App\Services\Domain\DomainFormOptionsService;
use App\Services\ServerNetworkInfoService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Who may add a domain, which domains it may refer to and which host names it
 * may take. A new domain gets a site in the web server configuration that all
 * accounts share, so none of this can be left to the forms.
 */
class DomainCreationAuthorizationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config([
            'panel.system_reserved_domains' => ['panel.reserved.example'],
            'panel.mail.hostname' => '',
            // The provisioning action builds the Cloudflare client; no request is made for these domains.
            'panel.cloudflare_api_token' => 'not-a-real-token',
        ]);
    }

    // ── Right to add a domain ────────────────────────────────────────────

    public function test_a_domain_of_its_own_takes_the_create_permission(): void
    {
        $manager = $this->manager();
        $fqdn = $this->freeName();

        $this->actingAs($manager)->post(route('domains.store'), $this->mainPayload($fqdn))->assertForbidden();

        $this->assertDatabaseMissing('domains', ['fqdn' => $fqdn]);
    }

    public function test_a_user_with_the_create_permission_adds_a_domain_of_their_own(): void
    {
        $creator = $this->creator();
        $other = $this->manager();
        $fqdn = $this->freeName();

        $this->actingAs($creator)
            ->post(route('domains.store'), $this->mainPayload($fqdn, ['owner_user_id' => $other->id]))
            ->assertSessionHasNoErrors();

        // Only an administrator picks the owner.
        $this->assertDatabaseHas('domains', ['fqdn' => $fqdn, 'owner_user_id' => $creator->id]);
    }

    public function test_a_domain_manager_adds_a_subdomain_below_a_domain_they_manage(): void
    {
        $manager = $this->manager();
        $parent = $this->domainOf($manager);

        $this->actingAs($manager)
            ->post(route('domains.store'), $this->subdomainPayload($parent, "api.{$parent->fqdn}"))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('domains', [
            'fqdn' => "api.{$parent->fqdn}",
            'parent_domain_id' => $parent->id,
            'owner_user_id' => $manager->id,
        ]);
    }

    public function test_seeing_a_domain_is_not_enough_to_add_a_subdomain_below_it(): void
    {
        $viewer = $this->user();
        $viewer->givePermissionTo(Permission::findOrCreate('domain.view', 'web'));
        $parent = $this->domainOf($viewer);

        $this->actingAs($viewer)
            ->post(route('domains.store'), $this->subdomainPayload($parent, "api.{$parent->fqdn}"))
            ->assertSessionHasErrors(['parent_domain_id']);

        $this->assertDatabaseMissing('domains', ['fqdn' => "api.{$parent->fqdn}"]);
    }

    public function test_a_subdomain_cannot_be_hung_below_a_domain_of_another_account(): void
    {
        $manager = $this->manager();
        $foreign = $this->domainOf($this->manager());

        $this->actingAs($manager)
            ->post(route('domains.store'), $this->subdomainPayload($foreign, "api.{$foreign->fqdn}"))
            ->assertSessionHasErrors(['parent_domain_id']);

        $this->assertDatabaseMissing('domains', ['fqdn' => "api.{$foreign->fqdn}"]);
    }

    public function test_a_subdomain_lies_below_its_parent(): void
    {
        $manager = $this->manager();
        $parent = $this->domainOf($manager);
        $fqdn = $this->freeName();

        $this->actingAs($manager)
            ->post(route('domains.store'), $this->subdomainPayload($parent, $fqdn))
            ->assertSessionHasErrors(['fqdn']);

        // A name that merely ends in the parent's name is not below it either.
        $this->actingAs($manager)
            ->post(route('domains.store'), $this->subdomainPayload($parent, "x{$parent->fqdn}"))
            ->assertSessionHasErrors(['fqdn']);

        $this->assertDatabaseMissing('domains', ['fqdn' => $fqdn]);
        $this->assertDatabaseMissing('domains', ['fqdn' => "x{$parent->fqdn}"]);
    }

    // ── Linked domains lend their web root ───────────────────────────────

    public function test_a_new_domain_cannot_be_linked_to_a_domain_of_another_account(): void
    {
        $creator = $this->creator();
        $foreign = $this->domainOf($this->manager());
        $fqdn = $this->freeName();

        $this->actingAs($creator)
            ->post(route('domains.store'), $this->mainPayload($fqdn, [
                'mode' => DomainMode::Addon->value,
                'linked_domain_id' => $foreign->id,
            ]))
            ->assertSessionHasErrors(['linked_domain_id']);

        $this->assertDatabaseMissing('domains', ['fqdn' => $fqdn]);
    }

    public function test_an_existing_domain_cannot_be_linked_to_a_domain_of_another_account(): void
    {
        $manager = $this->manager();
        $domain = $this->domainOf($manager);
        $foreign = $this->domainOf($this->manager());

        $this->actingAs($manager)
            ->put(route('domains.update', $domain), $this->updatePayload($domain, ['linked_domain_id' => $foreign->id]))
            ->assertSessionHasErrors(['linked_domain_id']);

        $this->assertNull($domain->fresh()->linked_domain_id);
    }

    public function test_a_domain_is_linked_to_another_domain_of_the_same_account(): void
    {
        $manager = $this->manager();
        $domain = $this->domainOf($manager);
        $own = $this->domainOf($manager);

        $this->actingAs($manager)
            ->put(route('domains.update', $domain), $this->updatePayload($domain, ['linked_domain_id' => $own->id]))
            ->assertSessionHasNoErrors();

        $this->assertSame($own->id, $domain->fresh()->linked_domain_id);
        $this->assertSame($own->getWebRootPath(), $domain->fresh()->getWebRootPath());
    }

    public function test_a_link_an_administrator_stored_can_be_sent_back_but_not_moved(): void
    {
        $manager = $this->manager();
        $foreign = $this->domainOf($this->manager());
        $otherForeign = $this->domainOf($this->manager());
        $domain = $this->domainOf($manager, ['linked_domain_id' => $foreign->id]);

        $this->actingAs($manager)
            ->put(route('domains.update', $domain), $this->updatePayload($domain, ['linked_domain_id' => $foreign->id]))
            ->assertSessionHasNoErrors();

        $this->actingAs($manager)
            ->put(route('domains.update', $domain), $this->updatePayload($domain, ['linked_domain_id' => $otherForeign->id]))
            ->assertSessionHasErrors(['linked_domain_id']);

        $this->assertSame($foreign->id, $domain->fresh()->linked_domain_id);
    }

    public function test_a_domain_cannot_be_linked_to_itself(): void
    {
        $manager = $this->manager();
        $domain = $this->domainOf($manager);

        $this->actingAs($manager)
            ->put(route('domains.update', $domain), $this->updatePayload($domain, ['linked_domain_id' => $domain->id]))
            ->assertSessionHasErrors(['linked_domain_id']);
    }

    /**
     * A cast reads "5.5" as domain 5 and the database stores it as domain 6:
     * an id that is not a whole number names no domain at all.
     */
    public function test_a_fractional_id_does_not_reach_the_parent_next_to_an_own_domain(): void
    {
        $manager = $this->manager();
        $own = $this->domainOf($manager);
        $foreign = $this->domainOf($this->manager());
        $this->assertSame($own->id + 1, $foreign->id);

        foreach (["{$own->id}.5", "{$own->id}.9", "{$own->id}.0", "{$own->id}e0", "+{$own->id}"] as $id) {
            $payload = $this->subdomainPayload($own, "api.{$own->fqdn}");
            $payload['parent_domain_id'] = $id;

            $this->actingAs($manager)->post(route('domains.store'), $payload)->assertSessionHasErrors(['parent_domain_id']);
        }

        // A JSON number arrives as a float.
        $payload = $this->subdomainPayload($own, "api.{$own->fqdn}");
        $payload['parent_domain_id'] = $own->id + 0.5;
        $this->actingAs($manager)->postJson(route('domains.store'), $payload)->assertJsonValidationErrors(['parent_domain_id']);

        $this->assertDatabaseMissing('domains', ['fqdn' => "api.{$own->fqdn}"]);
        $this->assertSame(0, Domain::query()->where('parent_domain_id', $foreign->id)->count());
    }

    public function test_a_fractional_id_does_not_reach_the_link_next_to_an_own_domain(): void
    {
        $manager = $this->manager();
        $domain = $this->domainOf($manager);
        $own = $this->domainOf($manager);
        $foreign = $this->domainOf($this->manager());
        $this->assertSame($own->id + 1, $foreign->id);

        // The neighbour of an own domain, and the domain itself spelled another way.
        foreach (["{$own->id}.5", $own->id + 0.5, "{$domain->id}.0"] as $id) {
            $this->actingAs($manager)
                ->putJson(route('domains.update', $domain), $this->updatePayload($domain, ['linked_domain_id' => $id]))
                ->assertJsonValidationErrors(['linked_domain_id']);
        }

        $this->assertNull($domain->fresh()->linked_domain_id);

        $fqdn = $this->freeName();
        $this->actingAs($this->creatorFrom($manager))
            ->post(route('domains.store'), $this->mainPayload($fqdn, ['mode' => DomainMode::Addon->value, 'linked_domain_id' => "{$own->id}.5"]))
            ->assertSessionHasErrors(['linked_domain_id']);

        $this->assertDatabaseMissing('domains', ['fqdn' => $fqdn]);
    }

    public function test_links_that_form_a_loop_do_not_recurse(): void
    {
        $owner = $this->manager();
        $first = $this->domainOf($owner);
        $second = $this->domainOf($owner, ['linked_domain_id' => $first->id]);
        $first->update(['linked_domain_id' => $second->id]);

        $this->assertSame("/var/www/vhosts/{$first->fqdn}/httpdocs/public", $first->fresh()->getWebRootPath());
        $this->assertSame("/var/www/vhosts/{$second->fqdn}/httpdocs/public", $second->fresh()->getWebRootPath());
    }

    // ── Host names ───────────────────────────────────────────────────────

    public function test_a_name_below_a_domain_of_another_account_is_refused(): void
    {
        $creator = $this->creator();
        $foreign = $this->domainOf($this->manager());
        $own = $this->domainOf($creator);

        $this->actingAs($creator)
            ->post(route('domains.store'), $this->mainPayload("shop.{$foreign->fqdn}"))
            ->assertSessionHasErrors(['fqdn']);

        $this->actingAs($creator)
            ->put(route('domains.update', $own), $this->updatePayload($own, ['additional_hostnames' => ["cdn.{$foreign->fqdn}"]]))
            ->assertSessionHasErrors(['additional_hostnames']);

        $this->actingAs($creator)
            ->put(route('domains.update', $own), $this->updatePayload($own, ['fqdn' => "blog.{$foreign->fqdn}"]))
            ->assertSessionHasErrors(['fqdn']);

        $this->assertDatabaseMissing('domains', ['fqdn' => "shop.{$foreign->fqdn}"]);
        $this->assertSame([], $own->fresh()->additional_hostnames);
    }

    public function test_names_below_an_own_domain_and_free_names_are_accepted(): void
    {
        $creator = $this->creator();
        $own = $this->domainOf($creator);
        $alias = $this->freeName();

        $this->actingAs($creator)
            ->post(route('domains.store'), $this->mainPayload("shop.{$own->fqdn}"))
            ->assertSessionHasNoErrors();

        $this->actingAs($creator)
            ->put(route('domains.update', $own), $this->updatePayload($own, ['additional_hostnames' => [$alias, "cdn.{$own->fqdn}"]]))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('domains', ['fqdn' => "shop.{$own->fqdn}", 'owner_user_id' => $creator->id]);
        $this->assertSame([$alias, "cdn.{$own->fqdn}"], $own->fresh()->additional_hostnames);
    }

    public function test_an_administrator_places_a_domain_below_a_domain_of_another_account(): void
    {
        $foreign = $this->domainOf($this->manager());

        $this->actingAs($this->admin())
            ->post(route('domains.store'), $this->mainPayload("shop.{$foreign->fqdn}"))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('domains', ['fqdn' => "shop.{$foreign->fqdn}"]);
    }

    public function test_a_host_name_another_domain_answers_for_is_refused_for_everyone(): void
    {
        $admin = $this->admin();
        $taken = $this->domainOf($this->manager(), ['enable_www_redirect' => true, 'additional_hostnames' => ['Alias-Of.'.$this->freeName()]]);
        $domain = $this->domainOf($admin);

        // The other domain's own name, its www redirect host and its alias.
        foreach ([$taken->fqdn, "www.{$taken->fqdn}", strtolower($taken->additional_hostnames[0])] as $host) {
            $this->actingAs($admin)
                ->put(route('domains.update', $domain), $this->updatePayload($domain, ['additional_hostnames' => [$host]]))
                ->assertSessionHasErrors(['additional_hostnames']);
        }

        // A domain of its own with the name of that redirect host.
        $this->actingAs($admin)
            ->post(route('domains.store'), $this->mainPayload("www.{$taken->fqdn}"))
            ->assertSessionHasErrors(['fqdn']);

        // A www redirect onto a name that is a domain already.
        $www = $this->domainOf($admin, ['fqdn' => "www.{$domain->fqdn}"]);
        $this->actingAs($admin)
            ->put(route('domains.update', $domain), $this->updatePayload($domain, ['enable_www_redirect' => true]))
            ->assertSessionHasErrors(['fqdn']);

        $this->assertSame([], $domain->fresh()->additional_hostnames);
        $this->assertFalse($domain->fresh()->enable_www_redirect);
        $this->assertDatabaseMissing('domains', ['fqdn' => "www.{$taken->fqdn}"]);
        $this->assertNotNull($www->fresh());
    }

    public function test_a_domain_cannot_list_one_of_its_own_names_twice(): void
    {
        $admin = $this->admin();
        $domain = $this->domainOf($admin);

        $this->actingAs($admin)
            ->put(route('domains.update', $domain), $this->updatePayload($domain, [
                'enable_www_redirect' => true,
                'additional_hostnames' => ["www.{$domain->fqdn}"],
            ]))
            ->assertSessionHasErrors(['additional_hostnames']);

        $this->actingAs($admin)
            ->put(route('domains.update', $domain), $this->updatePayload($domain, ['additional_hostnames' => [$domain->fqdn]]))
            ->assertSessionHasErrors(['additional_hostnames']);
    }

    public function test_the_name_of_a_system_service_cannot_be_an_alias(): void
    {
        $admin = $this->admin();
        $domain = $this->domainOf($admin);

        $this->actingAs($admin)
            ->put(route('domains.update', $domain), $this->updatePayload($domain, ['additional_hostnames' => ['Panel.Reserved.Example']]))
            ->assertSessionHasErrors(['additional_hostnames']);
    }

    public function test_the_webmail_hosts_of_a_domain_with_local_mail_are_taken(): void
    {
        config(['panel.mail.hostname' => 'mail.provider.example']);

        $manager = $this->manager();
        $parent = $this->domainOf($manager, ['mail_hosting' => MailHosting::Local]);

        $this->actingAs($manager)
            ->post(route('domains.store'), $this->subdomainPayload($parent, "webmail.{$parent->fqdn}"))
            ->assertSessionHasErrors(['fqdn']);

        $this->actingAs($manager)
            ->post(route('domains.store'), $this->subdomainPayload($parent, "shop.{$parent->fqdn}"))
            ->assertSessionHasNoErrors();
    }

    public function test_names_a_domain_holds_already_are_not_questioned_again(): void
    {
        $manager = $this->manager();
        $foreign = $this->domainOf($this->manager());
        // Placed by an administrator before these checks existed.
        $domain = $this->domainOf($manager, [
            'fqdn' => "legacy.{$foreign->fqdn}",
            'additional_hostnames' => ["old.{$foreign->fqdn}"],
        ]);

        $this->actingAs($manager)
            ->put(route('domains.update', $domain), $this->updatePayload($domain, [
                'additional_hostnames' => ["old.{$foreign->fqdn}"],
                'enable_worker' => true,
                'worker_num' => 2,
            ]))
            ->assertSessionHasNoErrors();

        $this->assertTrue($domain->fresh()->enable_worker);
    }

    // ── Renaming ─────────────────────────────────────────────────────────

    public function test_a_subdomain_cannot_be_renamed_out_of_its_parent(): void
    {
        $manager = $this->manager();
        $parent = $this->domainOf($manager);
        $subdomain = $this->domainOf($manager, [
            'fqdn' => "api.{$parent->fqdn}",
            'mode' => DomainMode::Subdomain,
            'parent_domain_id' => $parent->id,
        ]);

        $this->actingAs($manager)
            ->put(route('domains.update', $subdomain), $this->updatePayload($subdomain, ['fqdn' => $this->freeName()]))
            ->assertSessionHasErrors(['fqdn']);

        $this->actingAs($manager)
            ->put(route('domains.update', $subdomain), $this->updatePayload($subdomain, ['fqdn' => "v2.{$parent->fqdn}"]))
            ->assertSessionHasNoErrors();

        $this->assertSame("v2.{$parent->fqdn}", $subdomain->fresh()->fqdn);
    }

    public function test_only_a_wildcard_subdomain_carries_a_wildcard_name(): void
    {
        $manager = $this->manager();
        $domain = $this->domainOf($manager);

        $this->actingAs($manager)
            ->put(route('domains.update', $domain), $this->updatePayload($domain, ['fqdn' => "*.{$domain->fqdn}"]))
            ->assertSessionHasErrors(['fqdn']);

        $this->assertSame($domain->fqdn, $domain->fresh()->fqdn);
    }

    // ── API ──────────────────────────────────────────────────────────────

    public function test_the_api_refuses_host_names_that_are_taken_or_belong_to_another_account(): void
    {
        $manager = $this->manager();
        $domain = $this->domainOf($manager);
        $foreign = $this->domainOf($this->manager());
        $token = $manager->createToken('test', ['domains:write'])->plainTextToken;

        $this->withToken($token)
            ->putJson("/api/domains/{$domain->id}", ['additional_hostnames' => [$foreign->fqdn]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['additional_hostnames']);

        $this->withToken($token)
            ->putJson("/api/domains/{$domain->id}", ['additional_hostnames' => ["cdn.{$foreign->fqdn}"]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['additional_hostnames']);

        $this->withToken($token)
            ->putJson("/api/domains/{$domain->id}", ['additional_hostnames' => ["cdn.{$domain->fqdn}"]])
            ->assertOk();

        $this->assertSame(["cdn.{$domain->fqdn}"], $domain->fresh()->additional_hostnames);
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    public function test_the_create_form_offers_only_domains_the_user_may_refer_to(): void
    {
        $this->mock(ServerNetworkInfoService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getServerIpAddresses')->andReturn([]);
        });
        $options = app(DomainFormOptionsService::class);

        // Sees the domain, may not change it: creating below it or linking to it would be refused.
        $viewer = $this->user();
        $viewer->givePermissionTo(Permission::findOrCreate('domain.view', 'web'));
        $this->domainOf($viewer);

        $manager = $this->manager();
        $own = $this->domainOf($manager);
        $foreign = $this->domainOf($this->manager());

        $forViewer = $options->forCreate($viewer);
        $forManager = $options->forCreate($manager);

        $this->assertCount(0, $forViewer['parentDomains']);
        $this->assertCount(0, $forViewer['linkableDomains']);
        $this->assertSame([$own->id], $forManager['parentDomains']->pluck('id')->all());
        $this->assertSame([$own->id], $forManager['linkableDomains']->pluck('id')->all());
        $this->assertNotContains($foreign->id, $forManager['parentDomains']->pluck('id')->all());
    }

    private function admin(): User
    {
        return $this->user(['admin' => true]);
    }

    /** A user who is not an administrator and holds the rights of the "Domain Manager" role used here. */
    private function manager(): User
    {
        $user = $this->user();

        foreach (['domain.view', 'domain.edit'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    /** A domain manager who may also add domains of their own. */
    private function creator(): User
    {
        $user = $this->manager();
        $user->givePermissionTo(Permission::findOrCreate('panel.domains.create', 'web'));

        return $user;
    }

    /** The same user, now also allowed to add domains of their own. */
    private function creatorFrom(User $user): User
    {
        $user->givePermissionTo(Permission::findOrCreate('panel.domains.create', 'web'));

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
        $name = 'creation-'.bin2hex(random_bytes(5));

        return User::factory()->create(['username' => $name, 'email' => "{$name}@example.com", ...$attributes]);
    }

    private function freeName(): string
    {
        return 'creation-'.bin2hex(random_bytes(5)).'.example';
    }

    /** @param array<string, mixed> $attributes */
    private function domainOf(User $owner, array $attributes = []): Domain
    {
        return Domain::factory()->create([
            'fqdn' => $this->freeName(),
            'owner_user_id' => $owner->id,
            'type' => DomainType::CaddyWebServer,
            'enable_www_redirect' => false,
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function mainPayload(string $fqdn, array $changes = []): array
    {
        return [
            'mode' => DomainMode::Main->value,
            'fqdn' => $fqdn,
            'type' => DomainType::CaddyWebServer->value,
            'cloudflare_mode' => 'skip',
            'enable_www_redirect' => false,
            'enable_worker' => false,
            'worker_watch' => false,
            ...$changes,
        ];
    }

    /** @return array<string, mixed> */
    private function subdomainPayload(Domain $parent, string $fqdn): array
    {
        return [
            'mode' => DomainMode::Subdomain->value,
            'fqdn' => $fqdn,
            'type' => DomainType::CaddyWebServer->value,
            'parent_domain_id' => $parent->id,
            'enable_www_redirect' => false,
            'enable_worker' => false,
            'worker_watch' => false,
            'create_dns_record' => false,
        ];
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
}
