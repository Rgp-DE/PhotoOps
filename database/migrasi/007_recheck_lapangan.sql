-- PhotoOps FIX-08 — recheck lapangan oleh PIC proyek. Migrasi untuk database yang SUDAH berjalan dengan skema FIX-06 (006).
-- Instalasi baru tidak memerlukan file ini: database/001_schema.sql sudah memuat definisi yang sama.
--
-- Isi (hanya menambah; tidak menghapus atau mengubah data yang ada):
--   1. Tabel recheck_lapangan (kepala): satu recheck final per proyek (UNIQUE proyek_id), pemeriksa (pengguna yang
--      mengonfirmasi, diambil dari sesi), waktu konfirmasi (jam server), catatan umum opsional.
--   2. Tabel detail_recheck_lapangan (rincian per alokasi yang sudah keluar): jumlah_diperiksa (saldo fisik saat konfirmasi,
--      > 0), jumlah_ditemukan (0..jumlah_diperiksa), catatan wajib bila ada yang tidak ditemukan. UNIQUE (recheck_id, alokasi_id).
--      Index idx_detail_recheck_alokasi untuk pencarian per alokasi (Serah Terima, laporan kehilangan) dan pemeriksaan FK.
--   3. riwayat_aktivitas.aksi menerima 'Recheck Lapangan' (CHECK diganti dengan daftar lama + nilai baru; data lama tetap sah).
--   4. Hak akses: role aplikasi hanya SELECT, INSERT pada dua tabel baru (hasil recheck final tidak bisa diubah atau dihapus
--      lewat aplikasi). Role aplikasi = role yang saat ini punya INSERT pada riwayat_aktivitas (photoops_app di Supabase,
--      photoops_si3_app di lokal), bukan pemilik tabel, bukan PUBLIC/anon/authenticated/service_role. Tidak ada hak untuk
--      PUBLIC maupun role Data API Supabase; RLS tidak diubah (tetap tidak aktif, sama dengan tabel PhotoOps lain).
-- FOREIGN KEY tanpa CASCADE: proyek, pengguna (pemeriksa), alokasi, dan kepala recheck yang sudah dirujuk tidak bisa terhapus
-- sehingga histori recheck tidak hilang diam-diam.
--
-- ATOMIK: seluruh migrasi adalah SATU perintah DO. Bila satu langkah gagal (pemeriksaan awal, batas tunggu kunci, dst.),
-- PostgreSQL membatalkan seluruh perintah dan skema tidak berubah sama sekali (psql, SQL Editor, maupun MCP apply_migration).
--
-- TARGET SCHEMA (sama dengan 006, ditolak bila meragukan):
--   - schema photoops ada  -> photoops (Supabase Production). Ditolak bila public juga berisi tabel PhotoOps (ambigu).
--   - schema photoops tidak ada -> public (PostgreSQL lokal). Ditolak bila ini database Supabase (schema auth ada).
--   search_path hanya diubah di dalam transaksi migrasi (set_config lokal).
--
-- KUNCI: penggantian CHECK memegang ACCESS EXCLUSIVE pada riwayat_aktivitas dan memindai isinya (tabel log kecil); tabel baru
-- memegang SHARE ROW EXCLUSIVE pada proyek, pengguna, dan alokasi_barang untuk FOREIGN KEY baru (membaca tetap jalan, menulis
-- menunggu sebentar). lock_timeout 5 detik: bila kunci tidak didapat, migrasi GAGAL tanpa mengubah apa pun.
--
-- Menjalankan:
--   lokal   : psql -U postgres -d <database> -v ON_ERROR_STOP=1 -f database/migrasi/007_recheck_lapangan.sql
--   Supabase: isi file ini apa adanya (MCP apply_migration atau SQL Editor), hanya setelah backup terverifikasi dan disetujui.
-- Migrasi menolak berjalan dua kali. Rollback: 007_recheck_lapangan_rollback.sql.

