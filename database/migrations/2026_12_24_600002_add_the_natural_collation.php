<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The order people expect names in: "app 4" before "app 38", and Ángel with the other As. The
 * database's own collation compares by code point in the bundled image, and by its locale elsewhere.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A PostgreSQL built without ICU has none of these. Its lists sort by code point then.
        $hasIcu = DB::scalar("select exists (select 1 from pg_collation where collprovider = 'i')");

        DB::statement($hasIcu
            ? "create collation if not exists convoy_natural (provider = icu, locale = 'en-u-kn-true-ks-level2', deterministic = false)"
            : 'create collation if not exists convoy_natural from "C"');
    }

    public function down(): void
    {
        DB::statement('drop collation if exists convoy_natural');
    }
};
