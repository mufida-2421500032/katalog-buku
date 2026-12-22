# Katalog Buku — Integrasi Open Library & Sinkronisasi CRUD

Aplikasi Laravel untuk mengelola katalog buku lokal (CRUD RESTful) yang dapat disinkronkan
dengan **Open Library Search API**. Dibuat untuk tugas **T3 — MKU221505 (CPMK-0705)**,
Universitas Nurul Jadid, TA 2026/2027.

- **Mahasiswa:** Mufida — **NIM:** _2421500032
- **Repositori:** https://github.com/mufida-2421500032/katalog-buku

## Fitur

- CRUD lokal tabel `books` melalui API JSON.
- Sinkronisasi data dari `https://openlibrary.org/search.json` (parameter `q` dan `limit`).
- Kunci deduplikasi: `external_id` = `key` (work key) dari Open Library.
- Aturan konflik **last-write-wins** berbasis `synced_at` (lihat bagian di bawah).
- Penanganan timeout, HTTP 429, dan 5xx dengan retry + backoff (hormati `Retry-After`).
- Seluruh penyimpanan hasil sinkronisasi dalam satu transaksi database.
- Pencatatan setiap sinkronisasi ke tabel `sync_logs`.
- Relasi Eloquent: `SyncLog hasMany Book`, `Book belongsTo SyncLog` (`last_sync_log_id`).
- Pembatasan laju API sendiri (throttle): 60 request/menit, sinkronisasi 10 request/menit per IP.

## Arsitektur

```
Route (routes/api.php)
  └─ Controller
       ├─ Api\BookController          → CRUD books
       └─ Api\BookSyncController      → sync, daftar & detail sync_logs
            └─ Job SyncOpenLibraryBooksJob (dispatchSync)
                 └─ Service OpenLibrarySyncService
                      ├─ HTTP client (timeout, retry, backoff)
                      └─ Model Book / SyncLog (transaksi DB)
```

`dispatchSync` dipilih karena tidak membutuhkan queue worker dan hasilnya langsung
terlihat pada respons API. Retry ditangani di level HTTP client, bukan retry job.

## Instalasi

Prasyarat: PHP 8.3+, Composer, MySQL/MariaDB (atau SQLite), Git.

```bash
git clone <url-repositori>
cd katalog-buku
composer install
cp .env.example .env
php artisan key:generate
```

Atur database di `.env`, lalu isi email kontak untuk User-Agent Open Library:

```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=db_katalog_buku
DB_USERNAME=root
DB_PASSWORD=

OPENLIBRARY_CONTACT_EMAIL=email-anda@contoh.ac.id
```

```bash
php artisan migrate
php artisan serve
```

API berjalan di `http://127.0.0.1:8000`.

## Endpoint

| Method | URL | Keterangan | Status |
|---|---|---|---|
| GET | `/api/books` | Daftar buku | 200 |
| POST | `/api/books` | Tambah buku | 201, 422 |
| GET | `/api/books/{id}` | Detail buku | 200, 404 |
| PUT/PATCH | `/api/books/{id}` | Ubah buku | 200, 404, 422 |
| DELETE | `/api/books/{id}` | Hapus buku | 200, 404 |
| POST | `/api/books/sync` | Sinkronisasi dari Open Library | 200, 422, 429, 500, 502 |
| GET | `/api/sync-logs` | Daftar log sinkronisasi | 200 |
| GET | `/api/sync-logs/{id}` | Detail log beserta buku (relasi) | 200, 404 |

Gunakan header `Accept: application/json`.

**Validasi buku:** `title` wajib (maks. 255); `author_name` opsional (maks. 255);
`first_publish_year` opsional (0–2100); `external_id` opsional dan unik.
`synced_at` dan `last_sync_log_id` diatur server, bukan klien.

**Body sinkronisasi (opsional):** `{ "q": "laravel", "limit": 5 }` — `q` maks. 100 karakter
(default `laravel`), `limit` 1–50 (default 10).

## Aturan sinkronisasi dan konflik

- Buku baru (belum ada `external_id`) → disisipkan (`total_inserted`).
- Buku yang sudah ada → diperbarui **hanya jika** `last_modified_i` dari Open Library
  **lebih baru** daripada `synced_at` lokal (`total_updated`).
- `synced_at` adalah waktu penulisan terakhir (UTC) dan selalu diisi server, baik dari
  sinkronisasi maupun dari edit lokal lewat API. Karena itu edit lokal yang lebih baru
  tidak tertimpa sinkronisasi.
- Data sumber dengan waktu lebih lama atau sama tidak menimpa data lokal.
- Field yang kosong dari sumber tidak menghapus data lokal.

**Keterbatasan:** perubahan di sumber yang terjadi sebelum sinkronisasi terakhir tetapi
baru muncul di indeks pencarian belakangan dapat terlewat.

## Penanganan error

| Kondisi | Perilaku |
|---|---|
| Timeout / gangguan jaringan | Maks. 3 percobaan, jeda 2 dan 4 detik, lalu gagal (502) |
| HTTP 429 / 5xx | Dicoba ulang dengan backoff; `Retry-After` dihormati bila ≤ 10 detik |
| HTTP 4xx lain (mis. 404) | Tidak dicoba ulang (502) |
| Gagal saat menyimpan | Transaksi dibatalkan, tidak ada data parsial (500) |

`sync_logs.error_message` berisi ringkasan aman. Detail lengkap hanya ada di
`storage/logs/laravel.log`.

## Pengujian

```bash
php artisan test --testdox
```

Tes memakai SQLite in-memory (`phpunit.xml`), sehingga tidak menyentuh database MySQL.
Respons Open Library pada tes **disimulasikan** dengan `Http::fake()` — termasuk HTTP 429
dan timeout. Bukti uji terhadap API asli ada pada koleksi insomnia di `docs/insomnia/`
dan dijelaskan dalam laporan. Daftar kasus uji: `docs/api-test-checklist.md`.

## Dokumentasi tambahan

- `docs/openlibrary-mapping.md` — endpoint, parameter, batas laju, dan pemetaan field.
- `docs/api-test-checklist.md` — checklist kasus uji Postman.