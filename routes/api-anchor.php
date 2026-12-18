<?php

use App\Http\Controllers\Anchor\EnrollmentController;
use App\Http\Controllers\Anchor\HeartbeatController;
use App\Http\Controllers\Anchor\IdentityController;
use App\Http\Middleware\AnchorAuthenticate;
use Illuminate\Support\Facades\Route;

// What Anchor checks against the key it pinned before it sends a token or a
// heartbeat. Unauthenticated: the request carries only a nonce. Each Anchor
// asks once per start and per new panel address, and again when the panel
// shows a certificate it doesn't know, and nodes behind one NAT address share
// the limit, so it is looser than enrollment's.
Route::get('/identity', IdentityController::class)
    ->middleware('throttle:120,1')
    ->name('identity');
Route::post('/enroll', EnrollmentController::class)
    ->middleware('throttle:10,1')
    ->name('enroll');
Route::post('/heartbeat', HeartbeatController::class)
    ->middleware(AnchorAuthenticate::class)
    ->name('heartbeat');
