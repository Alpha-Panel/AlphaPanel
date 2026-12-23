<?php

namespace App\Http\Requests;

use App\Enums\DomainMode;
use App\Enums\DomainType;
use App\Enums\MailHosting;
use App\Models\Domain;
use App\Rules\FtpUsername;
use App\Rules\ManageableDomain;
use App\Rules\NoExistingCatchall;
use App\Rules\NotReservedDomain;
use App\Rules\RequiresAdmin;
use App\Rules\ValidDomainRootPath;
use App\Rules\ValidHostname;
use App\Services\Mail\MailSettingsService;
use App\Support\DomainHostnames;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Validator;

class StoreDomainRequest extends FormRequest
{
    public function authorize(): bool
    {
        // A name below a domain the user manages takes no further right; the
        // parent itself is checked by its own rule. Every other mode adds a
        // domain of its own to the server.
        return $this->isSubdomainMode() || (bool) $this->user()?->can('create', Domain::class);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'owner_user_id' => [
                Rule::excludeIf(fn () => $this->filled('parent_domain_id')),
                'nullable',
                'exists:users,id',
            ],
            'mode' => ['required', new Enum(DomainMode::class)],
            'fqdn' => array_filter([
                'required',
                'string',
                'max:255',
                'unique:domains,fqdn',
                new NotReservedDomain,
                // RFC-1123 hostname for regular domain modes.
                in_array($this->input('mode'), [
                    DomainMode::Main->value,
                    DomainMode::Subdomain->value,
                    DomainMode::Addon->value,
                ], true)
                    ? new ValidHostname
                    : null,
                // Wildcard subdomain: must be *.something.tld
                $this->input('mode') === DomainMode::WildcardSubdomain->value
                    ? 'starts_with:*.'
                    : null,
                $this->input('mode') === DomainMode::WildcardSubdomain->value
                    ? new ValidHostname(allowWildcard: true)
                    : null,
                // Catch-all: must be literal *, admin only, no existing one
                $this->input('mode') === DomainMode::WildcardCatchall->value
                    ? Rule::in(['*'])
                    : null,
                $this->input('mode') === DomainMode::WildcardCatchall->value
                    ? new NoExistingCatchall
                    : null,
                $this->input('mode') === DomainMode::WildcardCatchall->value
                    ? new RequiresAdmin
                    : null,
            ]),
            'parent_domain_id' => [
                Rule::requiredIf(fn () => in_array($this->input('mode'), [
                    DomainMode::Subdomain->value,
                    DomainMode::WildcardSubdomain->value,
                ], true)),
                'nullable',
                'integer',
                new ManageableDomain($this->user()),
            ],
            // A linked domain lends its web root to this one.
            'linked_domain_id' => [
                'nullable',
                'integer',
                new ManageableDomain($this->user()),
            ],
            'type' => ['required', new Enum(DomainType::class)],
            'root_path' => [
                'nullable',
                'string',
                'max:500',
                new ValidDomainRootPath(fn (): ?string => $this->resolveRootPathApex()),
            ],
            'inherit_parent_root_path' => [
                Rule::excludeIf(fn () => ! $this->filled('parent_domain_id')),
                'sometimes',
                'boolean',
            ],
            'dns_provider' => [
                Rule::excludeIf(fn () => $this->filled('parent_domain_id')),
                'nullable',
                'string',
                Rule::in(['local', 'cloudflare']),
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
            'php_version_id' => [
                'nullable',
                'exists:php_versions,id',
                Rule::requiredIf(fn () => in_array($this->input('type'), ['apache_reverse_proxy', 'caddy_fastcgi'], true)),
            ],
            'cloudflare_mode' => [
                'nullable',
                'string',
                Rule::in(['add', 'skip', 'existing']),
                Rule::requiredIf(fn () => ! $this->filled('parent_domain_id')),
            ],
            'create_dns_record' => [
                Rule::excludeIf(fn () => ! $this->filled('parent_domain_id')),
                'sometimes',
                'boolean',
            ],
            'dns_target_ip' => [
                'nullable',
                'ip',
                Rule::requiredIf(fn () => $this->shouldRequireDnsTargetIp()),
            ],
            'ftp_username' => [
                'nullable',
                'string',
                'max:32',
                new FtpUsername,
                'unique:ftp_users,username',
                Rule::requiredIf(fn () => $this->isApacheParentDomain()),
            ],
            'ftp_password' => [
                'nullable',
                'string',
                'min:8',
                'max:128',
                Rule::requiredIf(fn () => $this->isApacheParentDomain()),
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

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $this->checkNameBelowParent($validator);

            // Names are compared with those of other domains once everything else holds.
            if ($validator->errors()->isEmpty()) {
                $this->checkHostnames($validator);
            }
        });
    }

