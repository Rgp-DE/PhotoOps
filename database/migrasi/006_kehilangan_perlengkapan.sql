-- PhotoOps FIX-06 — kehilangan perlengkapan Studio. Migrasi untuk database yang SUDAH berjalan (skema 001 lama).
-- Instalasi baru tidak memerlukan file ini: database/001_schema.sql sudah memuat definisi yang sama.
--
-- Isi (semua menambah/memperluas, tidak menghapus atau mengubah data):
--   1. perlengkapan.kondisi menerima 'Hilang'.
--   2. laporan_insiden.jenis menerima 'Hilang', ditambah kolom penyelesaian: hasil, diselesaikan_pada, diselesaikan_oleh,
--      catatan_selesai, dan CHECK ck_insiden_kehilangan (data penyelesaian lengkap atau kosong; aturan laporan kehilangan).
--   3. v_saldo_alokasi: kolom lama tetap (urutan dan arti sama); ditambah hilang_ditangani, hilang_selesai, sisa_kewajiban.
--      Hak akses (GRANT), pemilik, dan opsi view (security_invoker di Supabase) dipertahankan.
-- Tidak ada tabel baru, data baru, atau perubahan hak role aplikasi (kolom baru ikut hak tabel laporan_insiden).
--
-- ATOMIK: seluruh migrasi adalah SATU perintah DO. Bila satu langkah gagal (termasuk pemeriksaan awal atau batas tunggu
-- kunci), PostgreSQL membatalkan seluruh perintah dan skema tidak berubah sama sekali, baik dijalankan lewat psql, SQL
-- Editor, maupun MCP apply_migration (dengan atau tanpa transaksi pembungkus).
--
-- TARGET SCHEMA (dipilih otomatis, ditolak bila meragukan):
--   - schema photoops ada  -> photoops (Supabase Production). Ditolak bila public juga berisi tabel PhotoOps (ambigu).
--   - schema photoops tidak ada -> public (PostgreSQL lokal). Ditolak bila ini database Supabase (schema auth ada), sehingga
--     fallback public tidak pernah dipakai di Supabase.
--   search_path hanya diubah di dalam transaksi migrasi (set_config lokal), tidak tertinggal di sesi.
--
-- KUNCI: ALTER TABLE memegang ACCESS EXCLUSIVE pada perlengkapan dan laporan_insiden (serta SHARE ROW EXCLUSIVE pada pengguna
-- untuk FOREIGN KEY baru) sampai migrasi selesai; CHECK baru memindai isi tabel. lock_timeout 5 detik: bila kunci tidak
-- didapat (mis. ada transaksi panjang), migrasi GAGAL dan tidak mengubah apa pun, sehingga aplikasi tidak ikut tertahan di
-- antrean kunci. Lama migrasi bergantung pada beban saat itu; tidak ada jaminan durasi.
--
-- Menjalankan:
--   lokal   : psql -U postgres -d <database> -v ON_ERROR_STOP=1 -f database/migrasi/006_kehilangan_perlengkapan.sql
--   Supabase: isi file ini apa adanya (MCP apply_migration atau SQL Editor), setelah disetujui.
-- Migrasi menolak berjalan dua kali (pemeriksaan di bawah). Rollback: 006_kehilangan_perlengkapan_rollback.sql.

