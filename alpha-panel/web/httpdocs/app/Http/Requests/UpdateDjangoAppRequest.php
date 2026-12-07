<?php

namespace App\Http\Requests;

use App\Models\DomainDjangoApp;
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
        $relPath = ['string', 'max:150', 'regex:/^(?!\/)(?!.*(^|\/)\.\.(\/|$))[A-Za-z0-9._\-\/]+$/'];
        $urlPrefix = ['string', 'max:100', 'regex:/^\/[A-Za-z0-9._\-\/]*\/$/'];

        return [
            'enabled' => ['required', 'boolean'],
            'server_type' => ['required', Rule::in([DomainDjangoApp::SERVER_WSGI, DomainDjangoApp::SERVER_ASGI])],
            'app_module' => ['required', 'string', 'max:150', 'regex:/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)*:[A-Za-z_][A-Za-z0-9_]*$/'],
            'workers' => ['required', 'integer', 'min:1', 'max:16'],
            'timeout' => ['required', 'integer', 'min:5', 'max:600'],
            'project_dir' => ['required', ...$relPath],
            'venv_dir' => ['required', ...$relPath],
            'static_url' => ['required', ...$urlPrefix],
            'static_dir' => ['nullable', ...$relPath],
            'media_url' => ['required', ...$urlPrefix],
            'media_dir' => ['nullable', ...$relPath],
        ];
    }
}
