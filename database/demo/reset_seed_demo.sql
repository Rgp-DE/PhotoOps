-- PhotoOps — RESET DATA DEMO: kosongkan 16 tabel bisnis (+ sesi_php bila ada di schema target), isi ulang Seed Demo V2,
-- validasi, lalu COMMIT. Semuanya dalam SATU transaksi: bila satu langkah gagal, tidak ada yang berubah (termasuk sequence).
--
-- PERINGATAN: menghapus SELURUH data bisnis di schema target. JANGAN dijalankan pada database development maupun Supabase
-- Production tanpa persetujuan terpisah, backup yang sudah diverifikasi (backup_photoops.ps1 + uji restore), dan review.
--
-- Wajib menyebut target secara eksplisit (tidak ada nilai bawaan):
--   psql "<koneksi admin>" -v ON_ERROR_STOP=1 \
--        -v target_db=<nama database> -v target_schema=<photoops|public> -v konfirmasi=<nama database> \
--        [-v tanggal_acuan=YYYY-MM-DD] [-v app_role=<role aplikasi>] \
--        -f database/demo/reset_seed_demo.sql
--   Supabase : target_db=postgres target_schema=photoops app_role=photoops_app
--   Lokal    : target_db=photoops_si3_dev target_schema=public app_role=photoops_si3_app
-- konfirmasi harus sama dengan target_db (pengaman salah ketik). app_role (opsional) dipakai untuk memeriksa hak FIX-10.
-- -v uji_rollback=1 : khusus pengujian; memaksa kegagalan sebelum COMMIT untuk membuktikan rollback total.
--
-- Yang disentuh HANYA: 16 tabel bisnis di target_schema (TRUNCATE ... RESTART IDENTITY, tanpa CASCADE) dan tabel sesi_php di
-- schema yang sama (semua sesi login berakhir). Schema lain (auth, storage, public di Supabase, dll.), struktur, constraint,
-- index, view, kepemilikan, dan hak akses (termasuk migrasi 008) tidak diubah; skrip memeriksanya sebelum COMMIT.
-- Kata sandi: hash bcrypt dipertahankan HANYA bila username DAN peran sebelum reset sama dengan akun seed (hash milik akun
-- Kru tidak pernah berpindah ke akun Admin/Petugas bernama sama). Hash seed lama yang diketahui umum dan penanda tidak
-- dipertahankan. Akun lain mendapat penanda '!seed-demo:belum-diatur' (tidak bisa login) sampai buat_sandi_demo.php
-- dijalankan untuk akun itu. Semua sesi (sesi_php) dihapus, jadi tidak ada sesi lama yang terbawa.

\set ON_ERROR_STOP on

\if :{?target_db}
\else
    DO $$ BEGIN RAISE EXCEPTION 'BERHENTI: -v target_db=<nama database> wajib diisi. Tidak ada yang diubah.'; END $$;
\endif
\if :{?target_schema}
\else
    DO $$ BEGIN RAISE EXCEPTION 'BERHENTI: -v target_schema=<photoops|public> wajib diisi. Tidak ada yang diubah.'; END $$;
\endif
\if :{?konfirmasi}
\else
    DO $$ BEGIN RAISE EXCEPTION 'BERHENTI: -v konfirmasi=<nama database> wajib diisi (sama dengan target_db). Tidak ada yang diubah.'; END $$;
\endif

BEGIN;
SET LOCAL lock_timeout = '15s';
SELECT set_config('photoops.reset_target_db', :'target_db', true) AS target_db,
       set_config('photoops.reset_target_schema', :'target_schema', true) AS target_schema,
       set_config('photoops.reset_konfirmasi', :'konfirmasi', true) AS konfirmasi;
\if :{?tanggal_acuan}
SELECT set_config('photoops.tanggal_acuan', :'tanggal_acuan', true) AS tanggal_acuan;
\endif
\if :{?app_role}
SELECT set_config('photoops.reset_app_role', :'app_role', true) AS app_role;
\endif

