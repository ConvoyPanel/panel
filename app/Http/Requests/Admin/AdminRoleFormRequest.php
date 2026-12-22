<?php

namespace App\Http\Requests\Admin;

use App\Auth\IdentityConfirmation;
use App\Enums\Admin\AdminPermission;
use App\Http\Requests\BaseApiRequest;
use App\Models\AdminRole;
use App\Models\PersonalAccessToken;
use App\Models\SystemActor;
use App\Policies\UserPolicy;
use App\Rules\NoBidiControls;
use Illuminate\Validation\Validator;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class AdminRoleFormRequest extends BaseApiRequest
{
    /**
     * Only a superadmin edits the catalog of who may do what.
     *
     * `users.manage` is enough to assign an existing role, which is the everyday act. Authoring a
     * role is not: three of the permissions (`tokens.manage`, `settings.manage`,
     * `users.impersonate`) are each a path back to full control, so an operator who could mint a
     * role holding them could promote themselves in one step.
     *
     * A request made with a token also needs one with full access (`*`). A scoped token with
     * `admin-roles:write` could otherwise add permissions to a role whose holders it reaches, and
     * so step past {@see UserPolicy}.
     */
    public function authorize(): bool
    {
        $actor = $this->actor();

        if (! $actor instanceof SystemActor && ! $actor->is_root_admin) {
            throw new AccessDeniedHttpException(__('Only a full administrator can author roles.'));
        }

        $token = $actor->currentAccessToken();

        if ($token instanceof PersonalAccessToken && ! in_array('*', $token->abilities ?? [], true)) {
            throw new AccessDeniedHttpException(__('Only a token with full access can author roles.'));
        }

        // Adding a permission to a role people hold widens all of their access at once, so it
        // gets the same identity gate as assigning a role. Removing one, renaming, or editing a
        // role nobody holds yet stays ungated: the assignment is where that role gets gated.
        if ($this->widensHeldRole() && ! IdentityConfirmation::satisfiedBy($this)) {
            throw new AccessDeniedHttpException(
                __('Your identity must be confirmed to add permissions to a role in use.'),
            );
        }

        return true;
    }

    private function widensHeldRole(): bool
    {
        $role = $this->route('admin_role');

        if (! $role instanceof AdminRole || $role->is_system) {
            return false;
        }

        $requested = array_filter((array) $this->input('permissions', []), 'is_string');

        return array_diff($requested, $role->permissions) !== []
            && $role->users()->exists();
    }

    public function rules(): array
    {
        $role = $this->route('admin_role');

        $rules = $role instanceof AdminRole
            ? AdminRole::getRulesForUpdate($role)
            : AdminRole::getRules();

        return [
            'name' => [...$rules['name'], new NoBidiControls],
            'description' => $rules['description'],
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string', 'in:'.implode(',', AdminPermission::values())],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $role = $this->route('admin_role');

                // A system role's wording is the operator's to change; what it grants is not.
                // Something has to stay recognisable when a custom role goes wrong.
                if ($role instanceof AdminRole
                    && $role->is_system
                    && ! $this->keepsPermissionsOf($role)) {
                    $validator->errors()->add(
                        'permissions',
                        __("A built-in role's permissions cannot be changed. Duplicate it instead."),
                    );
                }
            },
        ];
    }

    /**
     * Whether the request sends back the permissions the API reports for the role, in any order.
     *
     * Compared with {@see AdminRole::grantedPermissions()} rather than the stored column: the
     * superadmin stores an empty list and reports the whole catalog, so the edit dialog always
     * sends back every permission for it.
     */
    private function keepsPermissionsOf(AdminRole $role): bool
    {
        $requested = array_unique(array_filter($this->array('permissions'), 'is_string'));
        $granted = array_map(fn (AdminPermission $p) => $p->value, $role->grantedPermissions());

        sort($requested);
        sort($granted);

        return $requested === $granted;
    }
}
