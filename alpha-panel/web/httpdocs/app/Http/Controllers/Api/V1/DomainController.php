<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\MailHosting;
use App\Jobs\DeleteDomainJob;
use App\Jobs\ProvisionDomainJob;
use App\Models\AuditLog;
use App\Models\Domain;
use App\Rules\AdminOnlyField;
use App\Rules\CorsOrigins;
use App\Rules\FtpUsername;
use App\Rules\SafeCaddyDirectives;
use App\Rules\ValidDomainRootPath;
use App\Rules\ValidHostname;
use App\Services\CloudflareDnsService;
use App\Services\Domain\DomainFormOptionsService;
use App\Services\FtpUserService;
use App\Services\Mail\MailSettingsService;
use App\Support\DomainHostnames;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DomainController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = Domain::query()
            ->with(['owner:id,name,email', 'phpVersion:id,slug'])
            ->when(! $user->isAdmin(), function ($q) use ($user): void {
                $q->where(function ($q) use ($user): void {
                    $q->where('owner_user_id', $user->id)
                        ->orWhereHas('authorizedUsers', fn ($q) => $q->where('user_id', $user->id));
                });
            })
            ->when($request->boolean('root_only'), fn ($q) => $q->whereNull('parent_domain_id'))
            ->orderBy('fqdn');

        return response()->json($this->paginate($query));
    }

    public function store(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        $validated = $request->validate([
            'fqdn' => ['required', 'string', 'max:255', 'unique:domains,fqdn', new ValidHostname],
            'type' => 'required|string|in:legacy,modern',
            'owner_user_id' => 'nullable|integer|exists:users,id',
            'parent_domain_id' => 'nullable|integer|exists:domains,id',
            'root_path' => [
                'nullable',
                'string',
                'max:500',
                new ValidDomainRootPath(fn (): ?string => $this->resolveRootPathApex($request)),
            ],
            'php_version_id' => 'nullable|integer|exists:php_versions,id',
            'dns_provider' => 'nullable|string|in:local,cloudflare,none',
            'enable_www_redirect' => 'boolean',
            'ftp_username' => ['nullable', 'string', 'max:32', new FtpUsername, 'unique:ftp_users,username'],
            'ftp_password' => 'nullable|string|min:8',
            'mail_hosting' => ['nullable', 'string', Rule::in($this->allowedMailHostingValues())],
            'mail_remote_mx_host' => 'nullable|string|max:255|required_if:mail_hosting,remote',
            'mail_remote_mx_priority' => 'nullable|integer|between:0,65535',
        ]);

        $this->ensureHostnamesAreFree($request, 'fqdn', DomainHostnames::served(
            $validated['fqdn'],
            false,
            (bool) ($validated['enable_www_redirect'] ?? false),
            null,
            ($validated['mail_hosting'] ?? null) === MailHosting::Local->value,
        ));

        $validated['owner_user_id'] = $validated['owner_user_id'] ?? $request->user()->id;
        $validated['modsecurity_enabled'] = true;
        $validated['modsecurity_mode'] = 'detection_only';
        $ftpUsername = $validated['ftp_username'] ?? null;
        $ftpPassword = $validated['ftp_password'] ?? null;
        unset($validated['ftp_username'], $validated['ftp_password']);

        $domain = Domain::create($validated);

        if ($ftpUsername && $ftpPassword) {
            app(FtpUserService::class)->addUser($domain, $ftpUsername, $ftpPassword);
        }

        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'domain_created',
            'domain_id' => $domain->id,
            'summary' => $domain->fqdn,
        ]);

        return response()->json(['data' => $domain->fresh(['owner', 'phpVersion'])], 201);
    }

    public function show(Request $request, Domain $domain): JsonResponse
    {
        $this->authorize('view', $domain);

        $domain->load(['owner:id,name,email', 'phpVersion:id,version', 'ftpUser:id,username,domain_id', 'activeSslCertificate', 'subdomains:id,fqdn,type,status,parent_domain_id,php_version_id']);

        return response()->json(['data' => $domain]);
    }

    public function update(Request $request, Domain $domain): JsonResponse
    {
        $this->authorize('update', $domain);

        $validated = $request->validate([
            'type' => 'sometimes|string|in:legacy,modern',
            'status' => 'sometimes|string|in:active,disabled,pending_cert,failed',
            'root_path' => [
                'nullable',
                'string',
                'max:500',
                new ValidDomainRootPath(fn (): ?string => $domain->getApexDomain()),
            ],
            'php_version_id' => 'nullable|integer|exists:php_versions,id',
            // Which DNS service the panel manages for the domain: a domain marked
            // as being on Cloudflare is given the zone of that name in the
            // account. Switched by administrators, as on switch-provider.
            'dns_provider' => [
                'nullable',
                'string',
                'in:local,cloudflare,none',
                new AdminOnlyField($request->user(), $domain->dns_provider?->value),
            ],
            'enable_www_redirect' => 'boolean',
            'additional_hostnames' => 'nullable|array',
            'additional_hostnames.*' => ['string', 'max:255', new ValidHostname],
            'enable_worker' => 'boolean',
            'worker_num' => 'nullable|integer|min:1|max:256',
            // Hand-written directives replace the generated handler, which is
            // configuration of the shared server: only panel admins change them
            // or switch them on (same policy as UpdateDomainRequest). While the
            // bypass is off they are not rendered and are kept as text.
            'custom_caddy_directives' => [
                'nullable',
                'string',
                'max:5000',
                match (true) {
                    ! $request->user()->isAdmin() => new AdminOnlyField($request->user(), $domain->custom_caddy_directives),
                    $request->has('bypass_reverse_proxy') ? $request->boolean('bypass_reverse_proxy') : (bool) $domain->bypass_reverse_proxy => new SafeCaddyDirectives(strict: false),
                    default => 'string',
                },
            ],
            'cors_enabled' => 'boolean',
            // Checked while CORS is or stays on. Switched off, the origins are
            // not rendered and are kept as text, so that a client sending the
            // whole domain back is not stopped by a value from before the
            // check; the renderer leaves out what is not an origin.
            'cors_allowed_origins' => [
                'nullable',
                'string',
                'max:2000',
                ...(($request->has('cors_enabled') ? $request->boolean('cors_enabled') : (bool) $domain->cors_enabled) ? [new CorsOrigins] : []),
            ],
            'bypass_reverse_proxy' => ['boolean', new AdminOnlyField($request->user(), (bool) $domain->bypass_reverse_proxy)],
            'mail_hosting' => ['nullable', 'string', Rule::in($this->allowedMailHostingValues())],
            'mail_remote_mx_host' => 'nullable|string|max:255|required_if:mail_hosting,remote',
            'mail_remote_mx_priority' => 'nullable|integer|between:0,65535',
        ]);

        $this->ensureHostnamesAreFree($request, 'additional_hostnames', DomainHostnames::servedAfter($domain, $validated), $domain);

        // An empty value passes the rules above; it is not a way to clear what
        // only an administrator may change.
        if (! $request->user()->isAdmin()) {
            unset($validated['dns_provider'], $validated['bypass_reverse_proxy'], $validated['custom_caddy_directives']);
        }

        $previousMailHosting = $domain->mail_hosting;
        $domain->update($validated);

        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'domain_updated',
            'domain_id' => $domain->id,
            'summary' => $domain->fqdn,
        ]);

        if ($domain->wasChanged(['mail_hosting', 'mail_remote_mx_host', 'mail_remote_mx_priority'])) {
            AuditLog::create([
                'user_id' => $request->user()->id,
                'action' => 'domain_mail_hosting_changed',
                'domain_id' => $domain->id,
                'summary' => $domain->fqdn.': '.($previousMailHosting?->value ?? 'null').' → '.($domain->mail_hosting?->value ?? 'null'),
            ]);
        }

        return response()->json(['data' => $domain->fresh()]);
    }

    public function destroy(Request $request, Domain $domain): Response
    {
        $this->ensureAdmin($request);

        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'domain_deleted',
            'summary' => $domain->fqdn,
        ]);

        dispatch(new DeleteDomainJob($domain));

        return response()->noContent();
    }

    public function provision(Request $request, Domain $domain): JsonResponse
    {
        $this->ensureAdmin($request);

        dispatch(new ProvisionDomainJob($domain));

        return response()->json(['message' => __('Provisioning started.')]);
    }

    public function updateFtp(Request $request, Domain $domain, FtpUserService $ftpUserService): JsonResponse
    {
        $this->authorize('manageFtp', $domain);

        $ftpUser = $domain->ftpUser;

        // Same rules as the web DomainController::updateFtp — the username becomes a
        // Linux account inside the PHP containers and the identity of everything the
        // tenant runs there. An unchanged legacy name stays accepted. A new account
        // always needs a password: an empty one would allow password-less FTP logins.
        $validated = $request->validate([
            'username' => [
                'required',
                'string',
                'max:32',
                new FtpUsername(except: $ftpUser?->username),
                Rule::unique('ftp_users', 'username')->ignore($ftpUser?->id),
            ],
            'password' => [Rule::requiredIf($ftpUser === null), 'nullable', 'string', 'min:8', 'max:128'],
        ]);

        if ($ftpUser) {
            $ftpUserService->updateUser(
                $ftpUser,
                password: $validated['password'] ?? null,
                username: $validated['username'],
            );
        } else {
            $ftpUserService->addUser($domain, $validated['username'], $validated['password']);
        }

        return response()->json(['data' => $domain->fresh('ftpUser')->ftpUser]);
    }

    public function fixFtpPermissions(Request $request, Domain $domain, FtpUserService $ftpUserService): JsonResponse
    {
        $this->authorize('manageFtp', $domain);

        try {
            $summary = $ftpUserService->fixPermissions($domain);
        } catch (\Throwable $exception) {
            Log::error("Fix permissions failed for {$domain->fqdn}: {$exception->getMessage()}");

            AuditLog::create([
                'user_id' => $request->user()?->id,
                'action' => 'ftp_permissions_fix_failed',
                'domain_id' => $domain->id,
                'summary' => $exception->getMessage(),
            ]);

            return response()->json([
                'message' => __('Failed to fix file permissions: :error', ['error' => $exception->getMessage()]),
            ], 422);
        }

        AuditLog::create([
            'user_id' => $request->user()?->id,
            'action' => 'ftp_permissions_fixed',
            'domain_id' => $domain->id,
            'summary' => $summary,
        ]);

        return response()->json(['message' => __('FTP permissions fixed.')]);
    }

    public function search(Request $request): JsonResponse
    {
        $q = (string) $request->input('q', '');
        $user = $request->user();

        $results = Domain::query()
            ->when($q !== '', fn ($query) => $query->where('fqdn', 'like', "%{$q}%"))
            ->when(! $user->isAdmin(), function ($query) use ($user): void {
                $query->where(function ($q) use ($user): void {
                    $q->where('owner_user_id', $user->id)
                        ->orWhereHas('authorizedUsers', fn ($q) => $q->where('user_id', $user->id));
                });
            })
            ->orderBy('fqdn')
            ->limit(20)
            ->get(['id', 'fqdn', 'type', 'status', 'parent_domain_id']);

        return response()->json(['data' => $results]);
    }

    /**
     * Choices for the "create domain" form, scoped to the caller (same data as the web create page).
     */
    public function createOptions(Request $request, DomainFormOptionsService $formOptions): JsonResponse
    {
        return response()->json(['data' => $formOptions->forCreate($request->user())]);
    }

    public function underAttackStatuses(Request $request, CloudflareDnsService $cloudflare): JsonResponse
    {
        $user = $request->user();

        $domains = Domain::query()
            ->when(! $user->isAdmin(), function ($q) use ($user): void {
                $q->where(function ($q) use ($user): void {
                    $q->where('owner_user_id', $user->id)
                        ->orWhereHas('authorizedUsers', fn ($q) => $q->where('user_id', $user->id));
                });
            })
            ->where('dns_provider', 'cloudflare')
            ->get(['id', 'fqdn']);

        $statuses = $domains->map(function (Domain $domain) use ($cloudflare): array {
            $underAttack = Cache::remember(
                "dashboard:under-attack:{$domain->id}",
                now()->addMinutes(2),
                function () use ($domain, $cloudflare): ?bool {
                    try {
                        $zoneSummary = $cloudflare->getZoneSummary($domain->fqdn);
                        if (! ($zoneSummary['exists'] ?? false) || ! is_string($zoneSummary['zone_id'] ?? null)) {
                            return null;
                        }
                        $setting = $cloudflare->getZoneSetting($zoneSummary['zone_id'], 'security_level');

                        return ($setting['value'] ?? null) === 'under_attack';
                    } catch (\Throwable) {
                        return null;
                    }
                }
            );

            return [
                'id' => $domain->id,
                'fqdn' => $domain->fqdn,
                'under_attack' => $underAttack,
            ];
        });

        return response()->json(['data' => $statuses]);
    }

    /**
     * Refuse host names that another domain answers for already or that lie
     * below a domain of another account, as the web forms do. One duplicate
     * site name makes Caddy reject the configuration of every domain.
     *
     * @param  list<string>  $wanted
     */
    private function ensureHostnamesAreFree(Request $request, string $field, array $wanted, ?Domain $domain = null): void
    {
        $objections = DomainHostnames::objections($wanted, $request->user(), $domain);

        if ($objections !== []) {
            throw ValidationException::withMessages([$field => array_values($objections)]);
        }
    }

    private function ensureAdmin(Request $request): void
    {
        if (! $request->user()->isAdmin()) {
            abort(403, 'Admin access required.');
        }
    }

    /**
     * Apex hostname whose jail a custom root_path must live inside on create.
     * Mirrors Domain::getApexDomain(): a subdomain inherits the parent FQDN,
     * any other mode jails to its own submitted FQDN.
     */
    private function resolveRootPathApex(Request $request): ?string
    {
        $parentId = $request->input('parent_domain_id');
        if ($parentId) {
            $parentFqdn = Domain::query()->whereKey($parentId)->value('fqdn');
            if (is_string($parentFqdn) && $parentFqdn !== '') {
                return $parentFqdn;
            }
        }

        $fqdn = trim((string) $request->input('fqdn', ''));

        return $fqdn === '' ? null : $fqdn;
    }

    /**
     * @return list<string> Mail hosting values the panel currently accepts.
     */
    private function allowedMailHostingValues(): array
    {
        return array_map(
            fn (MailHosting $h) => $h->value,
            app(MailSettingsService::class)->availableHostings(),
        );
    }
}