DO $migrasi$
DECLARE
    skema text;
    opsi_view text;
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

    -- Pemeriksaan awal.
    IF to_regclass('perlengkapan') IS NULL OR to_regclass('laporan_insiden') IS NULL OR to_regclass('v_saldo_alokasi') IS NULL THEN
        RAISE EXCEPTION 'BERHENTI: skema PhotoOps tidak ditemukan di schema %.', skema;
    END IF;
    IF EXISTS (SELECT 1 FROM information_schema.columns
               WHERE table_schema = skema AND table_name = 'laporan_insiden' AND column_name = 'hasil') THEN
        RAISE EXCEPTION 'BERHENTI: migrasi 006 sudah pernah diterapkan di schema %.', skema;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid = 'perlengkapan'::regclass AND conname = 'perlengkapan_kondisi_check')
       OR NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid = 'laporan_insiden'::regclass AND conname = 'laporan_insiden_jenis_check') THEN
        RAISE EXCEPTION 'BERHENTI: nama CHECK kondisi/jenis berbeda dari skema 001; periksa skema sebelum migrasi.';
    END IF;

    -- 1. Kondisi unit Hilang. Kondisi fisik saat serah terima (detail_transaksi.kondisi) tetap Baik/Maintenance/Rusak:
    --    barang hilang tidak pernah dicatat sebagai pengembalian.
    ALTER TABLE perlengkapan
        DROP CONSTRAINT perlengkapan_kondisi_check,
        ADD CONSTRAINT perlengkapan_kondisi_check CHECK (kondisi IN ('Baik', 'Maintenance', 'Rusak', 'Hilang'));

    -- 2. Laporan kehilangan memakai laporan_insiden. detail_id laporan kehilangan menunjuk rincian transaksi KELUAR unit itu
    --    (UNIQUE: satu laporan kehilangan per barang keluar). Hasil hanya untuk laporan kehilangan: 'Tidak Ditemukan'
    --    (diselesaikan Super Admin tanpa barang kembali) atau 'Ditemukan' (barang diterima kembali).
    --    ck_insiden_kehilangan: data penyelesaian lengkap atau kosong sama sekali (pada/oleh berpasangan; laporan yang belum
    --    Selesai tidak punya hasil, waktu/penyelesai, atau catatan penyelesaian); laporan kehilangan wajib merujuk rincian
    --    barang keluar dan, bila Selesai, wajib punya hasil, siapa/kapan, dan catatan. Insiden Selesai lama (sebelum migrasi,
    --    tanpa data penyelesaian) tetap sah.
    ALTER TABLE laporan_insiden
        DROP CONSTRAINT laporan_insiden_jenis_check,
        ADD CONSTRAINT laporan_insiden_jenis_check CHECK (jenis IN ('Rusak', 'Masalah Teknis', 'Hilang')),
        ADD COLUMN hasil VARCHAR(15) CHECK (hasil IN ('Ditemukan', 'Tidak Ditemukan')),
        ADD COLUMN diselesaikan_pada TIMESTAMP,
        ADD COLUMN diselesaikan_oleh INTEGER REFERENCES pengguna (id),
        ADD COLUMN catatan_selesai TEXT NOT NULL DEFAULT '',
        ADD CONSTRAINT ck_insiden_kehilangan CHECK (
            (diselesaikan_pada IS NULL) = (diselesaikan_oleh IS NULL)
            AND (status = 'Selesai' OR (hasil IS NULL AND diselesaikan_pada IS NULL AND catatan_selesai = ''))
            AND CASE WHEN jenis = 'Hilang'
                     THEN detail_id IS NOT NULL
                          AND (status <> 'Selesai' OR (hasil IS NOT NULL AND diselesaikan_pada IS NOT NULL AND btrim(catatan_selesai) <> ''))
                     ELSE hasil IS NULL
                END);

    -- 3. Saldo alokasi. CREATE OR REPLACE VIEW mempertahankan GRANT dan pemilik, tetapi opsi view (WITH ...) diganti dengan
    --    yang ditulis di perintahnya, jadi opsi lama dicatat dulu lalu dipasang kembali.
    --    Kolom lama tidak berubah arti: jumlah_kembali/sisa = pengembalian FISIK saja.
    --      hilang_ditangani = laporan kehilangan yang masih terbuka (Dilaporkan/Ditangani);
    --      hilang_selesai   = kehilangan yang diselesaikan Super Admin tanpa barang ditemukan DAN barangnya masih belum kembali
    --                         fisik (operasional: bila kemudian ditemukan dan diterima kembali menjadi 0; keputusan
    --                         administratifnya tetap tercatat di laporan_insiden);
    --      sisa_kewajiban   = sisa fisik dikurangi hilang_selesai, minimal 0. Selalu: sisa = sisa_kewajiban + hilang_selesai.
    SELECT COALESCE(array_to_string(reloptions, ','), '') INTO opsi_view FROM pg_class WHERE oid = 'v_saldo_alokasi'::regclass;

    CREATE OR REPLACE VIEW v_saldo_alokasi AS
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
    ),
    hilang AS (
        SELECT d.alokasi_id,
               COUNT(*) FILTER (WHERE i.status <> 'Selesai')                                AS ditangani,
               COUNT(*) FILTER (WHERE i.status = 'Selesai' AND i.hasil = 'Tidak Ditemukan') AS selesai
        FROM laporan_insiden i
        JOIN detail_transaksi d ON d.id = i.detail_id
        WHERE i.jenis = 'Hilang'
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
           END                                 AS status_kembali,
           COALESCE(hilang.ditangani, 0)       AS hilang_ditangani,
           LEAST(COALESCE(hilang.selesai, 0), GREATEST(keluar.jumlah - COALESCE(kembali.jumlah, 0), 0)) AS hilang_selesai,
           GREATEST(keluar.jumlah - COALESCE(kembali.jumlah, 0) - COALESCE(hilang.selesai, 0), 0) AS sisa_kewajiban
    FROM alokasi_barang a
    JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id
    JOIN keluar             ON keluar.alokasi_id = a.id
    LEFT JOIN kembali       ON kembali.alokasi_id = a.id
    LEFT JOIN hilang        ON hilang.alokasi_id = a.id;

    IF opsi_view <> '' THEN
        EXECUTE format('ALTER VIEW v_saldo_alokasi SET (%s)', opsi_view);
    END IF;

    RAISE NOTICE 'Migrasi 006 diterapkan di schema % (opsi view: %).', skema, NULLIF(opsi_view, '');
END
$migrasi$;