-- 1. Pengaman target.
DO $$
DECLARE
    db text := current_setting('photoops.reset_target_db');
    sk text := current_setting('photoops.reset_target_schema');
    tabel text[] := ARRAY['pengguna', 'kategori_perlengkapan', 'perlengkapan', 'proyek', 'anggota_proyek', 'preset_perlengkapan',
                          'detail_preset', 'kebutuhan_proyek', 'alokasi_barang', 'persiapan_proyek', 'transaksi_barang',
                          'detail_transaksi', 'laporan_insiden', 'riwayat_aktivitas', 'recheck_lapangan', 'detail_recheck_lapangan'];
    supabase boolean := EXISTS (SELECT 1 FROM pg_namespace WHERE nspname IN ('auth', 'storage'));
    luar text;
BEGIN
    IF current_database() <> db THEN
        RAISE EXCEPTION 'BERHENTI: terhubung ke database %, bukan target %.', current_database(), db;
    END IF;
    IF current_setting('photoops.reset_konfirmasi') <> db THEN
        RAISE EXCEPTION 'BERHENTI: konfirmasi (%) tidak sama dengan target_db (%).', current_setting('photoops.reset_konfirmasi'), db;
    END IF;
    IF sk NOT IN ('photoops', 'public') THEN
        RAISE EXCEPTION 'BERHENTI: target_schema hanya boleh photoops atau public (diterima: %).', sk;
    END IF;
    IF supabase AND sk <> 'photoops' THEN
        RAISE EXCEPTION 'BERHENTI: database Supabase terdeteksi (schema auth/storage ada); hanya schema photoops yang boleh direset.';
    END IF;
    IF (SELECT COUNT(*) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
        WHERE n.nspname = sk AND c.relkind = 'r' AND c.relname = ANY (tabel)) <> 16 THEN
        RAISE EXCEPTION 'BERHENTI: schema % tidak memuat ke-16 tabel PhotoOps.', sk;
    END IF;
    -- TRUNCATE tanpa CASCADE: pastikan tidak ada foreign key dari tabel lain ke 16 tabel ini.
    SELECT string_agg(DISTINCT c.conrelid::regclass::text, ', ') INTO luar
    FROM pg_constraint c
    WHERE c.contype = 'f' AND c.confrelid IN (SELECT ('"' || sk || '"."' || t || '"')::regclass FROM unnest(tabel) t)
      AND c.conrelid NOT IN (SELECT ('"' || sk || '"."' || t || '"')::regclass FROM unnest(tabel) t);
    IF luar IS NOT NULL THEN
        RAISE EXCEPTION 'BERHENTI: ada foreign key dari tabel lain (%) ke tabel PhotoOps; reset dihentikan.', luar;
    END IF;
END $$;

SELECT set_config('search_path', current_setting('photoops.reset_target_schema') || ', pg_catalog', true) AS search_path;

-- 2. Sidik struktur dan hak akses sebelum reset (dibandingkan lagi sebelum COMMIT).
CREATE TEMP TABLE _sidik_awal ON COMMIT DROP AS
SELECT md5(string_agg(x, '|' ORDER BY x)) AS sidik
FROM (
    SELECT 'rel:' || c.relname || ':' || c.relkind::text || ':' || pg_get_userbyid(c.relowner) || ':' || COALESCE(c.relacl::text, '') AS x
    FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = current_setting('photoops.reset_target_schema')
    UNION ALL
    SELECT 'con:' || conrelid::regclass::text || ':' || conname || ':' || pg_get_constraintdef(oid)
    FROM pg_constraint WHERE connamespace = current_setting('photoops.reset_target_schema')::regnamespace
    UNION ALL
    SELECT 'view:' || pg_get_viewdef(to_regclass(current_setting('photoops.reset_target_schema') || '.v_saldo_alokasi'))
) s;

-- 3. Simpan hash kata sandi yang sudah diatur (bukan penanda, bukan hash seed lama), per username dan peran.
CREATE TEMP TABLE _sandi ON COMMIT DROP AS
SELECT username, peran, password_hash FROM pengguna
WHERE password_hash NOT LIKE '!%' AND password_hash <> '$2y$10$WtzkXqUtHElDQBjEbMZC.u1Hk1Y8XZi40sGANzN/8R83h9YMFnN9S';

-- 4. Kosongkan 16 tabel bisnis (satu perintah, tanpa CASCADE; RESTART IDENTITY ikut batal bila transaksi gagal) dan sesi.
TRUNCATE TABLE detail_recheck_lapangan, recheck_lapangan, riwayat_aktivitas, laporan_insiden, detail_transaksi, transaksi_barang,
               persiapan_proyek, alokasi_barang, kebutuhan_proyek, detail_preset, preset_perlengkapan, anggota_proyek, proyek,
               perlengkapan, kategori_perlengkapan, pengguna
    RESTART IDENTITY;

