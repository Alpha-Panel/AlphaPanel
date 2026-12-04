<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PKCE (RFC 7636) for public OAuth clients — the AlphaPanel mobile/desktop app
 * cannot hold a client secret, so the authorization code is bound to a
 * code_challenge that only the app that started the flow can answer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('oauth_authorization_codes', function (Blueprint $table): void {
            $table->string('code_challenge', 128)->nullable()->after('redirect_uri');
            $table->string('code_challenge_method', 10)->nullable()->after('code_challenge');
        });
    }

    public function down(): void
    {
        Schema::table('oauth_authorization_codes', function (Blueprint $table): void {
            $table->dropColumn(['code_challenge', 'code_challenge_method']);
        });
    }
};
