-- PhotoOps x Supabase - langkah 6: verifikasi READ-ONLY setelah langkah 1-5 (termasuk \password).
--   psql "<koneksi admin>" -v ON_ERROR_STOP=1 -f database/supabase/05_verifikasi.sql
-- Setiap pemeriksaan dicetak OK/GAGAL; bila ada yang GAGAL, skrip berakhir dengan error (exit code bukan 0).
-- Angka acuan sama dengan database lokal (32 FK, 14 UNIQUE, 29 CHECK, 17 sequence, 34 index) ditambah tabel sesi_php.
-- FIX-06 (migrasi 006): +1 FK (laporan_insiden.diselesaikan_oleh), +2 CHECK (laporan_insiden.hasil, ck_insiden_kehilangan).
-- FIX-08 (migrasi 007): +2 tabel (recheck_lapangan, detail_recheck_lapangan), +2 sequence identity, +4 FK, +2 UNIQUE, +3 CHECK,
-- +5 index (2 PK, 2 UNIQUE, idx_detail_recheck_alokasi). CHECK aksi riwayat diganti (jumlah tetap).
-- FIX-10 (migrasi 008): hanya hak akses. Role aplikasi tanpa DELETE pada pengguna, proyek, perlengkapan; jumlah objek tetap.

\set ON_ERROR_STOP on
\if :{?app_role}
\else
    \set app_role photoops_app
\endif

BEGIN READ ONLY;
SET LOCAL photoops.app_role = :'app_role';
SET LOCAL client_min_messages = notice;

