<?php

namespace App\Http\Requests\Admin\Servers\Disks;

use App\Enums\Node\Storage\StorageContentType;
use App\Http\Requests\BaseApiRequest;
use App\Models\Server;
use App\Models\ServerDisk;
use App\Models\Storage;
use App\Rules\StorageAllows;
use App\Services\Nodes\StorageCapacityService;
use Illuminate\Validation\Validator;

class MoveServerDiskRequest extends BaseApiRequest
{
    public function rules(): array
    {
        return [
            'storage_id' => [
                'required',
                'integer',
                'exists:storages,id',
                new StorageAllows(StorageContentType::KVM),
            ],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $server = $this->parameter('server', Server::class);
                $disk = $this->parameter('disk', ServerDisk::class);
                $storage = Storage::findOrFail($this->integer('storage_id'));

                $error = match (true) {
                    $disk->isMoving() => 'This disk is already being moved.',
                    $server->lifecycle->isBusy() => 'Wait for the operation in progress to finish before moving a disk.',
                    $storage->id === $disk->storage_id => 'The disk is already on this storage.',
                    ! $server->node->storages()->whereKey($storage->id)->exists() => "{$storage->name} isn't on this server's node.",
                    default => app(StorageCapacityService::class)->rejects($server->node, $storage, (int) $disk->size),
                };

                if ($error !== null) {
                    $validator->errors()->add('storage_id', $error);
                }
            },
        ];
    }
}
