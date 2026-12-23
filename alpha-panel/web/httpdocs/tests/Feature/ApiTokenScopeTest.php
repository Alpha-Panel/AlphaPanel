<?php

namespace Tests\Feature;

use App\Models\RefreshToken;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A token that is limited to some abilities stays limited: it cannot manage
 * tokens, and it cannot read another credential's answers through a shared
 * Idempotency-Key.
 */
class ApiTokenScopeTest extends TestCase
{
    use DatabaseTransactions;

    // ── Token management ─────────────────────────────────────────────────

    public function test_a_limited_token_cannot_create_a_token(): void
    {
        $admin = $this->admin();
        $limited = $admin->createToken('limited', ['domains:read'])->plainTextToken;

        $this->withToken($limited)
            ->postJson('/api/api-tokens', ['name' => 'escalated', 'abilities' => ['*']])
            ->assertForbidden();

        $this->assertSame(1, $admin->tokens()->count());
    }

    public function test_a_limited_token_cannot_delete_tokens_or_change_their_ip_rules(): void
    {
        $admin = $this->admin();
        $limited = $admin->createToken('limited', ['domains:read']);
        $other = $admin->createToken('other', ['*']);

        $this->withToken($limited->plainTextToken)
            ->deleteJson("/api/api-tokens/{$other->accessToken->id}")
            ->assertForbidden();

        $this->withToken($limited->plainTextToken)
            ->postJson("/api/api-tokens/{$limited->accessToken->id}/ip-rules", ['ip_cidr' => '0.0.0.0/0'])
            ->assertForbidden();

        $this->assertSame(2, $admin->tokens()->count());
    }

    public function test_a_full_access_token_manages_tokens(): void
    {
        $admin = $this->admin();
        $full = $admin->createToken('full', ['*'])->plainTextToken;

        $created = $this->withToken($full)
            ->postJson('/api/api-tokens', ['name' => 'ci', 'abilities' => ['domains:read']])
            ->assertCreated()
            ->json('data');

        $this->withToken($full)->deleteJson("/api/api-tokens/{$created['id']}")->assertNoContent();

        $this->assertSame(1, $admin->tokens()->count());
    }

    public function test_deleting_the_token_of_a_sign_in_ends_its_refresh_chain(): void
    {
        $admin = $this->admin();
        $full = $admin->createToken('full', ['*'])->plainTextToken;
        $device = $admin->createToken('phone', ['*'], now()->addMinutes(15));
        $rawRefresh = Str::random(64);

        $refresh = RefreshToken::create([
            'user_id' => $admin->id,
            'token_hash' => hash('sha256', $rawRefresh),
            'scopes' => ['*'],
            'family_id' => (string) Str::ulid(),
            'personal_access_token_id' => $device->accessToken->id,
            'device_name' => 'phone',
            'expires_at' => now()->addDays(30),
        ]);

        $this->withToken($full)->deleteJson("/api/api-tokens/{$device->accessToken->id}")->assertNoContent();

        $this->assertNotNull($refresh->fresh()->revoked_at);
        $this->postJson('/api/auth/refresh', ['refresh_token' => $rawRefresh])->assertUnauthorized();
        $this->assertSame(1, $admin->tokens()->count());
    }

    // ── Idempotency-Key ──────────────────────────────────────────────────

    public function test_a_retry_with_the_same_credential_gets_the_first_answer(): void
    {
        $admin = $this->admin();
        $full = $admin->createToken('full', ['*'])->plainTextToken;
        $payload = ['name' => 'ci', 'abilities' => ['domains:read']];
        $key = ['Idempotency-Key' => (string) Str::uuid()];

        $first = $this->withToken($full)->postJson('/api/api-tokens', $payload, $key)->assertCreated();
        $retry = $this->withToken($full)->postJson('/api/api-tokens', $payload, $key)->assertCreated();

        $retry->assertHeader('Idempotent-Replay', 'true');
        $this->assertSame($first->json('data.token'), $retry->json('data.token'));
        $this->assertSame(2, $admin->tokens()->count());
    }

    public function test_another_credential_does_not_get_that_answer(): void
    {
        $admin = $this->admin();
        $full = $admin->createToken('full', ['*'])->plainTextToken;
        $limited = $admin->createToken('limited', ['domains:read'])->plainTextToken;
        $payload = ['name' => 'ci', 'abilities' => ['domains:read']];
        $key = ['Idempotency-Key' => (string) Str::uuid()];

        $this->withToken($full)->postJson('/api/api-tokens', $payload, $key)->assertCreated();

        // The guard keeps the user of the first request for the whole test otherwise.
        Auth::forgetGuards();

        // Same user, same key, same request: the limited token is judged on its own.
        $this->withToken($limited)
            ->postJson('/api/api-tokens', $payload, $key)
            ->assertForbidden()
            ->assertHeaderMissing('Idempotent-Replay');
    }

    public function test_the_same_key_on_a_different_request_is_a_new_request(): void
    {
        $admin = $this->admin();
        $full = $admin->createToken('full', ['*'])->plainTextToken;
        $key = ['Idempotency-Key' => (string) Str::uuid()];

        $first = $this->withToken($full)
            ->postJson('/api/api-tokens', ['name' => 'one', 'abilities' => ['domains:read']], $key)
            ->assertCreated();
        $second = $this->withToken($full)
            ->postJson('/api/api-tokens', ['name' => 'two', 'abilities' => ['domains:read']], $key)
            ->assertCreated();

        $second->assertHeaderMissing('Idempotent-Replay');
        $this->assertNotSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(3, $admin->tokens()->count());
    }

    public function test_a_stored_answer_cannot_be_read_from_the_cache(): void
    {
        $admin = $this->admin();
        $full = $admin->createToken('full', ['*'])->plainTextToken;

        $secret = $this->withToken($full)
            ->postJson('/api/api-tokens', ['name' => 'ci', 'abilities' => ['*']], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertCreated()
            ->json('data.token');

        // Everything the array cache store holds, as a shared cache server would.
        $stored = (fn (): array => $this->storage)->call(Cache::getStore());

        $this->assertNotEmpty($stored);
        $this->assertStringNotContainsString($secret, serialize($stored));
    }

    private function admin(): User
    {
        $name = 'token-scope-'.bin2hex(random_bytes(5));

        return User::factory()->create(['username' => $name, 'email' => "{$name}@example.com", 'admin' => true]);
    }
}
