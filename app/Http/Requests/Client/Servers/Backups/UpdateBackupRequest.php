<?php

namespace App\Http\Requests\Client\Servers\Backups;

use App\Http\Requests\BaseApiRequest;
use App\Models\Server;

class UpdateBackupRequest extends BaseApiRequest
{
    /** A lock only stops a backup from being deleted, so it goes with being able to. */
    public function authorize(): bool
    {
        return $this->user()->can('deleteBackup', $this->parameter('server', Server::class));
    }

    public function rules(): array
    {
        return [
            'is_locked' => ['required', 'boolean'],
        ];
    }
}
