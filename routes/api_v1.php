<?php

// Versioned console API (rebuild design §8). Added next to the existing /api routes, which stay unchanged.
// Every route here declares its roles with console.role; AccessMatrixTest checks every route.

use App\Http\Controllers\V1\SubscriberPasswordController;
use App\Http\Controllers\V1\TwoFactorController;
use App\Http\Middleware\RequireConsoleRole;
use App\Support\ConsoleActor;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->middleware('web')->group(function () {
    // Second login step for operators with two-factor login on (failed attempts are limited by ThrottleFailedLogins).
    Route::post('/two-factor/challenge', [TwoFactorController::class, 'challenge']);

    Route::middleware(RequireConsoleRole::class.':master')->group(function () {
        Route::post('/two-factor/setup', [TwoFactorController::class, 'setup']);
        Route::post('/two-factor/confirm', [TwoFactorController::class, 'confirm']);
        Route::delete('/two-factor', [TwoFactorController::class, 'disable']);
    });

    Route::middleware(RequireConsoleRole::class.':master,reseller')->group(function () {
        Route::get('/me', fn (ConsoleActor $actor) => response()->json(['role' => $actor->role, 'id' => $actor->id]));
        Route::post('/subscribers/{id}/reveal-password', [SubscriberPasswordController::class, 'reveal'])->whereNumber('id');
    });
});
