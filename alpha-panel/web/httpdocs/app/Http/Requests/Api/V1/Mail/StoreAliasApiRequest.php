<?php

namespace App\Http\Requests\Api\V1\Mail;

use Illuminate\Foundation\Http\FormRequest;

class StoreAliasApiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'from_local_part' => ['required', 'string', 'max:64', 'regex:/\A[A-Za-z0-9._%+\-]+\z/'],
            'to_address' => ['required', 'email:rfc'],
        ];
    }
}
