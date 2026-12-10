# SLiMS Copy Cataloging Plugin (v1.1.0)

Plugin untuk melakukan salin katalog (*copy cataloging*) secara paralel dari beberapa server OPAC berbasis SLiMS sekaligus dan menyimpannya ke bibliografi lokal.

Dikembangkan oleh: **Ruang Perpustakaan** ([ruangperpustakaan.com](https://ruangperpustakaan.com))

---

Panduan video penggunaan awal: https://youtu.be/J1mpPpfuKyw

## Persyaratan Sistem

- SLiMS 9 Bulian
- PHP 7.4 – 8.3+ dengan ekstensi `curl`, `libxml`, `simplexml`, `fileinfo`, dan `mbstring`

## Langkah Pemasangan (Installation)

1. **Unduh & Ekstrak:**
   Salin atau ekstrak folder plugin ke direktori `plugins/` pada instalasi SLiMS Anda:
   ```text
   plugins/
   └── SLIMS-Copy/
       ├── slims_copy.plugin.php
       ├── index.php
       ├── server_list.inc.php
       └── README.md
   ```
2. **Konfigurasi Daftar Server Target (`server_list.inc.php`):**
   Sesuaikan daftar URL dasar OPAC SLiMS target pada [server_list.inc.php](server_list.inc.php) menggunakan alamat `http://` atau `https://` tanpa akhiran `/index.php`.
3. **Aktivasi di SLiMS:**
   - Masuk ke Admin SLiMS → **Sistem → Plugin**.
   - Cari **SLiMS Copy Cataloging**, lalu ubah statusnya menjadi **Aktif (On)**.

## Cara Penggunaan

1. Buka modul **Bibliografi → SLiMS Copy**.
2. Masukkan kata kunci judul, pengarang, atau ISBN lalu klik **Cari di Semua Server**.
3. Sistem mencari ke seluruh server target secara paralel (`curl_multi`), lalu mengurutkan server yang memiliki hasil di bagian atas.
4. Centang buku yang sesuai dan klik **Simpan Data Terpilih** untuk menyalin metadata bibliografi, pengarang, subjek, serta gambar sampul (bila tersedia) ke database lokal.

## Catatan Pembaruan (v1.1.0)

- Pencarian multi-server paralel via `curl_multi` dengan timeout 6 detik per server.
- Penambahan verifikasi session/IP SLiMS, pemeriksaan hak akses (`bibliography:r/w`), token CSRF, validasi TLS (`CURLOPT_SSL_VERIFYPEER`), sanitasi output HTML, serta validasi MIME gambar sampul.
- Perbaikan penyimpanan sampul buku melalui `Storage::images()` Flysystem SLiMS 9 (prioritas unduhan resolusi penuh `images/docs/` dengan fallback `createthumb.php?width=600`).
- Pemetaan pengarang, subjek, kolom `biblio`, normalisasi URL target (menghindari duplikasi `/index.php/index.php`), serta pembaruan daftar server aktif di `server_list.inc.php`.

Repositori asli: [ferdyferdyan/SLIMS-Copy](https://github.com/ferdyferdyan/SLIMS-Copy)

*Data bibliografi hasil salin katalog tetap perlu ditinjau kembali oleh pustakawan sesuai pedoman pengatalogan perpustakaan masing-masing.*
