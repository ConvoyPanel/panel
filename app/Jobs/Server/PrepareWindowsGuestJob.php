<?php

namespace App\Jobs\Server;

use App\Exceptions\Http\Server\Proxmox\GuestAgentUnavailableException;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Middleware\LeaveReplacedGuest;
use App\Models\Server;
use App\Rules\WindowsPassword;
use App\Services\Proxmox\Node\ProxmoxNetworkClient;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use App\Services\Proxmox\Server\ProxmoxGuestAgentClient;
use App\Services\Servers\WindowsGuestNetworkScript;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

use function base64_encode;
use function explode;
use function mb_convert_encoding;
use function now;
use function preg_match;
use function str_starts_with;
use function trim;
use function usleep;

/**
 * Gives a new Windows server its password and static addresses through the guest agent as soon
 * as Windows setup has finished.
 *
 * cloudbase-init applies both from the config drive, but only a couple of minutes after the
 * sign-in screen appears. Until then the screen takes only the image's own password and the
 * adapter is on DHCP. cloudbase-init still runs afterwards and applies the same settings again.
 *
 * It runs in the build's chain only to start: each attempt that can't finish queues the next one,
 * so the build doesn't wait for the guest.
 */
class PrepareWindowsGuestJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** How long after the VM starts to keep trying. cloudbase-init has done it all by then. */
    public const WINDOW_SECONDS = 900;

    public const RETRY_DELAY_SECONDS = 10;

    /** Half-second polls for a command's answer. */
    private const SETUP_CHECK_POLLS = 10;

    private const NETWORK_POLLS = 40;

    public int $tries = 1;

    public bool $deleteWhenMissingModels = true;

    public int $timeout = 60;

    public function __construct(
        #[WithoutRelations]
        public Server $server,
        public ?string $password,
        public ?int $deadline = null,
        public ?string $digest = null,
        public bool $isPasswordSet = false,
    ) {}

    /** @return list<object> */
    public function middleware(): array
    {
        return [new LeaveReplacedGuest];
    }

    public function handle(ProxmoxConfigClient $configClient, ProxmoxGuestAgentClient $agent, ProxmoxNetworkClient $networkClient): void
    {
        // From the first attempt, not from when the build was queued: fetching the image can
        // take longer than the whole window.
        $this->deadline ??= now()->addSeconds(self::WINDOW_SECONDS)->getTimestamp();

        try {
            // Proxmox masks `cipassword` when it is read, so the digest stands in for it: the
            // first attempt runs right after the build started the VM, and a change since (a new
            // password, a network change, a rebuild) means these settings are out of date.
            $raw = $configClient->setServer($this->server)->getRawConfig();
            $digest = (string) ($raw['digest'] ?? '');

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

            if ($this->password !== null && ! $this->isPasswordSet) {
                $this->setPassword($agent);
                $this->isPasswordSet = true;
            }

            $this->applyNetwork($agent, $networkClient, $raw);
        } catch (GuestAgentUnavailableException) {
            // Including "not running": the first attempt can beat Proxmox's start task.
            $this->retry();
        } catch (RequestException) {
            // An agent still starting up times out rather than refusing.
            $this->retry();
        } catch (ConnectionException) {
            $this->retry();
        }
    }

    /**
     * @throws GuestAgentUnavailableException
     * @throws RequestException
     * @throws ConnectionException
     */
    private function setPassword(ProxmoxGuestAgentClient $agent): void
    {
        try {
            $agent->setUserPassword(WindowsPassword::ACCOUNT, (string) $this->password);
        } catch (RequestException $e) {
            // The guest answered and refused it. cloudbase-init will be refused the same way.
            if (! self::isAgentError($e)) {
                throw $e;
            }

            Log::warning('Windows refused the password set when the server was built.', [
                'server_id' => $this->server->id,
                'message' => self::message($e),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $raw  the VM's config
     *
     * @throws GuestAgentUnavailableException
     * @throws RequestException
     * @throws ConnectionException
     */
    private function applyNetwork(ProxmoxGuestAgentClient $agent, ProxmoxNetworkClient $networkClient, array $raw): void
    {
        // What Proxmox writes into the config drive: the VM's own resolvers, else the node's.
        $nameservers = filled($raw['nameserver'] ?? null)
            ? explode(' ', trim((string) $raw['nameserver']))
            : $networkClient->setNode($this->server->node)->getDnsServers();

        $script = WindowsGuestNetworkScript::for($raw, $nameservers);

        if ($script === null) {
            return;
        }

        try {
            $pid = $agent->exec(['powershell.exe', '-NoProfile', '-NonInteractive', '-EncodedCommand', self::encode($script)]);
        } catch (RequestException $e) {
            // Commands are off for this guest: cloudbase-init does it later.
            if (self::isAgentError($e)) {
                return;
            }

            throw $e;
        }

        for ($i = 0; $i < self::NETWORK_POLLS; $i++) {
            usleep(500_000);

            $status = $agent->getExecStatus($pid);

            if ($status->exited) {
                if ($status->exitCode !== 0) {
                    Log::warning('Could not set a Windows server\'s addresses through the guest agent; cloudbase-init sets them later.', [
                        'server_id' => $this->server->id,
                        'error' => trim((string) $status->errData),
                    ]);
                }

                return;
            }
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
            if (self::isAgentError($e)) {
                return false;
            }

            throw $e;
        }

        for ($i = 0; $i < self::SETUP_CHECK_POLLS; $i++) {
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

        self::dispatch($this->server, $this->password, $this->deadline, $this->digest, $this->isPasswordSet)
            ->delay(now()->addSeconds(self::RETRY_DELAY_SECONDS));
    }

    /** PowerShell's -EncodedCommand: base64 of UTF-16LE, so nothing in the script needs quoting. */
    private static function encode(string $script): string
    {
        return base64_encode(mb_convert_encoding($script, 'UTF-16LE', 'UTF-8'));
    }

    /** The guest's own answer, as opposed to Proxmox or the agent timing out. */
    private static function isAgentError(RequestException $e): bool
    {
        return str_starts_with(self::message($e), 'Agent error:');
    }

    private static function message(RequestException $e): string
    {
        return (string) ($e->response->json('message') ?? $e->getMessage());
    }
}
