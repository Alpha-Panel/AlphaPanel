<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\Acme\PanelSslService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class PanelSslController extends ApiController
{
    public function __construct(private readonly PanelSslService $panelSsl) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->panelSsl->status()]);
    }

    public function issue(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ssl_method' => ['required', 'in:'.implode(',', PanelSslService::SSL_METHODS)],
        ]);

        try {
            $this->panelSsl->issue($validated['ssl_method'], $request->user()->id, $request->ip());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => __('Certificate issuance started. This may take a few minutes.')], 202);
    }

    public function sync(): JsonResponse
    {
        try {
            $this->panelSsl->sync();
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => __('Certificate synced to panel successfully.')]);
    }
}
