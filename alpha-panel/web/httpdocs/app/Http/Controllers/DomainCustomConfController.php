<?php

namespace App\Http\Controllers;

use App\Models\Domain;
use App\Rules\SafeCaddyDirectives;
use App\Services\Domain\DomainCustomConfService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DomainCustomConfController extends Controller
{
    public function show(Domain $domain, DomainCustomConfService $customConf): Response
    {
        $this->authorize('update', $domain);

        return Inertia::render('Domains/CustomConf', [
            'domain' => $domain,
            'content' => $customConf->read($domain),
        ]);
    }

    public function update(Request $request, Domain $domain, DomainCustomConfService $customConf): RedirectResponse
    {
        $this->authorize('update', $domain);

        $request->validate([
            'content' => ['nullable', 'string', 'max:65536', new SafeCaddyDirectives],
        ]);

        $customConf->save($domain, $request->string('content')->toString());

        return redirect()
            ->route('domains.custom-conf.show', $domain)
            ->with('success', __('Custom configuration saved and Caddy reloaded.'));
    }
}
