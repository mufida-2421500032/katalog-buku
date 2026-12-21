<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SyncOpenLibraryBooksJob;
use App\Models\SyncLog;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class BookSyncController extends Controller
{
    public function sync(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $query = $validated['q'] ?? 'laravel';
        $limit = $validated['limit'] ?? 10;

        $log = SyncLog::create([
            'started_at' => now(),
            'total_fetched' => 0,
            'total_inserted' => 0,
            'total_updated' => 0,
            'error_message' => null,
        ]);

        try {
            // dispatchSync: berjalan langsung di request ini, tanpa queue worker.
            SyncOpenLibraryBooksJob::dispatchSync($query, $limit, $log->id);

            return response()->json([
                'message' => 'Sinkronisasi buku selesai.',
                'sync_log' => $log->fresh(),
            ], 200);
        } catch (Throwable $e) {
            // Detail exception hanya ada di storage/logs/laravel.log.
            $status = ($e instanceof ConnectionException || $e instanceof RequestException) ? 502 : 500;

            return response()->json([
                'message' => 'Sinkronisasi gagal diproses.',
                'sync_log' => $log->fresh(),
            ], $status);
        }
    }

    public function show(SyncLog $syncLog): JsonResponse
    {
        return response()->json([
            'data' => $syncLog->load('books'),
        ]);
    }

    public function logs(): JsonResponse
    {
        return response()->json([
            'data' => SyncLog::latest('id')->get(),
        ]);
    }
}