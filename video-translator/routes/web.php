<?php

use App\Http\Controllers\VideoController;
use Illuminate\Support\Facades\Route;

Route::get('/', [VideoController::class, 'showForm'])->name('upload.form');
Route::post('/upload', [VideoController::class, 'upload'])->name('upload.video');

Route::get('/processing/{uuid}', [VideoController::class, 'showProcessing'])->name('processing.show');
Route::get('/result/{uuid}', [VideoController::class, 'showResult'])->name('result.show');

Route::get('/api/jobs/{uuid}/status', [VideoController::class, 'jobStatus'])->name('api.job.status');
Route::get('/api/jobs/{uuid}/segment-stream', [VideoController::class, 'segmentStream'])->name('api.job.segment-stream');

Route::post('/api/debug/video-seek', [VideoController::class, 'logVideoSeekDebug'])
    ->middleware('throttle:200,1')
    ->name('api.debug.video-seek');

Route::get('/stream/video/{filename}', [VideoController::class, 'streamVideo'])
    ->where('filename', '[A-Za-z0-9_.-]+')
    ->name('video.stream');

Route::get('/video/{filename}', [VideoController::class, 'viewVideo'])->name('video.view');
