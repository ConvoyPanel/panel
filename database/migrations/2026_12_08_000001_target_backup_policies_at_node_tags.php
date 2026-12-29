<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * A backup policy that isn't panel-wide covers the nodes carrying every one of
 * its tags, instead of a list of nodes.
 *
 * Each policy limited to a list of nodes gets a tag of its own, made from its
 * name, and every node on the list is given that tag, so the policy still
 * covers exactly the nodes it did.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backup_policies', function (Blueprint $table): void {
            // Ignored when the policy applies to all nodes.
            $table->jsonb('node_tags')->default('[]')->after('applies_to_all_nodes');
        });

        DB::table('backup_policies')
            ->where('applies_to_all_nodes', false)
            ->orderBy('id')
            ->each(function (object $policy): void {
                $nodeIds = DB::table('backup_policy_node')
                    ->where('backup_policy_id', $policy->id)
                    ->pluck('node_id')
                    ->all();

                if ($nodeIds === []) {
                    return;
                }

                $tag = $this->tagFor($policy, $nodeIds);

                DB::table('nodes')->whereIn('id', $nodeIds)->orderBy('id')->each(function (object $node) use ($tag): void {
                    $tags = json_decode($node->tags, true) ?? [];

                    if (! in_array($tag, $tags, true)) {
                        $tags[] = $tag;
                        sort($tags);

                        DB::table('nodes')->where('id', $node->id)->update(['tags' => json_encode($tags)]);
                    }
                });

                DB::table('backup_policies')->where('id', $policy->id)->update(['node_tags' => json_encode([$tag])]);
            });

        Schema::drop('backup_policy_node');
    }

    public function down(): void
    {
        Schema::create('backup_policy_node', function (Blueprint $table): void {
            $table->foreignId('backup_policy_id')->constrained()->cascadeOnDelete();
            $table->foreignId('node_id')->constrained()->cascadeOnDelete();

            $table->primary(['backup_policy_id', 'node_id']);
        });

        DB::table('backup_policies')
            ->where('applies_to_all_nodes', false)
            ->whereRaw('jsonb_array_length(node_tags) > 0')
            ->orderBy('id')
            ->each(function (object $policy): void {
                DB::table('backup_policy_node')->insert(
                    DB::table('nodes')
                        ->whereRaw('tags @> ?::jsonb', [$policy->node_tags])
                        ->pluck('id')
                        ->map(fn (int $nodeId) => ['backup_policy_id' => $policy->id, 'node_id' => $nodeId])
                        ->all(),
                );
            });

        Schema::table('backup_policies', function (Blueprint $table): void {
            $table->dropColumn('node_tags');
        });
    }

    /**
     * The policy's name as a tag, unless a node outside the policy already
     * carries it, in which case the policy's id is added to it.
     *
     * @param  list<int>  $nodeIds
     */
    private function tagFor(object $policy, array $nodeIds): string
    {
        $tag = trim(Str::limit(Str::slug($policy->name), 63, ''), '-') ?: 'backup-policy';

        $taken = DB::table('nodes')
            ->whereNotIn('id', $nodeIds)
            ->whereRaw('tags @> ?::jsonb', [json_encode([$tag])])
            ->exists();

        if (! $taken) {
            return $tag;
        }

        $suffix = "-{$policy->id}";

        return rtrim(Str::limit($tag, 63 - strlen($suffix), ''), '-').$suffix;
    }
};
