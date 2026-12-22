<?php

namespace App\Http\Requests\Client\Account;

use App\Rules\NoBidiControls;
use App\Rules\SshPublicKey;
use Illuminate\Foundation\Http\FormRequest;

class StoreSSHKeyRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:40', new NoBidiControls],
            'public_key' => ['required', 'string', 'max:16384', new SshPublicKey],
        ];
    }
}
