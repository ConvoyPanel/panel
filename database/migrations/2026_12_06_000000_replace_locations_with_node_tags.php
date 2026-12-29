<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Locations become optional tags on nodes.
 *
 * Each node keeps its location's short code as a tag, so an upgraded install
 * keeps its grouping. A short code that slugs to nothing is dropped.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->jsonb('tags')->default('[]');
        });

        DB::table('nodes')
            ->join('locations', 'locations.id', '=', 'nodes.location_id')
            ->select('nodes.id', 'locations.short_code')
            ->orderBy('nodes.id')
            ->each(function (object $row): void {
                $tag = Str::limit(Str::slug($row->short_code), 63, '');

                if ($tag !== '') {
                    DB::table('nodes')->where('id', $row->id)->update(['tags' => json_encode([$tag])]);
                }
            });

        DB::statement('CREATE INDEX nodes_tags_index ON nodes USING gin (tags)');

        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropForeign(['location_id']);
            $table->dropColumn('location_id');
        });

        Schema::drop('locations');

        DB::table('admin_roles')->orderBy('id')->each(function (object $role): void {
            $permissions = json_decode($role->permissions, true) ?? [];
            $kept = array_values(array_filter(
                $permissions,
                fn (string $permission) => ! Str::startsWith($permission, 'locations.'),
            ));

            if ($kept !== $permissions) {
                DB::table('admin_roles')->where('id', $role->id)->update(['permissions' => json_encode($kept)]);
            }
        });

        DB::table('admin_roles')
            ->where('is_system', true)
            ->where('name', 'Network')
            ->where('description', 'Owns nodes, locations and address space.')
            ->update(['description' => 'Owns nodes and address space.']);

        DB::table('personal_access_tokens')->whereNotNull('abilities')->orderBy('id')->each(function (object $token): void {
            $abilities = json_decode($token->abilities, true) ?? [];
            $kept = array_values(array_filter(
                Arr::wrap($abilities),
                fn ($ability) => ! (is_string($ability) && Str::startsWith($ability, 'locations:')),
            ));

            if ($kept !== $abilities) {
                DB::table('personal_access_tokens')->where('id', $token->id)->update(['abilities' => json_encode($kept)]);
            }
        });
    }

    public function down(): void
    {
        Schema::create('locations', function (Blueprint $table): void {
            $table->id();
            $table->string('short_code')->unique();
            $table->string('description')->nullable();
        });

        Schema::table('nodes', function (Blueprint $table): void {
            $table->unsignedBigInteger('location_id')->nullable()->after('id');
        });

        // Each node goes back to a location named after its first tag, or a
        // shared one when it has none.
        DB::table('nodes')->orderBy('id')->each(function (object $node): void {
            $code = Arr::first(json_decode($node->tags, true) ?? []) ?? 'default';
            $location = DB::table('locations')->where('short_code', $code)->value('id')
                ?? DB::table('locations')->insertGetId(['short_code' => $code]);

            DB::table('nodes')->where('id', $node->id)->update(['location_id' => $location]);
        });

        Schema::table('nodes', function (Blueprint $table): void {
            $table->unsignedBigInteger('location_id')->nullable(false)->change();
            $table->foreign('location_id')->references('id')->on('locations')->onDelete('cascade');
            $table->dropIndex('nodes_tags_index');
            $table->dropColumn('tags');
        });
    }
};
