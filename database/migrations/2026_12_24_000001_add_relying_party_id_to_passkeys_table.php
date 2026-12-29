<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('passkeys', function (Blueprint $table): void {
            // The host name the passkey was made at, the only one browsers offer it at.
            $table->string('relying_party_id')->nullable()->after('credential_id');
        });

        // The address wasn't kept until now. The current one is right unless the panel has moved
        // before, and a passkey that is used corrects its own.
        DB::table('passkeys')->update(['relying_party_id' => config('passkeys.relying_party.id')]);
    }

    public function down(): void
    {
        Schema::table('passkeys', function (Blueprint $table): void {
            $table->dropColumn('relying_party_id');
        });
    }
};
