<?php

namespace App\Http\Requests\Client\Servers;

use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Http\Server\ServerUnavailableException;
use App\Http\Requests\BaseApiRequest;
use App\Models\Server;

class RetryInstallationRequest extends BaseApiRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $server = $this->parameter('server', Server::class);

        // Exempt from AuthenticateServerAccess (a failed install is by definition not ready),
        // so both the permission and the suspension check happen here or not at all.
        if (! $this->user()->can('reinstall', $server)) {
            return false;
        }

        if ($server->isSuspended() || $server->lifecycle->isBusy()) {
            throw new ServerUnavailableException($server);
        }

        if ($server->lifecycle !== ServerLifecycle::INSTALL_FAILED) {
            throw RefusedException::conflict('no_failed_installation', __("This server's installation didn't fail, so there's nothing to try again."));
        }

        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [];
    }
}
