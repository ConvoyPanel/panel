<?php

namespace App\Services\Servers;

use App\Data\Server\ServerSecuritySettingsData;
use App\Exceptions\Http\Server\Proxmox\GuestAgentUnavailableException;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Server;
use App\Rules\WindowsPassword;
use App\Services\Proxmox\Server\ProxmoxCloudinitClient;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use App\Services\Proxmox\Server\ProxmoxGuestAgentClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

use function array_diff;
use function array_filter;
use function array_map;
use function array_values;
use function is_string;
use function preg_split;
use function str_contains;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;

class ServerAuthService
{
    /** Attempts at the guest agent before falling back to the next boot. */
    private const AGENT_ATTEMPTS = 2;

    public function __construct(
        private ProxmoxConfigClient $configClient,
        private ProxmoxCloudinitClient $cloudinitClient,
        private ProxmoxGuestAgentClient $guestAgentClient,
        private ServerOsResolver $osResolver,
        private GuestAuthorizedKeysService $guestKeys,
    ) {}

    /**
     * Change the password of a server that is already built.
     *
     * Cloud-init stays the source of truth, so a guest that is off still gets the password at
     * its next boot. A running Windows guest also gets it right away, because there cloud-init
     * is slow: cloudbase-init starts minutes after the sign-in screen appears, so a password
     * saved only for the next boot looks like it didn't work.
     *
     * @return bool whether the guest already has the new password
     *
     * @throws ValidationException when Windows refuses the password
     * @throws RequestException
     * @throws ConnectionException
     */
    public function setPassword(Server $server, string $password): bool
    {
        if (! $this->osResolver->isWindows($server)) {
            $this->storePassword($server, $password);

            return false;
        }

        // Live first: if Windows refuses the password, nothing has been stored that it would
        // refuse again at the next boot.
        $isApplied = $this->setWindowsPasswordLive($server, $password);

        $this->storePassword($server, $password);
        $this->regenerateCloudinitDrive($server);

        return $isApplied;
    }

    /**
     * Store the password for cloud-init to apply at the guest's next boot, and nothing else. For
     * a build, where the VM is off until its first start.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function storePassword(Server $server, string $password): void
    {
        $this->configClient->setServer($server)->update(['cipassword' => $password]);
    }

    /**
     * The keys cloud-init gives the guest, and the account it gives them and the password to.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getSettings(Server $server): ServerSecuritySettingsData
    {
        $cloudinit = $this->configClient->setServer($server)->getConfig()->cloudinit;

        return new ServerSecuritySettingsData(
            sshKeys: self::splitKeys($cloudinit->sshKeys),
            // Without a user set, cloud-init uses the default one of the image's distribution,
            // which only the guest knows. cloudbase-init always sets Administrator.
            username: $this->osResolver->isWindows($server) ? WindowsPassword::ACCOUNT : $cloudinit->username,
        );
    }

    /**
     * @return list<string>
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getSSHKeys(Server $server): array
    {
        return self::splitKeys($this->configClient->setServer($server)->getConfig()->cloudinit->sshKeys);
    }

    /**
     * Store the keys for cloud-init to give the guest at its next boot, and nothing else.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function setSSHKeys(Server $server, ?string $keys): void
    {
        if (! empty($keys)) {
            $this->configClient->setServer($server)->update(['sshkeys' => rawurlencode($keys)]);
        } else {
            $this->configClient->setServer($server)->update(['delete' => 'sshkeys']);
        }
    }

    /**
     * Change the keys of a server that is already built.
     *
     * Cloud-init only ever adds keys, so a key taken off the list would keep working. The ones
     * that were removed are taken out of the guest through its agent.
     *
     * @return ?bool whether the removed keys are gone from the guest, or null when none was removed
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function changeSSHKeys(Server $server, ?string $keys): ?bool
    {
        $kept = array_map(self::keyMaterial(...), self::splitKeys($keys));
        $removed = array_values(array_diff(
            array_map(self::keyMaterial(...), $this->getSSHKeys($server)),
            $kept,
        ));

        $this->setSSHKeys($server, $keys);

        return $removed === [] ? null : $this->guestKeys->remove($server, $removed);
    }

    /** @return list<string> */
    private static function splitKeys(?string $keys): array
    {
        return array_values(array_filter(
            array_map(trim(...), preg_split('/\R/', (string) $keys) ?: []),
            fn (string $key) => $key !== '',
        ));
    }

    /** The base64 part of a key line: the same key can come back with another comment. */
    private static function keyMaterial(string $line): string
    {
        return preg_split('/\s+/', $line)[1] ?? $line;
    }

    /**
     * Set the Administrator password through the QEMU guest agent.
     *
     * A guest that can't take it now (off, agent not running, agent timing out) is not an
     * error: the password still reaches it through cloud-init. Only a guest that answers and
     * refuses the password is, since cloudbase-init would be refused the same way.
     *
     * @throws ValidationException
     */
    private function setWindowsPasswordLive(Server $server, string $password): bool
    {
        $agent = $this->guestAgentClient->setServer($server);

        for ($attempt = 1; ; $attempt++) {
            try {
                $agent->setUserPassword(WindowsPassword::ACCOUNT, $password);

                return true;
            } catch (GuestAgentUnavailableException) {
                return false;
            } catch (RequestException $e) {
                $message = self::proxmoxMessage($e);

                // `Agent error:` is the guest's own answer, e.g. "failed to set password: The
                // password does not meet the password policy requirements."
                if (str_starts_with($message, 'Agent error:')) {
                    throw ValidationException::withMessages([
                        'password' => __('Windows refused this password: :reason', [
                            'reason' => trim(substr($message, strlen('Agent error:'))),
                        ]),
                    ]);
                }

                // PVE gives up on an agent after 5 seconds. A busy guest can take longer than
                // that, and setting the same password twice is harmless.
                $isTimeout = str_contains($message, 'got timeout');

                if (! $isTimeout || $attempt >= self::AGENT_ATTEMPTS) {
                    Log::info('Could not set a Windows password through the guest agent; it applies at the next boot.', [
                        'server_id' => $server->id,
                        'message' => $message,
                    ]);

                    return false;
                }
            } catch (ConnectionException $e) {
                if ($attempt >= self::AGENT_ATTEMPTS) {
                    Log::info('Could not reach Proxmox to set a Windows password through the guest agent.', [
                        'server_id' => $server->id,
                        'message' => $e->getMessage(),
                    ]);

                    return false;
                }
            }
        }
    }

    /**
     * Put the new password on the cloud-init drive now rather than at the next start.
     *
     * Without this, a guest booted shortly before the change still holds the old drive, and its
     * cloudbase-init, which starts minutes after boot, would set the old password over the one
     * the agent just set. A failure here only delays the password to the next start, when PVE
     * rebuilds the drive anyway.
     */
    private function regenerateCloudinitDrive(Server $server): void
    {
        try {
            $this->cloudinitClient->setServer($server)->regenerate();
        } catch (RequestException|ConnectionException $e) {
            Log::warning('Could not rebuild the cloud-init drive after a password change; it is rebuilt at the next start.', [
                'server_id' => $server->id,
                'message' => $e instanceof RequestException ? self::proxmoxMessage($e) : $e->getMessage(),
            ]);
        }
    }

    private static function proxmoxMessage(RequestException $e): string
    {
        $message = $e->response->json('message');

        return trim(is_string($message) ? $message : $e->getMessage());
    }
}
