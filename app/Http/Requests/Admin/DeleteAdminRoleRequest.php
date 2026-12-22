<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\BaseApiRequest;

class DeleteAdminRoleRequest extends BaseApiRequest
{
    use AuthorsAdminRoles;

    public function authorize(): bool
    {
        $this->ensureCanAuthorRoles();

        return true;
    }

    public function rules(): array
    {
        return [];
    }
}
