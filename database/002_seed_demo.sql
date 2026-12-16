-- PhotoOps — Seed Demo V2 untuk database yang tabelnya MASIH KOSONG (development lokal, atau Supabase langkah 3 lewat
-- database/supabase/03_seed_demo.sql). Skrip psql (memakai \ir dan \if), bukan untuk pgAdmin.
--   psql -h localhost -U postgres -d photoops_si3_dev -v ON_ERROR_STOP=1 -f database/002_seed_demo.sql
--   psql ... -v tanggal_acuan=2026-12-16 -f database/002_seed_demo.sql     (tanggal acuan tetap; bawaan: hari ini Asia/Jakarta)
-- Database yang sudah berisi data: gunakan database/demo/reset_seed_demo.sql (perlu persetujuan terpisah).
--
-- Isi data: database/demo/isi_seed_demo.sql. Validasi: database/demo/validasi_seed_demo.sql. Keduanya dijalankan di SATU
-- transaksi: bila satu pemeriksaan gagal, tidak ada data yang tersimpan.
-- Bukan fixture regression test (itu database/pendukung/002_fixture_uji.sql).
-- Setelah seed: atur kata sandi akun demo (database/supabase/buat_sandi_demo.php --schema=public untuk lokal); seed tidak
-- berisi kata sandi atau hash yang bisa dipakai login.

\set ON_ERROR_STOP on

BEGIN;

\if :{?tanggal_acuan}
SELECT set_config('photoops.tanggal_acuan', :'tanggal_acuan', true) AS tanggal_acuan;
\endif

\ir demo/isi_seed_demo.sql
\ir demo/validasi_seed_demo.sql

COMMIT;
