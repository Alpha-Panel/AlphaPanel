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

        $request->validate([
            'content' => ['nullable', 'string', 'max:65536', new SafeCaddyDirectives],
        ]);

        $content = $request->string('content')->toString();
        $customConf->save($domain, $content);

        return response()->json([
            'message' => __('Custom configuration saved and Caddy reloaded.'),
            'data' => ['content' => $content],
        ]);
    }
}
