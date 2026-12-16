-- PhotoOps — Seed Demo V2: VALIDASI (tanpa BEGIN/COMMIT). Dipanggil sesudah isi_seed_demo.sql di transaksi yang sama.
-- Setiap pemeriksaan yang gagal membuat RAISE EXCEPTION sehingga seluruh transaksi seed dibatalkan (tidak ada data setengah).
-- Hanya membaca; tidak mengubah data. Tabel tanpa nama schema (mengikuti search_path pemanggil).

DO $$
DECLARE
    baris record;
    gagal int := 0;
    acuan date := (SELECT a FROM _basis);
BEGIN
    FOR baris IN
        WITH saldo AS (SELECT * FROM v_saldo_alokasi),
        keluar AS (
            SELECT d.alokasi_id, t.waktu, t.dicatat_pada, a.perlengkapan_id, k.proyek_id
            FROM detail_transaksi d JOIN transaksi_barang t ON t.id = d.transaksi_id
            JOIN alokasi_barang a ON a.id = d.alokasi_id JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id
            WHERE t.jenis = 'Keluar'
        ),
        kembali_terakhir AS (
            SELECT d.alokasi_id, MAX(t.waktu) AS waktu
            FROM detail_transaksi d JOIN transaksi_barang t ON t.id = d.transaksi_id WHERE t.jenis = 'Kembali' GROUP BY d.alokasi_id
        ),
        -- Ikatan unit FIX-05: dipinjam (sisa > 0, proyek apa pun) atau reservasi aktif (belum pernah keluar, bukan Dibatalkan,
        -- proyek aktif). Sama dengan ikatan_unit_db() / indeks_status_unit().
        ikatan AS (
            SELECT a.perlengkapan_id, a.id, CASE WHEN s.sisa > 0 THEN 'pinjam' ELSE 'reservasi' END AS jenis
            FROM alokasi_barang a JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id JOIN proyek p ON p.id = k.proyek_id
            LEFT JOIN saldo s ON s.alokasi_id = a.id
            WHERE a.sumber = 'Studio' AND (s.sisa > 0 OR (s.alokasi_id IS NULL AND a.status <> 'Dibatalkan' AND p.status NOT IN ('Selesai', 'Dibatalkan')))
        ),
        -- Periode fisik unit di luar studio: keluar s.d. kembali terakhir (atau tak hingga bila belum kembali).
        periode AS (
            SELECT kl.perlengkapan_id, kl.alokasi_id, kl.waktu AS dari, COALESCE(kt.waktu, 'infinity'::timestamp) AS sampai
            FROM keluar kl LEFT JOIN kembali_terakhir kt ON kt.alokasi_id = kl.alokasi_id
            WHERE kl.perlengkapan_id IS NOT NULL
        ),
        aktif AS (SELECT * FROM proyek WHERE status NOT IN ('Selesai', 'Dibatalkan')),
        -- Nilai checklist per proyek aktif, sama dengan persiapan_proyek() di data/logic_proyek.php: total = alokasi selain
        -- Dibatalkan; selesai = dicentang DAN bisa diperiksa (Dikonfirmasi, Rental sudah diterima, unit Studio belum keluar
        -- tidak Hilang); kurang = sisa kebutuhan yang belum dialokasikan. Siap = total > 0, selesai = total, kurang = 0.
        persiapan_nilai AS (
            SELECT p.id, p.kode, p.deadline_persiapan, COUNT(a.id) AS total,
                   COUNT(a.id) FILTER (WHERE a.diperiksa AND a.status = 'Dikonfirmasi' AND (a.sumber <> 'Rental' OR a.diterima_pada IS NOT NULL)
                                         AND NOT (a.sumber = 'Studio' AND u.kondisi = 'Hilang'
                                                  AND NOT EXISTS (SELECT 1 FROM keluar kl WHERE kl.alokasi_id = a.id))) AS selesai,
                   (SELECT COALESCE(SUM(GREATEST(k2.jumlah - COALESCE((SELECT SUM(a2.jumlah) FROM alokasi_barang a2
                                                                        WHERE a2.kebutuhan_id = k2.id AND a2.status <> 'Dibatalkan'), 0), 0)), 0)
                    FROM kebutuhan_proyek k2 WHERE k2.proyek_id = p.id) AS kurang
            FROM aktif p
            LEFT JOIN kebutuhan_proyek k ON k.proyek_id = p.id
            LEFT JOIN alokasi_barang a ON a.kebutuhan_id = k.id AND a.status <> 'Dibatalkan'
            LEFT JOIN perlengkapan u ON u.id = a.perlengkapan_id
            GROUP BY p.id, p.kode, p.deadline_persiapan
        ),
        -- Lewat batas sepanjang hari A (sekarang() >= A 00.00 > batas) dan belum Siap.
        lewat_batas AS (
            SELECT * FROM persiapan_nilai
            WHERE (total > 0 OR kurang > 0) AND NOT (total > 0 AND selesai = total AND kurang = 0) AND deadline_persiapan < acuan
        )
        SELECT * FROM (VALUES
            -- Jumlah dan komposisi
            ('V01 akun 9: Admin 1, Petugas Inventaris 2, User/Kru 6 (minimal 1 Nonaktif)',
                (SELECT COUNT(*) FROM pengguna) = 9 AND (SELECT COUNT(*) FROM pengguna WHERE peran = 'sa') = 1
                AND (SELECT COUNT(*) FROM pengguna WHERE peran = 'pi') = 2 AND (SELECT COUNT(*) FROM pengguna WHERE peran = 'us') = 6
                AND EXISTS (SELECT 1 FROM pengguna WHERE status = 'Nonaktif')
                AND EXISTS (SELECT 1 FROM pengguna WHERE username = 'fiki.cantik' AND id = 1 AND peran = 'sa' AND status = 'Aktif')),
            ('V02 5 kategori, 50 unit, 5 preset, 12 proyek',
                (SELECT COUNT(*) FROM kategori_perlengkapan) = 5 AND (SELECT COUNT(*) FROM perlengkapan) = 50
                AND (SELECT COUNT(*) FROM preset_perlengkapan) = 5 AND (SELECT COUNT(*) FROM proyek) = 12),
            ('V03 kondisi unit: Baik 38, Maintenance 5, Rusak 4, Hilang 3; ada unit Nonaktif',
                (SELECT string_agg(kondisi || '=' || n, ' ' ORDER BY kondisi) FROM (SELECT kondisi, COUNT(*) n FROM perlengkapan GROUP BY kondisi) x)
                    = 'Baik=38 Hilang=3 Maintenance=5 Rusak=4'
                AND EXISTS (SELECT 1 FROM perlengkapan WHERE status_aktif = 'Nonaktif')),
            ('V04 semua status proyek terwakili', (SELECT COUNT(DISTINCT status) FROM proyek) = 5),
            ('V05 nomor_terakhir kategori = nomor kode unit tertinggi', NOT EXISTS (
                SELECT 1 FROM kategori_perlengkapan c
                WHERE c.nomor_terakhir <> (SELECT COALESCE(MAX(substring(u.kode_unit FROM '\d+$')::int), 0) FROM perlengkapan u WHERE u.kategori_id = c.id)
                   OR EXISTS (SELECT 1 FROM perlengkapan u WHERE u.kategori_id = c.id AND u.kode_unit NOT LIKE c.kode_awalan || '-%'))),
            -- Proyek, tim, persiapan
            ('V06 jadwal: batas persiapan H-1 20.00 <= mulai <= selesai', NOT EXISTS (
                SELECT 1 FROM proyek WHERE deadline_persiapan <> (mulai::date - 1) + time '20:00' OR selesai < mulai)),
            ('V07 satu baris persiapan per proyek', NOT EXISTS (
                SELECT 1 FROM proyek p WHERE (SELECT COUNT(*) FROM persiapan_proyek s WHERE s.proyek_id = p.id) <> 1)),
            ('V08 PIC = User/Kru dan tidak tercatat ganda sebagai kru; kru = User/Kru', NOT EXISTS (
                SELECT 1 FROM proyek p JOIN pengguna u ON u.id = p.pic_id WHERE u.peran <> 'us'
                UNION ALL SELECT 1 FROM anggota_proyek a JOIN proyek p ON p.id = a.proyek_id WHERE a.pengguna_id = p.pic_id
                UNION ALL SELECT 1 FROM anggota_proyek a JOIN pengguna u ON u.id = a.pengguna_id WHERE u.peran <> 'us')),
            ('V09 PIC dan kru proyek aktif berstatus Aktif', NOT EXISTS (
                SELECT 1 FROM aktif p JOIN pengguna u ON u.id = p.pic_id WHERE u.status <> 'Aktif'
                UNION ALL SELECT 1 FROM anggota_proyek a JOIN aktif p ON p.id = a.proyek_id JOIN pengguna u ON u.id = a.pengguna_id WHERE u.status <> 'Aktif')),
            ('V10 dibuat_oleh proyek = Admin; pencatat persiapan/transaksi = Admin atau Petugas', NOT EXISTS (
                SELECT 1 FROM proyek p JOIN pengguna u ON u.id = p.dibuat_oleh WHERE u.peran <> 'sa'
                UNION ALL SELECT 1 FROM transaksi_barang t JOIN pengguna u ON u.id = t.petugas_id WHERE u.peran NOT IN ('sa', 'pi')
                UNION ALL SELECT 1 FROM persiapan_proyek s JOIN pengguna u ON u.id IN (s.diperbarui_oleh, s.dikonfirmasi_oleh) WHERE u.peran NOT IN ('sa', 'pi'))),
            -- Kebutuhan dan alokasi
            ('V11 alokasi sesuai kebutuhan: kategori unit Studio, pemilik Milik Kru = PIC/kru, alokasi tidak melebihi kebutuhan', NOT EXISTS (
                SELECT 1 FROM alokasi_barang a JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id JOIN perlengkapan u ON u.id = a.perlengkapan_id
                WHERE u.kategori_id <> k.kategori_id
                UNION ALL
                SELECT 1 FROM alokasi_barang a JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id JOIN proyek p ON p.id = k.proyek_id
                WHERE a.sumber = 'Milik Kru' AND a.pemilik_id <> p.pic_id
                  AND NOT EXISTS (SELECT 1 FROM anggota_proyek ap WHERE ap.proyek_id = p.id AND ap.pengguna_id = a.pemilik_id)
                UNION ALL
                SELECT 1 FROM kebutuhan_proyek k
                WHERE (SELECT COALESCE(SUM(a.jumlah), 0) FROM alokasi_barang a WHERE a.kebutuhan_id = k.id AND a.status <> 'Dibatalkan') > k.jumlah)),
            ('V12 rentang alokasi = tanggal batas persiapan s.d. tanggal selesai proyek', NOT EXISTS (
                SELECT 1 FROM alokasi_barang a JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id JOIN proyek p ON p.id = k.proyek_id
                WHERE a.tgl_mulai <> LEAST(p.deadline_persiapan::date, p.mulai::date) OR a.tgl_selesai <> p.selesai::date)),
            ('V13 FIX-05: setiap unit Studio paling banyak satu ikatan (dipinjam/reservasi aktif)', NOT EXISTS (
                SELECT 1 FROM ikatan GROUP BY perlengkapan_id HAVING COUNT(*) > 1)),
            ('V14 reservasi aktif (belum keluar) hanya pada unit Aktif dan Baik', NOT EXISTS (
                SELECT 1 FROM ikatan i JOIN perlengkapan u ON u.id = i.perlengkapan_id
                WHERE i.jenis = 'reservasi' AND (u.status_aktif <> 'Aktif' OR u.kondisi <> 'Baik'))),
            ('V15 tidak ada unit Studio yang secara fisik keluar di dua proyek pada waktu beririsan', NOT EXISTS (
                SELECT 1 FROM periode x JOIN periode y ON x.perlengkapan_id = y.perlengkapan_id AND x.alokasi_id < y.alokasi_id
                WHERE x.dari < y.sampai AND y.dari < x.sampai)),
            ('V16 rental: diterima sebelum keluar; dikembalikan ke vendor hanya setelah seluruh unit kembali dari proyek', NOT EXISTS (
                SELECT 1 FROM alokasi_barang a JOIN keluar kl ON kl.alokasi_id = a.id
                WHERE a.sumber = 'Rental' AND (a.diterima_pada IS NULL OR a.diterima_pada > kl.waktu)
                UNION ALL
                SELECT 1 FROM alokasi_barang a LEFT JOIN saldo s ON s.alokasi_id = a.id LEFT JOIN kembali_terakhir kt ON kt.alokasi_id = a.id
                WHERE a.dikembalikan_vendor_pada IS NOT NULL AND (COALESCE(s.sisa, 0) > 0 OR a.dikembalikan_vendor_pada < kt.waktu))),
            -- Serah terima dan saldo
            ('V17 satu transaksi Keluar per alokasi, jumlah keluar = jumlah alokasi, hanya alokasi Dikonfirmasi', NOT EXISTS (
                SELECT 1 FROM detail_transaksi d JOIN transaksi_barang t ON t.id = d.transaksi_id JOIN alokasi_barang a ON a.id = d.alokasi_id
                WHERE t.jenis = 'Keluar' GROUP BY d.alokasi_id, a.jumlah, a.status HAVING COUNT(*) > 1 OR SUM(d.jumlah) <> a.jumlah OR a.status <> 'Dikonfirmasi')),
            ('V18 saldo: tidak negatif, sisa = sisa_kewajiban + hilang_selesai, kembali hanya untuk alokasi yang keluar', NOT EXISTS (
                SELECT 1 FROM saldo WHERE sisa < 0 OR sisa_kewajiban < 0 OR sisa <> sisa_kewajiban + hilang_selesai)
                AND NOT EXISTS (SELECT 1 FROM detail_transaksi d JOIN transaksi_barang t ON t.id = d.transaksi_id
                                WHERE t.jenis = 'Kembali' AND NOT EXISTS (SELECT 1 FROM keluar kl WHERE kl.alokasi_id = d.alokasi_id))),
            ('V19 transaksi milik proyek alokasinya; penerima Keluar = PIC/kru aktif proyek', NOT EXISTS (
                SELECT 1 FROM detail_transaksi d JOIN transaksi_barang t ON t.id = d.transaksi_id JOIN alokasi_barang a ON a.id = d.alokasi_id
                JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id WHERE k.proyek_id <> t.proyek_id
                UNION ALL
                SELECT 1 FROM transaksi_barang t JOIN proyek p ON p.id = t.proyek_id
                WHERE t.jenis = 'Keluar' AND t.penerima_id <> p.pic_id
                  AND NOT EXISTS (SELECT 1 FROM anggota_proyek ap WHERE ap.proyek_id = p.id AND ap.pengguna_id = t.penerima_id))),
            ('V20 barang keluar hanya setelah persiapan dikonfirmasi (tidak ada data lama tanpa konfirmasi)', NOT EXISTS (
                SELECT 1 FROM transaksi_barang t JOIN persiapan_proyek s ON s.proyek_id = t.proyek_id
                WHERE t.jenis = 'Keluar' AND (s.dikonfirmasi_pada IS NULL OR s.dikonfirmasi_pada > t.waktu))),
            ('V21 persiapan terkonfirmasi yang belum keluar memenuhi seluruh syarat (tidak dicabut otomatis)', NOT EXISTS (
                SELECT 1 FROM aktif p JOIN persiapan_proyek s ON s.proyek_id = p.id
                WHERE s.dikonfirmasi_pada IS NOT NULL AND NOT EXISTS (SELECT 1 FROM transaksi_barang t WHERE t.proyek_id = p.id)
                  AND (EXISTS (SELECT 1 FROM kebutuhan_proyek k WHERE k.proyek_id = p.id
                               AND (SELECT COALESCE(SUM(a.jumlah), 0) FROM alokasi_barang a WHERE a.kebutuhan_id = k.id AND a.status <> 'Dibatalkan') <> k.jumlah)
                       OR EXISTS (SELECT 1 FROM alokasi_barang a JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id LEFT JOIN perlengkapan u ON u.id = a.perlengkapan_id
                                  WHERE k.proyek_id = p.id AND a.status <> 'Dibatalkan'
                                    AND (a.status <> 'Dikonfirmasi' OR NOT a.diperiksa
                                         OR (a.sumber = 'Rental' AND (a.diterima_pada IS NULL OR a.dikembalikan_vendor_pada IS NOT NULL))
                                         OR (a.sumber = 'Studio' AND (u.status_aktif <> 'Aktif' OR u.kondisi <> 'Baik'))))))),
            -- Insiden dan kehilangan (FIX-06)
            ('V22 laporan kehilangan merujuk rincian KELUAR Studio unit dan proyek yang sama', NOT EXISTS (
                SELECT 1 FROM laporan_insiden i LEFT JOIN detail_transaksi d ON d.id = i.detail_id
                LEFT JOIN transaksi_barang t ON t.id = d.transaksi_id LEFT JOIN alokasi_barang a ON a.id = d.alokasi_id
                LEFT JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id
                WHERE i.jenis = 'Hilang' AND (t.jenis IS DISTINCT FROM 'Keluar' OR a.sumber IS DISTINCT FROM 'Studio'
                    OR a.perlengkapan_id IS DISTINCT FROM i.perlengkapan_id OR i.proyek_id IS DISTINCT FROM k.proyek_id))),
            ('V23 insiden otomatis merujuk rincian KEMBALI unit yang sama dengan kondisi sama', NOT EXISTS (
                SELECT 1 FROM laporan_insiden i JOIN detail_transaksi d ON d.id = i.detail_id JOIN transaksi_barang t ON t.id = d.transaksi_id
                JOIN alokasi_barang a ON a.id = d.alokasi_id
                WHERE i.jenis <> 'Hilang' AND (t.jenis <> 'Kembali' OR a.perlengkapan_id <> i.perlengkapan_id
                    OR d.kondisi <> CASE i.jenis WHEN 'Rusak' THEN 'Rusak' ELSE 'Maintenance' END))),
            ('V24 unit Hilang <=> kehilangan terbuka atau Tidak Ditemukan dan barang belum kembali', NOT EXISTS (
                SELECT 1 FROM perlengkapan u
                WHERE (u.kondisi = 'Hilang') <> EXISTS (
                    SELECT 1 FROM laporan_insiden i JOIN detail_transaksi d ON d.id = i.detail_id JOIN saldo s ON s.alokasi_id = d.alokasi_id
                    WHERE i.perlengkapan_id = u.id AND i.jenis = 'Hilang' AND (i.status <> 'Selesai' OR i.hasil = 'Tidak Ditemukan') AND s.sisa > 0))),
            ('V25 kehilangan Ditemukan punya transaksi Kembali nyata setelah laporan; Tidak Ditemukan tanpa Kembali', NOT EXISTS (
                SELECT 1 FROM laporan_insiden i JOIN detail_transaksi dk ON dk.id = i.detail_id
                WHERE i.jenis = 'Hilang' AND i.hasil = 'Ditemukan' AND NOT EXISTS (
                    SELECT 1 FROM detail_transaksi d JOIN transaksi_barang t ON t.id = d.transaksi_id
                    WHERE d.alokasi_id = dk.alokasi_id AND t.jenis = 'Kembali' AND t.waktu >= i.waktu AND t.catatan LIKE '%' || i.kode || '%')
                UNION ALL
                SELECT 1 FROM laporan_insiden i JOIN detail_transaksi dk ON dk.id = i.detail_id
                WHERE i.jenis = 'Hilang' AND (i.hasil IS NULL OR i.hasil = 'Tidak Ditemukan') AND EXISTS (
                    SELECT 1 FROM detail_transaksi d JOIN transaksi_barang t ON t.id = d.transaksi_id
                    WHERE d.alokasi_id = dk.alokasi_id AND t.jenis = 'Kembali'))),
            ('V26 proyek tertutup tanpa barang Studio di luar maupun kehilangan terbuka', NOT EXISTS (
                SELECT 1 FROM proyek p JOIN saldo s ON s.proyek_id = p.id
                WHERE p.status IN ('Selesai', 'Dibatalkan') AND s.sumber = 'Studio' AND (s.sisa_kewajiban > 0 OR s.hilang_ditangani > 0))),
            ('V27 setiap unit dengan insiden terbuka berkondisi tidak Baik', NOT EXISTS (
                SELECT 1 FROM laporan_insiden i JOIN perlengkapan u ON u.id = i.perlengkapan_id WHERE i.status <> 'Selesai' AND u.kondisi = 'Baik')),
            -- Recheck (FIX-08)
            ('V28 recheck: PIC proyek, alokasi milik proyek yang sama, sudah keluar sebelum recheck, Studio 1 unit, belum kembali saat recheck', NOT EXISTS (
                SELECT 1 FROM recheck_lapangan rk JOIN proyek p ON p.id = rk.proyek_id WHERE rk.diperiksa_oleh <> p.pic_id
                UNION ALL
                SELECT 1 FROM detail_recheck_lapangan d JOIN recheck_lapangan rk ON rk.id = d.recheck_id
                JOIN alokasi_barang a ON a.id = d.alokasi_id JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id
                LEFT JOIN keluar kl ON kl.alokasi_id = a.id
                WHERE k.proyek_id <> rk.proyek_id OR kl.alokasi_id IS NULL OR COALESCE(kl.dicatat_pada, kl.waktu) > rk.waktu_konfirmasi
                   OR (a.sumber = 'Studio' AND d.jumlah_diperiksa <> 1) OR d.jumlah_diperiksa <> a.jumlah
                   OR EXISTS (SELECT 1 FROM detail_transaksi x JOIN transaksi_barang t ON t.id = x.transaksi_id
                              WHERE x.alokasi_id = a.id AND t.jenis = 'Kembali' AND t.waktu <= rk.waktu_konfirmasi))),
            ('V29 recheck mencakup seluruh alokasi yang di luar saat konfirmasi', NOT EXISTS (
                SELECT 1 FROM recheck_lapangan rk JOIN keluar kl ON kl.proyek_id = rk.proyek_id
                WHERE COALESCE(kl.dicatat_pada, kl.waktu) <= rk.waktu_konfirmasi
                  AND NOT EXISTS (SELECT 1 FROM detail_transaksi x JOIN transaksi_barang t ON t.id = x.transaksi_id
                                  WHERE x.alokasi_id = kl.alokasi_id AND t.jenis = 'Kembali' AND t.waktu <= rk.waktu_konfirmasi)
                  AND NOT EXISTS (SELECT 1 FROM detail_recheck_lapangan d WHERE d.recheck_id = rk.id AND d.alokasi_id = kl.alokasi_id))),
            ('V30 unit tidak ditemukan saat recheck dilaporkan hilang SESUDAH recheck (recheck tidak menetapkan kehilangan)', NOT EXISTS (
                SELECT 1 FROM detail_recheck_lapangan d JOIN recheck_lapangan rk ON rk.id = d.recheck_id JOIN alokasi_barang a ON a.id = d.alokasi_id
                JOIN keluar kl ON kl.alokasi_id = a.id
                WHERE a.sumber = 'Studio' AND d.jumlah_ditemukan < d.jumlah_diperiksa
                  AND NOT EXISTS (SELECT 1 FROM laporan_insiden i JOIN detail_transaksi dk ON dk.id = i.detail_id
                                  WHERE dk.alokasi_id = a.id AND i.jenis = 'Hilang' AND i.waktu > rk.waktu_konfirmasi))),
            -- Kronologi dan riwayat
            ('V31 seluruh kejadian tercatat sebelum tanggal acuan', NOT EXISTS (
                SELECT 1 FROM riwayat_aktivitas WHERE waktu >= acuan
                UNION ALL SELECT 1 FROM transaksi_barang WHERE waktu >= acuan OR dicatat_pada >= acuan OR dicatat_pada < waktu
                UNION ALL SELECT 1 FROM laporan_insiden WHERE waktu >= acuan OR diselesaikan_pada >= acuan OR diselesaikan_pada < waktu
                UNION ALL SELECT 1 FROM recheck_lapangan WHERE waktu_konfirmasi >= acuan
                UNION ALL SELECT 1 FROM persiapan_proyek WHERE diperbarui_pada >= acuan OR dikonfirmasi_pada >= acuan OR batal_pada >= acuan
                UNION ALL SELECT 1 FROM alokasi_barang WHERE diterima_pada >= acuan OR dikembalikan_vendor_pada >= acuan)),
            ('V32 kronologi: persiapan dikonfirmasi sebelum batas, kembali/insiden/recheck sesudah keluar', NOT EXISTS (
                SELECT 1 FROM persiapan_proyek s JOIN proyek p ON p.id = s.proyek_id WHERE s.dikonfirmasi_pada > p.deadline_persiapan
                UNION ALL
                SELECT 1 FROM detail_transaksi d JOIN transaksi_barang t ON t.id = d.transaksi_id JOIN keluar kl ON kl.alokasi_id = d.alokasi_id
                WHERE t.jenis = 'Kembali' AND t.waktu < kl.waktu
                UNION ALL
                SELECT 1 FROM laporan_insiden i JOIN detail_transaksi d ON d.id = i.detail_id JOIN keluar kl ON kl.alokasi_id = d.alokasi_id
                WHERE i.waktu < kl.waktu
                UNION ALL
                SELECT 1 FROM recheck_lapangan rk JOIN proyek p ON p.id = rk.proyek_id WHERE rk.waktu_konfirmasi < p.mulai)),
            ('V33 kode dokumen urut waktu (PRJ = waktu dibuat, TRX = waktu transaksi, INS = waktu laporan)', NOT EXISTS (
                SELECT 1 FROM (SELECT kode, waktu, lag(waktu) OVER (ORDER BY kode) AS sebelum FROM transaksi_barang) x WHERE waktu < sebelum
                UNION ALL
                SELECT 1 FROM (SELECT kode, waktu, lag(waktu) OVER (ORDER BY kode) AS sebelum FROM laporan_insiden) x WHERE waktu < sebelum
                UNION ALL
                SELECT 1 FROM (SELECT p.kode, r.waktu, lag(r.waktu) OVER (ORDER BY p.kode) AS sebelum
                               FROM proyek p JOIN riwayat_aktivitas r ON r.aksi = 'Proyek' AND r.keterangan = 'Proyek baru dibuat'
                                    AND r.objek = p.kode || ' · ' || p.nama) x WHERE waktu < sebelum)),
            ('V34 riwayat: id urut waktu, pelaku ada, setiap proyek punya log pembuatan', NOT EXISTS (
                SELECT 1 FROM (SELECT waktu, lag(waktu) OVER (ORDER BY id) AS sebelum FROM riwayat_aktivitas) x WHERE waktu < sebelum)
                AND NOT EXISTS (SELECT 1 FROM riwayat_aktivitas WHERE pengguna_id IS NULL)
                AND NOT EXISTS (SELECT 1 FROM proyek p WHERE NOT EXISTS (
                    SELECT 1 FROM riwayat_aktivitas r WHERE r.aksi = 'Proyek' AND r.objek = p.kode || ' · ' || p.nama AND r.keterangan = 'Proyek baru dibuat'))),
            ('V35 riwayat mencatat setiap transaksi, insiden, dan recheck', NOT EXISTS (
                SELECT 1 FROM transaksi_barang t WHERE NOT EXISTS (SELECT 1 FROM riwayat_aktivitas r WHERE r.objek LIKE '% · ' || t.kode)
                UNION ALL SELECT 1 FROM laporan_insiden i WHERE NOT EXISTS (SELECT 1 FROM riwayat_aktivitas r WHERE r.aksi = 'Insiden' AND r.keterangan LIKE i.kode || ' · %')
                UNION ALL SELECT 1 FROM recheck_lapangan rk JOIN proyek p ON p.id = rk.proyek_id
                          WHERE NOT EXISTS (SELECT 1 FROM riwayat_aktivitas r WHERE r.aksi = 'Recheck Lapangan' AND r.objek = p.kode || ' · Recheck lapangan'))),
            -- Skenario batas persiapan pada tanggal A
            ('V37 batas persiapan: hanya PRJ-010 lewat batas (checklist sebagian, kebutuhan kurang, tanpa konfirmasi); PRJ-008 batas A 20.00; PRJ-009 dikonfirmasi',
                (SELECT string_agg(kode, ',' ORDER BY kode) FROM lewat_batas) = 'PRJ-010'
                AND EXISTS (SELECT 1 FROM persiapan_nilai WHERE kode = 'PRJ-010' AND selesai > 0 AND selesai < total AND kurang > 0)
                AND EXISTS (SELECT 1 FROM persiapan_proyek s JOIN proyek p ON p.id = s.proyek_id
                            WHERE p.kode = 'PRJ-010' AND s.dikonfirmasi_pada IS NULL AND s.diperbarui_pada <= p.deadline_persiapan)
                AND EXISTS (SELECT 1 FROM persiapan_nilai WHERE kode = 'PRJ-008' AND deadline_persiapan = acuan + time '20:00'
                            AND NOT (total > 0 AND selesai = total AND kurang = 0))
                AND EXISTS (SELECT 1 FROM persiapan_proyek s JOIN proyek p ON p.id = s.proyek_id WHERE p.kode = 'PRJ-008' AND s.dikonfirmasi_pada IS NULL)
                AND EXISTS (SELECT 1 FROM persiapan_proyek s JOIN proyek p ON p.id = s.proyek_id WHERE p.kode = 'PRJ-009' AND s.dikonfirmasi_pada IS NOT NULL))
        ) AS t (cek, ok)
    LOOP
        IF COALESCE(baris.ok, false) THEN
            RAISE NOTICE 'OK     %', baris.cek;
        ELSE
            RAISE WARNING 'GAGAL  %', baris.cek;
            gagal := gagal + 1;
        END IF;
    END LOOP;
    IF gagal > 0 THEN
        RAISE EXCEPTION 'Validasi seed demo GAGAL: % pemeriksaan tidak terpenuhi. Seluruh perubahan dibatalkan.', gagal;
    END IF;
    RAISE NOTICE 'Validasi seed demo selesai: semua pemeriksaan OK (tanggal acuan %).', acuan;
