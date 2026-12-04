<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Scoped OAuth tokens + refresh-token families.
 *
 * - `scopes`: abilities requested at authorize time; carried through every
 *   refresh so AlphaCenter / app tokens are not blanket `*` tokens.
 * - `family_id`: every refresh rotation of one sign-in shares a family, so
 *   reuse of a revoked refresh token kills only that device's chain and
 *   logout revokes only the caller's device.
 * - `personal_access_token_id`: the Sanctum access token minted alongside,
 *   to revoke access tokens together with their family.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('oauth_authorization_codes', function (Blueprint $table): void {
            $table->json('scopes')->nullable()->after('code_challenge_method');
        });

        Schema::table('refresh_tokens', function (Blueprint $table): void {
            $table->json('scopes')->nullable()->after('token_hash');
            $table->string('family_id', 26)->nullable()->index()->after('scopes');
            $table->unsignedBigInteger('personal_access_token_id')->nullable()->index()->after('family_id');
            $table->string('device_name')->nullable()->after('personal_access_token_id');
        });
    }

    public function down(): void
    {
        Schema::table('refresh_tokens', function (Blueprint $table): void {
            $table->dropIndex(['family_id']);
            $table->dropIndex(['personal_access_token_id']);
            $table->dropColumn(['scopes', 'family_id', 'personal_access_token_id', 'device_name']);
        });

        Schema::table('oauth_authorization_codes', function (Blueprint $table): void {
            $table->dropColumn('scopes');
        });
    }
};
