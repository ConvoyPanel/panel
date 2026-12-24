<?php

namespace App\Http\Requests\Client\Servers\Settings;

use App\Auth\IdentityConfirmation;
use App\Enums\Server\AuthenticationType;
use App\Exceptions\Http\RefusedException;
use App\Http\Requests\BaseApiRequest;
use App\Models\Server;
use App\Rules\Password;
use App\Rules\SshPublicKey;
use App\Rules\USKeyboardCharacters;
use App\Rules\WindowsPassword;
use App\Services\Servers\ServerOsResolver;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Validator;

class UpdateAuthSettingsRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        // The guest's password is a standing credential for the guest: once applied, it
        // outlives this session, this panel account's password, and
        // any revoked access to the server. So it gets the same identity gate as the
        // account credentials that outlive their session (API tokens, SSH keys) rather
        // than trusting a live cookie alone. The gate is on the password branch only —
        // rewriting the authorized key set stays a plain permission check, as before.
        if ($this->input('type') === AuthenticationType::PASSWORD->value
            && ! IdentityConfirmation::satisfiedBy($this)) {
            throw RefusedException::forbidden('identity_confirmation_required', __('Your identity must be confirmed to set a password.'));
        }

        return $this->user()->can('updateAuthSettings', $this->parameter('server', Server::class));
    }

    public function rules(): array
    {
        return [
            'type' => [new Enum(AuthenticationType::class), 'required'],
            'ssh_keys' => ['nullable', 'string', 'max:65536', 'exclude_unless:type,ssh_keys'],
            'password' => [
                'string', 'min:8', 'max:191', new Password, new USKeyboardCharacters,
                ...($this->setsWindowsPassword() ? [new WindowsPassword] : []),
                'exclude_unless:type,password',
            ],
        ];
    }

    /** Asked only for a password change: for an imageless guest it costs a call to Proxmox. */
    private function setsWindowsPassword(): bool
    {
        return $this->input('type') === AuthenticationType::PASSWORD->value
            && app(ServerOsResolver::class)->isWindows($this->parameter('server', Server::class));
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $sshKeys = $this->input('ssh_keys');

                if ($this->input('type') !== AuthenticationType::KEY->value || ! is_string($sshKeys)) {
                    return;
                }

                // One newline-separated string, as cloud-init stores it, so each line is a key.
                $lines = array_values(array_filter(
                    preg_split('/\R/', $sshKeys) ?: [],
                    fn (string $line) => trim($line) !== '',
                ));

                foreach ($lines as $index => $line) {
                    $isPrivateKey = str_contains($line, 'PRIVATE KEY-----');

                    (new SshPublicKey)->validate(
                        'ssh_keys',
                        $line,
                        fn () => $validator->errors()->add('ssh_keys', $isPrivateKey
                            ? __('That is a private key. Use the contents of the .pub file instead.')
                            : __('Key :number isn\'t a valid SSH public key.', ['number' => $index + 1])),
                    );

                    if ($validator->errors()->has('ssh_keys')) {
                        return;
                    }
                }
            },
        ];
    }
}
