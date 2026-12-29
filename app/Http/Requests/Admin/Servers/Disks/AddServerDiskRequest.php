<?php

namespace App\Http\Requests\Admin\Servers\Disks;

use App\Enums\Node\Storage\StorageContentType;
use App\Http\Requests\BaseApiRequest;
use App\Models\Server;
use App\Models\Storage;
use App\Rules\StorageAllows;
use App\Rules\StorageBelongsToNode;
use App\Rules\WholeGibibytes;
use App\Services\Nodes\StorageCapacityService;
use Closure;

class AddServerDiskRequest extends BaseApiRequest
{
    public function rules(): array
    {
        /** @var Server $server */
        $server = $this->parameter('server', Server::class);

        return [
            'storage_id' => [
                'required',
                'integer',
                'exists:storages,id',
                new StorageAllows(StorageContentType::KVM),
                new StorageBelongsToNode($server->node_id),
            ],
            // Bytes, in whole GiB.
            'size' => [
                'bail',
                'required',
                new WholeGibibytes,
                'integer',
                // Reject a disk that won't fit the target storage: its free space less the
                // reserve, and its overallocation if it has one. See StorageCapacityService.
                function (string $attribute, mixed $value, Closure $fail) use ($server): void {
                    $storage = Storage::find($this->input('storage_id'));
                    if (! $storage instanceof Storage) {
                        return;
                    }

                    $error = app(StorageCapacityService::class)->rejects($server->node, $storage, (int) $value);
                    if ($error !== null) {
                        $fail($error);
                    }
                },
            ],
        ];
    }
}
