# Checklist Kasus Uji insomnia

Jalankan sendiri di **Insomnia Desktop** (Cloud Agent tidak bisa mengakses `127.0.0.1`).
Isi kolom **Hasil aktual** dan **Lolos/Gagal** berdasarkan yang benar-benar Anda lihat.
Jangan mengubah log atau screenshot setelah diambil.

## Persiapan

1. `php artisan serve` berjalan; database sudah `php artisan migrate`.
2. Buat koleksi **Katalog Buku T3**, variabel koleksi `base_url` = `http://127.0.0.1:8000`.
3. Header koleksi: `Accept: application/json`.
4. Beri jeda sekitar satu menit antar-sinkronisasi agar throttle (10/menit) tidak terpicu.

## A. CRUD lokal

| ID | Request | Body | Harapan | Hasil aktual | Lolos/Gagal | Screenshot |
|---|---|---|---|---|---|---|
| A1 | POST `{{base_url}}/api/books` | `{"title":"Buku Uji","author_name":"Penulis","first_publish_year":2024}` | 201, `data.title` = Buku Uji | | | |
| A2 | POST `{{base_url}}/api/books` | `{"author_name":"Tanpa Judul"}` | 422, error `title` | | | |
| A3 | POST `{{base_url}}/api/books` ×2 | `{"title":"X","external_id":"uji-1"}` (kirim dua kali) | Pertama 201, kedua 422 (`external_id` unik) | | | |
| A4 | GET `{{base_url}}/api/books` | – | 200, array `data` | | | |
| A5 | GET `{{base_url}}/api/books/{id}` | – | 200 | | | |
| A6 | GET `{{base_url}}/api/books/999999` | – | 404 | | | |
| A7 | PUT `{{base_url}}/api/books/{id}` | `{"title":"Judul Diubah"}` | 200, judul berubah | | | |
| A8 | PUT `{{base_url}}/api/books/{id}` | `{"title":""}` | 422 | | | |
| A9 | DELETE `{{base_url}}/api/books/{id}` | – | 200 | | | |
| A10 | DELETE (id yang sama lagi) | – | 404 | | | |

## B. Sinkronisasi Open Library (API asli)

| ID | Request | Body | Harapan | Hasil aktual | Lolos/Gagal | Screenshot |
|---|---|---|---|---|---|---|
| B1 | POST `{{base_url}}/api/books/sync` | `{"q":"laravel","limit":5}` | 200; `total_fetched` > 0; `error_message` null | | | |
| B2 | Ulangi B1 | sama | 200; tidak ada duplikasi; `total_updated` 0 bila data sumber tidak berubah | | | |
| B3 | GET `{{base_url}}/api/sync-logs` | – | 200; log B1 dan B2 tercatat | | | |
| B4 | GET `{{base_url}}/api/sync-logs/{id}` | – | 200; `books` terisi untuk sync yang menyisipkan/memperbarui | | | |
| B5 | PUT salah satu buku hasil sync (ubah `title`), lalu ulangi B1, lalu GET buku tersebut | `{"title":"Edit Lokal"}` | Judul tetap `Edit Lokal` (tidak tertimpa) | | | |
| B6 | POST sync dengan `synced_at` palsu, lalu GET `/api/books` | `{"q":"laravel","limit":5,"synced_at":"2099-01-01"}` | `synced_at` buku tidak berisi 2099 | | | |
| B7 | POST sync body tidak valid | `{"limit":999}` | 422 | | | |
| B8 | POST sync saat internet dimatikan | `{"q":"laravel","limit":5}` | 502; tanpa field `error`; `error_message` ringkasan; detail ada di `laravel.log`. Catat juga lama respons (±beberapa detik karena retry) | | | |
| B9 | POST sync 11 kali beruntun | `{"limit":999}` | 10 pertama 422, ke-11 429 (throttle aplikasi sendiri) | | | |

Catatan: waktu pada respons berformat UTC (`…Z`); Indonesia Barat = UTC+7.

## C. Tidak dapat diuji di insomnia terhadap API asli

HTTP 429 dari Open Library, `Retry-After`, dan timeout sulit dipicu secara wajar tanpa
membanjiri layanan publik. Kasus ini dibuktikan lewat simulasi `Http::fake()` pada
`tests/Feature/BookSyncTest.php` (`php artisan test --testdox`). Tulis di laporan bahwa
bukti ini **simulasi**, bukan hasil dari API asli.

## D. Ekspor bukti

1. Setelah semua request dijalankan, simpan respons penting lewat **Save Response → Save as example**.
2. Ekspor koleksi: **… → Export → Collection v2.1** → simpan sebagai
   `docs/insomnia/katalog-buku.insomnia_collection.json`.
3. Jalankan **Run collection** bila perlu, lalu screenshot ringkasan hasil.
4. Pastikan isi berkas ekspor tidak memuat data pribadi atau token, lalu commit.