-- PhotoOps FIX-06 — ROLLBACK SKEMA migrasi 006 (kehilangan perlengkapan). Hanya untuk keadaan darurat dan hanya setelah disetujui.
-- Mengembalikan skema ke bentuk sebelum 006: view v_saldo_alokasi tanpa kolom kehilangan, CHECK kondisi/jenis tanpa 'Hilang',
-- dan menghapus kolom penyelesaian laporan_insiden (hasil, diselesaikan_pada, diselesaikan_oleh, catatan_selesai).
--
-- KAPAN BOLEH: hanya bila BELUM ada data kehilangan maupun data penyelesaian insiden. Skrip ini MENOLAK berjalan bila ada
-- unit berkondisi Hilang, laporan berjenis Hilang, atau kolom penyelesaian yang sudah berisi (termasuk insiden kerusakan yang
-- ditutup dengan kode FIX-06), karena menghapus kolom itu berarti menghapus data. Dalam keadaan itu JANGAN rollback skema dan
-- JANGAN kembali ke kode FIX-05 (kode lama tidak mengenal Hilang: unit hilang bisa dikembalikan biasa tanpa menutup laporan,
-- dan penutupan laporan kehilangan lewat jalur lama ditolak CHECK). Pilihannya: perbaikan maju (forward fix) di kode/skema
-- 006, atau pemulihan dari backup dengan risiko kehilangan perubahan data setelah backup.
--
-- ATOMIK: satu perintah DO; bila satu langkah gagal, tidak ada yang berubah. Pemilik, GRANT, dan opsi view
-- (security_invoker di Supabase) dicatat sebelum view dibuat ulang lalu dipasang kembali. Target schema dipilih dengan aturan
-- yang sama dengan migrasi 006 (photoops di Supabase, public di lokal; ditolak bila meragukan).
--
-- Menjalankan:
--   psql -U postgres -d <database> -v ON_ERROR_STOP=1 -f database/migrasi/006_kehilangan_perlengkapan_rollback.sql

