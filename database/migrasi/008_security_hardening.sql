-- PhotoOps FIX-10 — security hardening: least privilege role aplikasi (temuan audit F-04 / A16).
-- Migrasi untuk database yang SUDAH berjalan dengan skema FIX-08 (007). Instalasi baru tidak memerlukan file ini:
-- database/pendukung/003_hak_akses.sql dan database/supabase/hak_akses_supabase.sql sudah memberi hak yang sama.
--
-- Isi (HANYA hak akses; tidak ada DDL tabel/index/constraint, tidak ada DML, tidak mengubah owner maupun RLS):
--   REVOKE DELETE ON pengguna, proyek, perlengkapan FROM <role aplikasi>.
-- Alasan: aplikasi tidak pernah menjalankan DELETE pada tiga tabel ini. Akun yang tidak dipakai dinonaktifkan
-- (HAPUS_PERMANEN_TERSEDIA = false), proyek dibatalkan (HAPUS_PROYEK_TERSEDIA = false), unit dinonaktifkan. Hak DELETE yang
-- tidak dipakai hanya memperbesar dampak bila kredensial database aplikasi bocor. SELECT, INSERT, UPDATE tetap.
-- Tabel lain tidak disentuh: DELETE yang memang dipakai aplikasi (anggota_proyek, kebutuhan_proyek, alokasi_barang,
-- preset_perlengkapan, detail_preset, sesi_php) tetap ada; tabel histori (transaksi, riwayat, recheck) tetap tanpa DELETE.
-- Bila kelak hapus permanen akun/proyek diaktifkan, hak DELETE harus diberikan lagi lewat migrasi baru yang disetujui.
--
-- ATOMIK: seluruh migrasi adalah SATU perintah DO. Bila satu pemeriksaan gagal, PostgreSQL membatalkan seluruh perintah dan
-- hak akses tidak berubah sama sekali (psql, SQL Editor, maupun MCP apply_migration).
--
-- TARGET SCHEMA (sama dengan 006/007, ditolak bila meragukan):
--   - schema photoops ada  -> photoops (Supabase Production). Ditolak bila public juga berisi tabel PhotoOps (ambigu).
--   - schema photoops tidak ada -> public (PostgreSQL lokal). Ditolak bila ini database Supabase (schema auth ada).
--   search_path hanya diubah di dalam transaksi migrasi (set_config lokal).
--
-- ROLE APLIKASI: penerima INSERT pada riwayat_aktivitas (tabel log yang hanya ditambah) selain pemilik, PUBLIC, dan role Data
-- API Supabase (photoops_app di Supabase, photoops_si3_app di lokal). Harus tepat satu, bukan role istimewa, dan bukan pemilik
-- tiga tabel target.
--
-- BASELINE YANG DIHARAPKAN (ditolak bila berbeda): migrasi 007 sudah ada; role aplikasi saat ini memegang SELECT, INSERT,
-- UPDATE, DELETE langsung pada ketiga tabel; PUBLIC tidak memegang hak apa pun pada ketiga tabel. Sesudah REVOKE diperiksa
-- ulang: DELETE tidak lagi efektif (termasuk lewat keanggotaan role lain), SELECT/INSERT/UPDATE tetap, dan ACL seluruh objek
-- lain di schema identik dengan sebelum migrasi.
--
-- KUNCI: REVOKE memperbarui ACL tiga tabel di katalog (tidak membaca atau menulis baris data). lock_timeout 5 detik: bila
-- kunci tidak didapat, migrasi GAGAL tanpa mengubah apa pun.
--
-- Menjalankan:
--   lokal   : psql -U postgres -d <database> -v ON_ERROR_STOP=1 -f database/migrasi/008_security_hardening.sql
--   Supabase: isi file ini apa adanya (MCP apply_migration atau SQL Editor), hanya setelah backup terverifikasi dan disetujui.
-- Migrasi menolak berjalan dua kali. Rollback: 008_security_hardening_rollback.sql.

DO $migrasi$
DECLARE
    skema text;
    peran_app text[];
    app text;
    t text;
    target constant text[] := ARRAY['pengguna', 'proyek', 'perlengkapan'];
    hak text;
    acl_lain_sebelum text;
    acl_lain_sesudah text;
