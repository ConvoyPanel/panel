<?php

use App\Http\Controllers\Base;
use Illuminate\Support\Facades\Route;

// Ahead of the SPA catch-all below, which would otherwise answer this with the
// app shell. The controller does its own signed-in check -- the shell is
// reachable signed out (the login screen is client-side), a stored picture is
// not.
Route::get('/avatars/{path}', Base\AvatarController::class)
    ->where('path', '[0-9a-f-]{36}/[0-9a-f]{64}')
    ->name('avatars.show');

Route::get('/', [Base\IndexController::class, 'index'])->name('index')
    ->fallback();

// A fallback, so that it's matched last. A cached route table, which every container has, otherwise
// puts it before the routes that packages and the framework add. Files are never answered with a
// page: a node would save it as the disk image or ISO it asked for.
Route::get('/{any}', [Base\IndexController::class, 'index'])
    ->where('any', '^(?!(\/)?(api|authorize|storage\/)).+')
    ->fallback();
