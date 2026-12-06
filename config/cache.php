<?php

use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Cache Key Prefix
    |--------------------------------------------------------------------------
    |
    | Laravel 13 changed the fallback prefix from `convoy_cache_` to
    | `convoy-cache-`. The old prefix is kept so sessions, locks and rate
    | limits stored before an upgrade are still found after it. Set
    | CACHE_PREFIX to override it.
    |
    */

    'prefix' => env('CACHE_PREFIX', Str::slug((string) env('APP_NAME', 'laravel'), '_').'_cache_'),

];
