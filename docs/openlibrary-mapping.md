# Dokumentasi Open Library Search API

## 1. Endpoint

- **Method:** `GET`
- **URL:** `https://openlibrary.org/search.json`
- **Contoh:** `https://openlibrary.org/search.json?q=laravel&limit=5&fields=key,title,author_name,first_publish_year,last_modified_i`
- **Autentikasi:** tidak ada. Permintaan sebaiknya diidentifikasi lewat header `User-Agent`
  yang memuat nama aplikasi dan email kontak.

## 2. Parameter yang dipakai aplikasi

| Parameter | Keterangan | Nilai dari aplikasi |
|---|---|---|
| `q` | Kata kunci pencarian | Dari body `q` (default `laravel`, maks. 100 karakter) |
| `limit` | Jumlah hasil pada `docs` | Dari body `limit` (default 10, 1–50) |
| `fields` | Field yang dikembalikan | `key,title,author_name,first_publish_year,last_modified_i` |

Aplikasi memakai `fields` karena Open Library membatasi field bawaan pada `search.json`;
field yang tidak diminta bisa tidak ikut dikembalikan. `last_modified_i` dibutuhkan untuk
aturan konflik last-write-wins.

## 3. Format respons (ringkas)

Objek JSON berisi antara lain `numFound`, `start`, dan array `docs`. Setiap elemen `docs`
memuat field yang diminta pada `fields`. `last_modified_i` berupa angka Unix timestamp (detik, UTC).

> **Catatan sampel:** `docs/samples/openlibrary_laravel.json` diambil **tanpa** parameter
> `fields`, sehingga belum memuat `last_modified_i`. Ambil sampel baru sendiri dari URL pada
> bagian 1, simpan sebagai `docs/samples/openlibrary_laravel_fields.json`, dan jangan
> mengubah isinya.

## 4. Batas laju dan penanganan error

Batas laju Open Library: sekitar **1 request/detik** untuk permintaan tanpa identitas dan
sekitar **3 request/detik** bila menyertakan `User-Agent` beserta email kontak
(lihat <https://openlibrary.org/developers/api>; periksa kembali angkanya di halaman
tersebut sebelum mengutipnya di laporan). Aplikasi mengirim `User-Agent`
`KatalogBukuLaravel/1.0 (<OPENLIBRARY_CONTACT_EMAIL>)` dan hanya memanggil API satu kali
per sinkronisasi.

| Kondisi | Penanganan |
|---|---|
| Timeout (koneksi 5 detik, total 10 detik) atau gangguan jaringan | Dicoba ulang |
| HTTP 429 | Dicoba ulang; header `Retry-After` dihormati bila ≤ 10 detik, jika lebih lama langsung gagal |
| HTTP 5xx | Dicoba ulang |
| HTTP 4xx lain | Tidak dicoba ulang |

Total 3 percobaan (1 awal + 2 ulang) dengan backoff 2 detik lalu 4 detik. Setelah gagal,
`sync_logs.error_message` diisi ringkasan, misalnya:

- `Open Library membalas HTTP 429 (batas laju terlampaui).`
- `Gagal terhubung ke Open Library: <pesan cURL>`
- `Terjadi kesalahan internal saat memproses data sinkronisasi.`

Detail exception lengkap ditulis ke `storage/logs/laravel.log`.

## 5. Pemetaan field `docs[]` ke tabel `books`

| Kolom `books` | Field Open Library | Aturan dan edge case |
|---|---|---|
| `external_id` | `key` (work key, mis. `/works/OL…W`) | Kunci unik deduplikasi. Dokumen tanpa `key` dilewati |
| `title` | `title` | Dipotong 255 karakter. Jika kosong: `Tanpa Judul` pada data baru; pada pembaruan, judul lokal dipertahankan |
| `author_name` | `author_name` (array) | Elemen dibersihkan lalu digabung `, `. Kosong/tidak ada → `null`. Kolom bertipe `text` |
| `first_publish_year` | `first_publish_year` | `integer`, atau `null` bila tidak tersedia |
| `synced_at` | — (waktu server) | Waktu penulisan terakhir (UTC). Dipakai sebagai pembanding last-write-wins |
| `last_sync_log_id` | — | ID `sync_logs` yang terakhir menyisipkan/memperbarui buku ini |
| — | `last_modified_i` | Tidak disimpan; hanya pembanding terhadap `synced_at` lokal |

Penyisipan dan pembaruan satu sinkronisasi dijalankan dalam satu transaksi database.

## 6. Aturan konflik last-write-wins

1. `external_id` belum ada → buku disisipkan.
2. `external_id` sudah ada → bandingkan `last_modified_i` (sumber) dengan `synced_at` (lokal).
3. Sumber **lebih baru** → data lokal diperbarui dan `synced_at` diisi waktu sekarang.
4. Sumber **lebih lama atau sama** → data lokal dibiarkan.
5. `last_modified_i` tidak tersedia pada data yang sudah ada → data lokal dibiarkan.

Edit lokal lewat `PUT/PATCH /api/books/{id}` juga mengisi `synced_at` dengan waktu sekarang,
sehingga edit tersebut dianggap lebih baru daripada data sumber yang tidak berubah.

## 7. Tabel `sync_logs`

| Kolom | Isi |
|---|---|
| `started_at` / `finished_at` | Waktu mulai dan selesai (UTC), terisi pada sinkronisasi sukses maupun gagal |
| `total_fetched` | Jumlah dokumen pada `docs` |
| `total_inserted` | Jumlah buku baru |
| `total_updated` | Jumlah buku yang benar-benar diperbarui |
| `error_message` | `null` bila sukses; ringkasan error bila gagal |

Bila sinkronisasi gagal, ketiga angka total bernilai 0 karena transaksi dibatalkan.