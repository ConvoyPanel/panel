<?php

namespace App\Services\Admin;

use App\Data\Admin\OutdatedNodeData;
use App\Data\Admin\UpdateNoticeData;
use App\Enums\Admin\AdminPermission;
use App\Enums\Admin\UpdateNoticeKind;
use App\Models\Node;
use App\Models\User;
use App\Services\Anchor\AnchorReleaseService;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The updates the dashboard tells an admin about: the panel's own, Anchor's
 * and Proxmox VE's.
 *
 * Each admin dismisses them for themselves. A dismissal is kept as the version
 * the notice was about, so the next one shows it again. Proxmox VE has one for
 * each major version, and Anchor's also remembers the nodes that needed it for
 * security, because another one is news.
 */
class UpdateNoticeService
{
    private const DISMISSED_ANCHOR_NODES = 'anchor_nodes';

    public function __construct(
        private UpdateCheckService $panel,
        private AnchorReleaseService $anchorReleases,
    ) {}

    /** @return list<UpdateNoticeData> the ones whose page the admin can open, less what they dismissed */
    public function for(User $user): array
    {
        $dismissed = $user->dismissed_update_notices ?? [];

        return collect([
            ...($user->hasAdminPermission(AdminPermission::NODES_READ) ? $this->nodeNotices() : []),
            $user->hasAdminPermission(AdminPermission::SETTINGS_READ) ? $this->panelNotice() : null,
        ])
            ->filter()
            ->reject(fn (UpdateNoticeData $notice): bool => $this->isDismissed($notice, $dismissed))
            ->values()
            ->all();
    }

    /** @param  list<int>  $nodeIds  the nodes the notice named */
    public function dismiss(User $user, UpdateNoticeKind $kind, string $version, array $nodeIds = []): void
    {
        // Locked, so dismissing two notices at once keeps both.
        DB::transaction(function () use ($user, $kind, $version, $nodeIds) {
            $row = User::query()->lockForUpdate()->findOrFail($user->id);
            $dismissed = $row->dismissed_update_notices ?? [];
            $key = self::key($kind, $version);
            $before = $dismissed[$key] ?? null;

            // A tab left open can still show the notice of an older version.
            if (! is_string($before) || ReleaseFeed::isOlder($before, $version)) {
                $dismissed[$key] = $version;
            }

            if ($kind === UpdateNoticeKind::ANCHOR) {
                $dismissed[self::DISMISSED_ANCHOR_NODES] = array_values(array_unique([
                    ...Arr::wrap($dismissed[self::DISMISSED_ANCHOR_NODES] ?? []),
                    ...$nodeIds,
                ]));
            }

            $row->forceFill(['dismissed_update_notices' => $dismissed])->save();
        });
    }

    /** @param  array<string, string|list<int>>  $dismissed */
    private function isDismissed(UpdateNoticeData $notice, array $dismissed): bool
    {
        $version = $dismissed[self::key($notice->kind, $notice->version)] ?? null;

        if (! is_string($version) || ReleaseFeed::isOlder($version, $notice->version)) {
            return false;
        }

        return ! $notice->isSecurityUpdate
            || array_diff(array_column($notice->nodes, 'id'), Arr::wrap($dismissed[self::DISMISSED_ANCHOR_NODES] ?? [])) === [];
    }

    private static function key(UpdateNoticeKind $kind, string $version): string
    {
        return $kind === UpdateNoticeKind::PROXMOX ? "{$kind->value}:".(int) $version : $kind->value;
    }

    private function panelNotice(): ?UpdateNoticeData
    {
        $status = $this->panel->status();

        return $status->updateAvailable && $status->latestVersion !== null
            ? new UpdateNoticeData(UpdateNoticeKind::PANEL, $status->latestVersion, $status->currentVersion, false, [])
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
            ->map(fn (Node $node): array => ['node' => $node, 'update' => $this->anchorReleases->updateFor($node->agent_version)])
            ->filter(fn (array $row): bool => $row['update'] !== null)
            ->map(fn (array $row): array => [
                'version' => $row['update']->version,
                'security' => $row['update']->isSecurityUpdate,
                'node' => new OutdatedNodeData($row['node']->id, $row['node']->display_name, $row['node']->agent_version),
            ]);

        // One notice for Anchor: installing the security update installs the newest version.
        $insecure = $anchor->where('security', true);

        $proxmox = $nodes
            ->whereNotNull('pve_update_version')
            ->map(fn (Node $node): array => [
                'version' => $node->pve_update_version,
                'node' => new OutdatedNodeData($node->id, $node->display_name, $node->pve_version),
            ])
            ->groupBy(fn (array $row): int => (int) $row['version'])
            ->sortKeysDesc();

        return [
            $insecure->isEmpty()
                ? $this->nodeNotice(UpdateNoticeKind::ANCHOR, $anchor)
                : $this->nodeNotice(UpdateNoticeKind::ANCHOR, $insecure, isSecurityUpdate: true),
            ...$proxmox->map(fn (Collection $rows): ?UpdateNoticeData => $this->nodeNotice(UpdateNoticeKind::PROXMOX, $rows))->values(),
        ];
    }

    /** @param  Collection<int, covariant array{version: string, node: OutdatedNodeData}>  $outdated */
    private function nodeNotice(UpdateNoticeKind $kind, Collection $outdated, bool $isSecurityUpdate = false): ?UpdateNoticeData
    {
        return $outdated->isEmpty() ? null : new UpdateNoticeData(
            kind: $kind,
            version: $outdated->pluck('version')->sort(version_compare(...))->last(),
            currentVersion: null,
            isSecurityUpdate: $isSecurityUpdate,
            nodes: $outdated->pluck('node')->values()->all(),
        );
    }
}
