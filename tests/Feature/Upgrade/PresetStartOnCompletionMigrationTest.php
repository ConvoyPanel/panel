<?php

use App\Models\ServerPreset;
use Illuminate\Support\Facades\DB;

it('renames start_on_completion in saved preset settings', function (): void {
    $migration = require database_path('migrations/2026_12_06_100005_rename_start_on_completion_in_server_preset_settings.php');

    $saved = ServerPreset::factory()->create(['settings' => ['cpu' => 2]]);
    $silent = ServerPreset::factory()->create(['settings' => ['cpu' => 4]]);

    DB::table('server_presets')->where('id', $saved->id)->update([
        'settings' => json_encode(['cpu' => 2, 'start_on_completion' => false]),
    ]);

    $migration->up();

    expect($saved->fresh()->settings)->toBe(['cpu' => 2, 'should_start_on_completion' => false])
        ->and($silent->fresh()->settings)->toBe(['cpu' => 4]);

    $migration->down();

    expect($saved->fresh()->settings)->toBe(['cpu' => 2, 'start_on_completion' => false]);
});
