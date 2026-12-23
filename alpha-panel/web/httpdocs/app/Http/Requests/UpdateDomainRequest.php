<?php

namespace App\Http\Requests;

use App\Enums\DomainType;
use App\Enums\MailHosting;
use App\Enums\SslMethod;
use App\Models\Domain;
use App\Rules\AdminOnlyField;
use App\Rules\CorsOrigins;
use App\Rules\ManageableDomain;
use App\Rules\NotReservedDomain;
use App\Rules\SafeCaddyDirectives;
use App\Rules\ValidDomainRootPath;
use App\Rules\ValidHostname;
use App\Services\Mail\MailSettingsService;
use App\Support\DomainHostnames;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Validator;

class UpdateDomainRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'owner_user_id' => ['sometimes', 'nullable', 'exists:users,id'],
            'fqdn' => array_filter([
                'required',
                'string',
                'max:255',
                Rule::unique('domains', 'fqdn')->ignore($this->route('domain')),
                // Only block renames INTO a reserved name; an already-registered
                // domain must stay editable (mail hosting, SSL, etc.).
                $this->fqdnUnchanged() ? null : new NotReservedDomain,
                // Catch-all domains use the literal "*" and have no RFC hostname
                // to validate; every other mode must be a real hostname so it
                // cannot inject directives when written into the Caddyfile.
                $this->existingDomain()?->isCatchall() ? null : new ValidHostname(allowWildcard: $this->mayKeepWildcardName()),
            ]),
            'type' => ['required', new Enum(DomainType::class)],
            'root_path' => [
                'nullable',
                'string',
                'max:500',
                new ValidDomainRootPath(fn (): ?string => $this->existingDomain()?->getApexDomain()),
            ],
            'enable_www_redirect' => ['boolean'],
            'additional_hostnames' => ['nullable', 'array'],
            'additional_hostnames.*' => ['string', 'max:255', new ValidHostname],
            'enable_worker' => ['boolean'],
            'worker_num' => [
                Rule::excludeIf(fn () => ! $this->boolean('enable_worker')),
                'nullable',
                'integer',
                'min:1',
                'max:100',
            ],
            'worker_watch' => [
                Rule::excludeIf(fn () => ! $this->boolean('enable_worker')),
                'boolean',
            ],
            'worker_max_requests' => [
                Rule::excludeIf(fn () => ! $this->boolean('enable_worker')),
                'nullable',
                'integer',
                'min:50',
                'max:10000',
            ],
            'forwarded_port' => [
                Rule::excludeIf(fn () => $this->input('type') !== 'apache_reverse_proxy'),
                'nullable',
                'integer',
                'in:80,443',
            ],
            'php_version_id' => [
                'nullable',
                'exists:php_versions,id',
                Rule::requiredIf(fn () => in_array($this->input('type'), ['apache_reverse_proxy', 'caddy_fastcgi'], true)),
            ],
            // A linked domain lends its web root to this one: linking takes the
            // right to change that domain. The stored link may be sent back.
            'linked_domain_id' => [
                'nullable',
                'integer',
                Rule::notIn([(string) $this->existingDomain()?->getKey()]),
                new ManageableDomain($this->user(), $this->existingDomain()?->linked_domain_id),
            ],
            'ssl_method' => ['sometimes', new Enum(SslMethod::class)],
            'cors_enabled' => ['boolean'],
            'cors_allowed_origins' => [
                'nullable',
                'string',
                'max:2000',
                Rule::excludeIf(fn () => ! $this->boolean('cors_enabled')),
                new CorsOrigins,
            ],
            // Directives written by hand replace the generated handler: they can
            // proxy to any internal service and serve any path the web server
            // reads. That is configuration of the shared server, so only panel
            // admins switch it on or change it. Everyone else can send back what
            // is stored, which is checked again when it is rendered.
            //
            // With the bypass off the directives are not rendered, and the form
            // still sends them. They are kept as text then: text written under
            // an older policy must not stand in the way of switching it off.
            'bypass_reverse_proxy' => [
                'boolean',
                new AdminOnlyField($this->user(), (bool) $this->existingDomain()?->bypass_reverse_proxy),
            ],
            'custom_caddy_directives' => [
                'nullable',
                'string',
                'max:5000',
                Rule::requiredIf(fn () => $this->boolean('bypass_reverse_proxy')),
                match (true) {
                    ! $this->user()?->isAdmin() => new AdminOnlyField($this->user(), $this->existingDomain()?->custom_caddy_directives),
                    $this->boolean('bypass_reverse_proxy') => new SafeCaddyDirectives(strict: false),
                    default => 'string',
                },
            ],
            'mail_hosting' => [
                'nullable',
                'string',
                Rule::in($this->allowedMailHostingValues()),
            ],
            'mail_remote_mx_host' => [
                'nullable',
                'string',
                'max:255',
                Rule::requiredIf(fn () => $this->input('mail_hosting') === 'remote'),
            ],
            'mail_remote_mx_priority' => [
                'nullable',
                'integer',
                'between:0,65535',
            ],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'php_version_id.required_if' => 'PHP version is required for Apache + Reverse Proxy domains.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $domain = $this->existingDomain();

            if ($domain === null) {
                return;
            }

            if (! $this->fqdnUnchanged()) {
                $this->checkNewName($validator, $domain);
            }

            // Names are compared with those of other domains once everything else holds.
            if ($validator->errors()->isEmpty()) {
                $this->checkHostnames($validator, $domain);
            }
        });
    }

    /**
     * A new name keeps the shape of the domain's mode: the catch-all stays "*",
     * and a subdomain or wildcard subdomain stays below its parent, which
     * decides its owner, directory and certificate.
     */
    private function checkNewName(Validator $validator, Domain $domain): void
    {
        $fqdn = strtolower(trim((string) $this->input('fqdn', '')));

        if ($domain->isCatchall()) {
            if ($fqdn !== '*') {
                $validator->errors()->add('fqdn', __('The catch-all domain cannot be renamed.'));
            }

            return;
        }

        if (! $domain->hasParentLikeBehavior() || $domain->parent_domain_id === null) {
            return;
        }

        $parentFqdn = strtolower($domain->getApexDomain());

        if ($domain->isWildcardSubdomain()) {
            if ($fqdn !== '*.'.$parentFqdn) {
                $validator->errors()->add('fqdn', __('Wildcard subdomain must match the apex of the selected parent.'));
            }
        } elseif (! str_ends_with($fqdn, '.'.$parentFqdn)) {
            $validator->errors()->add('fqdn', __('A subdomain must end with the name of its parent domain (.:parent).', ['parent' => $parentFqdn]));
        }
    }

    /**
     * Every host name the change adds must still be free and must not lie
     * below a domain of another account.
     */
    private function checkHostnames(Validator $validator, Domain $domain): void
    {
        $wanted = DomainHostnames::servedAfter(
            $domain,
            $this->only(['fqdn', 'enable_www_redirect', 'additional_hostnames', 'mail_hosting']),
        );

        $aliases = array_map(
            fn (mixed $alias): string => is_string($alias) ? strtolower(trim($alias)) : '',
            (array) $this->input('additional_hostnames', []),
        );

        foreach (DomainHostnames::objections($wanted, $this->user(), $domain) as $host => $message) {
            $validator->errors()->add(in_array($host, $aliases, true) ? 'additional_hostnames' : 'fqdn', $message);
        }
    }

    /**
     * Only a wildcard subdomain is named "*.parent". Any other domain keeps a
     * wildcard name it already has, but cannot be renamed to one.
     */
    private function mayKeepWildcardName(): bool
    {
        return $this->fqdnUnchanged() || (bool) $this->existingDomain()?->isWildcardSubdomain();
    }

    /**
     * Resolve the domain being updated. Used to derive the apex for the
     * root-path jail and the mode for hostname validation, both of which must
     * come from server-trusted state rather than the request body.
     */
    private function existingDomain(): ?Domain
    {
        $route = $this->route('domain');

        if ($route instanceof Domain) {
            return $route;
        }

        if ($route === null) {
            return null;
        }

        return Domain::find($route);
    }

    private function fqdnUnchanged(): bool
    {
        $current = $this->existingDomain()?->fqdn;

        return $current !== null
            && strtolower(trim((string) $this->input('fqdn'))) === strtolower($current);
    }

    /**
     * Hostings the user is allowed to assign right now. Mirror of the rule
     * used by StoreDomainRequest; keeps Local/Zimbra hidden when their
     * feature flags are off.
     *
     * @return list<string>
     */
    private function allowedMailHostingValues(): array
    {
        $settings = app(MailSettingsService::class);

        return array_map(
            fn (MailHosting $h) => $h->value,
            $settings->availableHostings(),
        );
    }
}
