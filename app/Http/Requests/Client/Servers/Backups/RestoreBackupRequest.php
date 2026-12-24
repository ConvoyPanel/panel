<?php

namespace App\Http\Requests\Client\Servers\Backups;

use App\Enums\Admin\AdminPermission;
use App\Enums\Server\PowerCommand;
use App\Http\Requests\BaseApiRequest;
use App\Models\Server;

class RestoreBackupRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        $server = $this->parameter('server', Server::class);

        return $this->user()->can('restoreBackup', $server)
            && (! $this->boolean('shut_down') || $this->user()->can('sendPowerCommand', [$server, PowerCommand::SHUTDOWN]));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // From an administrator: the VM in the backup is or was the server's. Ignored from
            // anybody else, who is refused either way.
            'confirm_guest' => ['sometimes', 'boolean'],
            // Shut a running server down first, and start it again afterwards.
            'shut_down' => ['sometimes', 'boolean'],
        ];
    }

    public function canConfirmGuest(): bool
    {
        return (bool) $this->actor()?->hasAdminPermission(AdminPermission::SERVERS_MANAGE);
    }
}
