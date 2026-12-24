<?php

namespace App\Http\Requests\Client\Servers\Backups;

use App\Enums\Admin\AdminPermission;
use App\Http\Requests\BaseApiRequest;
use App\Models\Server;

class RestoreBackupRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        $server = $this->parameter('server', Server::class);

        return $this->user()->can('restoreBackup', $server);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // From an administrator: the VM in the backup is or was the server's. Ignored from
            // anybody else, who is refused either way.
            'confirm_guest' => ['sometimes', 'boolean'],
        ];
    }

    public function canConfirmGuest(): bool
    {
        return (bool) $this->actor()?->hasAdminPermission(AdminPermission::SERVERS_MANAGE);
    }
}
