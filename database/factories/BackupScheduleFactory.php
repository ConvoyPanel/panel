<?php

namespace Database\Factories;

use App\Models\BackupSchedule;
use App\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BackupSchedule>
 */
class BackupScheduleFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'server_id' => Server::factory(),
            'name' => 'Nightly',
            'frequency' => 'daily',
            'weekdays' => null,
            'day_of_month' => null,
            'time' => '03:00',
            'keep' => 7,
            'mode' => 'snapshot',
            'compression_type' => 'zstd',
            'is_enabled' => true,
        ];
    }
}
