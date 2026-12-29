<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A preset stores the create form's answers under the form's field names, so the saved key
 * follows `deployments.should_start_on_completion`.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->renameKey('start_on_completion', 'should_start_on_completion');
    }

    public function down(): void
    {
        $this->renameKey('should_start_on_completion', 'start_on_completion');
    }

    private function renameKey(string $from, string $to): void
    {
        DB::table('server_presets')->orderBy('id')->each(function (object $preset) use ($from, $to): void {
            $settings = json_decode($preset->settings, true);

            if (! is_array($settings) || ! array_key_exists($from, $settings)) {
                return;
            }

            $settings[$to] = $settings[$from];
            unset($settings[$from]);

            DB::table('server_presets')
                ->where('id', $preset->id)
                ->update(['settings' => json_encode($settings)]);
        });
    }
};
