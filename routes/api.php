<?php

use App\Http\Controllers\Api\BookController;
use App\Http\Controllers\Api\BookSyncController;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:api')->group(function () {
    Route::apiResource('books', BookController::class);
    Route::post('books/sync', [BookSyncController::class, 'sync'])->middleware('throttle:sync');
    Route::get('sync-logs', [BookSyncController::class, 'logs']);
    Route::get('sync-logs/{syncLog}', [BookSyncController::class, 'show']);
});