-- PhotoOps FIX-10 — ROLLBACK migrasi 008 (least privilege role aplikasi). Hanya untuk keadaan darurat dan hanya setelah disetujui.
-- Mengembalikan SATU hal: GRANT DELETE ON pengguna, proyek, perlengkapan TO <role aplikasi>. Tidak ada perubahan lain
-- (tanpa GRANT ALL, tanpa DDL, tanpa DML, owner dan RLS tidak disentuh).
--
-- PERINGATAN: rollback ini MENGEMBALIKAN RISIKO yang ditutup migrasi 008. Role aplikasi kembali memegang hak DELETE yang tidak
-- dipakai kode aplikasi, sehingga bila kredensial database aplikasi bocor, akun, proyek, dan unit yang belum dirujuk data lain
-- bisa dihapus langsung. Kode aplikasi FIX-10 TIDAK membutuhkan hak ini; rollback hanya diperlukan bila kode lama yang memang
-- menghapus tiga tabel ini diaktifkan lagi. Lebih baik perbaikan maju (forward fix) daripada rollback.
--
-- ATOMIK: satu perintah DO; bila satu pemeriksaan gagal, tidak ada yang berubah. Target schema dan role aplikasi dipilih
-- dengan aturan yang sama dengan migrasi 008 (photoops di Supabase, public di lokal; ditolak bila meragukan).
-- Ditolak bila keadaan bukan "sesudah 008" (role aplikasi masih memegang DELETE, atau tidak memegang SELECT/INSERT/UPDATE).
--
-- Menjalankan:
--   psql -U postgres -d <database> -v ON_ERROR_STOP=1 -f database/migrasi/008_security_hardening_rollback.sql

DO $rollback$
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
    IF to_regnamespace('photoops') IS NOT NULL THEN
        skema := 'photoops';
        IF to_regclass('public.perlengkapan') IS NOT NULL THEN
            RAISE EXCEPTION 'BERHENTI: tabel PhotoOps ada di schema photoops dan public sekaligus; target rollback ambigu.';
        END IF;
    ELSE
        skema := 'public';
        IF to_regnamespace('auth') IS NOT NULL THEN
            RAISE EXCEPTION 'BERHENTI: database Supabase terdeteksi tetapi schema photoops tidak ada; rollback tidak dijalankan di public.';
        END IF;
    END IF;
    PERFORM set_config('search_path', skema, true);
    PERFORM set_config('lock_timeout', '5s', true);

    IF to_regclass('pengguna') IS NULL OR to_regclass('proyek') IS NULL OR to_regclass('perlengkapan') IS NULL
       OR to_regclass('riwayat_aktivitas') IS NULL THEN
        RAISE EXCEPTION 'BERHENTI: skema PhotoOps tidak ditemukan di schema %.', skema;
    END IF;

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

    -- Keadaan harus "sesudah 008".
    FOREACH t IN ARRAY target LOOP
        IF has_table_privilege(app, t, 'DELETE') THEN
            RAISE EXCEPTION 'BERHENTI: role % masih memegang DELETE pada %; migrasi 008 belum diterapkan, tidak ada yang di-rollback.', app, t;
        END IF;
        FOREACH hak IN ARRAY ARRAY['SELECT', 'INSERT', 'UPDATE'] LOOP
            IF NOT has_table_privilege(app, t, hak) THEN
                RAISE EXCEPTION 'BERHENTI: role % tidak memegang % pada %; keadaan berbeda dari hasil migrasi 008.', app, hak, t;
            END IF;
        END LOOP;
    END LOOP;

    SELECT COALESCE(string_agg(c.relname || '=' || COALESCE(c.relacl::text, '-'), ';' ORDER BY c.relname), '')
    INTO acl_lain_sebelum
    FROM pg_class c
    WHERE c.relnamespace = skema::regnamespace AND c.relkind IN ('r', 'v', 'm', 'S', 'p', 'f')
      AND c.relname <> ALL (target);

    EXECUTE format('GRANT DELETE ON pengguna, proyek, perlengkapan TO %I', app);

    FOREACH t IN ARRAY target LOOP
        IF NOT has_table_privilege(app, t, 'DELETE') THEN
            RAISE EXCEPTION 'BERHENTI: sesudah GRANT role % belum memegang DELETE pada %.', app, t;
        END IF;
    END LOOP;
    SELECT COALESCE(string_agg(c.relname || '=' || COALESCE(c.relacl::text, '-'), ';' ORDER BY c.relname), '')
    INTO acl_lain_sesudah
    FROM pg_class c
    WHERE c.relnamespace = skema::regnamespace AND c.relkind IN ('r', 'v', 'm', 'S', 'p', 'f')
      AND c.relname <> ALL (target);
    IF acl_lain_sesudah IS DISTINCT FROM acl_lain_sebelum THEN
        RAISE EXCEPTION 'BERHENTI: ACL objek lain di schema % ikut berubah; rollback dibatalkan.', skema;
    END IF;

    RAISE WARNING 'Rollback 008 selesai di schema %: DELETE pada pengguna, proyek, perlengkapan dikembalikan ke %. Risiko hak DELETE yang tidak dipakai aplikasi kembali terbuka.', skema, app;
END
$rollback$;
