<?php

namespace App\Jobs\Server;

use App\Exceptions\Http\Server\Proxmox\GuestAgentUnavailableException;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Server;
use App\Rules\WindowsPassword;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use App\Services\Proxmox\Server\ProxmoxGuestAgentClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

use function now;
use function preg_match;
use function str_starts_with;
use function usleep;

/**
 * Sets a new Windows server's Administrator password through the guest agent as soon as Windows
 * setup has finished.
 *
 * cloudbase-init sets the same password, but only minutes after the sign-in screen appears, and
 * until then the screen takes only the image's own password. The agent answers much sooner.
 * cloudbase-init still runs and sets the same password again, which changes nothing.
 *
 * It runs in the build's chain only to start: each attempt that finds no agent queues the next
 * one, so the build finishes without waiting for the guest.
 */
class ApplyWindowsPasswordJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** How long after the VM starts to keep trying. cloudbase-init has set it by then anyway. */
    public const WINDOW_SECONDS = 900;

    public const RETRY_DELAY_SECONDS = 10;

    /** Half-second polls for the setup check's answer. */
    private const EXEC_POLLS = 10;

    public int $tries = 1;

    public bool $deleteWhenMissingModels = true;

    public int $timeout = 30;

    public function __construct(
        #[WithoutRelations]
        public Server $server,
        public string $password,
        public ?int $deadline = null,
        public ?string $digest = null,
    ) {}

    public function handle(ProxmoxConfigClient $configClient, ProxmoxGuestAgentClient $agent): void
    {
        // From the first attempt, not from when the build was queued: fetching the image can
        // take longer than the whole window.
        $this->deadline ??= now()->addSeconds(self::WINDOW_SECONDS)->getTimestamp();

        try {
            // Proxmox masks `cipassword` when it is read, so the digest stands in for it: the
            // first attempt runs right after the build started the VM, and a change since (a new
            // password, a rebuild) means this one must not be set over it.
            $digest = (string) ($configClient->setServer($this->server)->getRawConfig()['digest'] ?? '');

            if ($this->digest !== null && $this->digest !== $digest) {
                return;
            }

            $this->digest = $digest;

            $agent->setServer($this->server);

            // The agent answers during setup's specialize pass, and setup resets the
            // Administrator password again before it finishes, so wait it out.
            if ($this->isSetupRunning($agent)) {
                $this->retry();

                return;
            }

            $agent->setUserPassword(WindowsPassword::ACCOUNT, $this->password);
        } catch (GuestAgentUnavailableException) {
            // Including "not running": the first attempt can beat Proxmox's start task.
            $this->retry();
        } catch (RequestException $e) {
            $message = (string) ($e->response->json('message') ?? $e->getMessage());

            // The guest answered and refused it. cloudbase-init will be refused the same way.
            if (str_starts_with($message, 'Agent error:')) {
                Log::warning('Windows refused the password set when the server was built.', [
                    'server_id' => $this->server->id,
                    'message' => $message,
                ]);

                return;
            }

            // An agent still starting up times out rather than refusing.
            $this->retry();
        } catch (ConnectionException) {
            $this->retry();
        }
    }

    /**
     * Whether Windows setup (specialize, then OOBE) is still running, from the flag it clears
     * when it is done. A guest that won't run commands through the agent can't say, and is
     * given the password anyway.
     *
     * @throws GuestAgentUnavailableException
     * @throws RequestException
     * @throws ConnectionException
     */
    private function isSetupRunning(ProxmoxGuestAgentClient $agent): bool
    {
        try {
            $pid = $agent->exec(['reg.exe', 'query', 'HKLM\\SYSTEM\\Setup', '/v', 'SystemSetupInProgress']);
        } catch (RequestException $e) {
            if (str_starts_with((string) ($e->response->json('message') ?? ''), 'Agent error:')) {
                return false;
            }

            throw $e;
        }

        for ($i = 0; $i < self::EXEC_POLLS; $i++) {
            usleep(500_000);

            $status = $agent->getExecStatus($pid);

            if ($status->exited) {
                return preg_match('/SystemSetupInProgress\s+REG_DWORD\s+0x1\b/', (string) $status->outData) === 1;
            }
        }

        // No answer in time: a guest this busy is most likely still in setup.
        return true;
    }

    private function retry(): void
    {
        if (now()->getTimestamp() >= $this->deadline) {
            return;
        }

        self::dispatch($this->server, $this->password, $this->deadline, $this->digest)
            ->delay(now()->addSeconds(self::RETRY_DELAY_SECONDS));
    }
}