BEGIN
    -- Target schema.
    IF to_regnamespace('photoops') IS NOT NULL THEN
        skema := 'photoops';
        IF to_regclass('public.perlengkapan') IS NOT NULL THEN
            RAISE EXCEPTION 'BERHENTI: tabel PhotoOps ada di schema photoops dan public sekaligus; target migrasi ambigu.';
        END IF;
    ELSE
        skema := 'public';
        IF to_regnamespace('auth') IS NOT NULL THEN
            RAISE EXCEPTION 'BERHENTI: database Supabase terdeteksi tetapi schema photoops tidak ada; migrasi tidak dijalankan di public.';
        END IF;
    END IF;
    PERFORM set_config('search_path', skema, true);
    PERFORM set_config('lock_timeout', '5s', true);

    -- Pemeriksaan awal: skema PhotoOps dengan FIX-08 (007).
    IF to_regclass('pengguna') IS NULL OR to_regclass('proyek') IS NULL OR to_regclass('perlengkapan') IS NULL
       OR to_regclass('riwayat_aktivitas') IS NULL THEN
        RAISE EXCEPTION 'BERHENTI: skema PhotoOps tidak ditemukan di schema %.', skema;
    END IF;
    IF to_regclass('recheck_lapangan') IS NULL OR to_regclass('detail_recheck_lapangan') IS NULL THEN
        RAISE EXCEPTION 'BERHENTI: migrasi 007 (recheck lapangan) belum diterapkan di schema %. Terapkan 007 lebih dulu.', skema;
    END IF;

    -- Role aplikasi.
    SELECT COALESCE(array_agg(DISTINCT p.rolname::text), '{}') INTO peran_app
    FROM pg_class c, aclexplode(c.relacl) a, pg_roles p
    WHERE p.oid = a.grantee AND c.oid = 'riwayat_aktivitas'::regclass AND a.privilege_type = 'INSERT' AND a.grantee <> 0 AND a.grantee <> c.relowner
      AND a.grantee NOT IN (SELECT oid FROM pg_roles WHERE rolname IN ('anon', 'authenticated', 'service_role'));
    IF cardinality(peran_app) <> 1 THEN
        RAISE EXCEPTION 'BERHENTI: role aplikasi tidak bisa dipastikan (penerima INSERT riwayat_aktivitas: %).', peran_app;
    END IF;
    app := peran_app[1];
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = app
               AND (rolsuper OR rolcreaterole OR rolcreatedb OR rolreplication OR rolbypassrls)) THEN
        RAISE EXCEPTION 'BERHENTI: role % punya hak istimewa; bukan role aplikasi least privilege.', app;
    END IF;

    -- Baseline hak pada tiga tabel target.
    FOREACH t IN ARRAY target LOOP
        IF EXISTS (SELECT 1 FROM pg_class c JOIN pg_roles o ON o.oid = c.relowner WHERE c.oid = t::regclass AND o.rolname = app) THEN
            RAISE EXCEPTION 'BERHENTI: role aplikasi % adalah pemilik tabel %; REVOKE tidak membatasi pemilik.', app, t;
        END IF;
        IF EXISTS (SELECT 1 FROM pg_class c, aclexplode(c.relacl) a WHERE c.oid = t::regclass AND a.grantee = 0) THEN
            RAISE EXCEPTION 'BERHENTI: PUBLIC memegang hak pada tabel %; keadaan berbeda dari baseline yang diharapkan.', t;
        END IF;
        FOREACH hak IN ARRAY ARRAY['SELECT', 'INSERT', 'UPDATE'] LOOP
            IF NOT has_table_privilege(app, t, hak) THEN
                RAISE EXCEPTION 'BERHENTI: role % tidak memegang % pada %; keadaan berbeda dari baseline yang diharapkan.', app, hak, t;
            END IF;
        END LOOP;
        IF NOT EXISTS (SELECT 1 FROM pg_class c, aclexplode(c.relacl) a
                       WHERE c.oid = t::regclass AND a.grantee = (SELECT oid FROM pg_roles WHERE rolname = app) AND a.privilege_type = 'DELETE') THEN
            IF NOT has_table_privilege(app, t, 'DELETE') THEN
                RAISE EXCEPTION 'BERHENTI: role % sudah tidak memegang DELETE pada %; migrasi 008 sudah pernah diterapkan (atau sebagian).', app, t;
            END IF;
            RAISE EXCEPTION 'BERHENTI: DELETE pada % didapat role % bukan dari GRANT langsung; keadaan berbeda dari baseline yang diharapkan.', t, app;
        END IF;
    END LOOP;

    -- ACL seluruh objek lain di schema (tabel, view, sequence) sebelum perubahan, untuk pembuktian "tidak ada yang lain berubah".
    SELECT COALESCE(string_agg(c.relname || '=' || COALESCE(c.relacl::text, '-'), ';' ORDER BY c.relname), '')
    INTO acl_lain_sebelum
    FROM pg_class c
    WHERE c.relnamespace = skema::regnamespace AND c.relkind IN ('r', 'v', 'm', 'S', 'p', 'f')
      AND c.relname <> ALL (target);

    EXECUTE format('REVOKE DELETE ON pengguna, proyek, perlengkapan FROM %I', app);

    -- Verifikasi sesudah perubahan.
    FOREACH t IN ARRAY target LOOP
        IF has_table_privilege(app, t, 'DELETE') THEN
            RAISE EXCEPTION 'BERHENTI: sesudah REVOKE role % masih memegang DELETE efektif pada % (pemberi hak lain atau keanggotaan role).', app, t;
        END IF;
        FOREACH hak IN ARRAY ARRAY['SELECT', 'INSERT', 'UPDATE'] LOOP
            IF NOT has_table_privilege(app, t, hak) THEN
                RAISE EXCEPTION 'BERHENTI: sesudah REVOKE role % kehilangan % pada %.', app, hak, t;
            END IF;
        END LOOP;
    END LOOP;
    SELECT COALESCE(string_agg(c.relname || '=' || COALESCE(c.relacl::text, '-'), ';' ORDER BY c.relname), '')
    INTO acl_lain_sesudah
    FROM pg_class c
    WHERE c.relnamespace = skema::regnamespace AND c.relkind IN ('r', 'v', 'm', 'S', 'p', 'f')
      AND c.relname <> ALL (target);
    IF acl_lain_sesudah IS DISTINCT FROM acl_lain_sebelum THEN
        RAISE EXCEPTION 'BERHENTI: ACL objek lain di schema % ikut berubah; migrasi dibatalkan.', skema;
    END IF;

    RAISE NOTICE 'Migrasi 008 selesai di schema %: DELETE pada pengguna, proyek, perlengkapan dicabut dari %; SELECT/INSERT/UPDATE tetap; ACL objek lain tidak berubah.', skema, app;
END
$migrasi$;
