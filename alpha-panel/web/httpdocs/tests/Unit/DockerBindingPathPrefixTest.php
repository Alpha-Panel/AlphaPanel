<?php

namespace Tests\Unit;

use App\Http\Requests\StoreDockerProjectDomainBindingRequest;
use App\Http\Requests\StoreDockerServiceDomainBindingRequest;
use App\Services\Domain\CaddyConfigRenderer;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The path prefix of a Docker binding is written into the Caddyfile as a bare
 * token. It may hold what real paths hold ("/socket.io", "/api/v1.0",
 * "/.well-known/x") and nothing that Caddy reads as syntax.
 */
class DockerBindingPathPrefixTest extends TestCase
{
    /** @return array<string, array{0: ?string}> */
    public static function accepted(): array
    {
        return [
            'none' => [null],
            'plain' => ['/api'],
            'nested' => ['/a_b-c/d'],
            'dot in a segment' => ['/socket.io'],
            'version' => ['/api/v1.0'],
            'dot segment' => ['/.well-known/thing'],
            'tilde' => ['/~user'],
            'trailing slash' => ['/api/'],
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function refused(): array
    {
        return [
            'relative' => ['api'],
            'space' => ['/a b'],
            'line break' => ["/a\nreverse_proxy evil:80"],
            'trailing line break' => ["/a\n"],
            'opening brace' => ['/a {'],
            'placeholder' => ['/{args}'],
            'closing brace' => ['/a}'],
            'quote' => ['/a"'],
            'wildcard' => ['/a*'],
            'comment' => ['/a#b'],
            'backslash' => ['/a\\b'],
            'dollar' => ['/a$b'],
        ];
    }

    #[DataProvider('accepted')]
    public function test_a_real_path_is_accepted(?string $prefix): void
    {
        foreach ([new StoreDockerProjectDomainBindingRequest, new StoreDockerServiceDomainBindingRequest] as $request) {
            $rules = ['path_prefix' => $request->rules()['path_prefix']];
            $this->assertTrue(Validator::make(['path_prefix' => $prefix], $rules)->passes(), $request::class);
        }

        $this->assertTrue($this->renderable($prefix));
    }

    #[DataProvider('refused')]
    public function test_caddyfile_syntax_is_refused(string $prefix): void
    {
        foreach ([new StoreDockerProjectDomainBindingRequest, new StoreDockerServiceDomainBindingRequest] as $request) {
            $rules = ['path_prefix' => $request->rules()['path_prefix']];
            $this->assertFalse(Validator::make(['path_prefix' => $prefix], $rules)->passes(), $request::class);
        }

        // A row saved before the rule existed is left out of the Caddyfile.
        $this->assertFalse($this->renderable($prefix));
    }

    private function renderable(?string $prefix): bool
    {
        $method = new \ReflectionMethod(CaddyConfigRenderer::class, 'bindingIsRenderable');

        return $method->invoke(app(CaddyConfigRenderer::class), 'project-web-1', $prefix);
    }
}
