# Seed Demo PhotoOps

Data demo untuk presentasi dan uji manual. PhotoOps adalah proyek PBL akademik, bukan sistem resmi Nicio Studio.
Semua nama orang, klien, dan vendor adalah fiktif; email memakai domain `photoops.test`.

## File

Satu sumber data (`isi_seed_demo.sql`) dipakai oleh development lokal, Supabase, dan skrip reset.

| File | Fungsi | Mengubah database? |
| --- | --- | --- |
| `../002_seed_demo.sql` | Pembungkus untuk database **kosong**: `BEGIN` → isi → validasi → `COMMIT` | Ya |
| `../supabase/03_seed_demo.sql` | Langkah 3 runbook Supabase; memanggil `../002_seed_demo.sql` | Ya |
| `isi_seed_demo.sql` | Isi data (tanpa `BEGIN`/`COMMIT`; tidak dijalankan langsung) | Ya |
| `validasi_seed_demo.sql` | 37 pemeriksaan (V01–V37); satu gagal → seluruh transaksi batal | Tidak |
| `reset_seed_demo.sql` | Database yang **sudah berisi** data: kosongkan 16 tabel bisnis (+ `sesi_php`), isi ulang, validasi, cek struktur dan hak akses, `COMMIT` | Ya (destruktif) |
| `sidik_data.sql` | Sidik jari READ-ONLY (md5 data per tabel, sequence, objek, constraint, pemilik/ACL) untuk verifikasi backup | Tidak |
| `../supabase/buat_sandi_demo.php` | Kata sandi acak untuk akun demo (`--schema=photoops` bawaan, `--schema=public` untuk lokal) | Ya (lewat psql) |

## Isi data

- **9 akun**:
  - 1 Admin: `fiki.cantik`.
  - 2 Petugas Inventaris: `bams.nyo` dan `wulan.p`.
  - 6 User/Kru: `rizky.p`, `sari.dewi`, `bagas.s`, `dimas.a`, `nina.k`, serta `yoga.p` yang **Nonaktif**.
- **5 kategori, 50 unit**: kondisi Baik 38, Maintenance 5, Rusak 4, Hilang 3; 3 unit Nonaktif. Lima unit Tersedia
  (satu per kategori: CAM-006, LNS-009, LGT-003, STD-006, MEM-006) untuk demo menambah kebutuhan dan alokasi baru,
  misalnya di PRJ-012 yang masih Draf.
- **5 preset, 12 proyek** dengan seluruh status (Draf, Dijadwalkan, Berlangsung, Selesai, Dibatalkan), 60 kebutuhan,
  72 alokasi (Studio, Rental dengan semua tahap vendor, Milik Kru).
- **Persiapan**: belum dimulai, sebagian, lewat batas, dikonfirmasi, dibuka kembali lalu dikonfirmasi ulang.
- **12 transaksi** (termasuk pengembalian sebagian), **8 insiden** (Rusak, Masalah Teknis, Hilang yang masih
  ditangani, "Tidak Ditemukan", dan "Ditemukan" lewat transaksi Kembali nyata), **2 recheck lapangan**, 226 riwayat.

### Tanggal acuan

Semua tanggal dihitung relatif terhadap **tanggal acuan A** (bawaan: hari ini Asia/Jakarta; tetap:
`-v tanggal_acuan=YYYY-MM-DD`). Seluruh kejadian tercatat sebelum A. Proyek tersebar di bulan lalu, bulan ini, dan
bulan depan; batas persiapan selalu H-1 pukul 20.00.

Aplikasi menghitung status dari tanggal "hari ini". Agar tampilan sama dengan hari seed, jalankan aplikasi pada tanggal
A atau set `PHOTOOPS_TANGGAL_DEMO=<A>`; tanpa itu status bergeser seiring hari. Untuk demo di hari lain, reset dengan
`tanggal_acuan` hari itu.

| Proyek | Jadwal | Keadaan pada A |
| --- | --- | --- |
| PRJ-010 Company Profile Arunika | acara A 13.00–17.00, batas A-1 20.00 | **Lewat batas**: checklist 2/4, 2 alokasi masih Direncanakan, 2 unit kebutuhan belum dialokasikan |
| PRJ-008 Wedding Reza & Putri | acara A+1, batas A 20.00 | **Mendekati batas** (kurang dari 48 jam), checklist 4/8 |
| PRJ-009 Gathering Corporate | acara A+2, batas A+1 20.00 | **Siap**: dikonfirmasi sebelum batas |

