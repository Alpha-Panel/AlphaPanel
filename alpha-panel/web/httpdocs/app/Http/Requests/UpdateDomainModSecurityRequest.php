<?php

namespace App\Http\Requests;

use App\Models\Domain;
use App\Rules\AdminOnlyField;
use App\Rules\IpOrCidr;
use App\Rules\SafeModSecurityRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateDomainModSecurityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $domain = $this->route('domain');

        return [
            'modsecurity_enabled' => ['required', 'boolean'],
            'modsecurity_mode' => [
                Rule::excludeIf(fn () => ! $this->boolean('modsecurity_enabled')),
                Rule::requiredIf(fn () => $this->boolean('modsecurity_enabled')),
                'string',
                Rule::in(['active', 'detection_only']),
            ],
            'modsecurity_ip_allowlist' => ['nullable', 'array'],
            'modsecurity_ip_allowlist.*' => ['string', 'max:64', new IpOrCidr],
            'modsecurity_ip_blocklist' => ['nullable', 'array'],
            'modsecurity_ip_blocklist.*' => ['string', 'max:64', new IpOrCidr],
            'modsecurity_disabled_rule_ids' => ['nullable', 'array'],
            'modsecurity_disabled_rule_ids.*' => ['integer', 'min:1'],
            // Hand-written rules are loaded into the WAF that every site shares and
            // are not limited to this domain's requests, so only panel admins write
            // them. Everyone else can send back what is stored; the controller
            // keeps the stored value for them.
            'modsecurity_custom_rules' => [
                'nullable',
                'string',
                'max:20000',
                $this->user()?->isAdmin()
                    ? new SafeModSecurityRules
                    : new AdminOnlyField($this->user(), $domain instanceof Domain ? $domain->modsecurity_custom_rules : null),
            ],
        ];
    }
}
