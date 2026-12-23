<?php

namespace App\Http\Requests;

use App\Models\DomainDjangoApp;
use App\Rules\SupervisorEnvValue;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateDjangoAppRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        // Relative path inside the domain's vhost directory, no traversal, no shell/Caddy metacharacters.
        $relPath = ['string', 'max:150', 'regex:/\A(?!\/)(?!.*(^|\/)\.\.(\/|$))[A-Za-z0-9._\-\/]+\z/'];
        $urlPrefix = ['string', 'max:100', 'regex:/\A\/[A-Za-z0-9._\-\/]*\/\z/'];

        return [
            'enabled' => ['required', 'boolean'],
            'server_type' => ['required', Rule::in([DomainDjangoApp::SERVER_WSGI, DomainDjangoApp::SERVER_ASGI])],
            'app_module' => ['required', 'string', 'max:150', 'regex:/\A[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)*:[A-Za-z_][A-Za-z0-9_]*\z/'],
            'workers' => ['required', 'integer', 'min:1', 'max:16'],
            'timeout' => ['required', 'integer', 'min:5', 'max:600'],
            'project_dir' => ['required', ...$relPath],
            'venv_dir' => ['required', ...$relPath],
            'static_url' => ['required', ...$urlPrefix],
            'static_dir' => ['nullable', ...$relPath],
            'media_url' => ['required', ...$urlPrefix],
            'media_dir' => ['nullable', ...$relPath],
            'python_version' => ['required', 'string', Rule::in(DomainDjangoApp::pythonVersions())],
            'package_manager' => ['required', Rule::in([DomainDjangoApp::PM_AUTO, DomainDjangoApp::PM_PIP, DomainDjangoApp::PM_UV])],
            'settings_module' => ['nullable', 'string', 'max:150', 'regex:/\A[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)*\z/'],
            'allow_migrate' => ['required', 'boolean'],
            'max_requests' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'health_path' => ['nullable', 'string', 'max:150', 'regex:/\A\/[A-Za-z0-9._\-\/]*\z/'],
            // List of {key, value} pairs; stored as a NAME => value map.
            'env' => ['nullable', 'array', 'max:100'],
            'env.*.key' => [
                'required', 'string', 'regex:/\A[A-Z_][A-Z0-9_]{0,63}\z/',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (is_string($value) && DomainDjangoApp::isForbiddenEnvName($value)) {
                        $fail(__('The environment variable :name is not allowed.', ['name' => $value]));
                    }
                },
            ],
            'env.*.value' => ['nullable', 'string', 'max:4096', new SupervisorEnvValue],
        ];
    }

    /** Turn the submitted pair list into the stored map (last duplicate wins). */
    public function validatedForStorage(): array
    {
        $data = $this->validated();

        $map = [];
        foreach ($data['env'] ?? [] as $pair) {
            $map[$pair['key']] = (string) ($pair['value'] ?? '');
        }
        $data['env'] = $map;

        return $data;
    }
}
