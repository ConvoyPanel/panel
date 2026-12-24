<?php

namespace App\Models\Filters;

use App\Enums\Node\NodeUpdateKind;
use App\Models\Node;
use App\Services\Anchor\AnchorReleaseService;
use Illuminate\Database\Eloquent\Builder;
use Spatie\QueryBuilder\Filters\Filter;

/**
 * Nodes with an update: `filter[updates]=anchor`, `anchor_security`, `proxmox`,
 * `kernel` or `qemu`, or several for nodes with any of them.
 *
 * @implements Filter<Node>
 */
class FiltersNodeUpdates implements Filter
{
    public function __invoke(Builder $query, mixed $value, string $property): void
    {
        $kinds = collect((array) $value)
            ->map(fn (mixed $kind) => NodeUpdateKind::tryFrom((string) $kind))
            ->filter();

        // A kind that doesn't exist matches no node, rather than all of them.
        $query->where(function (Builder $query) use ($kinds) {
            $query->whereRaw('false');

            foreach ($kinds as $kind) {
                $query->orWhere(fn (Builder $query) => self::whereOutdated($query, $kind));
            }
        });
    }

    /** @param  Builder<Node>  $query */
    public static function whereOutdated(Builder $query, NodeUpdateKind $kind): void
    {
        match ($kind) {
            NodeUpdateKind::PROXMOX => $query->whereNotNull('pve_update_version'),
            NodeUpdateKind::KERNEL => $query->whereNotNull('pve_kernel_update_version')->orWhereNotNull('pve_kernel_pending_version'),
            NodeUpdateKind::QEMU => $query->whereNotNull('pve_qemu_update_version'),
            NodeUpdateKind::ANCHOR => $query->whereIn('agent_version', self::outdatedAnchorVersions()),
            NodeUpdateKind::ANCHOR_SECURITY => $query->whereIn('agent_version', self::outdatedAnchorVersions(onlySecurity: true)),
        };
    }

    /**
     * Compared here, because Postgres would order `alpha.10` below `alpha.9`.
     * A fleet runs a handful of versions at most.
     *
     * @return list<string>
     */
    private static function outdatedAnchorVersions(bool $onlySecurity = false): array
    {
        $releases = app(AnchorReleaseService::class);

        return Node::query()
            ->whereNotNull('agent_version')
            ->distinct()
            ->pluck('agent_version')
            ->filter(function (string $version) use ($releases, $onlySecurity) {
                $update = $releases->updateFor($version);

                return $update !== null && ($update->isSecurityUpdate || ! $onlySecurity);
            })
            ->values()
            ->all();
    }
}
