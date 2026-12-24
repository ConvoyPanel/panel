<?php

namespace App\Http\Requests\Admin\Users;

use App\Http\Requests\BaseApiRequest;
use App\Http\Requests\Concerns\LowercasesEmail;
use App\Models\User;
use App\Rules\NoBidiControls;
use App\Rules\PasswordPolicy;

class UpdateUserRequest extends BaseApiRequest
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

    /**
     * An untouched password field posts as an empty string, which is the same intent as omitting
     * it: leave the password alone. Normalizing here keeps that from being reported as a policy
     * failure on a field the admin never filled in.
     */
    protected function prepareForValidation(): void
    {
        if ($this->input('password') === '') {
            $this->merge(['password' => null]);
        }

        $this->lowercaseEmail();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $user = $this->parameter('user', User::class);

        $rules = User::getRulesForUpdate($user);

        return [
            // Either can be left out, which keeps it.
            'name' => ['sometimes', ...$rules['name'], new NoBidiControls],
            'email' => ['sometimes', ...$rules['email']],
            'external_id' => $rules['external_id'],
            'password' => ['nullable', ...PasswordPolicy::rules()],
            'type' => $rules['type'],
            'admin_role_id' => $rules['admin_role_id'],
            // See StoreUserRequest: the old spelling still works.
            'is_root_admin' => $rules['is_root_admin'],
        ];
    }
}
