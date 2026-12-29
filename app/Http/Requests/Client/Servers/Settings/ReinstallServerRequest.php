<?php

namespace App\Http\Requests\Client\Servers\Settings;

use App\Auth\IdentityConfirmation;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Http\Server\ServerUnavailableException;
use App\Http\Requests\BaseApiRequest;
use App\Models\ImageDefinition;
use App\Models\Server;
use App\Rules\ImageFitsStorage;
use App\Rules\ImageIsAvailable;
use App\Rules\Password;
use App\Rules\ProvisionersCanRunOn;
use App\Rules\SshPublicKey;
use App\Rules\WindowsPassword;
use App\Services\Images\OsProfiles;
use App\Support\Provisioners\ProvisionerFieldRules;
use Illuminate\Validation\Validator;

class ReinstallServerRequest extends BaseApiRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $server = $this->parameter('server', Server::class);

        if (! $this->user()->can('reinstall', $server)) {
            return false;
        }

        // This route is exempt from AuthenticateServerAccess (a server awaiting OS selection
        // has to reach it), so the suspension check has to happen here or not at all.
        if ($server->isSuspended()) {
            throw new ServerUnavailableException($server);
        }

        // Rebuilding a live server destroys its disk, so it gets the same identity gate as
        // the other irreversible acts (setting a guest's password, minting a token) rather than
        // trusting a live cookie alone. The gate is on the rebuild branch only: a server that
        // waits for its operating system, or whose install failed, has nothing to erase, and
        // gating its first install would stop a brand-new account from reaching a usable server
        // at all.
        if ($server->isReady() && ! IdentityConfirmation::satisfiedBy($this)) {
            throw RefusedException::forbidden('identity_confirmation_required', __('Your identity must be confirmed to rebuild a server.'));
        }

        // Whether anything else keeps it from being installed is for RebuildServerAction to say.
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'image_uuid' => [
                'required',
                'uuid',
                'exists:image_definitions,uuid',
                new ImageIsAvailable,
                new ImageFitsStorage,
                new ProvisionersCanRunOn,
            ],
            // Left out, the server gets the newest build. Picking an older
            // one is an advanced option on the rebuild form.
            'image_version_uuid' => ['sometimes', 'nullable', 'uuid'],
            // It takes a password or SSH keys to get in. The server can have keys to keep, which the
            // controller knows, but those were for signing in to Linux.
            'account_password' => [
                'nullable', ...Password::rules(),
                ...($this->installsWindows() ? ['required_without:ssh_keys', new WindowsPassword] : []),
            ],
            'should_start_on_completion' => 'present|boolean',
            ...ProvisionerFieldRules::for($this->imageDefinition()),
            'ssh_keys' => ['sometimes', 'nullable', 'array', 'max:50'],
            'ssh_keys.*' => ['required', 'string', 'max:16384', new SshPublicKey],
        ];
    }

    public function attributes(): array
    {
        return ProvisionerFieldRules::attributes($this->imageDefinition());
    }

    public function messages(): array
    {
        return [
            // Deleted while the form was open.
            'image_uuid.exists' => __("This image isn't available any more. Choose another."),
            'provisioner_fields.*.regex' => __('The :attribute field cannot contain line breaks.'),
        ];
    }

    private ?ImageDefinition $image = null;

    private function installsWindows(): bool
    {
        $ostype = $this->imageDefinition()?->ostype;

        return is_string($ostype) && OsProfiles::isWindows($ostype);
    }

    private function imageDefinition(): ?ImageDefinition
    {
        $uuid = $this->input('image_uuid');

        if (! is_string($uuid) || blank($uuid)) {
            return null;
        }

        return $this->image ??= ImageDefinition::with('provisioners')->where('uuid', $uuid)->first();
    }

    /**
     * Prepare the data for validation.
     */
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $this->validateFirst([
            'image_uuid' => 'nullable|uuid',
            'image_version_uuid' => 'nullable|uuid',
        ]);

        $server = $this->parameter('server', Server::class);

        $this->merge([
            'node_id' => $server->node_id,
            'limits' => [
                'disk' => $server->disk,
            ],
        ]);
    }

    /**
     * Get the validation hooks for the request.
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $image = ImageDefinition::where('uuid', '=', $this->image_uuid)->first();

                // The group carries the same flag, and hiding a group has to
                // hide what is inside it -- otherwise an admin-only OS is one
                // guessed uuid away from anyone.
                if ($image && ($image->is_admin_only || $image->group->is_admin_only) && ! $this->user()->isAdmin()) {
                    $validator->errors()->add('image_uuid', __('You are not authorized to use this image.'));
                }

                if ($image && $this->filled('image_version_uuid') && ! $image->offeredVersion($this->input('image_version_uuid'))) {
                    $validator->errors()->add('image_version_uuid', __('This build isn’t available. Choose another.'));
                }
            },
        ];
    }
}
