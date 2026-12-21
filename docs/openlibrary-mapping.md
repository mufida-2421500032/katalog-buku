# Dokumentasi Open Library Search API

## 1. Endpoint Uji
- **Method:** GET
- **URL Utama:** `https://openlibrary.org/search.json?q=laravel`
- **Contoh Uji Terbatas:** `https://openlibrary.org/search.json?q=laravel&limit=5`
- **Hasil Uji:** Mengembalikan `numFound: 60` dan array `docs` berisi data buku.

## 2. Parameter Query
| Parameter | Keterangan | Contoh |
| :--- | :--- | :--- |
| `q` | Kata kunci pencarian buku | `q=laravel` |
| `limit` | Membatasi jumlah hasil pada `docs` saat pengujian/pengambilan | `limit=5` |
| `offset` / `page` | Mengatur posisi/halaman hasil pencarian (opsional) | `offset=0` |

## 3. Batas Laju (`HTTP 429`) & Penanganan Error
- Jika Open Library merespons dengan status `429 Too Many Requests` atau terjadi *timeout* jaringan, proses sinkronisasi tidak langsung gugur tanpa jejak.
- Sistem melakukan tunggu dan coba ulang (*retry* dengan *backoff*) sesuai konfigurasi, dan mencatat pesan kegagalan ke kolom `error_message` pada tabel `sync_logs`.

## 4. Pemetaan Field JSON (`docs[]`) ke Tabel `books`
| Kolom Tabel `books` | Field JSON Open Library | Contoh Nilai dari Sampel JSON | Aturan Pemetaan & Edge Case |
| :--- | :--- | :--- | :--- |
| `external_id` | `key` | `"/works/OL30423135W"` | Dipetakan sebagai `work_key` dan dijadikan kunci unik (`unique`) agar tidak terjadi duplikasi data |
| `title` | `title` | `"Laravel"`, `"Beginning Laravel"`, `"Laravel Secrets"` | Diambil langsung sebagai judul buku (`string`) |
| `author_name` | `author_name` | `["Sanjib Sinha"]` -> `"Sanjib Sinha"` | Jika array tidak kosong, gabungkan dengan `implode(', ', $doc['author_name'])`; jika tidak ada/kosong, isi `null` |
| `first_publish_year` | `first_publish_year` | `2019` | Disimpan sebagai `integer` (atau `null` jika tidak tersedia) |
| `synced_at` | Waktu sinkronisasi | Timestamp proses sync (`now()`) | Dipakai untuk pencatatan waktu sinkronisasi dan evaluasi aturan konflik *last-write-wins* |