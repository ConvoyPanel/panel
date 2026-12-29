<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether an entry's actor was staff when they acted, which is what hides their name from
     * customers. Asking the account instead stops working once it loses its role or is deleted.
     */
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table): void {
            $table->boolean('is_staff_actor')->default(false)->after('actor_label');
        });

        // Today's admins are the only ones still on record.
        DB::table('audit_logs')
            ->where('actor_type', User::class)
            ->whereIn('actor_id', DB::table('users')->whereNotNull('admin_role_id')->select('id'))
            ->update(['is_staff_actor' => true]);
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table): void {
            $table->dropColumn('is_staff_actor');
        });
    }
};
