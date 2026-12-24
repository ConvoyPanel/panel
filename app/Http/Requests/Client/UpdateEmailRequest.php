<?php

namespace App\Http\Requests\Client;

use App\Http\Requests\Concerns\LowercasesEmail;
use App\Services\Users\AccountPolicyResolver;
use App\Services\Users\EmailChangeService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateEmailRequest extends FormRequest
{
    use LowercasesEmail;

    /**
     * {@see UpdateProfileRequest::authorize()} — the same policy, and the switch operators are
     * likeliest to reach for: the email is what an upstream billing system keys the account on.
     */
    public function authorize(): bool
    {
        // Resolved rather than injected: kept in step with its siblings, one of which extends a base class that fixes this signature.
        return app(AccountPolicyResolver::class)->for($this->user())->canChangeEmail;
    }

    protected function prepareForValidation(): void
    {
        $this->lowercaseEmail();
    }

    public function rules(): array
    {
        return [
            'email' => [
                'required',
                'email',
                'between:1,191',
                Rule::unique('users', 'email')->ignore($this->user()->id),
                // Without a mail server nothing else catches a typo, and it counts at once.
                Rule::when(! app(EmailChangeService::class)->needsConfirmation(), 'confirmed'),
            ],
        ];
    }
}
