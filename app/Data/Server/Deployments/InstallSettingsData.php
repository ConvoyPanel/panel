<?php

namespace App\Data\Server\Deployments;

use App\Models\Deployment;
use App\Support\StoredData;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Spatie\LaravelData\Data;

/**
 * What was filled in on the form that started an install, so that a failed one can be tried again
 * without typing it all a second time. Kept on the deployment until the install succeeds. The
 * password isn't part of it.
 */
class InstallSettingsData extends Data
{
    public function __construct(
        /** An older build that was picked. Null for the newest. */
        public ?string $imageVersionUuid,
        /** @var list<string> Public keys. */
        public array $sshKeys,
        /** @var array<string, string|null> By field key, for the image's provisioners. */
        public array $provisionerFields,
    ) {}

    /** What goes in the deployment's context. Provisioner fields can hold a license or an API key. */
    public function toContext(): array
    {
        return ['install' => Crypt::encryptString(StoredData::toJson($this))];
    }

    public static function fromDeployment(Deployment $deployment): ?self
    {
        $encrypted = $deployment->context['install'] ?? null;

        if ($encrypted === null) {
            return null;
        }

        try {
            return self::from(json_decode(Crypt::decryptString($encrypted), true));
        } catch (DecryptException) {
            // The panel's key has changed since.
            return null;
        }
    }
}
