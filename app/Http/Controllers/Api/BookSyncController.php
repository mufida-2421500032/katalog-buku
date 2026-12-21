<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SyncOpenLibraryBooksJob;
use App\Models\SyncLog;
use App\Services\OpenLibrarySyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class BookSyncController extends Controller
{
    public function sync(Request $request, OpenLibrarySyncService $syncService): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'synced_at' => ['nullable', 'date'],
        ]);

        $query = $validated['q'] ?? 'laravel';
        $limit = $validated['limit'] ?? 10;
        $syncedAt = $validated['synced_at'] ?? null;

        $log = SyncLog::create([
            'started_at' => now(),
            'total_fetched' => 0,
            'total_inserted' => 0,
            'total_updated' => 0,
            'error_message' => null,
        ]);

        try {
            $job = new SyncOpenLibraryBooksJob($query, $limit, $syncedAt, $log->id);
            $updatedLog = $job->handle($syncService);

            return response()->json([
                'message' => 'Sinkronisasi buku selesai.',
                'sync_log' => $updatedLog,
            ], 200);
        } catch (Throwable $e) {
            $failedLog = $log->fresh();

            return response()->json([
                'message' => 'Sinkronisasi gagal diproses.',
                'error' => $e->getMessage(),
                'sync_log' => $failedLog,
            ], 502);
        }
    }

    public function logs(): JsonResponse
    {
        return response()->json([
            'data' => SyncLog::latest('id')->get(),
        ]);
    }

    public function show(SyncLog $syncLog): JsonResponse
    {
        return response()->json([
            'data' => $syncLog->load('books'),
        ]);
    }
}