<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Session Lifetime
    |--------------------------------------------------------------------------
    |
    | Minutes a session may go unused before it ends: two weeks. Every request
    | restarts the count, so only a browser left alone that long signs in again.
    |
    */

    'lifetime' => (int) env('SESSION_LIFETIME', 20160),

];
