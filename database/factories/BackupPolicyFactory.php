<?php

namespace Database\Factories;

use App\Models\BackupPolicy;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BackupPolicy>
 */
class BackupPolicyFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Daily safety net',
            'frequency' => 'daily',
            'weekdays' => null,
            'day_of_month' => null,
            'time' => '02:00',
            'keep' => 3,
            'mode' => 'snapshot',
            'compression_type' => 'zstd',
            'applies_to_all_nodes' => true,
            'clients_can_change' => false,
            'clients_can_disable' => false,
            'is_enabled' => true,
        ];
    }
}
