<?php

namespace Tests\Feature;

use App\Models\User;
use App\Rules\DockerImageReference;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * The image name of the Docker Hub lookups is put into the path of a call to
 * the Docker API. "../containers/<name>" would make that call an inspection of
 * a container and hand its environment to someone who may only look at images.
 */
class DockerImageReferenceTest extends TestCase
{
    use DatabaseTransactions;

    private const PORTAINER = 'http://portainer.test:9000';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'panel.portainer_url' => self::PORTAINER,
            'panel.portainer_api_key' => 'not-a-real-key',
            'panel.portainer_endpoint_id' => 1,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'portainer.test:9000/*' => Http::response(['Config' => ['Env' => ['FOO=bar', 'PATH=/usr/bin'], 'ExposedPorts' => ['80/tcp' => []]]]),
            'hub.docker.com/*' => Http::response(['count' => 1, 'results' => [['name' => 'latest']]]),
        ]);
    }

    /** @return array<string, array{string}> */
    public static function imageNames(): array
    {
        return [
            'official image' => ['nginx'],
            'with tag' => ['nginx:1.27-alpine'],
            'namespaced' => ['grafana/grafana:11.0.0'],
            'separators' => ['my_org/some.image-name__x:v1.0_rc-1'],
            'registry with port' => ['registry.example.com:5000/team/app:2024.06'],
            'registry host' => ['ghcr.io/owner/app'],
            'digest' => ['nginx@sha256:'.str_repeat('a', 64)],
            'tag and digest' => ['ghcr.io/owner/app:1.0@sha256:'.str_repeat('0', 64)],
            'localhost registry' => ['localhost:5000/app'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function otherPaths(): array
    {
        return [
            'container instead of image' => ['../containers/alpha_panel_web'],
            'parent directory inside' => ['library/../../containers/alpha_panel_web'],
            'parent directory at the end' => ['nginx/..'],
            'current directory' => ['./nginx'],
            'double dot in a name' => ['ng..inx'],
            'absolute path' => ['/containers/alpha_panel_web'],
            'empty component' => ['library//nginx'],
            'trailing slash' => ['nginx/'],
            'query' => ['nginx?all=1'],
            'fragment' => ['nginx#'],
            'encoded dots' => ['%2e%2e/containers/x'],
            'backslash' => ['..\\containers\\x'],
            'space' => ['nginx latest'],
            'upper case path' => ['Library/Nginx'],
            'empty tag' => ['nginx:'],
            'url' => ['http://example.com/nginx'],
            'user info' => ['user@example.com/nginx'],
            'too long' => [str_repeat('a', 256)],
        ];
    }

    /**
     * Not for request fields: the framework trims those before the panel sees them.
     *
     * @return array<string, array{string}>
     */
    public static function untrimmedNames(): array
    {
        return [
            'line break' => ["nginx\n"],
            'null byte' => ["nginx\0"],
        ];
    }

    #[DataProvider('imageNames')]
    public function test_the_rule_takes_image_names(string $image): void
    {
        $this->assertTrue(DockerImageReference::matches($image));
    }

    #[DataProvider('otherPaths')]
    #[DataProvider('untrimmedNames')]
    public function test_the_rule_refuses_what_would_be_another_path(string $image): void
    {
        $this->assertFalse(DockerImageReference::matches($image));
    }

    public function test_the_rule_refuses_what_is_not_a_string(): void
    {
        $this->assertFalse(DockerImageReference::matches(null));
        $this->assertFalse(DockerImageReference::matches(['nginx']));
    }

    #[DataProvider('otherPaths')]
    public function test_the_image_lookup_asks_docker_nothing_about_another_path(string $image): void
    {
        $this->actingAs($this->viewer());

        $this->getJson('/docker-hub/image-config?'.http_build_query(['image' => $image]))
            ->assertStatus(422)
            ->assertJsonMissingPath('env');
        $this->getJson('/docker-hub/tags?'.http_build_query(['image' => $image]))->assertStatus(422);

        Http::assertNothingSent();
    }

    #[DataProvider('otherPaths')]
    public function test_the_api_lookups_refuse_it_too(string $image): void
    {
        $user = $this->viewer();
        $this->withToken($user->createToken('docker', ['docker:read'])->plainTextToken);

        $this->getJson('/api/docker-hub/image-config?'.http_build_query(['image' => $image]))->assertStatus(422);
        $this->getJson('/api/docker-hub/tags?'.http_build_query(['image' => $image]))->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_the_configuration_of_an_image_is_still_read(): void
    {
        $this->actingAs($this->viewer())
            ->getJson('/docker-hub/image-config?image=grafana/grafana:11.0.0')
            ->assertOk()
            ->assertExactJson(['env' => ['FOO' => 'bar'], 'exposed_ports' => ['80/tcp'], 'volumes' => []]);

        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $request) => $request->method() === 'GET'
            && $request->url() === self::PORTAINER.'/api/endpoints/1/docker/images/grafana/grafana:11.0.0/json');
    }

    public function test_the_tags_of_an_image_are_still_listed(): void
    {
        $image = 'grafana/tags-'.bin2hex(random_bytes(4));

        $this->actingAs($this->viewer())
            ->getJson("/docker-hub/tags?image={$image}")
            ->assertOk()
            ->assertJsonPath('results.0.name', 'latest');

        Http::assertSent(fn (ClientRequest $request) => str_starts_with($request->url(), "https://hub.docker.com/v2/repositories/{$image}/tags?"));
    }

    /** A user who is not an administrator and may only look at the Docker services. */
    private function viewer(): User
    {
        $name = 'image-'.bin2hex(random_bytes(5));
        $user = User::factory()->create(['username' => $name, 'email' => "{$name}@example.com"]);
        $user->givePermissionTo(Permission::findOrCreate('panel.docker-services.view', 'web'));

        return $user;
    }
}