DO $$
BEGIN
    IF to_regclass(current_setting('photoops.reset_target_schema') || '.sesi_php') IS NOT NULL THEN
        EXECUTE format('TRUNCATE TABLE %I.sesi_php', current_setting('photoops.reset_target_schema'));
        RAISE NOTICE 'sesi_php dikosongkan: semua pengguna perlu login ulang.';
    END IF;
END $$;

-- 5. Isi ulang Seed Demo V2.
\ir isi_seed_demo.sql

-- 6. Kembalikan hash kata sandi hanya untuk username DAN peran yang sama.
UPDATE pengguna p SET password_hash = s.password_hash FROM _sandi s WHERE p.username = s.username AND p.peran = s.peran;
SELECT (SELECT COUNT(*) FROM pengguna WHERE password_hash NOT LIKE '!%') AS akun_sandi_dipertahankan,
       (SELECT COUNT(*) FROM pengguna WHERE password_hash LIKE '!%') AS akun_perlu_sandi_baru,
       (SELECT COALESCE(string_agg(username, ' ' ORDER BY id), '-') FROM pengguna WHERE password_hash LIKE '!%') AS username_perlu_sandi;

-- 7. Validasi data, struktur, dan hak akses.
\ir validasi_seed_demo.sql

DO $$
DECLARE
    sk text := current_setting('photoops.reset_target_schema');
    app text := COALESCE(current_setting('photoops.reset_app_role', true), '');
    sidik_akhir text;
BEGIN
    SELECT md5(string_agg(x, '|' ORDER BY x)) INTO sidik_akhir
    FROM (
        SELECT 'rel:' || c.relname || ':' || c.relkind::text || ':' || pg_get_userbyid(c.relowner) || ':' || COALESCE(c.relacl::text, '') AS x
        FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = sk
        UNION ALL
        SELECT 'con:' || conrelid::regclass::text || ':' || conname || ':' || pg_get_constraintdef(oid)
        FROM pg_constraint WHERE connamespace = sk::regnamespace
        UNION ALL
        SELECT 'view:' || pg_get_viewdef(to_regclass(sk || '.v_saldo_alokasi'))
    ) s;
    IF sidik_akhir IS DISTINCT FROM (SELECT sa.sidik FROM _sidik_awal sa) THEN
        RAISE EXCEPTION 'BERHENTI: struktur/kepemilikan/hak akses schema % berubah selama reset.', sk;
    END IF;
    RAISE NOTICE 'OK     struktur, constraint, index, view, kepemilikan, dan hak akses tidak berubah (sidik %)', sidik_akhir;
    IF app <> '' THEN
        IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = app) THEN
            RAISE EXCEPTION 'BERHENTI: role aplikasi % tidak ada.', app;
        END IF;
        IF has_table_privilege(app, sk || '.pengguna', 'DELETE') OR has_table_privilege(app, sk || '.proyek', 'DELETE')
           OR has_table_privilege(app, sk || '.perlengkapan', 'DELETE') OR has_table_privilege(app, sk || '.riwayat_aktivitas', 'DELETE')
           OR has_table_privilege(app, sk || '.recheck_lapangan', 'UPDATE')
           OR NOT has_table_privilege(app, sk || '.pengguna', 'UPDATE') OR NOT has_table_privilege(app, sk || '.v_saldo_alokasi', 'SELECT') THEN
            RAISE EXCEPTION 'BERHENTI: hak role % tidak sesuai FIX-10/008.', app;
        END IF;
        RAISE NOTICE 'OK     hak role % sesuai FIX-10 (tanpa DELETE pengguna/proyek/perlengkapan, riwayat append-only)', app;
    END IF;
END $$;

\if :{?uji_rollback}
DO $$ BEGIN RAISE EXCEPTION 'UJI ROLLBACK: kegagalan dipaksa sebelum COMMIT; seluruh reset harus dibatalkan.'; END $$;
\endif

COMMIT;
\echo 'Reset seed demo selesai. Atur kata sandi akun yang masih bertanda !seed-demo (buat_sandi_demo.php).'