Keadaan ini dinilai aplikasi dari data (`persiapan_proyek()`), tanpa label khusus. V37 memastikan hanya PRJ-010 yang
lewat batas sepanjang hari A.

## Seed demo vs fixture regression test

|  | Seed demo (folder ini) | Fixture uji (`../pendukung/002_fixture_uji.sql`) |
| --- | --- | --- |
| Dipakai untuk | Presentasi dan uji manual (lokal, Supabase) | Regression test otomatis (`tests/*.php`) |
| Database | `photoops_si3_dev`, Supabase `photoops` | `photoops_si3_test` (dimuat `reset_db_uji.sql`) |
| Tanggal | Relatif terhadap tanggal acuan | Tetap |
| Kata sandi | Tidak ada (penanda, diatur sesudahnya) | Kata sandi uji yang diketahui |

Suite uji bergantung pada isi tetap fixture. Jangan mengubah fixture untuk keperluan demo, dan jangan memuat fixture
ke database demo.

## Pengaman sebelum reset

`reset_seed_demo.sql` menghapus seluruh data bisnis di schema target. Sebelum menjalankannya:

1. Dapatkan persetujuan terpisah. Database development dan Supabase Production tidak pernah direset tanpa izin.
2. Buat backup dan **uji restore**: sidik `sidik_data.sql` dari database sumber dan hasil restore harus identik.
3. Sebutkan target secara eksplisit: `target_db`, `target_schema`, dan `konfirmasi` (harus sama dengan `target_db`).

Skrip berjalan dalam satu transaksi dan menolak berjalan bila database atau schema tidak cocok, salah satu dari 16 tabel
tidak ada, atau ada foreign key dari tabel lain. Yang disentuh hanya 16 tabel bisnis dan `sesi_php`
(`TRUNCATE … RESTART IDENTITY` tanpa `CASCADE`). Sebelum `COMMIT`, skrip memastikan struktur, constraint, index, view,
kepemilikan, dan hak akses tidak berubah, serta role aplikasi (`app_role`) tetap memenuhi FIX-10. Bila satu langkah
gagal, tidak ada yang berubah; backup hanya diperlukan untuk membatalkan reset yang sudah `COMMIT`.

## Development lokal (`photoops_si3_dev`, schema `public`)

Database kosong:

```powershell
psql -h localhost -U postgres -d photoops_si3_dev -v ON_ERROR_STOP=1 -f database/002_seed_demo.sql
```

Database yang sudah berisi data:

1. Backup dan uji restore (PowerShell, dari folder proyek):

   ```powershell
   $BIN = 'D:\PostgreSQL 17\bin'
   $DIR = Join-Path $env:USERPROFILE ("PhotoOps-backup\dev-" + (Get-Date -Format 'yyyyMMdd-HHmmss'))
   New-Item -ItemType Directory -Path $DIR | Out-Null
   & "$BIN\psql.exe" -h localhost -U postgres -d photoops_si3_dev -X -v ON_ERROR_STOP=1 -v skema=public -f database/demo/sidik_data.sql | Out-File "$DIR\sidik_sebelum.txt" -Encoding utf8
   & "$BIN\pg_dump.exe" -h localhost -U postgres -Fc -d photoops_si3_dev -f "$DIR\photoops_si3_dev.dump"
   & "$BIN\psql.exe" -h localhost -U postgres -d postgres -X -v ON_ERROR_STOP=1 -c "CREATE DATABASE photoops_si3_backupuji TEMPLATE template0 ENCODING 'UTF8'"
   & "$BIN\pg_restore.exe" -h localhost -U postgres --exit-on-error --single-transaction -d photoops_si3_backupuji "$DIR\photoops_si3_dev.dump"
   & "$BIN\psql.exe" -h localhost -U postgres -d photoops_si3_backupuji -X -v ON_ERROR_STOP=1 -v skema=public -f database/demo/sidik_data.sql | Out-File "$DIR\sidik_restore.txt" -Encoding utf8
   if (Compare-Object (Get-Content "$DIR\sidik_sebelum.txt") (Get-Content "$DIR\sidik_restore.txt")) { throw 'BACKUP TIDAK TERVERIFIKASI: sidik berbeda. Jangan reset.' } else { 'BACKUP TERVERIFIKASI' }
   & "$BIN\psql.exe" -h localhost -U postgres -d postgres -X -c "DROP DATABASE photoops_si3_backupuji"
   ```

   Lanjut hanya bila tercetak `BACKUP TERVERIFIKASI`.

