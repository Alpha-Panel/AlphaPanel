<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Sanctum\PersonalAccessToken;

class RefreshToken extends Model
{
    protected $fillable = [
        'user_id',
        'token_hash',
        'scopes',
        'family_id',
        'personal_access_token_id',
        'device_name',
        'alpha_center_webhook_url',
        'alpha_center_webhook_secret',
        'expires_at',
        'last_used_at',
        'revoked_at',
        'ip',
        'user_agent',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'last_used_at' => 'datetime',
        'revoked_at' => 'datetime',
        'scopes' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Revoke every refresh token of this sign-in chain and delete the
     * Sanctum access tokens minted with them. Legacy rows without a family
     * revoke only themselves.
     */
    public function revokeFamily(): void
    {
        $family = $this->family_id === null
            ? self::query()->whereKey($this->id)
            : self::query()->where('family_id', $this->family_id);

        PersonalAccessToken::query()
            ->whereIn('id', (clone $family)->whereNotNull('personal_access_token_id')->pluck('personal_access_token_id'))
            ->delete();

        $family->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    public function isValid(): bool
    {
        return $this->revoked_at === null && $this->expires_at->isFuture();
    }
}
