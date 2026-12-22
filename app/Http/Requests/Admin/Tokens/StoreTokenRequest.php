<?php

namespace App\Http\Requests\Admin\Tokens;

use App\Rules\IpAddressOrCidr;
use App\Rules\NoBidiControls;
use App\Support\Api\TokenAbilities;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTokenRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'between:1,191', new NoBidiControls],
            // Omit for a full-access token; otherwise scope it to specific resource abilities. An
            // empty list is refused: it reads as no access, and used to mean all of it.
            'abilities' => 'sometimes|array|min:1',
            'abilities.*' => ['string', Rule::in(TokenAbilities::all())],
            // Omit, or send null, for a token that never expires.
            'expires_at' => ['bail', 'sometimes', 'nullable', 'string', 'date', 'after:now'],
            'allowed_networks' => ['sometimes', 'array', 'max:100'],
            'allowed_networks.*' => ['required', 'string', 'max:191', new IpAddressOrCidr],
        ];
    }

    /**
     * @return list<string>
     */
    public function abilities(): array
    {
        /** @var array<array-key, string> $abilities */
        $abilities = $this->validated('abilities', ['*']);

        return array_values($abilities);
    }

    public function expiresAt(): ?CarbonImmutable
    {
        $value = $this->validated('expires_at');

        return $value === null ? null : CarbonImmutable::parse($value);
    }

    /** @return list<string> */
    public function allowedNetworks(): array
    {
        /** @var array<int, string> $networks */
        $networks = $this->validated('allowed_networks', []);

        return array_values(array_unique(array_map(trim(...), $networks)));
    }
}
