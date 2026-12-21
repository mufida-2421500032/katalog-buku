<?php

namespace App\Services;

use App\Models\Book;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

class OpenLibrarySyncService
{
    private string $baseUrl = 'https://openlibrary.org/search.json';

    /**
     * @return array{total_fetched: int, total_inserted: int, total_updated: int}
     */
    public function sync(string $query = 'laravel', int $limit = 10, ?CarbonImmutable $incomingSyncedAt = null): array
    {
        $syncTimestamp = $incomingSyncedAt ?? CarbonImmutable::now();

        $response = Http::withHeaders([
            'User-Agent' => 'KatalogBukuLaravel/1.0 (mahasiswa-t3@example.com)',
        ])
            ->timeout(15)
            ->retry(
                3,
                fn (int $attempt, Throwable $exception) => $attempt * 2000, // backoff: 2s, 4s, 6s
                function (Throwable $exception, mixed $request) {
                    if ($exception instanceof ConnectionException) {
                        return true; // timeout / masalah koneksi jaringan
                    }

                    if (method_exists($exception, 'response') && $exception->response instanceof Response) {
                        return $exception->response->status() === 429 || $exception->response->serverError();
                    }

                    return false;
                },
                throw: false
            )
            ->get($this->baseUrl, [
                'q' => $query,
                'limit' => $limit,
            ]);

        $response->throw();

        $docs = $response->json('docs', []);
        if (!is_array($docs)) {
            $docs = [];
        }

        $totalFetched = count($docs);
        $totalInserted = 0;
        $totalUpdated = 0;

        foreach ($docs as $doc) {
            if (!is_array($doc)) {
                continue;
            }

            $workKey = isset($doc['key']) ? trim((string) $doc['key']) : '';
            if ($workKey === '') {
                continue;
            }

            $title = isset($doc['title']) && trim((string) $doc['title']) !== ''
                ? trim((string) $doc['title'])
                : 'Tanpa Judul';

            $authorName = null;
            if (isset($doc['author_name']) && is_array($doc['author_name']) && count($doc['author_name']) > 0) {
                $cleanAuthors = array_values(array_filter(
                    array_map(fn ($a) => trim((string) $a), $doc['author_name']),
                    fn ($a) => $a !== ''
                ));
                if (count($cleanAuthors) > 0) {
                    $authorName = implode(', ', $cleanAuthors);
                }
            }

            $firstPublishYear = isset($doc['first_publish_year']) && is_numeric($doc['first_publish_year'])
                ? (int) $doc['first_publish_year']
                : null;

            $existingBook = Book::where('external_id', $workKey)->first();

            if (!$existingBook) {
                Book::create([
                    'external_id' => $workKey,
                    'title' => $title,
                    'author_name' => $authorName,
                    'first_publish_year' => $firstPublishYear,
                    'synced_at' => $syncTimestamp,
                ]);
                $totalInserted++;
                continue;
            }

            $localSyncedAt = $existingBook->synced_at
                ? CarbonImmutable::instance($existingBook->synced_at)
                : null;

            if ($localSyncedAt === null || $syncTimestamp->greaterThan($localSyncedAt)) {
                $existingBook->update([
                    'title' => $title,
                    'author_name' => $authorName,
                    'first_publish_year' => $firstPublishYear,
                    'synced_at' => $syncTimestamp,
                ]);
                $totalUpdated++;
            }
        }

        return [
            'total_fetched' => $totalFetched,
            'total_inserted' => $totalInserted,
            'total_updated' => $totalUpdated,
        ];
    }
}