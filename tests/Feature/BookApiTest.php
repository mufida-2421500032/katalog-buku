<?php

namespace Tests\Feature;

use App\Models\Book;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pengujian CRUD lokal tabel books (endpoint RESTful).
 */
class BookApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_menambah_buku_mengembalikan_201(): void
    {
        $this->postJson('/api/books', [
            'title' => 'Panduan Laravel',
            'author_name' => 'Budi',
            'first_publish_year' => 2024,
        ])
            ->assertCreated()
            ->assertJsonPath('data.title', 'Panduan Laravel');

        $this->assertDatabaseHas('books', ['title' => 'Panduan Laravel']);
    }

    public function test_menambah_buku_tanpa_judul_ditolak_dengan_422(): void
    {
        $this->postJson('/api/books', ['author_name' => 'Budi'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('title');
    }

    public function test_external_id_harus_unik(): void
    {
        Book::create(['external_id' => '/works/OL1W', 'title' => 'A']);

        $this->postJson('/api/books', ['external_id' => '/works/OL1W', 'title' => 'B'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('external_id');
    }

    public function test_melihat_daftar_dan_detail_buku(): void
    {
        $book = Book::create(['title' => 'A']);

        $this->getJson('/api/books')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/books/{$book->id}")->assertOk()->assertJsonPath('data.title', 'A');
        $this->getJson('/api/books/9999')->assertNotFound();
    }

    public function test_memperbarui_buku(): void
    {
        $book = Book::create(['title' => 'Lama']);

        $this->putJson("/api/books/{$book->id}", ['title' => 'Baru'])
            ->assertOk()
            ->assertJsonPath('data.title', 'Baru');

        $this->patchJson("/api/books/{$book->id}", ['first_publish_year' => 2001])->assertOk();
        $this->assertSame(2001, $book->fresh()->first_publish_year);
    }

    public function test_memperbarui_dengan_judul_kosong_ditolak(): void
    {
        $book = Book::create(['title' => 'Lama']);

        $this->putJson("/api/books/{$book->id}", ['title' => ''])->assertStatus(422);
    }

    public function test_menghapus_buku(): void
    {
        $book = Book::create(['title' => 'A']);

        $this->deleteJson("/api/books/{$book->id}")->assertOk();

        $this->assertDatabaseMissing('books', ['id' => $book->id]);
        $this->deleteJson("/api/books/{$book->id}")->assertNotFound();
    }
}