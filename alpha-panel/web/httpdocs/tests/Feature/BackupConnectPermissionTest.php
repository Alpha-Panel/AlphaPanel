<?php

namespace Tests\Feature;

use App\Models\BackupSetting;
use App\Models\User;
use App\Services\GoogleDriveService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Mockery\MockInterface;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * The connected Google account is where every backup of the server is
 * uploaded to, so connecting one is part of managing backups, not of viewing
 * them.
 */
class BackupConnectPermissionTest extends TestCase
{
    use DatabaseTransactions;

    public function test_viewing_backups_does_not_allow_connecting_an_account(): void
    {
        $this->mock(GoogleDriveService::class, function (MockInterface $drive): void {
            $drive->shouldNotReceive('getAuthUrl');
            $drive->shouldNotReceive('exchangeCode');
        });
        $connectedBefore = BackupSetting::instance()->connected_email;

        $this->actingAs($this->userWith(['panel.backups.view']));

        $this->get('/backups/connect')->assertForbidden();
        $this->withSession(['google_oauth_state' => 'expected-state'])
            ->get('/backups/callback?state=expected-state&code=code-of-another-account')
            ->assertForbidden();

        $this->assertSame($connectedBefore, BackupSetting::instance()->fresh()->connected_email);
    }

    public function test_managing_backups_allows_connecting_an_account(): void
    {
        $this->mock(GoogleDriveService::class, function (MockInterface $drive): void {
            $drive->shouldReceive('getAuthUrl')->once()->andReturn('https://accounts.google.com/o/oauth2/v2/auth?state=x');
        });

        $this->actingAs($this->userWith(['panel.backups.view', 'panel.backups.manage']))
            ->get('/backups/connect')
            ->assertRedirect('https://accounts.google.com/o/oauth2/v2/auth?state=x');
    }

    /** @param list<string> $permissions */
    private function userWith(array $permissions): User
    {
        $name = 'backup-'.bin2hex(random_bytes(5));
        $user = User::factory()->create(['username' => $name, 'email' => "{$name}@example.com"]);

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }
}
