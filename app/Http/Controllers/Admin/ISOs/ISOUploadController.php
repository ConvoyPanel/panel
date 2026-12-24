<?php

namespace App\Http\Controllers\Admin\ISOs;

use App\Enums\Audit\AuditEvent;
use App\Http\Controllers\Admin\Images\ImageUploadController;
use App\Models\ImageUpload;
use App\Models\User;
use App\Services\Images\ChunkedUploadService;

/**
 * Takes an ISO the operator has nowhere else to host, a chunk at a time like a disk image: most
 * install ISOs are larger than one request may be.
 */
class ISOUploadController extends ImageUploadController
{
    protected function begin(string $fileName, int $size, ?string $sha256, ?User $user): ImageUpload
    {
        return $this->uploads->beginIso($fileName, $size, $sha256, $user);
    }

    protected function accepts(ImageUpload $upload): bool
    {
        return $upload->format === ChunkedUploadService::ISO;
    }

    protected function auditEvent(): AuditEvent
    {
        return AuditEvent::ADMIN_ISO_UPLOADED;
    }

    protected function describe(array $described, string $fileName): array
    {
        return [
            'path' => $described['path'],
            'sha256' => $described['sha256'],
            'size' => $described['size'],
            // What it will be called on a node, so the name in Proxmox stays recognizable.
            'file_name' => $fileName,
        ];
    }
}