DO $$
DECLARE
    app text := current_setting('photoops.app_role');
    r record;
    gagal int := 0;
    seed_ada boolean;
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = app) OR to_regclass('photoops.pengguna') IS NULL THEN
        RAISE EXCEPTION 'GAGAL: role % atau schema/tabel photoops belum ada.', app;
    END IF;
    seed_ada := EXISTS (SELECT 1 FROM photoops.pengguna);
    FOR r IN
        WITH objek AS (
            SELECT c.relname, c.relkind, c.relacl, c.reloptions FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'photoops'
        ), kendala AS (
            SELECT c.contype FROM pg_constraint c JOIN pg_namespace n ON n.oid = c.connamespace WHERE n.nspname = 'photoops'
        ), peran AS (
            SELECT * FROM pg_roles WHERE rolname = app
        ), hak_luar AS (
            -- Hak untuk PUBLIC (grantee 0) dan role Data API Supabase pada schema dan objek photoops.
            SELECT a.grantee FROM pg_namespace n, aclexplode(n.nspacl) a WHERE n.nspname = 'photoops'
            UNION ALL
            SELECT a.grantee FROM objek o, aclexplode(o.relacl) a
        )
        SELECT * FROM (VALUES
            ('17 tabel (16 bisnis + sesi_php)', (SELECT COUNT(*) FROM objek WHERE relkind = 'r') = 17,
                (SELECT string_agg(relname, ', ' ORDER BY relname) FROM objek WHERE relkind = 'r')),
            ('view v_saldo_alokasi, security_invoker', EXISTS (SELECT 1 FROM objek WHERE relname = 'v_saldo_alokasi' AND relkind = 'v'
                AND 'security_invoker=true' = ANY (reloptions)), ''),
            ('19 sequence (3 kode dokumen + 16 identity)', (SELECT COUNT(*) FROM objek WHERE relkind = 'S') = 19
                AND (SELECT COUNT(*) FROM objek WHERE relname IN ('seq_kode_proyek', 'seq_kode_transaksi', 'seq_kode_insiden')) = 3,
                (SELECT COUNT(*) FROM objek WHERE relkind = 'S')::text),
            ('36 FOREIGN KEY, 16 UNIQUE, 33 CHECK', (SELECT COUNT(*) FROM kendala WHERE contype = 'f') = 36
                AND (SELECT COUNT(*) FROM kendala WHERE contype = 'u') = 16 AND (SELECT COUNT(*) FROM kendala WHERE contype = 'c') = 33,
                format('FK %s, UNIQUE %s, CHECK %s', (SELECT COUNT(*) FROM kendala WHERE contype = 'f'),
                    (SELECT COUNT(*) FROM kendala WHERE contype = 'u'), (SELECT COUNT(*) FROM kendala WHERE contype = 'c'))),
            ('41 index', (SELECT COUNT(*) FROM objek WHERE relkind = 'i') = 41, (SELECT COUNT(*) FROM objek WHERE relkind = 'i')::text),
            -- RLS tanpa policy membuat role aplikasi (bukan pemilik tabel) melihat 0 baris; event trigger auto-RLS di
            -- Supabase hanya untuk schema public, tetapi tetap dipastikan di sini.
            ('RLS tidak aktif di tabel photoops', NOT EXISTS (SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = 'photoops' AND c.relrowsecurity), ''),
            ('role aplikasi: login, bukan superuser/createrole/createdb/replication/bypassrls',
                (SELECT rolcanlogin AND NOT rolsuper AND NOT rolcreaterole AND NOT rolcreatedb AND NOT rolreplication AND NOT rolbypassrls FROM peran), app),
            ('role aplikasi: search_path photoops, zona waktu Asia/Jakarta',
                (SELECT rolconfig @> ARRAY['search_path=photoops', 'TimeZone=Asia/Jakarta'] FROM peran),
                (SELECT array_to_string(rolconfig, '; ') FROM peran)),
            ('role aplikasi tanpa hak CREATE (DDL) di schema photoops', NOT has_schema_privilege(app, 'photoops', 'CREATE'), ''),
            ('riwayat & transaksi hanya ditambah (tanpa UPDATE/DELETE)',
                has_table_privilege(app, 'photoops.riwayat_aktivitas', 'INSERT') AND NOT has_table_privilege(app, 'photoops.riwayat_aktivitas', 'UPDATE')
                AND NOT has_table_privilege(app, 'photoops.riwayat_aktivitas', 'DELETE') AND NOT has_table_privilege(app, 'photoops.transaksi_barang', 'DELETE')
                AND NOT has_table_privilege(app, 'photoops.detail_transaksi', 'UPDATE'), ''),
            ('hak tabel inti dan sesi_php sesuai', has_table_privilege(app, 'photoops.kebutuhan_proyek', 'DELETE')
                AND has_table_privilege(app, 'photoops.alokasi_barang', 'DELETE') AND NOT has_table_privilege(app, 'photoops.kategori_perlengkapan', 'INSERT')
                AND has_table_privilege(app, 'photoops.sesi_php', 'DELETE') AND has_table_privilege(app, 'photoops.v_saldo_alokasi', 'SELECT')
                AND has_sequence_privilege(app, 'photoops.seq_kode_insiden', 'USAGE'), ''),
            -- FIX-10 (migrasi 008): akun, proyek, dan unit tidak pernah dihapus aplikasi (dinonaktifkan/dibatalkan).
            ('migrasi 008: tanpa DELETE pada pengguna, proyek, perlengkapan (SELECT/INSERT/UPDATE tetap)',
                NOT has_table_privilege(app, 'photoops.pengguna', 'DELETE') AND NOT has_table_privilege(app, 'photoops.proyek', 'DELETE')
                AND NOT has_table_privilege(app, 'photoops.perlengkapan', 'DELETE')
                AND (SELECT bool_and(has_table_privilege(app, 'photoops.' || t, h)) FROM unnest(ARRAY['pengguna', 'proyek', 'perlengkapan']) t,
                     unnest(ARRAY['SELECT', 'INSERT', 'UPDATE']) h), ''),
            ('tidak ada hak untuk PUBLIC/anon/authenticated/service_role di photoops',
                NOT EXISTS (SELECT 1 FROM hak_luar WHERE grantee = 0
                    OR grantee IN (SELECT oid FROM pg_roles WHERE rolname IN ('anon', 'authenticated', 'service_role'))),
                (SELECT COUNT(*) FROM hak_luar WHERE grantee = 0 OR grantee IN (SELECT oid FROM pg_roles WHERE rolname IN ('anon', 'authenticated', 'service_role')))::text),
            -- Seed Demo V2 (database/demo/isi_seed_demo.sql). Data yang dimuat dengan seed sebelum V2 (7 pengguna, 23 unit,
            -- 10 proyek) gagal di sini sampai direset dengan database/demo/reset_seed_demo.sql.
            ('seed demo V2: 9 pengguna (3 peran), 5 kategori, 50 unit, 12 proyek', NOT seed_ada OR (
                (SELECT COUNT(*) FROM photoops.pengguna) = 9 AND (SELECT COUNT(DISTINCT peran) FROM photoops.pengguna) = 3
                AND (SELECT COUNT(*) FROM photoops.kategori_perlengkapan) = 5 AND (SELECT COUNT(*) FROM photoops.perlengkapan) = 50
                AND (SELECT COUNT(*) FROM photoops.proyek) = 12), CASE WHEN seed_ada THEN '' ELSE 'dilewati (belum ada seed)' END),
            ('tidak ada akun dengan kata sandi seed lama', NOT EXISTS (SELECT 1 FROM photoops.pengguna
                WHERE password_hash = '$2y$10$WtzkXqUtHElDQBjEbMZC.u1Hk1Y8XZi40sGANzN/8R83h9YMFnN9S'), 'langkah 4 (buat_sandi_demo.php)'),
            ('tidak ada akun tanpa kata sandi (penanda seed !...)', NOT EXISTS (SELECT 1 FROM photoops.pengguna
                WHERE password_hash LIKE '!%'), 'langkah 4 (buat_sandi_demo.php)'),
            ('sequence kode dokumen sejajar dengan data', NOT seed_ada OR (
                (SELECT last_value FROM photoops.seq_kode_proyek) >= (SELECT MAX(CAST(SUBSTRING(kode FROM 5) AS INTEGER)) FROM photoops.proyek)
                AND (SELECT last_value FROM photoops.seq_kode_transaksi) >= (SELECT MAX(CAST(SUBSTRING(kode FROM 5) AS INTEGER)) FROM photoops.transaksi_barang)
                AND (SELECT last_value FROM photoops.seq_kode_insiden) >= (SELECT MAX(CAST(SUBSTRING(kode FROM 5) AS INTEGER)) FROM photoops.laporan_insiden)), ''),
            -- FIX-06 (migrasi 006).
            ('migrasi 006: kolom penyelesaian insiden dan kolom saldo kehilangan ada', (SELECT COUNT(*) FROM information_schema.columns
                WHERE table_schema = 'photoops' AND ((table_name = 'laporan_insiden' AND column_name IN ('hasil', 'diselesaikan_pada', 'diselesaikan_oleh', 'catatan_selesai'))
                    OR (table_name = 'v_saldo_alokasi' AND column_name IN ('hilang_ditangani', 'hilang_selesai', 'sisa_kewajiban')))) = 7, ''),
            ('saldo alokasi: tidak negatif, sisa = sisa_kewajiban + hilang_selesai', NOT EXISTS (SELECT 1 FROM photoops.v_saldo_alokasi
                WHERE sisa < 0 OR sisa_kewajiban < 0 OR hilang_selesai < 0 OR sisa <> sisa_kewajiban + hilang_selesai), ''),
            ('laporan kehilangan merujuk barang keluar Studio untuk unit dan proyek yang sama', NOT EXISTS (
                SELECT 1 FROM photoops.laporan_insiden i
                LEFT JOIN photoops.detail_transaksi d ON d.id = i.detail_id
                LEFT JOIN photoops.transaksi_barang tb ON tb.id = d.transaksi_id
                LEFT JOIN photoops.alokasi_barang a ON a.id = d.alokasi_id
                LEFT JOIN photoops.kebutuhan_proyek k ON k.id = a.kebutuhan_id
                WHERE i.jenis = 'Hilang' AND (tb.jenis IS DISTINCT FROM 'Keluar' OR a.sumber IS DISTINCT FROM 'Studio'
                    OR a.perlengkapan_id IS DISTINCT FROM i.perlengkapan_id OR i.proyek_id IS DISTINCT FROM k.proyek_id)), ''),
            -- FIX-08 (migrasi 007).
            ('migrasi 007: tabel recheck, aksi riwayat Recheck Lapangan', to_regclass('photoops.recheck_lapangan') IS NOT NULL
                AND to_regclass('photoops.detail_recheck_lapangan') IS NOT NULL AND to_regclass('photoops.idx_detail_recheck_alokasi') IS NOT NULL
                AND (SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname = 'riwayat_aktivitas_aksi_check'
                     AND conrelid = 'photoops.riwayat_aktivitas'::regclass) LIKE '%Recheck Lapangan%', ''),
            ('recheck hanya ditambah (SELECT, INSERT; tanpa UPDATE/DELETE)',
                has_table_privilege(app, 'photoops.recheck_lapangan', 'SELECT') AND has_table_privilege(app, 'photoops.recheck_lapangan', 'INSERT')
                AND has_table_privilege(app, 'photoops.detail_recheck_lapangan', 'SELECT') AND has_table_privilege(app, 'photoops.detail_recheck_lapangan', 'INSERT')
                AND NOT has_table_privilege(app, 'photoops.recheck_lapangan', 'UPDATE') AND NOT has_table_privilege(app, 'photoops.recheck_lapangan', 'DELETE')
                AND NOT has_table_privilege(app, 'photoops.detail_recheck_lapangan', 'UPDATE') AND NOT has_table_privilege(app, 'photoops.detail_recheck_lapangan', 'DELETE'), ''),
            ('rincian recheck: alokasi milik proyek yang sama, sudah keluar, unit Studio 1', NOT EXISTS (
                SELECT 1 FROM photoops.detail_recheck_lapangan d
                JOIN photoops.recheck_lapangan rk ON rk.id = d.recheck_id
                JOIN photoops.alokasi_barang a ON a.id = d.alokasi_id
                JOIN photoops.kebutuhan_proyek k ON k.id = a.kebutuhan_id
                WHERE k.proyek_id <> rk.proyek_id OR (a.sumber = 'Studio' AND d.jumlah_diperiksa <> 1)
                   OR NOT EXISTS (SELECT 1 FROM photoops.v_saldo_alokasi v WHERE v.alokasi_id = d.alokasi_id
                                  AND v.jumlah_keluar >= d.jumlah_diperiksa)), '')
        ) AS t(cek, ok, info)
    LOOP
        RAISE NOTICE '%  %', CASE WHEN r.ok THEN 'OK   ' ELSE 'GAGAL' END,
            r.cek || CASE WHEN COALESCE(r.info, '') = '' THEN '' ELSE ': ' || r.info END;
        IF NOT COALESCE(r.ok, false) THEN
            gagal := gagal + 1;
        END IF;
    END LOOP;
    IF gagal > 0 THEN
        RAISE EXCEPTION 'Verifikasi GAGAL: % pemeriksaan tidak terpenuhi.', gagal;
    END IF;
    RAISE NOTICE 'Verifikasi selesai: semua pemeriksaan OK.';
END $$;

ROLLBACK;