2. Reset dan isi ulang:

   ```powershell
   & 'D:\PostgreSQL 17\bin\psql.exe' -h localhost -U postgres -d photoops_si3_dev -v ON_ERROR_STOP=1 `
     -v target_db=photoops_si3_dev -v target_schema=public -v konfirmasi=photoops_si3_dev `
     -v app_role=photoops_si3_app -f database/demo/reset_seed_demo.sql
   ```

3. Atur kata sandi akun yang dicetak sebagai `username_perlu_sandi` (lihat [Kata sandi akun demo](#kata-sandi-akun-demo)).

## Supabase (schema `photoops`)

- **Schema kosong**: ikuti runbook `../supabase/README.md` (langkah 3 = `03_seed_demo.sql`).
- **Sudah berisi data**: hanya dengan review, backup terverifikasi (`backup_photoops.ps1` di luar repository, pg_dump
  PG 17, uji restore, sidik DATA/STRUKTUR/HAK identik), dan persetujuan eksplisit. Jalankan sebagai `postgres` lewat
  Session Pooler; password diminta psql, jangan ditulis di perintah:

  ```powershell
  & $PSQL $ADMIN -v ON_ERROR_STOP=1 -v target_db=postgres -v target_schema=photoops -v konfirmasi=postgres `
    -v app_role=photoops_app -f database/demo/reset_seed_demo.sql
  ```

  Schema `auth`, `storage`, dan `public` tidak disentuh. Semua sesi login berakhir.

Sesudahnya atur kata sandi akun bertanda, lalu verifikasi:
`& $PSQL $ADMIN -v ON_ERROR_STOP=1 -f database/supabase/05_verifikasi.sql` harus menghasilkan 23 baris `OK`.
Bila tampilan harus tetap seperti hari reset, set `PHOTOOPS_TANGGAL_DEMO` di environment Vercel.

## Kata sandi akun demo

Seed tidak berisi kata sandi maupun hash yang bisa dipakai login. Akun baru mendapat penanda `!seed-demo:belum-diatur`
(tidak bisa login) sampai kata sandinya diatur:

```powershell
# Lokal
php database/supabase/buat_sandi_demo.php --schema=public <username …> | & 'D:\PostgreSQL 17\bin\psql.exe' -h localhost -U postgres -d photoops_si3_dev -v ON_ERROR_STOP=1
# Supabase
php database/supabase/buat_sandi_demo.php <username …> | & $PSQL $ADMIN -v ON_ERROR_STOP=1
```

Tanpa daftar username, kesembilan akun diberi kata sandi baru. Daftar kata sandi tampil sekali di layar (STDERR);
simpan di password manager, jangan di repository atau chat.

Saat reset, hash bcrypt hanya dipertahankan bila **username dan peran** sebelum reset sama dengan akun seed. Username
dengan peran berbeda, hash seed lama yang diketahui umum, penanda, dan username baru mendapat penanda. Username lama
yang tidak ada di seed hilang bersama hash-nya.

## Regression test

Dijalankan pada database uji `photoops_si3_test` (dibuat ulang dari fixture), tidak pernah pada database demo:

```powershell
php tests/jalankan_uji.php --reset
& 'D:\PostgreSQL 17\bin\psql.exe' -h localhost -U postgres -d photoops_si3_test -f database/pendukung/005_uji_integritas.sql
```

Bila `psql` tidak ada di PATH, set `$env:PHOTOOPS_PSQL = 'D:\PostgreSQL 17\bin\psql.exe'` sebelum menjalankan runner.
Setiap baris hasil `005_uji_integritas.sql` diawali `LULUS` atau `GAGAL`; pesan `ERROR` di bagian B memang disengaja.

Seed demo divalidasi otomatis oleh `validasi_seed_demo.sql` setiap kali dimuat; untuk mengujinya tanpa menyentuh
database development, muat `002_seed_demo.sql` ke database uji kosong yang terpisah.
