<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\SyncLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Pengujian sinkronisasi Open Library.
 *
 * CATATAN: seluruh respons Open Library di sini DISIMULASIKAN dengan Http::fake().
 * Tes ini tidak menghubungi API asli, dan bukan pengganti uji Postman.
 */
class BookSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();               // jeda retry tidak benar-benar menunggu
        Http::preventStrayRequests(); // pastikan tidak ada request nyata
    }

    private function doc(string $key = '/works/OL1W', string $title = 'Judul API', ?int $modified = null): array
    {
        return array_filter([
            'key' => $key,
            'title' => $title,
            'author_name' => ['Penulis A', 'Penulis B'],
            'first_publish_year' => 2020,
            'last_modified_i' => $modified,
        ], fn ($v) => $v !== null);
    }

    private function fakeDocs(array $docs): void
    {
        Http::fake(['openlibrary.org/*' => Http::response(['docs' => $docs], 200)]);
    }

    public function test_sinkronisasi_menyimpan_buku_baru_dan_mencatat_log(): void
    {
        $this->fakeDocs([$this->doc('/works/OL1W'), $this->doc('/works/OL2W', 'Buku Dua')]);

        $response = $this->postJson('/api/books/sync', ['q' => 'laravel', 'limit' => 2]);

        $response->assertOk()
            ->assertJsonPath('sync_log.total_fetched', 2)
            ->assertJsonPath('sync_log.total_inserted', 2)
            ->assertJsonPath('sync_log.total_updated', 0)
            ->assertJsonPath('sync_log.error_message', null);

        $this->assertDatabaseCount('books', 2);
        $this->assertDatabaseHas('books', [
            'external_id' => '/works/OL1W',
            'title' => 'Judul API',
            'author_name' => 'Penulis A, Penulis B',
            'first_publish_year' => 2020,
        ]);

        $log = SyncLog::first();
        $this->assertNotNull($log->started_at);
        $this->assertNotNull($log->finished_at);
        $this->assertSame(2, Book::where('last_sync_log_id', $log->id)->count());
    }

    public function test_request_ke_open_library_memakai_parameter_dan_user_agent(): void
    {
        $this->fakeDocs([]);

        $this->postJson('/api/books/sync', ['q' => 'php', 'limit' => 3])->assertOk();

        Http::assertSent(function (Request $request) {
            return str_starts_with($request->url(), 'https://openlibrary.org/search.json')
                && $request['q'] === 'php'
                && (string) $request['limit'] === '3'
                && str_contains($request->header('User-Agent')[0], 'KatalogBukuLaravel');
        });
    }

    public function test_buku_dengan_external_id_sama_tidak_diduplikasi(): void
    {
        $this->fakeDocs([$this->doc()]);

        $this->postJson('/api/books/sync')->assertOk();
        $this->postJson('/api/books/sync')->assertOk();

        $this->assertDatabaseCount('books', 1);
    }

    public function test_data_sumber_lebih_baru_memperbarui_data_lokal(): void
    {
        $book = Book::create([
            'external_id' => '/works/OL1W',
            'title' => 'Judul Lama',
            'synced_at' => Carbon::now()->subDays(2),
        ]);

        $this->fakeDocs([$this->doc('/works/OL1W', 'Judul Baru', Carbon::now()->subDay()->timestamp)]);

        $this->postJson('/api/books/sync')
            ->assertOk()
            ->assertJsonPath('sync_log.total_inserted', 0)
            ->assertJsonPath('sync_log.total_updated', 1);

        $this->assertSame('Judul Baru', $book->fresh()->title);
        $this->assertTrue($book->fresh()->synced_at->isAfter(Carbon::now()->subMinute()));
    }

    public function test_data_sumber_lebih_lama_tidak_menimpa_data_lokal(): void
    {
        $book = Book::create([
            'external_id' => '/works/OL1W',
            'title' => 'Editan Lokal',
            'synced_at' => Carbon::now()->subDay(),
        ]);

        $this->fakeDocs([$this->doc('/works/OL1W', 'Judul API', Carbon::now()->subDays(3)->timestamp)]);

        $this->postJson('/api/books/sync')
            ->assertOk()
            ->assertJsonPath('sync_log.total_updated', 0);

        $this->assertSame('Editan Lokal', $book->fresh()->title);
    }

    public function test_data_sumber_dengan_waktu_sama_tidak_menimpa_data_lokal(): void
    {
        $moment = Carbon::now()->subDay()->startOfSecond();
        $book = Book::create([
            'external_id' => '/works/OL1W',
            'title' => 'Editan Lokal',
            'synced_at' => $moment,
        ]);

        $this->fakeDocs([$this->doc('/works/OL1W', 'Judul API', $moment->timestamp)]);

        $this->postJson('/api/books/sync')->assertOk()->assertJsonPath('sync_log.total_updated', 0);

        $this->assertSame('Editan Lokal', $book->fresh()->title);
    }

    public function test_edit_lokal_lewat_api_tidak_tertimpa_sinkronisasi(): void
    {
        $this->fakeDocs([$this->doc('/works/OL1W', 'Judul API', Carbon::now()->subDay()->timestamp)]);
        $this->postJson('/api/books/sync')->assertOk();

        $id = Book::first()->id;
        $this->putJson("/api/books/{$id}", ['title' => 'Edit Lokal'])->assertOk();

        $this->postJson('/api/books/sync')->assertOk()->assertJsonPath('sync_log.total_updated', 0);

        $this->assertSame('Edit Lokal', Book::first()->title);
    }

    public function test_synced_at_kiriman_klien_diabaikan(): void
    {
        $this->fakeDocs([$this->doc()]);

        $this->postJson('/api/books/sync', ['synced_at' => '2099-01-01'])->assertOk();
        $this->assertTrue(Book::first()->synced_at->isBefore(Carbon::now()->addMinute()));

        $this->postJson('/api/books', ['title' => 'Manual', 'synced_at' => '2099-01-01'])->assertCreated();
        $this->assertTrue(Book::where('title', 'Manual')->first()->synced_at->isBefore(Carbon::now()->addMinute()));
    }

    public function test_field_kosong_dari_sumber_tidak_menghapus_data_lokal(): void
    {
        $book = Book::create([
            'external_id' => '/works/OL1W',
            'title' => 'Judul',
            'author_name' => 'Penulis Lokal',
            'first_publish_year' => 1999,
            'synced_at' => Carbon::now()->subDays(2),
        ]);

        $this->fakeDocs([[
            'key' => '/works/OL1W',
            'title' => 'Judul Baru',
            'last_modified_i' => Carbon::now()->subDay()->timestamp,
        ]]);

        $this->postJson('/api/books/sync')->assertOk()->assertJsonPath('sync_log.total_updated', 1);

        $book->refresh();
        $this->assertSame('Judul Baru', $book->title);
        $this->assertSame('Penulis Lokal', $book->author_name);
        $this->assertSame(1999, $book->first_publish_year);
    }

    public function test_penulis_kosong_atau_tidak_ada_disimpan_sebagai_null(): void
    {
        $this->fakeDocs([
            ['key' => '/works/OL1W', 'title' => 'Tanpa Penulis'],
            ['key' => '/works/OL2W', 'title' => 'Penulis Kosong', 'author_name' => []],
        ]);

        $this->postJson('/api/books/sync')->assertOk();

        $this->assertNull(Book::where('external_id', '/works/OL1W')->first()->author_name);
        $this->assertNull(Book::where('external_id', '/works/OL2W')->first()->author_name);
    }

    public function test_http_429_dicoba_ulang_dengan_backoff_lalu_berhasil(): void
    {
        Http::fake(['openlibrary.org/*' => Http::sequence()
            ->push('', 429)
            ->push(['docs' => [$this->doc()]], 200)]);

        $this->postJson('/api/books/sync')
            ->assertOk()
            ->assertJsonPath('sync_log.total_inserted', 1);

        Http::assertSentCount(2);
        Sleep::assertSequence([Sleep::for(2)->seconds()]);
    }

    public function test_header_retry_after_dihormati(): void
    {
        Http::fake(['openlibrary.org/*' => Http::sequence()
            ->push('', 429, ['Retry-After' => '7'])
            ->push(['docs' => [$this->doc()]], 200)]);

        $this->postJson('/api/books/sync')->assertOk();

        Sleep::assertSequence([Sleep::for(7)->seconds()]);
    }

    public function test_retry_after_terlalu_lama_tidak_dicoba_ulang(): void
    {
        Http::fake(['openlibrary.org/*' => Http::response('', 429, ['Retry-After' => '60'])]);

        $this->postJson('/api/books/sync')->assertStatus(502);

        Http::assertSentCount(1);
        Sleep::assertNeverSlept();
    }

    public function test_http_429_terus_menerus_berakhir_gagal_dan_tercatat_di_log(): void
    {
        Http::fake(['openlibrary.org/*' => Http::response('', 429)]);

        $this->postJson('/api/books/sync')
            ->assertStatus(502)
            ->assertJsonPath('sync_log.total_fetched', 0);

        Http::assertSentCount(3);
        Sleep::assertSequence([Sleep::for(2)->seconds(), Sleep::for(4)->seconds()]);

        $log = SyncLog::first();
        $this->assertStringContainsString('429', $log->error_message);
        $this->assertNotNull($log->finished_at);
        $this->assertDatabaseCount('books', 0);
    }

    public function test_http_503_dicoba_ulang_lalu_berhasil(): void
    {
        Http::fake(['openlibrary.org/*' => Http::sequence()
            ->push('', 503)
            ->push(['docs' => [$this->doc()]], 200)]);

        $this->postJson('/api/books/sync')->assertOk();

        Http::assertSentCount(2);
    }

    public function test_http_404_tidak_dicoba_ulang(): void
    {
        Http::fake(['openlibrary.org/*' => Http::response('', 404)]);

        $this->postJson('/api/books/sync')->assertStatus(502);

        Http::assertSentCount(1);
        Sleep::assertNeverSlept();
    }

    public function test_timeout_dicoba_ulang_lalu_dicatat_sebagai_gagal(): void
    {
        $attempts = 0;
        Http::fake(['openlibrary.org/*' => function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('cURL error 28: Operation timed out');
        }]);

        $this->postJson('/api/books/sync')
            ->assertStatus(502)
            ->assertJsonMissingPath('error');

        $this->assertSame(3, $attempts);
        Sleep::assertSequence([Sleep::for(2)->seconds(), Sleep::for(4)->seconds()]);

        $log = SyncLog::first();
        $this->assertStringContainsString('Gagal terhubung ke Open Library', $log->error_message);
        $this->assertNotNull($log->finished_at);
    }

    public function test_gagal_di_tengah_penyimpanan_membatalkan_seluruh_transaksi(): void
    {
        $this->fakeDocs([
            $this->doc('/works/OL1W', 'Buku Satu'),
            $this->doc('/works/OL2W', 'BUKU RUSAK'),
        ]);

        Book::creating(function (Book $book) {
            if ($book->title === 'BUKU RUSAK') {
                throw new \RuntimeException('SQLSTATE rahasia: detail internal');
            }
        });

        $response = $this->postJson('/api/books/sync');

        $response->assertStatus(500);
        $this->assertStringNotContainsString('rahasia', $response->getContent());

        $this->assertDatabaseCount('books', 0); // buku pertama ikut dibatalkan

        $log = SyncLog::first();
        $this->assertSame(0, $log->total_inserted);
        $this->assertStringNotContainsString('rahasia', $log->error_message);
        $this->assertNotNull($log->finished_at);
    }

    public function test_judul_panjang_dipotong_dan_penulis_panjang_tersimpan(): void
    {
        $this->fakeDocs([[
            'key' => '/works/OL1W',
            'title' => str_repeat('x', 400),
            'author_name' => [str_repeat('Penulis ', 100)],
        ]]);

        $this->postJson('/api/books/sync')->assertOk();

        $book = Book::first();
        $this->assertSame(255, mb_strlen($book->title));
        $this->assertGreaterThan(255, strlen($book->author_name));
    }

    public function test_detail_sync_log_menampilkan_relasi_buku(): void
    {
        $this->fakeDocs([$this->doc('/works/OL1W'), $this->doc('/works/OL2W')]);
        $logId = $this->postJson('/api/books/sync')->json('sync_log.id');

        $this->getJson("/api/sync-logs/{$logId}")
            ->assertOk()
            ->assertJsonCount(2, 'data.books');

        $this->getJson('/api/sync-logs/9999')->assertNotFound();
    }

    public function test_endpoint_sync_dibatasi_throttle(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/books/sync', ['limit' => 999])->assertStatus(422);
        }

        $this->postJson('/api/books/sync', ['limit' => 999])->assertStatus(429);
    }

    public function test_validasi_input_sinkronisasi(): void
    {
        $this->postJson('/api/books/sync', ['limit' => 0])->assertStatus(422);
        $this->postJson('/api/books/sync', ['q' => str_repeat('a', 101)])->assertStatus(422);
    }
}