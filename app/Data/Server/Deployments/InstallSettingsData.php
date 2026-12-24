<?php

namespace App\Data\Server\Deployments;

use App\Models\Deployment;
use App\Models\Server;
use App\Models\SystemActor;
use App\Models\User;
use App\Support\StoredData;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Arr;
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
        /**
         * By field key, for the image's provisioners. The values are null for anybody but the
         * account that filled them in.
         *
         * @var array<string, string|null>
         */
        public array $provisionerFields,
    ) {}

    /**
     * What goes in the deployment's context, with who filled it in. Provisioner fields can hold a
     * license or an API key, which nobody else the server is shared with has any use for. An
     * application token belongs to no account.
     */
    public function toContext(User|SystemActor $actor): array
    {
        return [
            'install' => Crypt::encryptString(StoredData::toJson($this)),
            'install_by' => $actor instanceof User ? $actor->id : null,
        ];
    }

    /** Leaves nothing of what the server's previous owner filled in. */
    public static function forget(Server $server): void
    {
        foreach ($server->deployments()->whereNotNull('context->install')->get() as $deployment) {
            $deployment->update(['context' => Arr::except($deployment->context, ['install', 'install_by']) ?: null]);
        }
    }

    public static function fromDeployment(Deployment $deployment, User $viewer): ?self
    {
        $encrypted = $deployment->context['install'] ?? null;

        if ($encrypted === null) {
            return null;
        }

        try {
            $settings = self::from(json_decode(Crypt::decryptString($encrypted), true));
        } catch (DecryptException) {
            // The panel's key has changed since.
            return null;
        }

        if ($viewer->id !== ($deployment->context['install_by'] ?? null)) {
            $settings->provisionerFields = array_fill_keys(array_keys($settings->provisionerFields), null);
        }

        return $settings;
    }
}
