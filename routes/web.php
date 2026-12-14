<?php

use App\Http\Controllers\XtreamCodeController;
use App\Models\Subscriber;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

Route::any('/test_api', [XtreamCodeController::class, 'playerApi']);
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

Route::get('/fix_build_assets', function () {
    $src = public_path('build');
    $rootBuild = base_path('build');

    function rcopy($src, $dst)
    {
        if (! file_exists($src)) {
            return;
        }
        @mkdir($dst, 0777, true);
        $dir = opendir($src);
        while (($file = readdir($dir))) {
            if ($file != '.' && $file != '..') {
                if (is_dir($src.'/'.$file)) {
                    rcopy($src.'/'.$file, $dst.'/'.$file);
                } else {
                    copy($src.'/'.$file, $dst.'/'.$file);
                }
            }
        }
        closedir($dir);
    }

    rcopy($src, $rootBuild);
    rcopy($src, base_path('public_html/build'));

    return response()->json([
        'status' => 'success',
        'src' => $src,
        'src_exists' => file_exists($src),
        'root_build_exists' => file_exists($rootBuild),
    ]);
});

Route::get('/debug_subs', function () {
    try {
        $columns = Schema::getColumnListing('subscribers');
        $subs = Subscriber::all();

        return response()->json([
            'columns' => $columns,
            'subscribers' => $subs,
        ]);
    } catch (Throwable $e) {
        return response()->json([
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString(),
        ], 500);
    }
});

Route::get('/login', function () {
    return view('welcome');
})->name('login');

Route::fallback(function () {
    return view('welcome');
});
