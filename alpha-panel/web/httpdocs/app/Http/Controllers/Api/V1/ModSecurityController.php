<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Domain;
use App\Rules\AdminOnlyField;
use App\Rules\SafeModSecurityRules;
use App\Services\WafLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ModSecurityController extends ApiController
{
    private const FIELDS = [
        'modsecurity_enabled',
        'modsecurity_mode',
        'modsecurity_ip_allowlist',
        'modsecurity_ip_blocklist',
        'modsecurity_disabled_rule_ids',
        'modsecurity_custom_rules',
    ];

    public function show(Domain $domain): JsonResponse
    {
        $this->authorize('viewModSecurity', $domain);

        return response()->json(['data' => $domain->only(self::FIELDS)]);
    }

    public function update(Request $request, Domain $domain): JsonResponse
    {
        $this->authorize('manageModSecurity', $domain);

        $validated = $request->validate([
            'modsecurity_enabled' => 'boolean',
            'modsecurity_mode' => 'nullable|string|in:detection_only,on',
            'modsecurity_ip_allowlist' => 'nullable|array',
            'modsecurity_ip_allowlist.*' => 'string|max:64',
            'modsecurity_ip_blocklist' => 'nullable|array',
            'modsecurity_ip_blocklist.*' => 'string|max:64',
            'modsecurity_disabled_rule_ids' => 'nullable|array',
            'modsecurity_disabled_rule_ids.*' => 'string',
            // Same policy as UpdateDomainModSecurityRequest: hand-written rules
            // reach the WAF that every site shares, so only panel admins write them.
            'modsecurity_custom_rules' => [
                'nullable',
                'string',
                'max:20000',
                $request->user()->isAdmin()
                    ? new SafeModSecurityRules
                    : new AdminOnlyField($request->user(), $domain->modsecurity_custom_rules),
            ],
        ]);

        if (! $request->user()->isAdmin()) {
            unset($validated['modsecurity_custom_rules']);
        }

        $domain->update($validated);

        return response()->json(['data' => $domain->fresh()->only(self::FIELDS)]);
    }

    public function logs(Domain $domain, WafLogService $wafLogService): JsonResponse
    {
        $this->authorize('viewModSecurity', $domain);

        $logs = $wafLogService->getLogsForDomain($domain);

        return response()->json(['data' => $logs]);
    }
}
