<?php

namespace App\Services\Servers;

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

use function is_string;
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

    public function getSSHKeys(Server $server): array
    {
        $raw = collect($this->configClient->setServer($server)->getConfig())->where('key', '=', 'sshkeys')->first()['value'] ?? '';

        return array_values(array_filter(
            explode("\n", rawurldecode($raw)),
            fn (string $key) => trim($key) !== '',
        ));
    }

    public function setSSHKeys(Server $server, ?string $keys): void
    {
        if (! empty($keys)) {
            $this->configClient->setServer($server)->update(['sshkeys' => rawurlencode($keys)]);
        } else {
            $this->configClient->setServer($server)->update(['delete' => 'sshkeys']);
        }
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
