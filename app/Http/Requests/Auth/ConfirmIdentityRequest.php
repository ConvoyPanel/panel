<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class ConfirmIdentityRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'passkey' => ['nullable', 'json', 'bail', function ($attribute, $value, $fail): void {
                if ($this->has('password')) {
                    $fail(__('Only one of passkey or password can be provided.'));
                }
            }],
            'password' => ['nullable', 'string', 'bail', function ($attribute, $value, $fail): void {
                if ($this->has('passkey')) {
                    $fail(__('Only one of passkey or password can be provided.'));
                }
            }],
        ];
    }
}
