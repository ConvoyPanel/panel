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
        /** Fleet memory: allocated VM memory vs. node capacity. */
        public ResourceAllocationData $memory,
        /** Fleet storage: allocated VM disk vs. VM-disk storage capacity. */
        public ResourceAllocationData $storage,
        public AddressUsageData $addresses,
        public BackupSummaryData $backups,
        public ISOSummaryData $isos,
        /** Enabled webhooks whose receiver has stopped accepting deliveries. */
        public int $failingWebhooks,
        /** @var DataCollection<int, NodeSummaryData> $nodes */
        public DataCollection $nodes,
        /** @var DataCollection<int, RelaySummaryData> $relays */
        public DataCollection $relays,
        /** @var DataCollection<int, UnappliedPolicyData> $unappliedPolicies */
        public DataCollection $unappliedPolicies,
        /** @var DataCollection<int, OfflineStorageData> $offlineStorages */
        public DataCollection $offlineStorages,
        /** @var DataCollection<int, FullStorageData> $fullStorages */
        public DataCollection $fullStorages,
        /** @var DataCollection<int, LowAddressPoolData> $lowAddressPools */
        public DataCollection $lowAddressPools,
        /** Week-over-week deltas + sparkline series for the KPI tiles (from VictoriaMetrics). */
        public OverviewTrendsData $trends,
        /** Checked for each request, unlike the rest, which is cached. */
        public ?PanelHealthData $panel = null,
        /** Set while the scheduler or the queue worker isn't running. */
        public ?BackgroundJobsData $backgroundJobs = null,
        /**
         * Servers that ran before their node restarted and are off now, by node. Not cached, and
         * empty for a viewer who may not see servers.
         *
         * @var DataCollection<int, NodeMissedStartsData> $missedStarts
         */
        public ?DataCollection $missedStarts = null,
        /** The first steps on a new panel, until they're all done. */
        public ?SetupData $setup = null,
    ) {}
}
