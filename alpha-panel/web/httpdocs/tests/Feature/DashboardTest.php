<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\ManagedDatabase;
use App\Models\ManagedPostgresDatabase;
use App\Models\User;
use App\Services\HostMetricsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use DatabaseTransactions;

    public function test_authenticated_user_can_view_dashboard_page(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('home'));

        $response->assertOk();
    }

    public function test_dashboard_data_respects_non_admin_scope(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();

        Domain::factory()->active()->create(['owner_user_id' => $user->id]);
        Domain::factory()->active()->create(['owner_user_id' => $otherUser->id]);

        $response = $this->actingAs($user)->getJson(route('dashboard.data'));

        $response->assertOk();
        $response->assertJsonPath('is_admin', false);
        $response->assertJsonPath('stats.total_domains', 1);
        $response->assertJsonPath('host_metrics', null);
        $response->assertJsonPath('docker_services', null);
        $response->assertJsonPath('mysql_monitor', null);
    }

    public function test_domain_counts_include_shared_domains(): void
    {
        $user = User::factory()->create();
        $this->createDatabasesFor($user);

        $this->actingAs($user)->getJson(route('dashboard.data'))
            ->assertOk()
            ->assertJsonPath('stats.total_domains', 2)
            ->assertJsonPath('stats.subdomains', 1);

        $this->actingAs($user)->getJson(route('domains.json'))
            ->assertOk()
            ->assertJsonPath('recordsTotal', 2);
    }

    public function test_only_admins_get_the_panel_wide_user_count(): void
    {
        $user = User::factory()->create();
        $admin = User::factory()->create(['admin' => true]);

        $this->actingAs($user)->getJson(route('dashboard.data'))
            ->assertOk()
            ->assertJsonPath('stats.total_users', null);

        $this->actingAs($admin)->get(route('home'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('dashboard.stats.total_users', User::count()));
    }

    public function test_api_dashboard_counts_follow_the_token_owner(): void
    {
        $user = User::factory()->create();
        $admin = User::factory()->create(['admin' => true]);
        $this->createDatabasesFor($user);

        $this->mock(HostMetricsService::class)->shouldReceive('getHostMetrics')->andReturn([
            'cpu_percent' => 0, 'mem_used_mb' => 0, 'mem_total_mb' => 0, 'disk_used_gb' => 0, 'disk_total_gb' => 0,
            'uptime_seconds' => 0, 'load_1' => 0, 'load_5' => 0, 'load_15' => 0,
        ]);

        Sanctum::actingAs($user, ['system:read']);
        $this->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('data.counts.domains', 2)
            ->assertJsonPath('data.counts.users', null);

        Sanctum::actingAs($admin, ['system:read']);
        $this->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('data.counts.domains', Domain::whereNull('parent_domain_id')->count())
            ->assertJsonPath('data.counts.users', User::count());
    }

    public function test_database_counts_cover_only_the_databases_a_user_can_open(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('domain.databases.view', 'web'));
        $this->createDatabasesFor($user);

        $this->actingAs($user)->getJson(route('dashboard.data'))
            ->assertOk()
            ->assertJsonPath('stats.total_mysql_db', 3)
            ->assertJsonPath('stats.total_postgresql_db', 2)
            ->assertJsonPath('stats.total_databases', 5);

        $this->actingAs($user)->get(route('home'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('dashboard.stats.total_mysql_db', 3)
                ->where('dashboard.stats.total_postgresql_db', 2)
                ->where('dashboard.stats.total_databases', 5));
    }

    public function test_database_counts_are_zero_without_the_database_permission(): void
    {
        $user = User::factory()->create();
        $this->createDatabasesFor($user);

        $this->actingAs($user)->getJson(route('dashboard.data'))
            ->assertOk()
            ->assertJsonPath('stats.total_mysql_db', 0)
            ->assertJsonPath('stats.total_postgresql_db', 0)
            ->assertJsonPath('stats.total_databases', 0);
    }

    public function test_admin_database_counts_cover_every_database(): void
    {
        $admin = User::factory()->create(['admin' => true]);
        $this->createDatabasesFor(User::factory()->create());

        $response = $this->actingAs($admin)->get(route('home'));

        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->where('dashboard.stats.total_mysql_db', ManagedDatabase::count())
            ->where('dashboard.stats.total_postgresql_db', ManagedPostgresDatabase::count())
            ->where('dashboard.stats.total_databases', ManagedDatabase::count() + ManagedPostgresDatabase::count()));
    }

    public function test_non_admin_cannot_trigger_docker_actions(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post(route('dashboard.docker.action'), [
            'action' => 'restart',
            'container_id' => 'abc123',
            'container_name' => 'sample',
        ]);

        $response->assertForbidden();
    }

    /**
     * Gives the user 3 MySQL and 2 PostgreSQL databases on an owned domain, its
     * subdomain and a shared domain, next to databases of somebody else.
     */
    private function createDatabasesFor(User $user): void
    {
        $owned = Domain::factory()->active()->create(['owner_user_id' => $user->id]);
        $subdomain = Domain::factory()->active()->subdomain($owned)->create();
        $shared = Domain::factory()->active()->create();
        $shared->authorizedUsers()->attach($user->id);
        $foreign = Domain::factory()->active()->create();

        foreach ([$owned, $subdomain, $shared] as $domain) {
            ManagedDatabase::factory()->create(['domain_id' => $domain->id]);
        }

        foreach ([$owned, $shared] as $domain) {
            ManagedPostgresDatabase::factory()->create(['domain_id' => $domain->id]);
        }

        // Created by the user, but on a domain they cannot open.
        ManagedDatabase::factory()->count(2)->create(['domain_id' => $foreign->id, 'created_by' => $user->id]);
        ManagedPostgresDatabase::factory()->count(2)->create(['domain_id' => $foreign->id]);
    }
}
