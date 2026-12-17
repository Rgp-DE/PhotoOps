# PhotoOps

**Sistem Manajemen Inventori dan Operasional Project Studio Fotografi Berbasis Web**

![PHP](https://img.shields.io/badge/PHP-8.4-777BB4?logo=php&logoColor=white)
![PostgreSQL](https://img.shields.io/badge/PostgreSQL-17-4169E1?logo=postgresql&logoColor=white)
![Supabase](https://img.shields.io/badge/Supabase-Database-3FCF8E?logo=supabase&logoColor=white)
![JavaScript](https://img.shields.io/badge/JavaScript-Vanilla-F7DF1E?logo=javascript&logoColor=black)
![Docker](https://img.shields.io/badge/Docker-Apache-2496ED?logo=docker&logoColor=white)
![Vercel](https://img.shields.io/badge/Vercel-Deployment-000000?logo=vercel&logoColor=white)

- **Mitra studi kasus:** Nicio Studio, Malang
- **Aplikasi:** [photoops-mocha.vercel.app](https://photoops-mocha.vercel.app) (memerlukan akun)

## Daftar Isi

- [Tentang PhotoOps](#tentang-photoops)
- [Fitur Utama](#fitur-utama)
- [Hak Akses Pengguna](#hak-akses-pengguna)
- [Alur Operasional](#alur-operasional)
- [Technology Stack](#technology-stack)
- [Struktur Repository](#struktur-repository)
- [Database](#database)
- [Instalasi dan Penggunaan](#instalasi-dan-penggunaan)
- [Tim Pengembang](#tim-pengembang)

## Tentang PhotoOps

Setiap proyek fotografi membutuhkan kamera, lensa, lampu, dan perlengkapan lain dalam kombinasi yang berbeda. Barangnya bisa berasal dari inventaris studio, vendor rental, atau milik kru. Bila jadwal proyek dan catatan perlengkapan dikelola terpisah, studio sulit memastikan unit mana yang tersedia, siapa yang membawanya, dan apakah semuanya sudah kembali.

PhotoOps menghubungkan inventaris dengan jadwal, tim, dan kebutuhan setiap proyek dalam satu aplikasi. Perlengkapan dapat ditelusuri sejak direncanakan, disiapkan, dan dibawa ke lokasi sampai dikembalikan ke studio.

Aplikasi ini dikembangkan sebagai proyek akademik Project-Based Learning (PBL) dengan Nicio Studio sebagai mitra studi kasus, dan bukan sistem resmi Nicio Studio.

## Fitur Utama

| Fitur | Keterangan |
| --- | --- |
| Dashboard dan kalender proyek | Ringkasan kondisi operasional sesuai role, dilengkapi kalender bulanan jadwal proyek. |
| Proyek dan penugasan tim | Pengelolaan data, jadwal, dan status proyek, serta penunjukan PIC dan kru. |
| Inventaris perlengkapan | Pencatatan setiap unit fisik dengan kode unik, kategori, kondisi, dan status pemakaian. |
| Preset perlengkapan | Daftar kebutuhan yang sering dipakai, untuk mengisi kebutuhan proyek dengan cepat. |
| Kebutuhan proyek | Perencanaan jenis dan jumlah perlengkapan yang diperlukan setiap proyek. |
| Alokasi dari tiga sumber | Pemenuhan kebutuhan dari Studio, Rental, atau Milik Kru. Satu unit Studio hanya dapat terikat pada satu alokasi yang belum selesai. |
| Persiapan H-1 | Checklist dan konfirmasi kesiapan barang, dengan batas waktu satu hari sebelum proyek pukul 20.00 WIB. |
| Serah terima | Pencatatan barang keluar dan pengembalian, yang dapat dilakukan bertahap beserta kondisi barangnya. |
| Recheck lapangan | Pemeriksaan keberadaan barang oleh PIC sebelum meninggalkan lokasi proyek. |
| Insiden dan kehilangan | Pelaporan unit Studio yang rusak, bermasalah, atau hilang sampai kasusnya selesai. |
| Pengguna dan riwayat aktivitas | Pengelolaan akun serta catatan perubahan data penting di dalam sistem. |

## Hak Akses Pengguna

PhotoOps memiliki tiga role login.

| Role | Akses utama |
| --- | --- |
| **Admin** | Mengelola proyek, penugasan tim, dan akun pengguna, serta memantau operasional. Admin juga memiliki seluruh akses Petugas Inventaris dan berwenang menutup kasus kehilangan yang barangnya tidak ditemukan. |
| **Petugas Inventaris** | Melihat semua proyek serta mengelola inventaris, preset, kebutuhan, alokasi, rental, persiapan, serah terima, dan insiden. Dapat melihat riwayat aktivitas. |
| **User/Kru** | Melihat dashboard, kalender, dan informasi proyek yang ditugaskan kepadanya. |

**PIC bukan role login tersendiri.** PIC adalah User/Kru yang ditunjuk sebagai penanggung jawab suatu proyek, sehingga kewenangan tambahannya hanya berlaku pada proyek tersebut:

- Menambah kebutuhan perlengkapan, secara manual atau dari preset, serta mengubah atau menghapus kebutuhan yang belum memiliki alokasi aktif. Kewenangan ini berakhir setelah ada barang proyek yang tercatat keluar.
- Mengisi dan mengonfirmasi recheck lapangan. Tindakan ini hanya dapat dilakukan oleh PIC.

## Alur Operasional

```mermaid
flowchart LR
    A[Pembuatan Proyek dan Tim] --> B[Penentuan Kebutuhan]
    B --> C[Alokasi Perlengkapan]
    C --> D[Persiapan H-1]
    D --> E[Serah Terima Keluar]
    E --> F[Pengembalian]
    E -. jika diperlukan .-> G[Recheck Lapangan]
    G -.-> F
    F --> H[Penyelesaian Proyek]
```

Barang baru dapat dicatat keluar setelah persiapan dikonfirmasi. Recheck lapangan membantu PIC memastikan barang lengkap sebelum pulang, tetapi tidak menggantikan pencatatan pengembalian.

Apabila unit Studio rusak atau hilang, sistem menyediakan pelaporan dan penanganan insiden. Proyek baru dapat ditutup setelah semua unit Studio yang keluar sudah kembali atau kasus kehilangannya diselesaikan.

## Technology Stack

| Bagian | Teknologi |
| --- | --- |
| Frontend | HTML, CSS, dan JavaScript tanpa framework |
| Backend | PHP Native 8.4 dengan PDO |
| Database | PostgreSQL 17 |
| Cloud database | Supabase |
| Deployment | Docker (PHP dan Apache) di Vercel |
| Version control | Git dan GitHub |

## Struktur Repository

```text
PhotoOps/
├── assets/            # CSS, JavaScript, dan gambar
├── config/            # Contoh konfigurasi database lokal
├── data/              # Logika bisnis dan akses data setiap modul
├── database/          # Skema, hak akses, dan data demonstrasi
│   ├── demo/          # Isi dan dokumentasi data demonstrasi
│   ├── migrasi/       # Pembaruan skema untuk database yang sudah berjalan
│   ├── pendukung/     # Skrip pendukung database lokal
│   └── supabase/      # Skrip dan panduan database Supabase
├── docker/            # Konfigurasi Apache, PHP, dan panduan deployment
├── includes/          # Koneksi, sesi, hak akses, dan layout bersama
├── pages/             # Halaman aplikasi
├── partials/          # Modal dan komponen tampilan
├── tests/             # Skrip pengujian
├── index.php          # Halaman masuk
├── dashboard.php      # Pengarah ke dashboard sesuai role
├── Dockerfile         # Definisi image aplikasi
└── vercel.json        # Konfigurasi Vercel
```

## Database

PostgreSQL menjadi basis data terpusat untuk akun, proyek, inventaris, alokasi, serah terima, insiden, dan riwayat aktivitas. Skemanya terdiri dari 16 tabel bisnis. Pada lingkungan cloud, database berjalan di Supabase dengan satu tabel tambahan untuk menyimpan sesi login.

Tersedia data demonstrasi berisi 9 akun, 50 unit perlengkapan dalam 5 kategori, 5 preset, dan 12 proyek dengan berbagai status. Nama orang, klien, dan vendor di dalamnya fiktif.

Dokumentasi terkait:

- [Data demonstrasi dan database lokal](database/demo/README.md)
- [Penyiapan database Supabase](database/supabase/README.md)
- [Deployment Docker dan Vercel](docker/README.md)

## Instalasi dan Penggunaan

### 1. Prasyarat

- Git
- PHP 8.4 dengan ekstensi `pdo_pgsql` dan `mbstring`
- PostgreSQL 17, dengan `psql` tersedia di `PATH`

### 2. Clone repository

```bash
git clone https://github.com/Rgp-DE/PhotoOps.git
cd PhotoOps
```

### 3. Konfigurasi database

Langkah ini untuk instalasi baru. Buat database `photoops_si3_dev` dan role `photoops_si3_app`, lalu tentukan password role tersebut saat diminta:

```bash
psql -h localhost -U postgres -d postgres -v ON_ERROR_STOP=1 -f database/pendukung/000_setup.sql
psql -h localhost -U postgres -d postgres -c "\password photoops_si3_app"
```

Salin contoh konfigurasi, kemudian isi `password` di `config/database.local.php` dengan password yang baru dibuat. Berkas ini diabaikan Git dan tidak boleh di-commit.

```bash
cp config/database.example.php config/database.local.php
```

### 4. Persiapan data awal

Jalankan berurutan untuk membuat tabel, memuat data demonstrasi, dan memberikan hak akses kepada aplikasi:

```bash
psql -h localhost -U postgres -d photoops_si3_dev -v ON_ERROR_STOP=1 -f database/001_schema.sql
psql -h localhost -U postgres -d photoops_si3_dev -v ON_ERROR_STOP=1 -f database/002_seed_demo.sql
psql -h localhost -U postgres -d photoops_si3_dev -v ON_ERROR_STOP=1 -f database/pendukung/003_hak_akses.sql
```

Akun demonstrasi belum memiliki password. Buat password acak dengan perintah berikut:

```bash
php database/supabase/buat_sandi_demo.php --schema=public | psql -h localhost -U postgres -d photoops_si3_dev -v ON_ERROR_STOP=1
```

Daftar username dan password hanya ditampilkan sekali di terminal. Simpan di tempat yang aman.

### 5. Menjalankan aplikasi

```bash
php -S localhost:8000
```

Server bawaan PHP ini hanya untuk penggunaan lokal. Untuk deployment, ikuti [panduan Docker dan Vercel](docker/README.md).

### 6. Mengakses aplikasi

Buka [http://localhost:8000](http://localhost:8000), lalu masuk dengan salah satu akun dari langkah 4. Dashboard yang tampil menyesuaikan role akun.

Status persiapan dan jadwal dihitung dari tanggal hari ini, sehingga tampilannya berubah seiring waktu. Untuk mempertahankan tanggal tertentu saat presentasi, lihat pengaturan `PHOTOOPS_TANGGAL_DEMO` di [dokumentasi data demonstrasi](database/demo/README.md).

## Tim Pengembang

PhotoOps dikembangkan secara berkelompok sebagai proyek akademik PBL. Daftar kontributor tersedia di [halaman Contributors GitHub](https://github.com/Rgp-DE/PhotoOps/graphs/contributors).
