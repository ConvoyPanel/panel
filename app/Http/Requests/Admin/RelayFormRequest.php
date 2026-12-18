<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\BaseApiRequest;
use App\Models\Relay;
use App\Rules\NoBidiControls;

class RelayFormRequest extends BaseApiRequest
{
    public function rules(): array
    {
        $relay = $this->route('relay');

        // The bundled relay's addresses follow the panel's own, so only its
        // name is the operator's to edit.
        if ($relay instanceof Relay && $relay->bundled) {
            return ['name' => ['required', 'string', 'max:191', new NoBidiControls]];
        }

        return [
            'name' => ['required', 'string', 'max:191', new NoBidiControls],
            'public_url' => ['required', 'url:http,https', 'max:2048'],
            'panel_url_override' => ['nullable', 'url:http,https', 'max:2048'],
        ];
    }
}