END $$;

-- V36 sequence: nilai berikutnya (last_value bila belum dipanggil, last_value + 1 bila sudah) harus melewati data.
DO $$
DECLARE
    t text;
    seq text;
    maks bigint;
    akhir bigint;
    dipanggil boolean;
    gagal text := '';
BEGIN
    FOR t, seq IN
        SELECT x, pg_get_serial_sequence(x, 'id') FROM unnest(ARRAY['pengguna', 'kategori_perlengkapan', 'perlengkapan', 'proyek',
            'anggota_proyek', 'preset_perlengkapan', 'detail_preset', 'kebutuhan_proyek', 'alokasi_barang', 'persiapan_proyek',
            'transaksi_barang', 'detail_transaksi', 'laporan_insiden', 'riwayat_aktivitas', 'recheck_lapangan', 'detail_recheck_lapangan']) x
        UNION ALL SELECT 'proyek#kode', 'seq_kode_proyek'
        UNION ALL SELECT 'transaksi_barang#kode', 'seq_kode_transaksi'
        UNION ALL SELECT 'laporan_insiden#kode', 'seq_kode_insiden'
    LOOP
        IF t LIKE '%#kode' THEN
            EXECUTE format('SELECT COALESCE(MAX(substring(kode FROM 5)::int), 0) FROM %I', split_part(t, '#', 1)) INTO maks;
        ELSE
            EXECUTE format('SELECT COALESCE(MAX(id), 0) FROM %I', t) INTO maks;
        END IF;
        EXECUTE format('SELECT last_value, is_called FROM %s', seq) INTO akhir, dipanggil;
        IF (CASE WHEN dipanggil THEN akhir + 1 ELSE akhir END) <= maks THEN
            gagal := gagal || format(' %s (berikut %s, data %s)', seq, CASE WHEN dipanggil THEN akhir + 1 ELSE akhir END, maks);
        END IF;
    END LOOP;
    IF gagal <> '' THEN
        RAISE EXCEPTION 'Validasi seed demo GAGAL: V36 sequence tertinggal dari data:%', gagal;
    END IF;
    RAISE NOTICE 'OK     V36 sequence identity dan kode dokumen berikutnya tidak bentrok dengan data';
END $$;

DROP FUNCTION pg_temp.w(text, int, text);
DROP FUNCTION pg_temp.d(text, int);
DROP FUNCTION pg_temp.tgl(timestamp, text);
DROP FUNCTION pg_temp.ymdhm(timestamp);
