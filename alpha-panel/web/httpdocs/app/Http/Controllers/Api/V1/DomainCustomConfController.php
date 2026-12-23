<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Domain;
use App\Rules\SafeCaddyDirectives;
use App\Services\Domain\DomainCustomConfService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DomainCustomConfController extends ApiController
{
    public function show(Domain $domain, DomainCustomConfService $customConf): JsonResponse
    {
        $this->authorize('update', $domain);

        return response()->json(['data' => ['content' => $customConf->read($domain)]]);
    }

    public function update(Request $request, Domain $domain, DomainCustomConfService $customConf): JsonResponse
    {
        $this->authorize('update', $domain);

        // custom.conf extends the generated site block. Panel admins, who write
        // the server's configuration anyway, get the lenient policy; everyone
        // else may not redefine routing, the document root or upstreams.
        $request->validate([
            'content' => ['nullable', 'string', 'max:65536', new SafeCaddyDirectives(strict: ! $request->user()->isAdmin())],
        ]);

        $content = $request->string('content')->toString();
        $customConf->save($domain, $content);

        return response()->json([
            'message' => __('Custom configuration saved and Caddy reloaded.'),
            'data' => ['content' => $content],
        ]);
    }
}
