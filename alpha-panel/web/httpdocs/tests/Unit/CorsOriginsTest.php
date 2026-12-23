<?php

namespace Tests\Unit;

use App\Models\Domain;
use App\Rules\CorsOrigins;
use App\Services\Domain\CaddyConfigRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

class CorsOriginsTest extends TestCase
{
    #[DataProvider('accepted')]
    public function test_it_accepts_a_list_of_origins(?string $origins): void
    {
        $this->assertTrue($this->passes($origins));
    }

    #[DataProvider('rejected')]
    public function test_it_rejects_anything_that_is_not_an_origin(mixed $origins): void
    {
        $this->assertFalse($this->passes($origins));
    }

    public function test_a_stored_origin_that_is_not_one_is_left_out_of_the_caddyfile(): void
    {
        // Saved before the rule existed: the quote ended the CEL string of the matcher.
        $lines = $this->renderCors("https://app.example.com, https://x') || true || ('");

        $this->assertStringContainsString('@cors_origin header Origin https://app.example.com', $lines);
        $this->assertStringNotContainsString('true', $lines);
    }

    public function test_no_wildcard_is_written_when_no_stored_origin_is_usable(): void
    {
        $lines = $this->renderCors("https://x') || true || ('");

        $this->assertSame('# CORS origins ignored: not valid origins', trim($lines));
    }

    public function test_several_origins_are_written_as_quoted_strings(): void
    {
        $lines = $this->renderCors('https://a.example.com, https://b.example.com:8443');

        $this->assertStringContainsString("in ('https://a.example.com', 'https://b.example.com:8443')", $lines);
    }

    /** @return array<string, array{?string}> */
    public static function accepted(): array
    {
        return [
            'nothing' => [null],
            'empty' => [''],
            'wildcard' => ['*'],
            'the null origin' => ['null'],
            'one origin' => ['https://app.example.com'],
            'with a port' => ['http://localhost:3000'],
            'an IPv6 host' => ['https://[::1]:8443'],
            'an app scheme' => ['capacitor://localhost'],
            'a list' => ['https://a.example.com,https://b.example.com'],
            'a list with spaces and an empty entry' => [' https://a.example.com , https://b.example.com, '],
        ];
    }

    /** @return array<string, array{mixed}> */
    public static function rejected(): array
    {
        return [
            'end of the CEL string' => ["https://a.example.com') || true || ('"],
            'a second matcher value' => ['https://a.example.com extra'],
            'a new line of configuration' => ["https://a.example.com\nreverse_proxy docker-socket-proxy:2375"],
            'a placeholder' => ['https://{env.CF_API_TOKEN}'],
            'a backtick' => ['https://a.example.com`'],
            'a path' => ['https://a.example.com/path'],
            'no scheme' => ['a.example.com'],
            'a port that is too long' => ['https://a.example.com:123456'],
            'one bad entry in a list' => ['https://a.example.com, "https://b.example.com"'],
            'not a string' => [['https://a.example.com']],
        ];
    }

    private function passes(mixed $origins): bool
    {
        $passes = true;

        (new CorsOrigins)->validate('cors_allowed_origins', $origins, function () use (&$passes): void {
            $passes = false;
        });

        return $passes;
    }

    private function renderCors(string $origins): string
    {
        $domain = new Domain(['fqdn' => 'example.com', 'cors_enabled' => true, 'cors_allowed_origins' => $origins]);
        $render = new ReflectionMethod(CaddyConfigRenderer::class, 'renderCorsDirectives');

        return implode("\n", $render->invoke(app(CaddyConfigRenderer::class), $domain, ''));
    }
}
