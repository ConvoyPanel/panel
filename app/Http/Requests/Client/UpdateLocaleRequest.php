<?php

namespace App\Http\Requests\Client;

use App\Support\Locales;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateLocaleRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // Null goes back to following the browser and the panel default.
            'locale' => ['present', 'nullable', 'string', Rule::in(Locales::selectable())],
        ];
    }
}
