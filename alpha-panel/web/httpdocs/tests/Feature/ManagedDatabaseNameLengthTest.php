<?php

namespace Tests\Feature;

use App\Enums\DomainType;
use App\Models\Domain;
use App\Models\ManagedDatabase;
use App\Models\User;
use App\Services\MysqlAdminService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * The grant names the database with every "_" escaped, and MySQL takes 64
 * characters there. A longer name used to be created and then left without
 * its grant, so it is refused before anything is made.
 */
class ManagedDatabaseNameLengthTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_name_whose_grant_would_not_fit_is_refused_before_anything_is_made(): void
    {
        $this->mock(MysqlAdminService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('createDatabase');
            $mock->shouldNotReceive('createUser');
            $mock->shouldNotReceive('grantPrivileges');
        });

        // 55 characters, ten of them "_": 65 once escaped.
        $name = 'p'.str_repeat('_', 10).str_repeat('q', 44);

        $this->actingAs($this->admin())
            ->postJson(route('domains.databases.store', $this->domain()), $this->payload($name))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['db_name']);

        $this->assertDatabaseMissing('managed_databases', ['db_name' => $name]);
    }

    public function test_a_name_whose_grant_just_fits_is_accepted(): void
    {
        // 54 characters, ten of them "_": 64 once escaped.
        $name = 'p'.str_repeat('_', 10).str_repeat('q', 43);

        $this->mock(MysqlAdminService::class, function (MockInterface $mock) use ($name): void {
            $mock->shouldReceive('createDatabase')->once()->with($name);
            $mock->shouldReceive('createUser')->once();
            $mock->shouldReceive('grantPrivileges')->once();
        });

        $this->actingAs($this->admin())
            ->postJson(route('domains.databases.store', $this->domain()), $this->payload($name))
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $this->assertTrue(ManagedDatabase::query()->where('db_name', $name)->exists());
    }

    public function test_a_name_of_64_characters_without_underscore_is_still_accepted(): void
    {
        $name = str_repeat('n', 64);

        $this->mock(MysqlAdminService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createDatabase')->once();
            $mock->shouldReceive('createUser')->once();
            $mock->shouldReceive('grantPrivileges')->once();
        });

        $this->actingAs($this->admin())
            ->postJson(route('domains.databases.store', $this->domain()), $this->payload($name))
            ->assertOk();
    }

    /** @return array<string, string> */
    private function payload(string $name): array
    {
        return [
            'db_name' => $name,
            'db_user' => 'u'.bin2hex(random_bytes(6)),
            'db_password' => 'Long-enough-secret-1',
            'db_password_confirmation' => 'Long-enough-secret-1',
        ];
    }

    private function admin(): User
    {
        $name = 'db-length-'.bin2hex(random_bytes(5));

        return User::factory()->create(['username' => $name, 'email' => "{$name}@example.com", 'admin' => true]);
    }

    private function domain(): Domain
    {
        return Domain::factory()->create([
            'fqdn' => 'db-length-'.bin2hex(random_bytes(5)).'.example',
            'type' => DomainType::CaddyWebServer,
        ]);
    }
}
