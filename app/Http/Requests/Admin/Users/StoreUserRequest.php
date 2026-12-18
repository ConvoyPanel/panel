<?php

namespace App\Http\Requests\Admin\Users;

use App\Http\Requests\Concerns\LowercasesEmail;
use App\Models\User;
use App\Rules\NoBidiControls;
use App\Rules\PasswordPolicy;
use Illuminate\Foundation\Http\FormRequest;

class StoreUserRequest extends FormRequest
{
    use LowercasesEmail;
    use ResolvesAdminRole;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->lowercaseEmail();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = User::getRules();

        return [
            'name' => [...$rules['name'], new NoBidiControls],
            'email' => $rules['email'],
            'external_id' => $rules['external_id'],
            // Optional now: omitting it invites the account instead, which is the flow that
            // exists so nobody has to pick — or email — a password on someone else's behalf.
            'password' => ['nullable', ...PasswordPolicy::rules()],
            'type' => $rules['type'],
            'admin_role_id' => $rules['admin_role_id'],
            // Still accepted, and still meaning the Superadmin role: the Application API has
            // taken this field since before roles existed. See ResolvesAdminRole.
            'is_root_admin' => $rules['is_root_admin'],
        ];
    }
}
