<?php

namespace App\Data\Admin\Overview;

use App\Support\OpenApi\Unwrapped;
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
        #[Unwrapped]
        public DataCollection $nodes,
        /** @var DataCollection<int, RelaySummaryData> $relays */
        #[Unwrapped]
        public DataCollection $relays,
        /** @var DataCollection<int, UnappliedPolicyData> $unappliedPolicies */
        #[Unwrapped]
        public DataCollection $unappliedPolicies,
        /** @var DataCollection<int, OfflineStorageData> $offlineStorages */
        #[Unwrapped]
        public DataCollection $offlineStorages,
        /** @var DataCollection<int, FullStorageData> $fullStorages */
        #[Unwrapped]
        public DataCollection $fullStorages,
        /** @var DataCollection<int, LowAddressPoolData> $lowAddressPools */
        #[Unwrapped]
        public DataCollection $lowAddressPools,
        /** Week-over-week deltas + sparkline series for the KPI tiles (from VictoriaMetrics). */
        public OverviewTrendsData $trends,
        /** Checked for each request, unlike the rest, which is cached. */
        public ?PanelHealthData $panel = null,
        /** Set while the scheduler or the queue worker isn't running. */
        public ?BackgroundJobsData $backgroundJobs = null,
        /**
         * Servers that ran before their node restarted and are off now, by node. Not cached.
         *
         * @var DataCollection<int, NodeMissedStartsData> $missedStarts
         */
        #[Unwrapped]
        public ?DataCollection $missedStarts = null,
        /** The first steps on a new panel, until they're all done. */
        public ?SetupData $setup = null,
    ) {}
}
