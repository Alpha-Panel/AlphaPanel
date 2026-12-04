<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\RefreshToken;
use App\Models\WebhookEndpoint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HandshakeController extends ApiController
{
    /**
     * Register AlphaCenter's webhook endpoint and return this panel's identity.
     *
     * Admin only: the endpoint receives every panel event (`*`). The webhook is
     * also bound to the caller's refresh-token family so it survives rotation.
     */
    public function registerWebhook(Request $request): JsonResponse
    {
        abort_unless($request->user()->isAdmin(), 403, 'Admin only.');

        $validated = $request->validate([
            'webhook_url' => 'required|url:https|max:500',
            'webhook_secret' => 'required|string|min:32|max:255',
        ]);

        $endpoint = WebhookEndpoint::updateOrCreate(
            ['url' => $validated['webhook_url']],
            [
                'name' => 'AlphaCenter',
                'secret' => encrypt($validated['webhook_secret']),
                'events' => ['*'],
                'active' => true,
            ]
        );

        $familyId = RefreshToken::where('personal_access_token_id', $request->user()->currentAccessToken()?->getKey())
            ->value('family_id');

        if ($familyId !== null) {
            RefreshToken::where('family_id', $familyId)->whereNull('revoked_at')->update([
                'alpha_center_webhook_url' => $validated['webhook_url'],
                'alpha_center_webhook_secret' => encrypt($validated['webhook_secret']),
            ]);
        }

        return response()->json([
            'data' => [
                'registered' => true,
                'webhook_endpoint_id' => $endpoint->id,
                'panel_id' => self::panelId(),
                'panel_url' => rtrim((string) config('app.url'), '/'),
                'panel_version' => config('app.version', '1.0.0'),
                'signature_header' => 'X-AlphaPanel-Signature',
                'signature_format' => 'sha256=<hex hmac_sha256(raw_body, secret)>',
            ],
        ]);
    }

    /**
     * Stable per-installation id, derived one-way from APP_KEY.
     * ponytail: changes if APP_KEY is rotated; persist a generated id if that ever matters.
     */
    public static function panelId(): string
    {
        return substr(hash('sha256', 'alphapanel-instance:'.config('app.key')), 0, 32);
    }
}
