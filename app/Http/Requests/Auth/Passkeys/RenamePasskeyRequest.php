<?php

namespace App\Http\Requests\Auth\Passkeys;

use App\Models\Passkey;
use App\Rules\NoBidiControls;
use Illuminate\Foundation\Http\FormRequest;

class RenamePasskeyRequest extends FormRequest
{
    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:'.Passkey::NAME_MAX_LENGTH, new NoBidiControls]];
    }
}
