<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateDomainModSecurityRequest;
use App\Jobs\ProvisionDomainJob;
use App\Models\Domain;
use App\Models\WafGlobalIpRule;
use App\Services\ReloadService;
use App\Services\WafLogService;
use App\Services\WafRulesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class DomainModSecurityController extends Controller
{
    public function index(Domain $domain): Response
    {
        $this->authorize('viewModSecurity', $domain);

        return Inertia::render('Domains/ModSecurity', [
            'domain' => $domain,
            'globalRules' => WafGlobalIpRule::query()
                ->where('enabled', true)
                ->orderBy('action')
                ->orderBy('ip_or_cidr')
                ->get(['id', 'ip_or_cidr', 'action', 'note']),
        ]);
    }

    public function update(
        UpdateDomainModSecurityRequest $request,
        Domain $domain,
        WafRulesService $wafRules,
        ReloadService $reloadService,
    ): RedirectResponse {
        $this->authorize('manageModSecurity', $domain);

        $validated = $request->validated();
        $enabled = (bool) ($validated['modsecurity_enabled'] ?? false);
        $mode = $enabled && ($validated['modsecurity_mode'] ?? null) === 'detection_only'
            ? 'detection_only'
            : 'active';

        $isAdmin = $request->user()->isAdmin();
        $previous = $domain->only([
            'modsecurity_enabled',
            'modsecurity_mode',
            'modsecurity_ip_allowlist',
            'modsecurity_ip_blocklist',
            'modsecurity_disabled_rule_ids',
            'modsecurity_custom_rules',
        ]);

        $domain->update([
            'modsecurity_enabled' => $enabled,
            'modsecurity_mode' => $enabled ? $mode : null,
            'modsecurity_ip_allowlist' => $enabled ? array_values(array_unique($validated['modsecurity_ip_allowlist'] ?? [])) : [],
            'modsecurity_ip_blocklist' => $enabled ? array_values(array_unique($validated['modsecurity_ip_blocklist'] ?? [])) : [],
            'modsecurity_disabled_rule_ids' => $enabled ? array_values(array_unique(array_map('intval', $validated['modsecurity_disabled_rule_ids'] ?? []))) : [],
            // Written by panel admins only; switching the WAF off as anyone else
            // must not throw away the rules an admin wrote.
            'modsecurity_custom_rules' => match (true) {
                ! $isAdmin => $domain->modsecurity_custom_rules,
                $enabled => trim((string) ($validated['modsecurity_custom_rules'] ?? '')),
                default => null,
            },
        ]);

        $wafRules->renderGlobalRules();
        $wafRules->renderDomainRules($domain);

        // A rule Coraza cannot load (a typo, an id that is already taken) fails
        // the whole configuration. The running server keeps the old one, but the
        // next start would not come up, so the change is taken back.
        if ($reloadService->reloadCaddy() === false && ($error = $reloadService->lastCaddyConfigError()) !== null) {
            $domain->update($previous);
            $wafRules->renderDomainRules($domain);

            throw ValidationException::withMessages([
                'modsecurity_custom_rules' => [$isAdmin
                    ? __('Caddy rejected the WAF configuration, so the previous settings were kept: :error', ['error' => $error])
                    : __('Caddy rejected the WAF configuration, so the previous settings were kept. The cause is in the panel log.')],
            ]);
        }

        if ($domain->wasChanged(['modsecurity_enabled', 'modsecurity_mode'])) {
            ProvisionDomainJob::dispatch(
                $domain,
                $request->user()->id,
                false,
                app()->getLocale(),
                actorIpAddress: $request->ip(),
                actorPort: is_numeric($request->server('REMOTE_PORT')) ? (int) $request->server('REMOTE_PORT') : null,
            );
        }

        return redirect()
            ->route('domains.modsecurity.index', $domain)
            ->with('success', __('ModSecurity settings updated successfully.'));
    }

    public function logs(Domain $domain, WafLogService $logService): JsonResponse
    {
        $this->authorize('viewModSecurity', $domain);

        $entries = $logService->getDomainEntries($domain, [
            'ip' => request()->string('ip')->toString(),
            'rule_id' => request()->string('rule_id')->toString(),
            'q' => request()->string('q')->toString(),
            'blocked_only' => request()->boolean('blocked_only'),
            'since' => request()->string('since')->toString(),
            'max_lines' => request()->integer('max_lines', 4000),
        ]);

        return response()->json([
            'entries' => $entries,
            'server_time' => now()->toIso8601String(),
        ]);
    }
}
