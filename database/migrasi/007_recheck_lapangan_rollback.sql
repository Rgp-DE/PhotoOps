-- PhotoOps FIX-08 — ROLLBACK SKEMA migrasi 007 (recheck lapangan). Hanya untuk keadaan darurat dan hanya setelah disetujui.
-- Mengembalikan skema ke bentuk FIX-06: menghapus tabel detail_recheck_lapangan dan recheck_lapangan (beserta index, FK, dan
-- hak aksesnya) dan mengembalikan CHECK riwayat_aktivitas.aksi tanpa 'Recheck Lapangan'.
--
-- KAPAN BOLEH: hanya bila BELUM ada recheck yang dikonfirmasi dan belum ada log 'Recheck Lapangan'. Skrip ini MENOLAK berjalan
-- bila ada, karena menghapus tabel berarti menghapus histori pemeriksaan, dan log riwayat tidak boleh dihapus (CHECK lama akan
-- menolaknya). Dalam keadaan itu JANGAN rollback skema: kode FIX-07 tetap berjalan dengan skema 007 (tidak membaca tabel baru),
-- jadi cukup kembalikan kode aplikasi bila perlu, atau lakukan perbaikan maju (forward fix).
--
-- ATOMIK: satu perintah DO; bila satu langkah gagal, tidak ada yang berubah. Target schema dipilih dengan aturan yang sama
-- dengan migrasi 007 (photoops di Supabase, public di lokal; ditolak bila meragukan).
--
-- Menjalankan:
--   psql -U postgres -d <database> -v ON_ERROR_STOP=1 -f database/migrasi/007_recheck_lapangan_rollback.sql

DO $rollback$
DECLARE
    skema text;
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

    IF to_regclass('recheck_lapangan') IS NULL OR to_regclass('detail_recheck_lapangan') IS NULL THEN
        RAISE EXCEPTION 'BERHENTI: migrasi 007 belum (lengkap) diterapkan di schema %; tidak ada yang di-rollback.', skema;
    END IF;
    -- Kunci dulu agar tidak ada recheck atau log baru yang masuk di antara pemeriksaan dan perubahan skema.
    LOCK TABLE recheck_lapangan, detail_recheck_lapangan, riwayat_aktivitas IN ACCESS EXCLUSIVE MODE;
    IF EXISTS (SELECT 1 FROM recheck_lapangan) OR EXISTS (SELECT 1 FROM detail_recheck_lapangan)
       OR EXISTS (SELECT 1 FROM riwayat_aktivitas WHERE aksi = 'Recheck Lapangan') THEN
        RAISE EXCEPTION 'BERHENTI: sudah ada data recheck lapangan atau log Recheck Lapangan; rollback skema akan menghapus histori. Gunakan forward fix.';
    END IF;

    DROP TABLE detail_recheck_lapangan;
    DROP TABLE recheck_lapangan;

    ALTER TABLE riwayat_aktivitas
        DROP CONSTRAINT riwayat_aktivitas_aksi_check,
        ADD CONSTRAINT riwayat_aktivitas_aksi_check CHECK (aksi IN (
            'Barang Keluar', 'Pengembalian', 'Insiden', 'Alokasi', 'Rental', 'Persiapan',
            'Proyek', 'Kebutuhan', 'Tim', 'Preset', 'Perlengkapan', 'Pengguna'));

    RAISE NOTICE 'Rollback 007 selesai di schema %: tabel recheck dihapus, CHECK aksi riwayat kembali ke daftar FIX-06.', skema;
END
$rollback$;
