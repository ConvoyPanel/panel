<?php

use App\Models\BackupPolicy;
use App\Models\Node;
use Illuminate\Support\Facades\DB;

it('gives each policy limited to nodes a tag that covers the same nodes', function (): void {
    $migration = require database_path('migrations/2026_12_08_000001_target_backup_policies_at_node_tags.php');

    $first = Node::factory()->create(['tags' => ['fra']]);
    $second = Node::factory()->create();
    $outside = Node::factory()->create(['tags' => ['nightly']]);
    $everywhere = BackupPolicy::factory()->create(['name' => 'Everywhere']);
    $nightly = BackupPolicy::factory()->forTags(['placeholder'])->create(['name' => 'Nightly']);
    $weekly = BackupPolicy::factory()->forTags(['placeholder'])->create(['name' => 'Weekly offsite']);
    $orphaned = BackupPolicy::factory()->forTags(['placeholder'])->create(['name' => 'Orphaned']);

    $migration->down();

    DB::table('backup_policy_node')->insert([
        ['backup_policy_id' => $nightly->id, 'node_id' => $first->id],
        ['backup_policy_id' => $nightly->id, 'node_id' => $second->id],
        ['backup_policy_id' => $weekly->id, 'node_id' => $second->id],
    ]);

    $migration->up();

    // `nightly` is already on a node outside the policy, so it gets the id.
    $nightlyTag = "nightly-{$nightly->id}";

    expect($nightly->fresh()->node_tags)->toBe([$nightlyTag])
        ->and($weekly->fresh()->node_tags)->toBe(['weekly-offsite'])
        ->and($orphaned->fresh()->node_tags)->toBe([])
        ->and($everywhere->fresh()->node_tags)->toBe([])
        ->and($first->fresh()->tags)->toBe(['fra', $nightlyTag])
        ->and($second->fresh()->tags)->toBe([$nightlyTag, 'weekly-offsite'])
        ->and($outside->fresh()->tags)->toBe(['nightly']);

    $migration->down();

    expect(DB::table('backup_policy_node')->where('backup_policy_id', $nightly->id)->pluck('node_id')->sort()->values()->all())
        ->toBe([$first->id, $second->id]);

    $migration->up();
});
