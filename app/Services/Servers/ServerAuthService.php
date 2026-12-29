<?php

namespace App\Services\Servers;

use App\Data\Server\ServerSecuritySettingsData;
use App\Data\Server\ServerSshKeysChangeData;
use App\Enums\Server\PendingChange;
use App\Exceptions\Http\Server\Proxmox\GuestAgentUnavailableException;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Server;
use App\Rules\WindowsPassword;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use App\Services\Proxmox\Server\ProxmoxGuestAgentClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

use function array_diff;
use function array_filter;
use function array_map;
use function array_values;
use function in_array;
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
        private ProxmoxGuestAgentClient $guestAgentClient,
        private ServerOsResolver $osResolver,
        private GuestAuthorizedKeysService $guestKeys,
        private GuestAccountResolver $accounts,
        private PendingRestartService $pendingRestart,
    ) {}

    /**
     * Change the password of a server that is already built.
     *
     * Cloud-init stays the source of truth, so a guest that is off still gets the password at
     * its next boot. A running one also gets it right away, through its agent. On Windows that
     * matters even after a restart: cloudbase-init starts minutes after the sign-in screen
     * appears, so a password saved only for the next boot looks like it didn't work.
     *
     * @return bool whether the guest already has the new password
     *
     * @throws ValidationException when Windows refuses the password
     * @throws RequestException
     * @throws ConnectionException
     */
    public function setPassword(Server $server, string $password): bool
    {
        $isWindows = $this->osResolver->isWindows($server);
        $account = $isWindows ? WindowsPassword::ACCOUNT : $this->linuxAccount($server);

        // Live first: if Windows refuses the password, nothing has been stored that it would
        // refuse again at the next boot.
        $isApplied = $account !== null && $this->setPasswordLive($server, $account, $password, $isWindows);

        $this->storePassword($server, $password);

        if ($isApplied) {
            // The drive too: a guest that booted from the old one just now, or that restarts
            // from inside, would set the old password over this one.
            $this->pendingRestart->regenerateDrive($server);
            $this->pendingRestart->applied($server, PendingChange::PASSWORD);
        } else {
            $this->pendingRestart->cloudinitChanged($server, PendingChange::PASSWORD);
        }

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
     * Cloud-init gives the guest the new ones at its next boot, and never takes one away. So both
     * are done through its agent: the new ones are added to the account they are for, and the
     * ones taken off the list are removed from every account.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function changeSSHKeys(Server $server, ?string $keys): ServerSshKeysChangeData
    {
        $before = $this->getSSHKeys($server);
        $after = self::splitKeys($keys);
        $known = array_map(self::keyMaterial(...), $before);
        $kept = array_map(self::keyMaterial(...), $after);

        $added = array_values(array_filter($after, fn (string $key): bool => ! in_array(self::keyMaterial($key), $known, true)));
        $removed = array_values(array_diff($known, $kept));

        $this->setSSHKeys($server, $keys);

        if ($added === [] && $removed === []) {
            return new ServerSshKeysChangeData(isRemovedFromGuest: null, isAddedToGuest: null);
        }

        $isAdded = $added === [] ? null : $this->addKeysLive($server, $added);

        if ($isAdded === false) {
            $this->pendingRestart->cloudinitChanged($server, PendingChange::SSH_KEYS);
        } else {
            $this->pendingRestart->regenerateDrive($server);
        }

        return new ServerSshKeysChangeData(
            isRemovedFromGuest: $removed === [] ? null : $this->guestKeys->remove($server, $removed),
            isAddedToGuest: $isAdded,
        );
    }

    /** @param  list<string>  $keys */
    private function addKeysLive(Server $server, array $keys): bool
    {
        // Only cloudbase-init knows where they go there, and it does so at the next boot.
        if ($this->osResolver->isWindows($server)) {
            return false;
        }

        $account = $this->linuxAccount($server);

        return $account !== null && $this->guestKeys->add($server, $account, $keys);
    }

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    private function linuxAccount(Server $server): ?string
    {
        return $this->accounts->resolve(
            $server,
            $this->configClient->setServer($server)->getConfig()->cloudinit->username,
        );
    }

    /** @return list<string> */
    private static function splitKeys(?string $keys): array
    {
        return array_values(array_filter(
            array_map(trim(...), preg_split('/\R/', (string) $keys) ?: []),
            fn (string $key): bool => $key !== '',
        ));
    }

    /** The base64 part of a key line: the same key can come back with another comment. */
    private static function keyMaterial(string $line): string
    {
        return preg_split('/\s+/', $line)[1] ?? $line;
    }

    /**
     * Set the password of an account through the QEMU guest agent.
     *
     * A guest that can't take it now (off, agent not running, agent timing out) is not an
     * error: the password still reaches it through cloud-init. Only a Windows guest that answers
     * and refuses the password is, since cloudbase-init would be refused the same way. On Linux,
     * cloud-init sets it without asking what the system thinks of it.
     *
     * @throws ValidationException
     */
    private function setPasswordLive(Server $server, string $account, string $password, bool $isWindows): bool
    {
        $agent = $this->guestAgentClient->setServer($server);

        for ($attempt = 1; ; $attempt++) {
            try {
                $agent->setUserPassword($account, $password);

                return true;
            } catch (GuestAgentUnavailableException) {
                return false;
            } catch (RequestException $e) {
                $message = self::proxmoxMessage($e);

                // `Agent error:` is the guest's own answer, e.g. "failed to set password: The
                // password does not meet the password policy requirements."
                if ($isWindows && str_starts_with($message, 'Agent error:')) {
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
                    Log::info('Could not set a password through the guest agent; it applies at the next boot.', [
                        'server_id' => $server->id,
                        'message' => $message,
                    ]);

                    return false;
                }
            } catch (ConnectionException $e) {
                if ($attempt >= self::AGENT_ATTEMPTS) {
                    Log::info('Could not reach Proxmox to set a password through the guest agent.', [
                        'server_id' => $server->id,
                        'message' => $e->getMessage(),
                    ]);

                    return false;
                }
            }
        }
    }

    private static function proxmoxMessage(RequestException $e): string
    {
        $message = $e->response->json('message');

        return trim(is_string($message) ? $message : $e->getMessage());
    }
}
