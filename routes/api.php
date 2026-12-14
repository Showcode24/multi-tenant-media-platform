<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\ContentCategoryController;
use App\Http\Controllers\ContentItemController;
use App\Http\Controllers\CreditController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EpgScheduleController;
use App\Http\Controllers\IntegrationController;
use App\Http\Controllers\PackageController;
use App\Http\Controllers\ProviderLineController;
use App\Http\Controllers\ResellerController;
use App\Http\Controllers\ServerController;
use App\Http\Controllers\StreamSourceController;
use App\Http\Controllers\SubscriberController;
use App\Http\Controllers\UserGroupController;
use App\Http\Controllers\XtreamCodeController;
use App\Http\Middleware\EnsureConsoleAuthenticated;
use App\Http\Middleware\EnsureMasterAdmin;
use Illuminate\Support\Facades\Route;

Route::any('/player_api.php', [XtreamCodeController::class, 'playerApi']);
Route::any('/public/player_api.php', [XtreamCodeController::class, 'playerApi']);
Route::any('/player_api', [XtreamCodeController::class, 'playerApi']);
Route::any('/public/player_api', [XtreamCodeController::class, 'playerApi']);

Route::any('/get.php', [XtreamCodeController::class, 'getM3u']);
Route::any('/public/get.php', [XtreamCodeController::class, 'getM3u']);
Route::any('/get', [XtreamCodeController::class, 'getM3u']);
Route::any('/public/get', [XtreamCodeController::class, 'getM3u']);

Route::any('/xmltv.php', [XtreamCodeController::class, 'xmltv']);
Route::any('/public/xmltv.php', [XtreamCodeController::class, 'xmltv']);
Route::any('/xmltv', [XtreamCodeController::class, 'xmltv']);
Route::any('/public/xmltv', [XtreamCodeController::class, 'xmltv']);

Route::any('/live/{username}/{password}/{stream_id}.{ext}', [XtreamCodeController::class, 'streamLive']);
Route::any('/public/live/{username}/{password}/{stream_id}.{ext}', [XtreamCodeController::class, 'streamLive']);
Route::any('/live/{username}/{password}/{stream_id}', [XtreamCodeController::class, 'streamLive']);
Route::any('/public/live/{username}/{password}/{stream_id}', [XtreamCodeController::class, 'streamLive']);

Route::any('/movie/{username}/{password}/{stream_id}.{ext}', [XtreamCodeController::class, 'streamMovie']);
Route::any('/public/movie/{username}/{password}/{stream_id}.{ext}', [XtreamCodeController::class, 'streamMovie']);
Route::any('/movie/{username}/{password}/{stream_id}', [XtreamCodeController::class, 'streamMovie']);
Route::any('/public/movie/{username}/{password}/{stream_id}', [XtreamCodeController::class, 'streamMovie']);

Route::any('/vod/{username}/{password}/{stream_id}.{ext}', [XtreamCodeController::class, 'streamMovie']);
Route::any('/public/vod/{username}/{password}/{stream_id}.{ext}', [XtreamCodeController::class, 'streamMovie']);
Route::any('/vod/{username}/{password}/{stream_id}', [XtreamCodeController::class, 'streamMovie']);
Route::any('/public/vod/{username}/{password}/{stream_id}', [XtreamCodeController::class, 'streamMovie']);

Route::any('/series/{username}/{password}/{stream_id}.{ext}', [XtreamCodeController::class, 'streamSeries']);
Route::any('/public/series/{username}/{password}/{stream_id}.{ext}', [XtreamCodeController::class, 'streamSeries']);
Route::any('/series/{username}/{password}/{stream_id}', [XtreamCodeController::class, 'streamSeries']);
Route::any('/public/series/{username}/{password}/{stream_id}', [XtreamCodeController::class, 'streamSeries']);

Route::any('/timeshift/{username}/{password}/{duration}/{start}/{stream_id}.{ext}', [XtreamCodeController::class, 'streamTimeshift']);
Route::any('/public/timeshift/{username}/{password}/{duration}/{start}/{stream_id}.{ext}', [XtreamCodeController::class, 'streamTimeshift']);
Route::any('/timeshift/{username}/{password}/{duration}/{start}/{stream_id}', [XtreamCodeController::class, 'streamTimeshift']);
Route::any('/public/timeshift/{username}/{password}/{duration}/{start}/{stream_id}', [XtreamCodeController::class, 'streamTimeshift']);
Route::any('/streaming/timeshift.php', [XtreamCodeController::class, 'streamTimeshiftPhp']);
Route::any('/public/streaming/timeshift.php', [XtreamCodeController::class, 'streamTimeshiftPhp']);
Route::any('/timeshift.php', [XtreamCodeController::class, 'streamTimeshiftPhp']);
Route::any('/public/timeshift.php', [XtreamCodeController::class, 'streamTimeshiftPhp']);

Route::any('/hls/{any}', [XtreamCodeController::class, 'proxyHls'])->where('any', '.*');
Route::any('/public/hls/{any}', [XtreamCodeController::class, 'proxyHls'])->where('any', '.*');

Route::prefix('api')->middleware('web')->group(function () {
    Route::get('/session', [AuthController::class, 'session']);
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/logout', [AuthController::class, 'logout']);

    Route::middleware(EnsureConsoleAuthenticated::class)->group(function () {
        Route::get('/health', [DashboardController::class, 'health']);
        Route::get('/bootstrap', [DashboardController::class, 'bootstrap']);
        Route::get('/activity', [DashboardController::class, 'activity']);
        Route::get('/settings', [DashboardController::class, 'settings']);
        Route::patch('/settings', [DashboardController::class, 'updateSettings']);
        Route::post('/change-password', [AuthController::class, 'changePassword']);

        Route::apiResource('users', SubscriberController::class);
        Route::post('/users/{id}/renew', [SubscriberController::class, 'renew']);
        Route::get('/credits', [CreditController::class, 'index']);
        Route::get('/groups', [UserGroupController::class, 'index']);
        Route::get('/packages', [PackageController::class, 'index']);

        // Master-only routes
        Route::middleware(EnsureMasterAdmin::class)->group(function () {
            Route::apiResource('groups', UserGroupController::class);
            Route::apiResource('packages', PackageController::class);
            Route::apiResource('servers', ServerController::class);
            Route::apiResource('sources', StreamSourceController::class);
            Route::apiResource('provider-lines', ProviderLineController::class);
            Route::post('provider-lines/{provider_line}/check', [ProviderLineController::class, 'check']);
            Route::apiResource('categories', ContentCategoryController::class);
            Route::apiResource('epg', EpgScheduleController::class);
            Route::apiResource('resellers', ResellerController::class);
            Route::apiResource('content', ContentItemController::class);

            Route::post('/credits/issue', [CreditController::class, 'issue']);
            Route::post('/credits/transfer', [CreditController::class, 'transfer']);

            Route::get('/integrations', [IntegrationController::class, 'index']);
            Route::patch('/integrations/{integration}', [IntegrationController::class, 'update']);
            Route::post('/integrations/{integration}/test', [IntegrationController::class, 'test']);
        });
    });
});

require __DIR__.'/api_v1.php';
