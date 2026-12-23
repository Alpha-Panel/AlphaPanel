<?php

namespace App\Http\Requests;

use App\Models\DockerProject;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDockerProjectDomainBindingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('panel.docker-services.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'docker_project_id' => [
                'required',
                'integer',
                Rule::exists(DockerProject::class, 'id')->where(fn ($query) => $this->user()->isAdmin() ? $query : $query->where('created_by', $this->user()->id)),
            ],
            'service_name' => ['required', 'string', 'max:128', 'regex:/\A[a-z0-9][a-z0-9_\-]*\z/'],
            'container_port' => ['required', 'integer', 'min:1', 'max:65535'],
            // Written unquoted into the domain's Caddyfile, so only plain path characters.
            'path_prefix' => ['nullable', 'string', 'max:255', 'regex:/\A\/[a-zA-Z0-9\-_.~\/]*\z/'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'path_prefix.regex' => __('Path prefix must start with / and contain only letters, numbers, dots, tildes, hyphens, underscores, and forward slashes.'),
            'service_name.regex' => __('Service name must be lowercase letters, numbers, hyphens, or underscores.'),
        ];
    }
}
