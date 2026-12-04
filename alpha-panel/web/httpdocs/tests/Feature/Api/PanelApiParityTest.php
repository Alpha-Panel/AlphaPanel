<?php

namespace Tests\Feature\Api;

use App\Models\DockerProject;
use App\Models\Domain;
use App\Models\User;
use App\Models\WebhookEndpoint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Covers the endpoints added to give the token API parity with the web UI.
 *
 * Uses DatabaseTransactions only — destructive database traits are forbidden in this project.
 */
class PanelApiParityTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * @return array<int, array{0: string, 1: string}>
     */
    public static function newRoutesProvider(): array
    {
        return [
            ['GET', 'api/dashboard/data'],
            ['POST', 'api/dashboard/container-action'],
            ['GET', 'api/server-stats'],
            ['PUT', 'api/account/email'],
            ['PUT', 'api/account/password'],
            ['GET', 'api/account/passkeys'],
            ['POST', 'api/account/passkeys/rename'],
            ['POST', 'api/account/passkeys/delete'],
            ['GET', 'api/notifications'],
            ['POST', 'api/notifications/read-all'],
            ['DELETE', 'api/notifications'],
            ['POST', 'api/notifications/{notification}/read'],
            ['DELETE', 'api/notifications/{notification}'],
            ['POST', 'api/admin/push-notifications/send'],
            ['GET', 'api/domains/create-options'],
            ['GET', 'api/domains/deletion-status'],
            ['GET', 'api/domains/{domain}/postgres-databases'],
            ['POST', 'api/domains/{domain}/postgres-databases'],
            ['GET', 'api/domains/{domain}/custom-conf'],
            ['PUT', 'api/domains/{domain}/custom-conf'],
            ['GET', 'api/domains/{domain}/docker-projects'],
            ['POST', 'api/domains/{domain}/docker-projects'],
            ['DELETE', 'api/domains/{domain}/docker-projects/{binding}'],
            ['GET', 'api/docker-projects'],
            ['POST', 'api/docker-projects'],
            ['GET', 'api/docker-projects/{dockerProject}'],
            ['PUT', 'api/docker-projects/{dockerProject}'],
            ['DELETE', 'api/docker-projects/{dockerProject}'],
            ['POST', 'api/docker-projects/{dockerProject}/action'],
            ['GET', 'api/docker-projects/{dockerProject}/logs'],
            ['GET', 'api/docker-projects/{dockerProject}/files/list'],
            ['POST', 'api/docker-projects/{dockerProject}/files/write'],
            ['DELETE', 'api/security/firewall/{rule}'],
            ['POST', 'api/php-versions/{phpVersion}/restart'],
            ['POST', 'api/php-versions/{phpVersion}/recreate-conf'],
            ['GET', 'api/settings/panel-ssl'],
            ['POST', 'api/settings/panel-ssl/issue'],
            ['POST', 'api/settings/panel-ssl/sync'],
            ['GET', 'api/settings/webhooks'],
            ['POST', 'api/settings/webhooks'],
            ['PUT', 'api/settings/webhooks/{endpoint}'],
            ['DELETE', 'api/settings/webhooks/{endpoint}'],
            ['POST', 'api/settings/webhooks/{endpoint}/test'],
            ['POST', 'api/settings/webhooks/{endpoint}/regenerate-secret'],
        ];
    }

    #[DataProvider('newRoutesProvider')]
    public function test_route_is_registered_and_requires_authentication(string $method, string $uri): void
    {
        $matched = collect(Route::getRoutes()->getRoutes())
            ->first(fn ($route) => in_array($method, $route->methods(), true) && $route->uri() === $uri);

        $this->assertNotNull($matched, "Route {$method} /{$uri} not registered.");
        $this->assertContains('auth:sanctum', $matched->gatherMiddleware());

        $url = '/'.preg_replace('/\{[^}]+\}/', '1', $uri);
        $this->json($method, $url)->assertStatus(401);
    }

    public function test_notifications_list_returns_paginated_inbox(): void
    {
        $user = User::factory()->create();

        $this->withToken($user->createToken('t', ['account:read'])->plainTextToken)
            ->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonStructure(['data', 'meta' => ['current_page', 'last_page', 'per_page', 'total', 'unread_count']]);
    }

    public function test_passkey_list_requires_account_read_ability(): void
    {
        $user = User::factory()->create();

        $this->withToken($user->createToken('t', ['domains:read'])->plainTextToken)
            ->getJson('/api/account/passkeys')
            ->assertForbidden();
    }

    public function test_webhooks_are_admin_only(): void
    {
        $user = User::factory()->create();

        $this->withToken($user->createToken('t', ['settings:read'])->plainTextToken)
            ->getJson('/api/settings/webhooks')
            ->assertForbidden();
    }

    public function test_admin_lists_webhooks_without_secrets(): void
    {
        $admin = User::factory()->admin()->create();
        WebhookEndpoint::create([
            'name' => 'Parity hook',
            'url' => 'https://example.com/hook',
            'secret' => 'super-secret-value',
            'events' => ['domain.created'],
            'active' => true,
        ]);

        $response = $this->withToken($admin->createToken('t', ['settings:read'])->plainTextToken)
            ->getJson('/api/settings/webhooks')
            ->assertOk()
            ->assertJsonStructure(['data', 'available_events']);

        $this->assertStringNotContainsString('super-secret-value', $response->getContent());
    }

    public function test_firewall_rule_delete_requires_manage_permission(): void
    {
        $user = User::factory()->create();

        $this->withToken($user->createToken('t', ['security:write'])->plainTextToken)
            ->deleteJson('/api/security/firewall/1')
            ->assertForbidden();
    }

    public function test_create_options_returns_form_data(): void
    {
        $admin = User::factory()->admin()->create();

        $this->withToken($admin->createToken('t', ['domains:read'])->plainTextToken)
            ->getJson('/api/domains/create-options')
            ->assertOk()
            ->assertJsonStructure(['data' => ['phpVersions', 'parentDomains', 'linkableDomains']]);
    }

    public function test_custom_conf_returns_file_content(): void
    {
        $base = storage_path('framework/testing/caddy-sites-'.uniqid());
        Config::set('panel.caddy_sites_base', $base);

        $admin = User::factory()->admin()->create();
        $domain = Domain::factory()->create(['owner_user_id' => $admin->id]);
        File::ensureDirectoryExists($base.'/'.$domain->fqdn);
        File::put($base.'/'.$domain->fqdn.'/custom.conf', 'header X-Parity "1"');

        try {
            $this->withToken($admin->createToken('t', ['domains:read'])->plainTextToken)
                ->getJson("/api/domains/{$domain->id}/custom-conf")
                ->assertOk()
                ->assertJsonPath('data.content', 'header X-Parity "1"');
        } finally {
            File::deleteDirectory($base);
        }
    }

    public function test_non_admin_only_sees_own_docker_projects_as_bindable(): void
    {
        [$user, $domain] = $this->dockerBindingUser();
        $own = DockerProject::create(['name' => 'parity-own-'.uniqid(), 'status' => 'running', 'created_by' => $user->id]);
        $foreign = DockerProject::create(['name' => 'parity-foreign-'.uniqid(), 'status' => 'running', 'created_by' => User::factory()->create()->id]);

        $ids = $this->withToken($user->createToken('t', ['docker:read'])->plainTextToken)
            ->getJson("/api/domains/{$domain->id}/docker-projects")
            ->assertOk()
            ->json('available_projects.*.id');

        $this->assertContains($own->id, $ids);
        $this->assertNotContains($foreign->id, $ids);
    }

    public function test_non_admin_cannot_bind_foreign_docker_project(): void
    {
        [$user, $domain] = $this->dockerBindingUser();
        $foreign = DockerProject::create(['name' => 'parity-foreign-'.uniqid(), 'status' => 'running', 'created_by' => User::factory()->create()->id]);

        $this->withToken($user->createToken('t', ['docker:write'])->plainTextToken)
            ->postJson("/api/domains/{$domain->id}/docker-projects", [
                'docker_project_id' => $foreign->id,
                'service_name' => 'web',
                'container_port' => 80,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('docker_project_id');

        $this->assertDatabaseMissing('docker_project_domain_bindings', ['docker_project_id' => $foreign->id]);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function foreignDomainRoutesProvider(): array
    {
        return [
            'cron jobs' => ['GET', 'cron-jobs', 'domains:read'],
            'dns records' => ['GET', 'dns', 'dns:read'],
            'ssl certificates' => ['GET', 'ssl', 'domains:read'],
        ];
    }

    #[DataProvider('foreignDomainRoutesProvider')]
    public function test_non_admin_cannot_reach_another_users_domain(string $method, string $suffix, string $ability): void
    {
        $user = User::factory()->create();
        $foreignDomain = Domain::factory()->create(['owner_user_id' => User::factory()->create()->id]);

        $this->withToken($user->createToken('t', [$ability])->plainTextToken)
            ->json($method, "/api/domains/{$foreignDomain->id}/{$suffix}")
            ->assertForbidden();
    }

    /**
     * A non-admin who owns a domain and holds the docker binding permissions.
     *
     * @return array{0: User, 1: Domain}
     */
    private function dockerBindingUser(): array
    {
        foreach (['panel.docker-services.manage', 'domain.edit'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create();
        $user->givePermissionTo(['panel.docker-services.manage', 'domain.edit']);
        $domain = Domain::factory()->create(['owner_user_id' => $user->id]);

        return [$user, $domain];
    }
}