DO $rollback$
DECLARE
    skema text;
    opsi_view text;
    pemilik_view text;
    hak_view text[];
    perintah text;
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

    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                   WHERE table_schema = skema AND table_name = 'laporan_insiden' AND column_name = 'hasil') THEN
        RAISE EXCEPTION 'BERHENTI: migrasi 006 belum diterapkan di schema %; tidak ada yang di-rollback.', skema;
    END IF;
    -- Kunci dulu agar tidak ada data kehilangan baru yang masuk di antara pemeriksaan dan perubahan skema.
    LOCK TABLE perlengkapan, laporan_insiden IN ACCESS EXCLUSIVE MODE;
    IF EXISTS (SELECT 1 FROM perlengkapan WHERE kondisi = 'Hilang')
       OR EXISTS (SELECT 1 FROM laporan_insiden WHERE jenis = 'Hilang')
       OR EXISTS (SELECT 1 FROM laporan_insiden
                  WHERE hasil IS NOT NULL OR diselesaikan_pada IS NOT NULL OR diselesaikan_oleh IS NOT NULL OR catatan_selesai <> '') THEN
        RAISE EXCEPTION 'BERHENTI: sudah ada data kehilangan atau data penyelesaian insiden; rollback skema akan menghapus data. Gunakan forward fix atau backup.';
    END IF;

    -- View harus dibuat ulang (CREATE OR REPLACE tidak bisa membuang kolom): catat opsi, pemilik, dan GRANT-nya dulu.
    SELECT COALESCE(array_to_string(reloptions, ','), ''), relowner::regrole::text INTO opsi_view, pemilik_view
    FROM pg_class WHERE oid = 'v_saldo_alokasi'::regclass;
    SELECT COALESCE(array_agg(format('GRANT %s ON v_saldo_alokasi TO %s', h.hak, h.penerima)), '{}') INTO hak_view
    FROM (SELECT CASE WHEN a.grantee = 0 THEN 'PUBLIC' ELSE a.grantee::regrole::text END AS penerima,
                 string_agg(a.privilege_type, ', ') AS hak
          FROM pg_class c, aclexplode(c.relacl) a
          WHERE c.oid = 'v_saldo_alokasi'::regclass AND a.grantee <> c.relowner
          GROUP BY a.grantee) h;

    DROP VIEW v_saldo_alokasi;

    ALTER TABLE laporan_insiden
        DROP CONSTRAINT ck_insiden_kehilangan,
        DROP COLUMN catatan_selesai,
        DROP COLUMN diselesaikan_oleh,
        DROP COLUMN diselesaikan_pada,
        DROP COLUMN hasil,
        DROP CONSTRAINT laporan_insiden_jenis_check,
        ADD CONSTRAINT laporan_insiden_jenis_check CHECK (jenis IN ('Rusak', 'Masalah Teknis'));

    ALTER TABLE perlengkapan
        DROP CONSTRAINT perlengkapan_kondisi_check,
        ADD CONSTRAINT perlengkapan_kondisi_check CHECK (kondisi IN ('Baik', 'Maintenance', 'Rusak'));

    CREATE VIEW v_saldo_alokasi AS
    WITH keluar AS (
        SELECT d.alokasi_id,
               d.transaksi_id,
               d.jumlah,
               t.waktu
        FROM detail_transaksi d
        JOIN transaksi_barang t ON t.id = d.transaksi_id
        WHERE t.jenis = 'Keluar'
    ),
    kembali AS (
        SELECT d.alokasi_id,
               SUM(d.jumlah)                                                    AS jumlah,
               SUM(CASE WHEN d.kondisi = 'Baik'        THEN d.jumlah ELSE 0 END) AS baik,
               SUM(CASE WHEN d.kondisi = 'Maintenance' THEN d.jumlah ELSE 0 END) AS maintenance,
               SUM(CASE WHEN d.kondisi = 'Rusak'       THEN d.jumlah ELSE 0 END) AS rusak,
               MAX(t.waktu)                                                     AS terakhir
        FROM detail_transaksi d
        JOIN transaksi_barang t ON t.id = d.transaksi_id
        WHERE t.jenis = 'Kembali'
        GROUP BY d.alokasi_id
    )
    SELECT a.id                                AS alokasi_id,
           k.proyek_id,
           a.sumber,
           keluar.transaksi_id                 AS trx_keluar,
           keluar.waktu                        AS waktu_keluar,
           keluar.jumlah                       AS jumlah_keluar,
           COALESCE(kembali.jumlah, 0)         AS jumlah_kembali,
           keluar.jumlah - COALESCE(kembali.jumlah, 0) AS sisa,
           COALESCE(kembali.baik, 0)           AS kembali_baik,
           COALESCE(kembali.maintenance, 0)    AS kembali_maintenance,
           COALESCE(kembali.rusak, 0)          AS kembali_rusak,
           kembali.terakhir                    AS kembali_terakhir,
           CASE
               WHEN COALESCE(kembali.jumlah, 0) = 0 THEN 'Belum Kembali'
               WHEN kembali.jumlah < keluar.jumlah  THEN 'Kembali Sebagian'
               ELSE 'Sudah Kembali'
           END                                 AS status_kembali
    FROM alokasi_barang a
    JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id
    JOIN keluar             ON keluar.alokasi_id = a.id
    LEFT JOIN kembali       ON kembali.alokasi_id = a.id;

    IF opsi_view <> '' THEN
        EXECUTE format('ALTER VIEW v_saldo_alokasi SET (%s)', opsi_view);
    END IF;
    IF pemilik_view <> current_user THEN
        EXECUTE format('ALTER VIEW v_saldo_alokasi OWNER TO %s', pemilik_view);
    END IF;
    FOREACH perintah IN ARRAY hak_view LOOP
        EXECUTE perintah;
    END LOOP;

    RAISE NOTICE 'Rollback 006 selesai di schema % (opsi view: %, GRANT dipasang ulang: %).', skema, NULLIF(opsi_view, ''), cardinality(hak_view);
END
$rollback$;
