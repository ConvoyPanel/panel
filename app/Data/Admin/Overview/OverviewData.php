<?php

namespace App\Data\Admin\Overview;

use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

class OverviewData extends Data
{
    public function __construct(
        public CarbonImmutable $generatedAt,
        public FleetSummaryData $summary,
        public ServerBreakdownData $servers,
        /** Fleet memory: committed VM memory vs. node capacity. */
        public ResourceAllocationData $memory,
        /** Fleet storage: committed VM disk vs. VM-disk storage capacity. */
        public ResourceAllocationData $storage,
        public AddressUsageData $addresses,
        public BackupSummaryData $backups,
        public ISOSummaryData $isos,
        /** @var DataCollection<int, NodeSummaryData> $nodes */
        public DataCollection $nodes,
        /** @var DataCollection<int, RelaySummaryData> $relays */
        public DataCollection $relays,
        /** @var DataCollection<int, UnappliedPolicyData> $unappliedPolicies */
        public DataCollection $unappliedPolicies,
        /** Week-over-week deltas + sparkline series for the KPI tiles (from VictoriaMetrics). */
        public OverviewTrendsData $trends,
        /** Checked for each request, unlike the rest, which is cached. */
        public ?PanelHealthData $panel = null,
    ) {}
}
