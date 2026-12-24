<?php

namespace App\Services\Admin;

use App\Data\Admin\OutdatedNodeData;
use App\Data\Admin\UpdateNoticeData;
use App\Enums\Admin\UpdateNoticeKind;
use App\Models\Node;
use App\Models\User;
use App\Services\Anchor\AnchorReleaseService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The updates the dashboard tells an admin about: the panel's own, Anchor's
 * and Proxmox VE's.
 *
 * Each admin dismisses them for themselves. A dismissal is kept as the version
 * the notice was about, so the next one shows it again.
 */
class UpdateNoticeService
{
    public function __construct(
        private UpdateCheckService $panel,
        private AnchorReleaseService $anchorReleases,
    ) {}

    /** @return list<UpdateNoticeData> */
    public function for(User $user): array
    {
        $dismissed = $user->dismissed_update_notices ?? [];

        return collect([...$this->nodeNotices(), $this->panelNotice()])
            ->filter()
            ->reject(function (UpdateNoticeData $notice) use ($dismissed) {
                $version = $dismissed[$notice->kind->value] ?? null;

                return $version !== null && ! ReleaseFeed::isOlder($version, $notice->version);
            })
            ->values()
            ->all();
    }

    public function dismiss(User $user, UpdateNoticeKind $kind, string $version): void
    {
        // Locked, so dismissing two notices at once keeps both.
        DB::transaction(function () use ($user, $kind, $version) {
            $row = User::query()->lockForUpdate()->findOrFail($user->id);

            $row->forceFill([
                'dismissed_update_notices' => [...($row->dismissed_update_notices ?? []), $kind->value => $version],
            ])->save();
        });
    }

    private function panelNotice(): ?UpdateNoticeData
    {
        $status = $this->panel->status();

        return $status->updateAvailable && $status->latestVersion !== null
            ? new UpdateNoticeData(UpdateNoticeKind::PANEL, $status->latestVersion, $status->currentVersion, [])
            : null;
    }

    /** @return list<UpdateNoticeData|null> */
    private function nodeNotices(): array
    {
        $nodes = Node::query()
            ->select(['id', 'display_name', 'agent_version', 'pve_version', 'pve_update_version'])
            ->orderBy('display_name')
            ->get();

        $anchor = $nodes
            ->map(fn (Node $node) => ['node' => $node, 'update' => $this->anchorReleases->updateFor($node->agent_version)])
            ->filter(fn (array $row) => $row['update'] !== null)
            ->map(fn (array $row) => [
                'version' => $row['update']->version,
                'security' => $row['update']->isSecurityUpdate,
                'node' => new OutdatedNodeData($row['node']->id, $row['node']->display_name, $row['node']->agent_version),
            ]);

        $proxmox = $nodes
            ->whereNotNull('pve_update_version')
            ->map(fn (Node $node) => [
                'version' => $node->pve_update_version,
                'node' => new OutdatedNodeData($node->id, $node->display_name, $node->pve_version),
            ]);

        return [
            $this->nodeNotice(UpdateNoticeKind::ANCHOR_SECURITY, $anchor->where('security', true)),
            $this->nodeNotice(UpdateNoticeKind::ANCHOR, $anchor),
            $this->nodeNotice(UpdateNoticeKind::PROXMOX, $proxmox),
        ];
    }

    /** @param  Collection<int, covariant array{version: string, node: OutdatedNodeData}>  $outdated */
    private function nodeNotice(UpdateNoticeKind $kind, Collection $outdated): ?UpdateNoticeData
    {
        return $outdated->isEmpty() ? null : new UpdateNoticeData(
            kind: $kind,
            version: $outdated->pluck('version')->sort(version_compare(...))->last(),
            currentVersion: null,
            nodes: $outdated->pluck('node')->values()->all(),
        );
    }
}
