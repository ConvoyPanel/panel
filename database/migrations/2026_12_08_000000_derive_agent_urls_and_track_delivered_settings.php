<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An agent's address becomes the node's own, and its settings come from the panel.
 *
 * `agent_public_url` turns into an override. Enrollment used to write
 * `https://{fqdn}:2115` into it, which is exactly the address the panel now
 * derives, so those rows are cleared rather than kept as overrides that say the
 * same thing and stop following the node when its address is edited.
 *
 * The revision columns record which delivered settings an installation last
 * reported applying, and the error columns the last revision it refused.
 * `relays.bundled` marks the relay that ships in the panel's own compose stack.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->string('agent_config_revision', 64)->nullable()->after('agent_reported_facts');
            $table->json('agent_config_error')->nullable()->after('agent_config_revision');
        });

        Schema::table('relays', function (Blueprint $table): void {
            $table->string('config_revision', 64)->nullable()->after('reported_facts');
            $table->json('config_error')->nullable()->after('config_revision');
            $table->boolean('bundled')->default(false)->after('config_error');
        });

        DB::table('nodes')
            ->whereNotNull('agent_public_url')
            ->orderBy('id')
            ->select(['id', 'fqdn', 'agent_public_url'])
            ->each(function (object $node): void {
                $host = filter_var($node->fqdn, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
                    ? '['.$node->fqdn.']'
                    : $node->fqdn;

                if (rtrim($node->agent_public_url, '/') === "https://{$host}:2115") {
                    DB::table('nodes')->where('id', $node->id)->update(['agent_public_url' => null]);
                }
            });
    }

    public function down(): void
    {
        DB::table('nodes')
            ->whereNull('agent_public_url')
            ->whereNotNull('agent_uuid')
            ->orderBy('id')
            ->select(['id', 'fqdn'])
            ->each(function (object $node): void {
                $host = filter_var($node->fqdn, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
                    ? '['.$node->fqdn.']'
                    : $node->fqdn;

                DB::table('nodes')->where('id', $node->id)->update(['agent_public_url' => "https://{$host}:2115"]);
            });

        Schema::table('relays', function (Blueprint $table): void {
            $table->dropColumn(['config_revision', 'config_error', 'bundled']);
        });

        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn(['agent_config_revision', 'agent_config_error']);
        });
    }
};
