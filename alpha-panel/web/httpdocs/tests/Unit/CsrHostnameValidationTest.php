<?php

namespace Tests\Unit;

use App\Http\Requests\GenerateCsrRequest;
use App\Models\Domain;
use App\Rules\ValidHostname;
use App\Services\Acme\OrderFinalizer;
use App\Services\SslCertificateService;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Host names of a CSR are written into an OpenSSL configuration file. A line
 * break in one of them adds sections of its own, and a section can make
 * openssl load any shared object from disk.
 */
class CsrHostnameValidationTest extends TestCase
{
    private const INJECTION = "b.example\n[default]\nopenssl_conf = oc\n[oc]\nproviders = ps\n[ps]\nx = xs\n[xs]\nmodule = /tmp/evil.so\nactivate = 1";

    /** @return array<string, array{string}> */
    public static function unsafeNames(): array
    {
        return [
            'config sections after a line break' => [self::INJECTION],
            'trailing line break' => ["a.example\n"],
            'carriage return' => ["a.example\rb.example"],
            'variable' => ['$ENV::HOME.example'],
            'space' => ['a.example b.example'],
            'section header' => ['[default]'],
        ];
    }

    #[DataProvider('unsafeNames')]
    public function test_the_form_refuses_such_a_name(string $name): void
    {
        $rules = (new GenerateCsrRequest)->rules();

        $asSan = Validator::make(['common_name' => 'a.example', 'san_domains' => [$name], 'key_type' => 'rsa2048'], $rules);
        $asCommonName = Validator::make(['common_name' => $name, 'key_type' => 'rsa2048'], $rules);

        $this->assertTrue($asSan->fails());
        $this->assertTrue($asCommonName->fails());
    }

    public function test_the_form_accepts_host_names_and_wildcards(): void
    {
        $validator = Validator::make([
            'common_name' => '*.example.com',
            'san_domains' => ['example.com', 'www.example.com', 'api.eu.example.co.uk'],
            'key_type' => 'ecdsa256',
        ], (new GenerateCsrRequest)->rules());

        $this->assertFalse($validator->fails());
    }

    #[DataProvider('unsafeNames')]
    public function test_the_service_never_passes_such_a_name_to_openssl(string $name): void
    {
        Process::fake();

        try {
            app(SslCertificateService::class)->generateCsr(new Domain(['fqdn' => 'a.example']), 'a.example', 'rsa2048', [], [$name]);
            $this->fail('The name was accepted.');
        } catch (InvalidArgumentException) {
            Process::assertNothingRan();
        }
    }

    #[DataProvider('unsafeNames')]
    public function test_an_acme_order_never_passes_such_a_name_to_openssl(string $name): void
    {
        Process::fake();
        $generateCsr = new ReflectionMethod(OrderFinalizer::class, 'generateCsr');

        try {
            $generateCsr->invoke(app(OrderFinalizer::class), 'unused-key', ['a.example', $name]);
            $this->fail('The name was accepted.');
        } catch (InvalidArgumentException) {
            Process::assertNothingRan();
        }
    }

    public function test_the_static_check_matches_the_rule(): void
    {
        $this->assertTrue(ValidHostname::matches('example.com'));
        $this->assertFalse(ValidHostname::matches('*.example.com'));
        $this->assertTrue(ValidHostname::matches('*.example.com', allowWildcard: true));
        $this->assertFalse(ValidHostname::matches("example.com\n"));
        $this->assertFalse(ValidHostname::matches(['example.com']));
    }
}
