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

        // custom.conf extends the generated site block. Panel admins, who write
        // the server's configuration anyway, get the lenient policy; everyone
        // else may not redefine routing, the document root or upstreams.
        $request->validate([
            'content' => ['nullable', 'string', 'max:65536', new SafeCaddyDirectives(strict: ! $request->user()->isAdmin())],
        ]);

        $customConf->save($domain, $request->string('content')->toString());

        return redirect()
            ->route('domains.custom-conf.show', $domain)
            ->with('success', __('Custom configuration saved and Caddy reloaded.'));
    }
}
