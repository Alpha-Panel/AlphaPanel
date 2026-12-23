<?php

namespace Tests\Feature\Mail;

use App\Enums\DomainType;
use App\Enums\MailHosting;
use App\Models\Domain;
use App\Models\User;
use App\Rules\MailLocalPart;
use App\Services\Mail\Exceptions\MailboxNotFoundException;
use App\Services\Mail\Providers\MailuProvider;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * The mailbox a request names is "<local part>@<domain of the account>". The
 * local part comes from the URL and the address goes into the path of the call
 * to the mail server, so it must not be able to name a mailbox of another domain.
 */
class MailboxAddressTest extends TestCase
{
    use DatabaseTransactions;

    private const API = 'http://mailu.test/api/v1';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'panel.features.mailu' => true,
            'panel.features.mail' => true,
            'panel.mail.mailu_api_base' => self::API,
            'services.mailu.api_token' => 'not-a-real-token',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'mailu.test/*' => Http::response(['email' => 'info@example.test', 'enabled' => true]),
        ]);
    }

    /** @return array<string, array{string}> */
    public static function foreignAddresses(): array
    {
        return [
            'fragment cuts off the own domain' => ['victim@other.test#'],
            'query cuts off the own domain' => ['victim@other.test?'],
            'second at sign' => ['victim@other.test'],
            'path separator' => ['a/b'],
            'parent directory' => ['../domain/other.test'],
            'backslash' => ['a\\b'],
            'space' => ['a b'],
            'too long' => [str_repeat('a', 65)],
        ];
    }

    /**
     * Not for form fields: the framework trims those before the panel sees them.
     *
     * @return array<string, array{string}>
     */
    public static function untrimmedNames(): array
    {
        return [
            'line break' => ["info\n"],
            'null byte' => ["info\0"],
        ];
    }

    /** @return array<string, array{string}> */
    public static function noName(): array
    {
        return ['empty' => ['']];
    }

    // ── The rule ─────────────────────────────────────────────────────────

    #[DataProvider('foreignAddresses')]
    #[DataProvider('untrimmedNames')]
    #[DataProvider('noName')]
    public function test_the_rule_refuses_what_is_not_a_plain_local_part(string $localPart): void
    {
        $this->assertFalse(MailLocalPart::matches($localPart));
    }

    public function test_the_rule_takes_the_names_the_create_forms_take(): void
    {
        foreach (['info', 'first.last', 'a+tag', 'a_b-c', 'A1', 'x%y', str_repeat('a', 64)] as $localPart) {
            $this->assertTrue(MailLocalPart::matches($localPart), $localPart);
        }

        $this->assertFalse(MailLocalPart::matches(null));
        $this->assertFalse(MailLocalPart::matches(['info']));
    }

    // ── The provider ─────────────────────────────────────────────────────

    #[DataProvider('foreignAddresses')]
    #[DataProvider('untrimmedNames')]
    #[DataProvider('noName')]
    public function test_the_provider_asks_the_mail_server_nothing_about_such_a_name(string $localPart): void
    {
        $domain = $this->mailDomainOf($this->mailManager());
        $provider = app(MailuProvider::class);

        $calls = [
            fn () => $provider->findMailbox($domain, $localPart),
            fn () => $provider->createMailbox($domain, $localPart, 'secret-password'),
            fn () => $provider->updateMailbox($domain, $localPart, ['active' => false]),
            fn () => $provider->setPassword($domain, $localPart, 'secret-password'),
            fn () => $provider->setForwarding($domain, $localPart, ['elsewhere@example.test'], false),
            fn () => $provider->deleteMailbox($domain, $localPart),
            fn () => $provider->createAlias($domain, $localPart, 'elsewhere@example.test'),
            fn () => $provider->deleteAlias($domain, $localPart),
        ];

        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('The mail server was asked about a name that is not a local part.');
            } catch (MailboxNotFoundException) {
                // expected
            }
        }

        Http::assertNothingSent();
    }

    public function test_the_address_is_one_path_segment_of_the_call(): void
    {
        $domain = $this->mailDomainOf($this->mailManager());

        app(MailuProvider::class)->setPassword($domain, 'a+b%c', 'secret-password');

        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $request) => $request->method() === 'PATCH'
            && $request->url() === self::API.'/user/a%2Bb%25c%40'.$domain->fqdn);
    }

    // ── The panel ────────────────────────────────────────────────────────

    #[DataProvider('foreignAddresses')]
    #[DataProvider('untrimmedNames')]
    public function test_the_panel_has_no_page_for_such_a_mailbox(string $localPart): void
    {
        $user = $this->mailManager();
        $domain = $this->mailDomainOf($user);
        $segment = rawurlencode($localPart);
        $base = "/mail/domains/{$domain->id}";

        $this->actingAs($user);

        $this->postJson("{$base}/mailboxes/{$segment}/password", ['password' => 'secret-password'])->assertNotFound();
        $this->postJson("{$base}/mailboxes/{$segment}/forwarding", ['addresses' => ['elsewhere@example.test']])->assertNotFound();
        $this->putJson("{$base}/mailboxes/{$segment}", ['active' => false])->assertNotFound();
        $this->deleteJson("{$base}/mailboxes/{$segment}")->assertNotFound();
        $this->deleteJson("{$base}/aliases/{$segment}")->assertNotFound();

        Http::assertNothingSent();
    }

    #[DataProvider('foreignAddresses')]
    #[DataProvider('noName')]
    public function test_the_fallback_for_old_pages_does_not_take_such_a_name_either(string $localPart): void
    {
        $user = $this->mailManager();
        $domain = $this->mailDomainOf($user);
        $base = "/mail/domains/{$domain->id}";

        $this->actingAs($user);

        $this->deleteJson($base.'?'.http_build_query(['local' => $localPart]))->assertStatus(422);
        $this->putJson($base, ['local_part' => $localPart, 'active' => false])->assertStatus(422);
        $this->deleteJson("{$base}/mailboxes", ['mailbox' => $localPart])->assertStatus(422);
        $this->deleteJson($base, [], ['Referer' => "http://localhost{$base}/mailboxes/".rawurlencode($localPart)])
            ->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_a_mailbox_of_the_own_domain_is_still_managed(): void
    {
        $user = $this->mailManager();
        $domain = $this->mailDomainOf($user);
        $base = "/mail/domains/{$domain->id}";
        $address = rawurlencode("info@{$domain->fqdn}");

        $this->actingAs($user);

        $this->postJson("{$base}/mailboxes/info/password", ['password' => 'secret-password'])->assertOk();
        $this->deleteJson($base.'?local=info')->assertOk();

        Http::assertSentCount(2);
        Http::assertSent(fn (ClientRequest $request) => $request->method() === 'PATCH'
            && $request->url() === self::API."/user/{$address}");
        Http::assertSent(fn (ClientRequest $request) => $request->method() === 'DELETE'
            && $request->url() === self::API."/user/{$address}");
    }

    // ── The API ──────────────────────────────────────────────────────────

    #[DataProvider('foreignAddresses')]
    #[DataProvider('untrimmedNames')]
    public function test_the_api_has_no_such_mailbox(string $localPart): void
    {
        $user = $this->mailManager();
        $domain = $this->mailDomainOf($user);
        $segment = rawurlencode($localPart);
        $base = "/api/domains/{$domain->id}/mail";

        $this->withToken($user->createToken('mail', ['mail:read', 'mail:write'])->plainTextToken);

        $this->getJson("{$base}/mailboxes/{$segment}")->assertNotFound();
        $this->putJson("{$base}/mailboxes/{$segment}", ['active' => false])->assertNotFound();
        $this->deleteJson("{$base}/mailboxes/{$segment}")->assertNotFound();
        $this->postJson("{$base}/mailboxes/{$segment}/password", ['password' => 'secret-password'])->assertNotFound();
        $this->postJson("{$base}/mailboxes/{$segment}/forwarding", ['addresses' => ['elsewhere@example.test']])->assertNotFound();
        $this->deleteJson("{$base}/aliases/{$segment}")->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_the_api_reads_a_mailbox_of_the_own_domain(): void
    {
        $user = $this->mailManager();
        $domain = $this->mailDomainOf($user);

        $this->withToken($user->createToken('mail', ['mail:read'])->plainTextToken)
            ->getJson("/api/domains/{$domain->id}/mail/mailboxes/info")
            ->assertOk();

        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $request) => $request->method() === 'GET'
            && $request->url() === self::API.'/user/'.rawurlencode("info@{$domain->fqdn}"));
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /** A user who is not an administrator and may manage the mail of their domains. */
    private function mailManager(): User
    {
        $name = 'mailbox-'.bin2hex(random_bytes(5));
        $user = User::factory()->create(['username' => $name, 'email' => "{$name}@example.com"]);

        foreach (['domain.view', 'domain.mail.view', 'domain.mail.manage'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    private function mailDomainOf(User $owner): Domain
    {
        return Domain::factory()->create([
            'fqdn' => 'mailbox-'.bin2hex(random_bytes(5)).'.example',
            'owner_user_id' => $owner->id,
            'type' => DomainType::CaddyWebServer,
            'enable_www_redirect' => false,
            'mail_hosting' => MailHosting::Local,
        ]);
    }
}
