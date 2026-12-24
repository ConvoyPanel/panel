<?php

namespace App\Http\Requests\Client\Servers\Settings;

use App\Enums\Server\PowerCommand;
use App\Models\Server;

class MountMediaRequest extends MediaRequest
{
    public function authorize(): bool
    {
        $server = $this->parameter('server', Server::class);

        // A server that is off is started, so it takes both.
        return parent::authorize() && (! $this->boolean('restart')
            || ($this->user()->can('sendPowerCommand', [$server, PowerCommand::RESTART])
                && $this->user()->can('sendPowerCommand', [$server, PowerCommand::START])));
    }

    public function rules(): array
    {
        return [
            // Restart the server from the ISO, or start it if it's off.
            'restart' => ['sometimes', 'boolean'],
        ];
    }
}
