<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\Auth\PanelSsoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PanelSsoController extends ApiController
{
    /**
     * Issue a one-time (60s) browser login link for the token owner.
     */
    public function link(Request $request, PanelSsoService $sso): JsonResponse
    {
        $validated = $request->validate([
            'redirect' => ['nullable', 'string', 'max:2048', 'regex:'.PanelSsoService::REDIRECT_PATTERN],
        ]);

        return response()->json($sso->issue($request->user(), $validated['redirect'] ?? '/'));
    }
}
