<?php

namespace App\Services;

use App\Models\Book;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

class OpenLibrarySyncService
{
    private string $baseUrl = 'https://openlibrary.org/search.json';

    private const MAX_ATTEMPTS = 3; // 1 percobaan awal + 2 percobaan ulang

    private const MAX_WAIT_SECONDS = 10;

    /**
     * @return array{total_fetched: int, total_inserted: int, total_updated: int}
     */
    public function sync(string $query = 'laravel', int $limit = 10, ?int $syncLogId = null): array
    {
        $syncTimestamp = CarbonImmutable::now();

        $contact = config('services.openlibrary.contact_email');
        $userAgent = 'KatalogBukuLaravel/1.0' . ($contact ? " ({$contact})" : '');

        $response = Http::withHeaders(['User-Agent' => $userAgent])
            ->connectTimeout(5)
            ->timeout(10)
            ->retry(
                self::MAX_ATTEMPTS,
                fn (int $attempt, Throwable $e) => $this->retryDelayMs($attempt, $e),
                fn (Throwable $e) => $this->shouldRetry($e),
                throw: false
            )
            ->get($this->baseUrl, [
                'q' => $query,
                'limit' => $limit,
                'fields' => 'key,title,author_name,first_publish_year,last_modified_i',
            ]);

        $response->throw();

        $docs = $response->json('docs', []);
        if (!is_array($docs)) {
            $docs = [];
        }

        $totalFetched = count($docs);

        // Semua penulisan dalam satu transaksi: jika ada yang gagal, tidak ada data parsial.
        [$totalInserted, $totalUpdated] = DB::transaction(function () use ($docs, $syncTimestamp, $syncLogId) {
            $inserted = 0;
            $updated = 0;

            foreach ($docs as $doc) {
                if (!is_array($doc)) {
                    continue;
                }

                $workKey = isset($doc['key']) ? trim((string) $doc['key']) : '';
                if ($workKey === '') {
                    continue;
                }

                $title = isset($doc['title']) && trim((string) $doc['title']) !== ''
                    ? mb_substr(trim((string) $doc['title']), 0, 255)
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
                        'last_sync_log_id' => $syncLogId,
                    ]);
                    $inserted++;
                    continue;
                }

                // Last-write-wins: data sumber menang hanya jika diubah
                // SETELAH penulisan terakhir pada data lokal (keduanya UTC).
                $sourceModifiedAt = isset($doc['last_modified_i']) && is_numeric($doc['last_modified_i'])
                    ? CarbonImmutable::createFromTimestampUTC((int) $doc['last_modified_i'])
                    : null;

                $localSyncedAt = $existingBook->synced_at;

                if ($localSyncedAt !== null && ($sourceModifiedAt === null || ! $sourceModifiedAt->greaterThan($localSyncedAt))) {
                    continue;
                }

                // Field yang tidak dikirim sumber tidak menghapus data lokal.
                $incoming = array_filter([
                    'title' => $title === 'Tanpa Judul' ? null : $title,
                    'author_name' => $authorName,
                    'first_publish_year' => $firstPublishYear,
                ], fn ($value) => $value !== null);

                $existingBook->update($incoming + [
                    'synced_at' => $syncTimestamp,
                    'last_sync_log_id' => $syncLogId,
                ]);
                $updated++;
            }

            return [$inserted, $updated];
        });

        return [
            'total_fetched' => $totalFetched,
            'total_inserted' => $totalInserted,
            'total_updated' => $totalUpdated,
        ];
    }

    private function shouldRetry(Throwable $e): bool
    {
        if ($e instanceof ConnectionException) {
            return true; // timeout atau gangguan jaringan
        }

        if (! $e instanceof RequestException) {
            return false;
        }

        if ($e->response->status() !== 429 && ! $e->response->serverError()) {
            return false;
        }

        // Jika server meminta menunggu lebih lama dari batas, jangan coba lebih awal.
        $retryAfter = $this->retryAfterSeconds($e);

        return $retryAfter === null || $retryAfter <= self::MAX_WAIT_SECONDS;
    }

    private function retryDelayMs(int $attempt, Throwable $e): int
    {
        $backoff = 2 ** $attempt; // 2 detik, lalu 4 detik
        $retryAfter = $e instanceof RequestException ? $this->retryAfterSeconds($e) : null;

        return max($backoff, $retryAfter ?? 0) * 1000;
    }

    private function retryAfterSeconds(RequestException $e): ?int
    {
        $header = trim($e->response->header('Retry-After'));

        if ($header === '') {
            return null;
        }

        if (ctype_digit($header)) {
            return (int) $header;
        }

        $date = strtotime($header); // format tanggal HTTP

        return $date === false ? null : max(0, $date - time());
    }

    /**
     * Ringkasan error yang aman disimpan di sync_logs dan ditampilkan ke klien.
     * Detail lengkap hanya masuk storage/logs/laravel.log.
     */
    public static function describeError(Throwable $e): string
    {
        if ($e instanceof ConnectionException) {
            $detail = strtok($e->getMessage(), "\n");

            return 'Gagal terhubung ke Open Library: ' . mb_substr((string) $detail, 0, 200);
        }

        if ($e instanceof RequestException) {
            $status = $e->response->status();

            return "Open Library membalas HTTP {$status}" . ($status === 429 ? ' (batas laju terlampaui).' : '.');
        }

        return 'Terjadi kesalahan internal saat memproses data sinkronisasi.';
    }
}