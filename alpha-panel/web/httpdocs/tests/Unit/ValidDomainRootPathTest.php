<?php

namespace Tests\Unit;

use App\Enums\DomainType;
use App\Models\Domain;
use App\Rules\ValidDomainRootPath;
use App\Services\Domain\CaddyConfigRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Values that are written unquoted into the generated Caddyfile and Apache vhost.
 */
class ValidDomainRootPathTest extends TestCase
{
    #[DataProvider('paths')]
    public function test_a_root_path_is_plain_text_inside_the_domain(string $path, bool $accepted): void
    {
        $passes = true;

        (new ValidDomainRootPath(fn (): string => 'example.com'))->validate('root_path', $path, function () use (&$passes): void {
            $passes = false;
        });

        $this->assertSame($accepted, $passes);
    }

    public function test_a_stored_root_path_that_would_break_the_configuration_is_not_used(): void
    {
        $domain = new Domain(['fqdn' => 'example.com', 'type' => DomainType::CaddyWebServer]);

        $domain->root_path = '/var/www/vhosts/example.com/httpdocs/app';
        $this->assertSame('/var/www/vhosts/example.com/httpdocs/app', $domain->getWebRootPath());

        // Saved before the character set was limited: a second argument for "root".
        $domain->root_path = '/var/www/vhosts/example.com/httpdocs /etc';
        $this->assertSame('/var/www/vhosts/example.com/httpdocs/public', $domain->getWebRootPath());
    }

    public function test_a_stored_docker_binding_that_would_break_the_configuration_is_not_rendered(): void
    {
        $renderable = new ReflectionMethod(CaddyConfigRenderer::class, 'bindingIsRenderable');
        $renderer = app(CaddyConfigRenderer::class);

        $this->assertTrue($renderable->invoke($renderer, 'shop-web-1', '/api/v1'));
        $this->assertTrue($renderable->invoke($renderer, 'shop_web.1', null));
        $this->assertFalse($renderable->invoke($renderer, 'shop-web-1', "/api {\n    reverse_proxy docker-socket-proxy:2375\n}\nhandle /x"));
        $this->assertFalse($renderable->invoke($renderer, 'shop-web-1', '/api /private'));
        $this->assertFalse($renderable->invoke($renderer, 'shop web', '/api'));
    }

    /** @return array<string, array{string, bool}> */
    public static function paths(): array
    {
        return [
            'the web root' => ['/var/www/vhosts/example.com/httpdocs', true],
            'a directory below it' => ['/var/www/vhosts/example.com/httpdocs/public_html/v1.2+build@x~y', true],
            'letters outside ASCII' => ['/var/www/vhosts/example.com/httpdocs/çalışma', true],
            'another domain' => ['/var/www/vhosts/other.com/httpdocs', false],
            'parent directory' => ['/var/www/vhosts/example.com/../other.com', false],
            'a space' => ['/var/www/vhosts/example.com/httpdocs /etc', false],
            'a quote' => ['/var/www/vhosts/example.com/httpdocs"', false],
            'a brace' => ['/var/www/vhosts/example.com/httpdocs{', false],
            'a placeholder' => ['/var/www/vhosts/example.com/{env.CF_API_TOKEN}', false],
            'a line break at the end' => ["/var/www/vhosts/example.com/httpdocs\n", false],
            'a tab' => ["/var/www/vhosts/example.com/httpdocs\t/etc", false],
            'a semicolon' => ['/var/www/vhosts/example.com/httpdocs;x', false],
            'a relative path' => ['httpdocs', false],
        ];
    }
}
