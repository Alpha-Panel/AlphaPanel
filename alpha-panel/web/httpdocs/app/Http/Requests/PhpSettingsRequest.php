<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PhpSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The same value written another way is not turned away: constants in
     * lower case, -1 for "everything", and function names separated by spaces,
     * line breaks or a trailing comma all arrive in the one form the rules take.
     */
    protected function prepareForValidation(): void
    {
        $normalised = [];

        $errorReporting = $this->input('error_reporting');
        if (is_string($errorReporting) || is_int($errorReporting)) {
            $errorReporting = strtoupper(trim((string) preg_replace('/\s+/', ' ', (string) $errorReporting)));
            $normalised['error_reporting'] = $errorReporting === '-1' ? 'E_ALL' : $errorReporting;
        }

        $disableFunctions = $this->input('disable_functions');
        if (is_string($disableFunctions)) {
            $names = preg_split('/[\s,]+/', $disableFunctions, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $normalised['disable_functions'] = $names === [] ? null : implode(',', array_values(array_unique($names)));
        }

        $this->merge($normalised);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'php_version_id' => ['required', 'exists:php_versions,id'],
            'display_errors' => ['required', 'in:On,Off'],
            // Both end up as one line of the PHP-FPM pool file: constants/operators
            // and plain function names only, never a line break or a "=".
            'error_reporting' => ['required', 'string', 'max:100', 'regex:/\A[A-Z0-9_~&|^() ]+\z/'],
            'memory_limit' => ['required', 'in:32M,64M,128M,256M,512M,1G,2G,4G'],
            'post_max_size' => ['required', 'in:8M,16M,32M,64M,128M,256M,512M,1G,2G,4G'],
            'upload_max_filesize' => ['required', 'in:8M,16M,32M,64M,128M,256M,512M,1G,2G,4G'],
            'max_execution_time' => ['required', 'integer', 'min:0', 'max:86400'],
            'max_input_time' => ['required', 'integer', 'min:0', 'max:86400'],
            'max_input_vars' => ['required', 'integer', 'min:100', 'max:100000'],
            'session_gc_maxlifetime' => ['required', 'integer', 'min:0', 'max:604800'],
            'session_cookie_lifetime' => ['required', 'integer', 'min:0', 'max:604800'],
            'opcache_enable' => ['required', 'in:On,Off'],
            'date_timezone' => ['required', 'timezone'],
            'allow_url_fopen' => ['required', 'in:On,Off'],
            'disable_functions' => ['nullable', 'string', 'max:1000', 'regex:/\A[A-Za-z_][A-Za-z0-9_]*(?:\s*,\s*[A-Za-z_][A-Za-z0-9_]*)*\z/'],
        ];
    }
}
