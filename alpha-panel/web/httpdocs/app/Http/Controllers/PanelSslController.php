<?php

namespace App\Http\Controllers;

use App\Services\Acme\PanelSslService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

class PanelSslController extends Controller
{
    public function __construct(private PanelSslService $panelSsl) {}

    public function index(): Response
    {
        return Inertia::render('Settings/PanelSsl', $this->panelSsl->status());
    }

    public function issue(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'ssl_method' => ['required', 'in:'.implode(',', PanelSslService::SSL_METHODS)],
        ]);

        try {
            $this->panelSsl->issue($validated['ssl_method'], $request->user()->id, $request->ip());
        } catch (RuntimeException $e) {
            return redirect()->route('settings.panel-ssl.index')->with('error', $e->getMessage());
        }

        return redirect()->route('settings.panel-ssl.index')
            ->with('success', __('Certificate issuance started. This may take a few minutes.'));
    }

    public function sync(): RedirectResponse
    {
        try {
            $this->panelSsl->sync();
        } catch (RuntimeException $e) {
            return redirect()->route('settings.panel-ssl.index')->with('error', $e->getMessage());
        }

        return redirect()->route('settings.panel-ssl.index')
            ->with('success', __('Certificate synced to panel successfully.'));
    }
}
