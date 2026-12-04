<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Settings\WebhookWebController;
use Illuminate\Http\JsonResponse;

/**
 * Webhook endpoint listing. Create/update/delete/test/regenerate-secret are served by
 * WebhookWebController, which already returns JSON.
 */
class WebhookController extends ApiController
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => WebhookWebController::listEndpoints(),
            'available_events' => WebhookWebController::AVAILABLE_EVENTS,
        ]);
    }
}
