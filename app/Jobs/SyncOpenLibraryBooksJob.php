<?php

namespace App\Jobs;

use App\Models\SyncLog;
use App\Services\OpenLibrarySyncService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class SyncOpenLibraryBooksJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(
        public string $query = 'laravel',
        public int $limit = 10,
        public ?string $syncedAt = null,
        public ?int $syncLogId = null,
    ) {}

    public function handle(OpenLibrarySyncService $syncService): SyncLog
    {
        $startedAt = CarbonImmutable::now();

        $log = $this->syncLogId
            ? SyncLog::find($this->syncLogId)
            : null;

        if (!$log) {
            $log = SyncLog::create([
                'started_at' => $startedAt,
                'total_fetched' => 0,
                'total_inserted' => 0,
                'total_updated' => 0,
                'error_message' => null,
            ]);
            $this->syncLogId = $log->id;
        } else {
            $log->update([
                'started_at' => $log->started_at ?? $startedAt,
                'error_message' => null,
            ]);
        }

        try {
            $incomingSyncedAt = $this->syncedAt
                ? CarbonImmutable::parse($this->syncedAt)
                : CarbonImmutable::now();

            $result = $syncService->sync($this->query, $this->limit, $incomingSyncedAt, $log->id);

            $log->update([
                'finished_at' => CarbonImmutable::now(),
                'total_fetched' => $result['total_fetched'],
                'total_inserted' => $result['total_inserted'],
                'total_updated' => $result['total_updated'],
                'error_message' => null,
            ]);

            return $log->fresh();
        } catch (Throwable $e) {
            $log->update([
                'finished_at' => CarbonImmutable::now(),
                'error_message' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    public function failed(Throwable $exception): void
    {
        if ($this->syncLogId) {
            SyncLog::where('id', $this->syncLogId)->update([
                'finished_at' => CarbonImmutable::now(),
                'error_message' => $exception->getMessage(),
            ]);
        }
    }
}