    /**
     * A subdomain or wildcard subdomain must lie below the parent it names:
     * the parent decides its owner, directory and certificate.
     */
    private function checkNameBelowParent(Validator $validator): void
    {
        if (! $this->isSubdomainMode()) {
            return;
        }

        $parentId = $this->input('parent_domain_id');
        $parentFqdn = is_int($parentId) || (is_string($parentId) && ctype_digit($parentId))
            ? Domain::query()->whereKey((int) $parentId)->value('fqdn')
            : null;

        if (! is_string($parentFqdn) || $parentFqdn === '') {
            return;
        }

        $fqdn = strtolower(trim((string) $this->input('fqdn', '')));
        $parentFqdn = strtolower($parentFqdn);

        if ($this->input('mode') === DomainMode::WildcardSubdomain->value) {
            // *.example.com must have apex = example.com (the parent's fqdn)
            if ($fqdn !== '*.'.$parentFqdn) {
                $validator->errors()->add('fqdn', __('Wildcard subdomain must match the apex of the selected parent.'));
            }

            return;
        }

        if (! str_ends_with($fqdn, '.'.$parentFqdn)) {
            $validator->errors()->add('fqdn', __('A subdomain must end with the name of its parent domain (.:parent).', ['parent' => $parentFqdn]));
        }
    }

    /**
     * Every host name the new domain would answer for must still be free and
     * must not lie below a domain of another account.
     */
    private function checkHostnames(Validator $validator): void
    {
        $aliases = array_values(array_filter((array) $this->input('additional_hostnames', []), 'is_string'));

        $wanted = DomainHostnames::served(
            (string) $this->input('fqdn', ''),
            in_array($this->input('mode'), [DomainMode::WildcardSubdomain->value, DomainMode::WildcardCatchall->value], true),
            $this->boolean('enable_www_redirect'),
            $aliases,
            $this->input('mail_hosting') === MailHosting::Local->value,
        );

        $aliases = array_map(fn (string $alias): string => strtolower(trim($alias)), $aliases);

        foreach (DomainHostnames::objections($wanted, $this->user()) as $host => $message) {
            $validator->errors()->add(in_array($host, $aliases, true) ? 'additional_hostnames' : 'fqdn', $message);
        }
    }

    private function isSubdomainMode(): bool
    {
        return in_array($this->input('mode'), [
            DomainMode::Subdomain->value,
            DomainMode::WildcardSubdomain->value,
        ], true);
    }

    /**
     * FTP is only required for Apache parent domains, not subdomains.
     */
    private function isApacheParentDomain(): bool
    {
        return $this->input('type') === 'apache_reverse_proxy'
            && ! $this->filled('parent_domain_id');
    }

    /**
     * Apex hostname whose jail a custom root_path must live inside. Mirrors
     * Domain::getApexDomain()/getBasePath() so the jail matches the directory
     * the panel actually provisions: a subdomain inherits the parent's FQDN,
     * any other mode jails to its own FQDN.
     */
    private function resolveRootPathApex(): ?string
    {
        $parentId = $this->input('parent_domain_id');
        if ($parentId) {
            $parentFqdn = Domain::query()->whereKey($parentId)->value('fqdn');
            if (is_string($parentFqdn) && $parentFqdn !== '') {
                return $parentFqdn;
            }
        }

        $fqdn = trim((string) $this->input('fqdn', ''));

        return $fqdn === '' ? null : $fqdn;
    }

    /**
     * Hostings the user is allowed to assign right now. Disabled is always
     * allowed. Local/Zimbra require their feature flag. Remote needs no
     * provider, so always allowed.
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

    private function shouldRequireDnsTargetIp(): bool
    {
        $isSubdomain = $this->filled('parent_domain_id');

        if ($isSubdomain) {
            return $this->boolean('create_dns_record');
        }

        return (string) $this->input('cloudflare_mode') === 'add';
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'php_version_id.required_if' => __('PHP version is required for Apache + Reverse Proxy domains.'),
            'fqdn.unique' => __('This domain is already registered.'),
            'cloudflare_mode.required_if' => __('Cloudflare status is required for parent domains.'),
            'cloudflare_mode.in' => __('Invalid Cloudflare status selected.'),
            'dns_target_ip.required' => __('Please select an IP address for DNS record creation.'),
            'dns_target_ip.ip' => __('Invalid DNS target IP address.'),
            'ftp_username.required_if' => __('FTP username is required for Apache + Reverse Proxy domains (used as PHP-FPM pool user).'),
            'ftp_password.required_if' => __('FTP password is required for Apache + Reverse Proxy domains.'),
        ];
    }
}
