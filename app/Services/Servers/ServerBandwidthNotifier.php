<?php

namespace App\Services\Servers;

use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Jobs\Server\SyncServerRateLimitJob;
use App\Models\Server;
use App\Notifications\ServerBandwidth;
use App\Services\Mail\MailConfigurator;
use App\Settings\BandwidthSettings;

/**
 * Tells a server's owner that it is close to its monthly bandwidth, and that it has used it up:
 * an entry in the server's activity, which webhooks hear too, and an email.
 *
 * The step a server is in is kept on it, so each is recorded once. Raising the limit or starting a
 * new month takes it back down, and the next time it gets there is recorded again. An email goes
 * out once per step and month whatever happens to the limit.
 */
class ServerBandwidthNotifier
{
    /** Percent of the limit from which somebody is told. The panel turns yellow at the same one. */
    public const NEAR = 80;

    public const REACHED = 100;

    public function __construct(
        private OveragePenaltyResolver $penalties,
        private BandwidthSettings $settings,
        private MailConfigurator $mail,
    ) {}

    public static function levelOf(Server $server): int
    {
        // Unlimited, or no bandwidth at all, which isn't something it used up.
        if ($server->bandwidth_limit <= 0) {
            return 0;
        }

        return match (true) {
            $server->bandwidth_usage >= $server->bandwidth_limit => self::REACHED,
            $server->bandwidth_usage >= $server->bandwidth_limit * self::NEAR / 100 => self::NEAR,
            default => 0,
        };
    }

    /** After the server's usage or limit changed. */
    public function check(Server $server): void
    {
        $previous = $server->bandwidth_level;
        $level = self::levelOf($server);

        // Two syncs at once would both find the new level, and only one of them may tell anybody.
        if ($level === $previous || Server::query()
            ->whereKey($server->id)
            ->where('bandwidth_level', $previous)
            ->update(['bandwidth_level' => $level]) === 0) {
            return;
        }

        $server->setAttribute('bandwidth_level', $level)->syncOriginalAttribute('bandwidth_level');

        // Slowed down now rather than at the next scheduled sync, so what is said about it is true.
        if (max($level, $previous) === self::REACHED && $server->hasGuest()) {
            SyncServerRateLimitJob::dispatch($server)->afterCommit();
        }

        if ($level > $previous) {
            $this->record($server, $level);
            $this->email($server, $level);
        }
    }

    private function record(Server $server, int $level): void
    {
        $penalty = $this->penalties->for($server);

        Audit::record(
            $level === self::REACHED
                ? AuditEvent::SERVER_BANDWIDTH_LIMIT_REACHED
                : AuditEvent::SERVER_BANDWIDTH_NEAR_LIMIT,
            subject: $server,
            properties: [
                'bandwidth_usage' => $server->bandwidth_usage,
                'bandwidth_limit' => $server->bandwidth_limit,
                'action' => $penalty->action->value,
                'rate' => $penalty->rate,
                'resets_at' => $server->bandwidthResetsAt()->toIso8601String(),
            ],
        );
    }

    private function email(Server $server, int $level): void
    {
        if ($level <= $server->bandwidth_emailed_level
            || ! $this->settings->send_usage_emails
            || ! $this->mail->isConfigured()
            || $server->isSuspended()) {
            return;
        }

        $server->update(['bandwidth_emailed_level' => $level]);

        $server->user->notify(new ServerBandwidth(
            server: $server,
            level: $level,
            usage: $server->bandwidth_usage,
            limit: $server->bandwidth_limit,
            penalty: $this->penalties->for($server),
            resetsAt: $server->bandwidthResetsAt(),
        ));
    }
}
