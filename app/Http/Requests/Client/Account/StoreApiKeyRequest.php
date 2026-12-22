<?php

namespace App\Http\Requests\Client\Account;

use App\Rules\NoBidiControls;
use App\Support\Api\AccountTokenAbilities;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreApiKeyRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'between:1,191', new NoBidiControls],
            // Omit for a full-access token; otherwise scope it to specific resource abilities. An
            // empty list is refused: it reads as no access, and used to mean all of it.
            'abilities' => 'sometimes|array|min:1',
            'abilities.*' => ['string', Rule::in(AccountTokenAbilities::all())],
            // Omit, or send null, for a token that never expires.
            'expires_at' => ['bail', 'sometimes', 'nullable', 'string', 'date', 'after:now'],
        ];
    }

    public function expiresAt(): ?CarbonImmutable
    {
        $value = $this->validated('expires_at');

        return $value === null ? null : CarbonImmutable::parse($value);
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
}