DO $migrasi$
DECLARE
    skema text;
    peran_app text[];
    r text;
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

    -- Pemeriksaan awal: skema PhotoOps dengan FIX-06 (006) sudah ada, 007 belum.
    IF to_regclass('proyek') IS NULL OR to_regclass('pengguna') IS NULL OR to_regclass('alokasi_barang') IS NULL
       OR to_regclass('riwayat_aktivitas') IS NULL OR to_regclass('v_saldo_alokasi') IS NULL THEN
        RAISE EXCEPTION 'BERHENTI: skema PhotoOps tidak ditemukan di schema %.', skema;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                   WHERE table_schema = skema AND table_name = 'v_saldo_alokasi' AND column_name = 'sisa_kewajiban') THEN
        RAISE EXCEPTION 'BERHENTI: migrasi 006 (kehilangan perlengkapan) belum diterapkan di schema %. Terapkan 006 lebih dulu.', skema;
    END IF;
    IF to_regclass('recheck_lapangan') IS NOT NULL OR to_regclass('detail_recheck_lapangan') IS NOT NULL THEN
        RAISE EXCEPTION 'BERHENTI: migrasi 007 sudah pernah diterapkan di schema % (tabel recheck sudah ada).', skema;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid = 'riwayat_aktivitas'::regclass AND conname = 'riwayat_aktivitas_aksi_check') THEN
        RAISE EXCEPTION 'BERHENTI: CHECK riwayat_aktivitas_aksi_check tidak ditemukan; skema berbeda dari yang diharapkan.';
    END IF;

    -- Role aplikasi: penerima INSERT pada riwayat_aktivitas (tabel log yang hanya ditambah) selain pemilik, PUBLIC, dan role
    -- Data API Supabase. Harus ada tepat satu dan bukan role istimewa.
    SELECT COALESCE(array_agg(DISTINCT p.rolname::text), '{}') INTO peran_app
    FROM pg_class c, aclexplode(c.relacl) a, pg_roles p
    WHERE p.oid = a.grantee AND c.oid = 'riwayat_aktivitas'::regclass AND a.privilege_type = 'INSERT' AND a.grantee <> 0 AND a.grantee <> c.relowner
      AND a.grantee NOT IN (SELECT oid FROM pg_roles WHERE rolname IN ('anon', 'authenticated', 'service_role'));
    IF cardinality(peran_app) <> 1 THEN
        RAISE EXCEPTION 'BERHENTI: role aplikasi tidak bisa dipastikan (penerima INSERT riwayat_aktivitas: %).', peran_app;
    END IF;
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = peran_app[1]
               AND (rolsuper OR rolcreaterole OR rolcreatedb OR rolreplication OR rolbypassrls)) THEN
        RAISE EXCEPTION 'BERHENTI: role % punya hak istimewa; bukan role aplikasi least privilege.', peran_app[1];
    END IF;

    -- 3. Aksi riwayat baru. Daftar lama tetap, sehingga seluruh baris lama tetap lolos pemindaian CHECK.
    ALTER TABLE riwayat_aktivitas
        DROP CONSTRAINT riwayat_aktivitas_aksi_check,
        ADD CONSTRAINT riwayat_aktivitas_aksi_check CHECK (aksi IN (
            'Barang Keluar', 'Pengembalian', 'Insiden', 'Alokasi', 'Rental', 'Persiapan',
            'Proyek', 'Kebutuhan', 'Tim', 'Preset', 'Perlengkapan', 'Pengguna', 'Recheck Lapangan'));

    -- 1. Kepala recheck.
    CREATE TABLE recheck_lapangan (
        id                INTEGER GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
        proyek_id         INTEGER      NOT NULL REFERENCES proyek (id),
        diperiksa_oleh    INTEGER      NOT NULL REFERENCES pengguna (id),
        waktu_konfirmasi  TIMESTAMP    NOT NULL,
        catatan           VARCHAR(300) NOT NULL DEFAULT '',
        CONSTRAINT uq_recheck_proyek UNIQUE (proyek_id)
    );

    -- 2. Rincian recheck.
    CREATE TABLE detail_recheck_lapangan (
        id                INTEGER GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
        recheck_id        INTEGER      NOT NULL REFERENCES recheck_lapangan (id),
        alokasi_id        INTEGER      NOT NULL REFERENCES alokasi_barang (id),
        jumlah_diperiksa  INTEGER      NOT NULL CHECK (jumlah_diperiksa > 0),
        jumlah_ditemukan  INTEGER      NOT NULL,
        catatan           VARCHAR(300) NOT NULL DEFAULT '',
        CONSTRAINT ck_recheck_ditemukan CHECK (jumlah_ditemukan BETWEEN 0 AND jumlah_diperiksa),
        CONSTRAINT ck_recheck_catatan CHECK (jumlah_ditemukan = jumlah_diperiksa OR char_length(btrim(catatan)) >= 5),
        CONSTRAINT uq_detail_recheck UNIQUE (recheck_id, alokasi_id)
    );
    CREATE INDEX idx_detail_recheck_alokasi ON detail_recheck_lapangan (alokasi_id);

    -- 4. Hak akses: tidak ada untuk PUBLIC dan role Data API; role aplikasi hanya membaca dan menambah.
    REVOKE ALL ON recheck_lapangan, detail_recheck_lapangan FROM PUBLIC;
    FOREACH r IN ARRAY ARRAY['anon', 'authenticated', 'service_role'] LOOP
        IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = r) THEN
            EXECUTE format('REVOKE ALL ON recheck_lapangan, detail_recheck_lapangan FROM %I', r);
        END IF;
    END LOOP;
    EXECUTE format('GRANT SELECT, INSERT ON recheck_lapangan, detail_recheck_lapangan TO %I', peran_app[1]);

    RAISE NOTICE 'Migrasi 007 selesai di schema %: tabel recheck_lapangan dan detail_recheck_lapangan, aksi riwayat ''Recheck Lapangan'', hak SELECT/INSERT untuk %.', skema, peran_app[1];
END
$migrasi$;
