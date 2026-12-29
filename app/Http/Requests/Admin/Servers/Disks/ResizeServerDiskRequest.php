<?php

namespace App\Http\Requests\Admin\Servers\Disks;

use App\Http\Requests\BaseApiRequest;
use App\Models\Server;
use App\Models\ServerDisk;
use App\Rules\WholeGibibytes;
use App\Services\Nodes\StorageCapacityService;
use Closure;

class ResizeServerDiskRequest extends BaseApiRequest
{
    public function rules(): array
    {
        /** @var Server $server */
        $server = $this->parameter('server', Server::class);
        /** @var ServerDisk $disk */
        $disk = $this->parameter('disk', ServerDisk::class);

        return [
            // Bytes, in whole GiB.
            'size' => [
                'bail',
                'required',
                new WholeGibibytes,
                'integer',
                // Only the *growth* consumes new space; live free already
                // reflects the disk's current allocation. Shrink is handled by
                // the service (CannotShrinkDiskException). Fails open offline.
                function (string $attribute, mixed $value, Closure $fail) use ($server, $disk): void {
                    if ($disk->isMoving()) {
                        $fail(__('Wait for the disk to finish moving before resizing it.'));

                        return;
                    }

                    $delta = (int) $value - (int) $disk->size;
                    if ($delta <= 0) {
                        return;
                    }

                    $error = app(StorageCapacityService::class)->rejects($server->node, $disk->storage, $delta);
                    if ($error !== null) {
                        $fail($error);
                    }
                },
            ],
        ];
    }
}
