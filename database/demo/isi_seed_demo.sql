-- PhotoOps — Seed Demo V2: ISI DATA (tanpa BEGIN/COMMIT). Jangan dijalankan langsung.
-- Dipanggil di dalam SATU transaksi oleh:
--   database/002_seed_demo.sql              (database kosong: development lokal / Supabase langkah 3)
--   database/demo/reset_seed_demo.sql       (kosongkan 16 tabel bisnis lalu isi ulang; perlu persetujuan terpisah)
-- Tabel ditulis tanpa nama schema: pemanggil mengatur search_path (public di lokal, photoops di Supabase).
--
-- Tanggal acuan (satu parameter): setting photoops.tanggal_acuan (YYYY-MM-DD) bila diisi pemanggil, selain itu tanggal
-- hari ini zona Asia/Jakarta. Semua jadwal, transaksi, insiden, dan riwayat dihitung relatif terhadap tanggal acuan A:
--   A  = tanggal acuan (hari "sekarang" data demo); kejadian terakhir tercatat paling lambat A-1 malam.
--   B  = jadwal Wedding Baskoro = MIN(A-24, tanggal 8 dari akhir bulan sebelumnya): selalu di bulan sebelum A.
--   W  = jadwal Wisuda Universitas = A-16.
--   X  = jadwal Prewedding Adit & Nabila = hari terakhir bulan yang memuat A+14 (selalu lintas bulan, X s.d. X+1).
-- Untuk demo yang konsisten jalankan aplikasi dengan PHOTOOPS_TANGGAL_DEMO = tanggal acuan yang sama (atau seed pada hari
-- presentasi tanpa parameter). Lihat database/demo/README.md.
--
-- Kata sandi: akun TIDAK diberi hash kata sandi yang bisa dipakai. password_hash diisi penanda '!seed-demo:belum-diatur'
-- (bukan hash bcrypt, password_verify() selalu gagal). Kata sandi diatur sesudahnya lewat
-- database/supabase/buat_sandi_demo.php (atau dipertahankan oleh reset_seed_demo.sql untuk username yang sudah ada).
--
-- ID ditulis eksplisit agar mudah ditelusuri; sequence identity dan sequence kode dokumen diselaraskan di akhir dengan
-- ALTER SEQUENCE ... RESTART (transaksional: ikut batal bila transaksi gagal, berbeda dengan setval()).

SET client_encoding = 'UTF8';

-- ---------------------------------------------------------------------------------------------
-- 0. Tanggal acuan dan fungsi bantu sementara (pg_temp; hilang saat sesi berakhir, tidak masuk schema aplikasi).
-- ---------------------------------------------------------------------------------------------
DO $$
DECLARE
    nilai text := COALESCE(current_setting('photoops.tanggal_acuan', true), '');
BEGIN
    IF nilai <> '' AND (nilai !~ '^\d{4}-\d{2}-\d{2}$' OR to_char(to_date(nilai, 'YYYY-MM-DD'), 'YYYY-MM-DD') <> nilai) THEN
        RAISE EXCEPTION 'BERHENTI: photoops.tanggal_acuan harus berformat YYYY-MM-DD yang valid (diterima: %).', nilai;
    END IF;
    IF EXISTS (SELECT 1 FROM pengguna) OR EXISTS (SELECT 1 FROM proyek) OR EXISTS (SELECT 1 FROM perlengkapan)
       OR EXISTS (SELECT 1 FROM riwayat_aktivitas) THEN
        RAISE EXCEPTION 'BERHENTI: tabel bisnis belum kosong. Seed demo hanya untuk tabel kosong (gunakan reset_seed_demo.sql).';
    END IF;
END $$;

CREATE TEMP TABLE _basis ON COMMIT DROP AS
WITH acuan AS (
    SELECT COALESCE(NULLIF(current_setting('photoops.tanggal_acuan', true), ''),
                    to_char(now() AT TIME ZONE 'Asia/Jakarta', 'YYYY-MM-DD'))::date AS a
)
SELECT a,
       LEAST(a - 24, date_trunc('month', a)::date - 8) AS b,
       a - 16 AS w,
       (date_trunc('month', a + 14) + interval '1 month' - interval '1 day')::date AS x
FROM acuan;

-- Waktu = tanggal basis + hari + jam ('HH24:MI').
CREATE FUNCTION pg_temp.w(basis text, hari int, jam text) RETURNS timestamp LANGUAGE sql STABLE AS $$
    SELECT (CASE basis WHEN 'A' THEN a WHEN 'B' THEN b WHEN 'W' THEN w WHEN 'X' THEN x END + hari) + jam::time FROM _basis
$$;
CREATE FUNCTION pg_temp.d(basis text, hari int) RETURNS date LANGUAGE sql STABLE AS $$
    SELECT CASE basis WHEN 'A' THEN a WHEN 'B' THEN b WHEN 'W' THEN w WHEN 'X' THEN x END + hari FROM _basis
$$;
-- Sama dengan tgl() di includes/helpers.php: 'pendek' = "16 Des 2026", 'lengkap' = "16 Des 2026 · 08.00".
CREATE FUNCTION pg_temp.tgl(t timestamp, bentuk text) RETURNS text LANGUAGE sql IMMUTABLE AS $$
    SELECT extract(day FROM t)::int || ' '
        || (ARRAY['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'])[extract(month FROM t)::int]
        || ' ' || extract(year FROM t)::int
        || CASE WHEN bentuk = 'lengkap' THEN ' · ' || to_char(t, 'HH24.MI') ELSE '' END
$$;
CREATE FUNCTION pg_temp.ymdhm(t timestamp) RETURNS text LANGUAGE sql IMMUTABLE AS $$
    SELECT to_char(t, 'YYYY-MM-DD HH24:MI')
$$;

-- ---------------------------------------------------------------------------------------------
-- 1. Akun (9): 1 Admin, 2 Petugas Inventaris, 6 User/Kru (5 Aktif, 1 Nonaktif). Nama dan kontak fiktif (domain .test).
--    Identitas Admin dipertahankan: id 1, username fiki.cantik, nama Fiki Azka.
-- ---------------------------------------------------------------------------------------------
INSERT INTO pengguna (id, nama, username, email, password_hash, peran, jenis_anggota, telepon, status) VALUES
    (1, 'Fiki Azka',     'fiki.cantik',  'fiki.azka@photoops.test',     '!seed-demo:belum-diatur', 'sa', 'Internal',   '0812-5550-0101', 'Aktif'),
    (2, 'Bambang Santoso', 'bams.nyo', 'bams.nyo@photoops.test',      '!seed-demo:belum-diatur', 'pi', 'Internal',   '0812-5550-0102', 'Aktif'),
    (3, 'Rizky Pratama', 'rizky.p',      'rizky.pratama@photoops.test', '!seed-demo:belum-diatur', 'us', 'Freelancer', '0813-5550-0103', 'Aktif'),
    (4, 'Sari Dewi',     'sari.dewi',    'sari.dewi@photoops.test',     '!seed-demo:belum-diatur', 'us', 'Internal',   '0813-5550-0104', 'Aktif'),
    (5, 'Bagas Saputra', 'bagas.s',      'bagas.saputra@photoops.test', '!seed-demo:belum-diatur', 'us', 'Internal',   '0813-5550-0105', 'Aktif'),
    (6, 'Dimas Arya',    'dimas.a',      'dimas.arya@photoops.test',    '!seed-demo:belum-diatur', 'us', 'Freelancer', '0857-5550-0106', 'Aktif'),
    (7, 'Nina Kartika',  'nina.k',       'nina.kartika@photoops.test',  '!seed-demo:belum-diatur', 'us', 'Internal',   '0813-5550-0107', 'Aktif'),
    (8, 'Wulan Pertiwi', 'wulan.p',      'wulan.pertiwi@photoops.test', '!seed-demo:belum-diatur', 'pi', 'Internal',   '0812-5550-0108', 'Aktif'),
    (9, 'Yoga Prasetyo', 'yoga.p',       'yoga.prasetyo@photoops.test', '!seed-demo:belum-diatur', 'us', 'Freelancer', '0857-5550-0109', 'Nonaktif');

-- ---------------------------------------------------------------------------------------------
-- 2. Kategori (5) dan unit Studio (50). nomor_terakhir = nomor kode unit tertinggi per kategori.
--    Kondisi: Baik 38 (2 di antaranya Nonaktif), Maintenance 5, Rusak 4 (1 Nonaktif), Hilang 3.
--    Kondisi akhir setiap unit sesuai kejadiannya (insiden, pengembalian, kehilangan, atau ubah kondisi di Inventaris).
-- ---------------------------------------------------------------------------------------------
INSERT INTO kategori_perlengkapan (id, nama, kode_awalan, deskripsi, nomor_terakhir) VALUES
    (1, 'Kamera',      'CAM', 'Body kamera foto dan video', 12),
    (2, 'Lensa',       'LNS', 'Lensa semua mount', 12),
    (3, 'Pencahayaan', 'LGT', 'Lampu LED, flash, softbox', 10),
    (4, 'Aksesori',    'STD', 'Stand, tripod, gimbal', 10),
    (5, 'Penyimpanan', 'MEM', 'SD card, SSD, card reader', 6);

INSERT INTO perlengkapan (id, kode_unit, nama, merek, kategori_id, kondisi, status_aktif, catatan) VALUES
    (1,  'CAM-001', 'Sony A7 III',          'Sony',     1, 'Baik',        'Aktif',    ''),
    (2,  'CAM-002', 'Sony A7 III',          'Sony',     1, 'Baik',        'Aktif',    ''),
    (3,  'CAM-003', 'Sony A7 III',          'Sony',     1, 'Baik',        'Aktif',    ''),
    (4,  'CAM-004', 'Sony A7 IV',           'Sony',     1, 'Baik',        'Aktif',    ''),
    (5,  'CAM-005', 'Sony A7 IV',           'Sony',     1, 'Baik',        'Aktif',    ''),
    (6,  'CAM-006', 'Canon EOS R6 Mark II', 'Canon',    1, 'Baik',        'Aktif',    ''),
    (7,  'CAM-007', 'Canon EOS R6 Mark II', 'Canon',    1, 'Baik',        'Aktif',    ''),
    (8,  'CAM-008', 'Fujifilm X-T5',        'Fujifilm', 1, 'Baik',        'Aktif',    ''),
    (9,  'CAM-009', 'Sony FX3',             'Sony',     1, 'Baik',        'Aktif',    ''),
    (10, 'CAM-010', 'Canon EOS 6D Mark II', 'Canon',    1, 'Baik',        'Nonaktif', 'Unit lama, tidak dipakai lagi untuk proyek'),
    (11, 'CAM-011', 'Sony A7 IV',           'Sony',     1, 'Maintenance', 'Aktif',    'Pembersihan sensor dan cek shutter terjadwal'),
    (12, 'CAM-012', 'Sony A7 III',          'Sony',     1, 'Rusak',       'Aktif',    'Layar LCD retak, di service center'),
    (13, 'LNS-001', 'Sony FE 24-70mm f/2.8 GM II', 'Sony',     2, 'Baik',        'Aktif', ''),
    (14, 'LNS-002', 'Sony FE 24-70mm f/2.8 GM II', 'Sony',     2, 'Baik',        'Aktif', ''),
    (15, 'LNS-003', 'Sony FE 24-70mm f/2.8 GM II', 'Sony',     2, 'Baik',        'Aktif', ''),
    (16, 'LNS-004', 'Sony FE 85mm f/1.8',          'Sony',     2, 'Baik',        'Aktif', ''),
    (17, 'LNS-005', 'Sony FE 85mm f/1.8',          'Sony',     2, 'Hilang',      'Aktif', ''),
    (18, 'LNS-006', 'Sony FE 70-200mm f/4 G',      'Sony',     2, 'Baik',        'Aktif', ''),
    (19, 'LNS-007', 'Sony FE 16-35mm f/4 G',       'Sony',     2, 'Baik',        'Aktif', ''),
    (20, 'LNS-008', 'Canon RF 24-105mm f/4L',      'Canon',    2, 'Baik',        'Aktif', ''),
    (21, 'LNS-009', 'Canon RF 50mm f/1.8',         'Canon',    2, 'Baik',        'Aktif', ''),
    (22, 'LNS-010', 'Fujinon XF 16-55mm f/2.8',    'Fujifilm', 2, 'Baik',        'Aktif', ''),
    (23, 'LNS-011', 'Sony FE 90mm f/2.8 Macro G',  'Sony',     2, 'Maintenance', 'Aktif', 'Kalibrasi autofocus'),
    (24, 'LNS-012', 'Tamron 28-75mm f/2.8 G2',     'Tamron',   2, 'Rusak',       'Aktif', 'Elemen depan tergores, menunggu suku cadang'),
    (25, 'LGT-001', 'Godox SL60W',             'Godox',   3, 'Maintenance', 'Aktif',    'Kipas pendingin berisik'),
    (26, 'LGT-002', 'Godox SL60W',             'Godox',   3, 'Baik',        'Aktif',    ''),
    (27, 'LGT-003', 'Godox SL60W',             'Godox',   3, 'Baik',        'Aktif',    ''),
    (28, 'LGT-004', 'Aputure Amaran 200x S',   'Aputure', 3, 'Baik',        'Aktif',    ''),
    (29, 'LGT-005', 'Aputure Amaran 200x S',   'Aputure', 3, 'Baik',        'Aktif',    ''),
    (30, 'LGT-006', 'Godox V1 Flash (Sony)',   'Godox',   3, 'Hilang',      'Aktif',    ''),
    (31, 'LGT-007', 'Godox V1 Flash (Sony)',   'Godox',   3, 'Baik',        'Aktif',    ''),
    (32, 'LGT-008', 'Godox AD200 Pro',         'Godox',   3, 'Baik',        'Aktif',    ''),
    (33, 'LGT-009', 'Aputure Amaran 200x S',   'Aputure', 3, 'Maintenance', 'Aktif',    'Penggantian kabel power'),
    (34, 'LGT-010', 'Godox SL150W',            'Godox',   3, 'Rusak',       'Nonaktif', 'Rusak berat, menunggu penghapusan aset'),
    (35, 'STD-001', 'DJI RS 3 Pro Gimbal',     'DJI',       4, 'Rusak',       'Aktif',    'Motor tilt macet'),
    (36, 'STD-002', 'DJI RS 3 Pro Gimbal',     'DJI',       4, 'Baik',        'Aktif',    ''),
    (37, 'STD-003', 'Manfrotto 055 Tripod',    'Manfrotto', 4, 'Baik',        'Aktif',    ''),
    (38, 'STD-004', 'Manfrotto 055 Tripod',    'Manfrotto', 4, 'Baik',        'Aktif',    ''),
    (39, 'STD-005', 'Benro Video Tripod A673', 'Benro',     4, 'Baik',        'Aktif',    ''),
    (40, 'STD-006', 'Kupo C-Stand 40"',        'Kupo',      4, 'Baik',        'Aktif',    ''),
    (41, 'STD-007', 'Kupo C-Stand 40"',        'Kupo',      4, 'Baik',        'Aktif',    ''),
    (42, 'STD-008', 'Manfrotto 1004BAC Light Stand', 'Manfrotto', 4, 'Baik',        'Aktif',    ''),
    (43, 'STD-009', 'Manfrotto 190 Tripod',    'Manfrotto', 4, 'Baik',        'Nonaktif', 'Kunci kaki aus, dipensiunkan'),
    (44, 'STD-010', 'Benro Video Tripod A673', 'Benro',     4, 'Maintenance', 'Aktif',    'Penggantian fluid head'),
    (45, 'MEM-001', 'SanDisk Extreme Pro SD 128GB', 'SanDisk', 5, 'Baik',   'Aktif', ''),
    (46, 'MEM-002', 'SanDisk Extreme Pro SD 128GB', 'SanDisk', 5, 'Baik',   'Aktif', ''),
    (47, 'MEM-003', 'SanDisk Extreme Pro SD 128GB', 'SanDisk', 5, 'Hilang', 'Aktif', ''),
    (48, 'MEM-004', 'Sony Tough SD 256GB',          'Sony',    5, 'Baik',   'Aktif', ''),
    (49, 'MEM-005', 'Samsung T7 SSD 1TB',           'Samsung', 5, 'Baik',   'Aktif', ''),
    (50, 'MEM-006', 'Samsung T7 SSD 1TB',           'Samsung', 5, 'Baik',   'Aktif', '');

-- ---------------------------------------------------------------------------------------------
-- 3. Preset (5). nama_perlengkapan = nama model unit Studio yang ada.
-- ---------------------------------------------------------------------------------------------
INSERT INTO preset_perlengkapan (id, nama, deskripsi, dibuat_oleh, diubah_pada) VALUES
    (1, 'Wedding Basic',       'Akad dan resepsi satu hari, dua fotografer',          1, pg_temp.w('A', -60, '10:00')),
    (2, 'Prewedding Outdoor',  'Sesi luar ruang dengan flash portabel dan gimbal',     1, pg_temp.w('A', -55, '10:00')),
    (3, 'Event / Festival',    'Liputan acara panggung beberapa hari',                 2, pg_temp.w('A', -50, '10:00')),
    (4, 'Company Profile',     'Video profil perusahaan dengan lampu kontinu',         2, pg_temp.w('A', -45, '10:00')),
    (5, 'Product Photography', 'Foto produk di studio dengan lampu kontinu',           2, pg_temp.w('A', -20, '14:00'));

INSERT INTO detail_preset (id, preset_id, nama_perlengkapan, kategori_id, jumlah) VALUES
    (1, 1, 'Sony A7 III', 1, 2),
    (2, 1, 'Sony FE 24-70mm f/2.8 GM II', 2, 1),
    (3, 1, 'Sony FE 85mm f/1.8', 2, 1),
    (4, 1, 'Godox V1 Flash (Sony)', 3, 1),
    (5, 1, 'SanDisk Extreme Pro SD 128GB', 5, 2),
    (6, 2, 'Sony A7 IV', 1, 1),
    (7, 2, 'Sony FE 85mm f/1.8', 2, 1),
    (8, 2, 'Godox AD200 Pro', 3, 1),
    (9, 2, 'DJI RS 3 Pro Gimbal', 4, 1),
    (10, 3, 'Sony A7 IV', 1, 2),
    (11, 3, 'Sony FE 70-200mm f/4 G', 2, 1),
    (12, 3, 'Sony FE 24-70mm f/2.8 GM II', 2, 1),
    (13, 3, 'Samsung T7 SSD 1TB', 5, 1),
    (14, 3, 'Manfrotto 055 Tripod', 4, 1),
    (15, 4, 'Sony FX3', 1, 1),
    (16, 4, 'Sony FE 16-35mm f/4 G', 2, 1),
    (17, 4, 'Aputure Amaran 200x S', 3, 2),
    (18, 4, 'Benro Video Tripod A673', 4, 1),
    (19, 4, 'DJI RS 3 Pro Gimbal', 4, 1),
    (20, 5, 'Canon EOS R6 Mark II', 1, 1),
    (21, 5, 'Canon RF 24-105mm f/4L', 2, 1),
    (22, 5, 'Godox SL60W', 3, 1),
    (23, 5, 'Manfrotto 055 Tripod', 4, 1),
    (24, 5, 'Manfrotto 1004BAC Light Stand', 4, 1);

-- ---------------------------------------------------------------------------------------------
-- 4. Proyek (12). Kode PRJ urut waktu pembuatan. Batas persiapan H-1 pukul 20.00 (deadline_otomatis()).
--    Semua status nyata terwakili: Draf, Dijadwalkan, Berlangsung, Selesai, Dibatalkan.
--    Skenario batas persiapan pada tanggal A (dinilai aplikasi lewat persiapan_proyek(), tanpa label khusus):
--      PRJ-010 lewat batas  : acara A 13.00, batas A-1 20.00 terlewati; checklist 2/4, 2 alokasi Direncanakan, 2 unit belum dialokasikan;
--      PRJ-008 mendekati    : batas A 20.00 (kurang dari 48 jam), checklist 4/8;
--      PRJ-009 siap         : persiapan dikonfirmasi sebelum batas.
-- ---------------------------------------------------------------------------------------------
INSERT INTO proyek (id, kode, nama, klien, lokasi, mulai, selesai, deadline_persiapan, status, pic_id, catatan, dibuat_oleh) VALUES
    (1,  'PRJ-001', 'Wedding Baskoro', 'Keluarga Baskoro', 'Gedung Graha Sekar',
         pg_temp.w('B', 0, '08:00'),  pg_temp.w('B', 0, '22:00'),  pg_temp.w('B', -1, '20:00'),  'Selesai',     4, 'Akad pagi dan resepsi malam.', 1),
    (2,  'PRJ-002', 'Wisuda Universitas', 'Universitas Nusantara Raya', 'Auditorium Utama Kampus Nusantara Raya',
         pg_temp.w('W', 0, '07:00'),  pg_temp.w('W', 1, '16:00'),  pg_temp.w('W', -1, '20:00'),  'Selesai',     3, 'Dua hari sesi wisuda; lensa tele sewa dari vendor.', 1),
    (3,  'PRJ-003', 'Commercial Video', 'PT Kopi Senja Nusantara', 'Studio Kreatif Selatan',
         pg_temp.w('A', 10, '08:00'), pg_temp.w('A', 11, '18:00'), pg_temp.w('A', 9, '20:00'),   'Dibatalkan',  5, 'Klien menunda produksi ke kuartal berikutnya.', 1),
    (4,  'PRJ-004', 'Fashion Campaign', 'Label Busana Kirana', 'Rooftop Hotel Lintang',
         pg_temp.w('A', -5, '09:00'), pg_temp.w('A', -4, '18:00'), pg_temp.w('A', -6, '20:00'),  'Berlangsung', 4, 'Pengembalian bertahap; sebagian alat masih di mobil operasional.', 1),
    (5,  'PRJ-005', 'Wedding Dimas & Alya', 'Keluarga Dimas & Alya', 'Taman Kebun Teh Lembah Hijau',
         pg_temp.w('A', -3, '07:00'), pg_temp.w('A', -3, '22:00'), pg_temp.w('A', -4, '20:00'),  'Berlangsung', 3, 'Dua unit belum ditemukan setelah acara.', 1),
    (6,  'PRJ-006', 'Dokumentasi Festival', 'Festival Musik Langit Senja', 'Lapangan Kota Baru',
         pg_temp.w('A', -1, '14:00'), pg_temp.w('A', 1, '23:00'),  pg_temp.w('A', -2, '20:00'),  'Berlangsung', 7, 'Liputan tiga hari, dua panggung.', 1),
    (7,  'PRJ-007', 'Graduation Session', 'SMA Cendekia Mandiri', 'Aula SMA Cendekia Mandiri',
         pg_temp.w('A', -1, '13:00'), pg_temp.w('A', -1, '18:00'), pg_temp.w('A', -2, '20:00'),  'Berlangsung', 6, 'Recheck lapangan selesai; menunggu pengembalian ke studio.', 1),
    (8,  'PRJ-008', 'Wedding Reza & Putri', 'Keluarga Reza & Putri', 'Ballroom Hotel Pelangi',
         pg_temp.w('A', 1, '08:00'),  pg_temp.w('A', 1, '22:00'),  pg_temp.w('A', 0, '20:00'),   'Dijadwalkan', 4, '', 1),
    (9,  'PRJ-009', 'Gathering Corporate', 'PT Sinar Bahari Logistik', 'Resort Bukit Damar',
         pg_temp.w('A', 2, '13:00'),  pg_temp.w('A', 3, '21:00'),  pg_temp.w('A', 1, '20:00'),   'Dijadwalkan', 5, 'Dua hari, menginap di lokasi.', 1),
    (10, 'PRJ-010', 'Company Profile Arunika', 'PT Arunika Teknologi', 'Kantor PT Arunika Teknologi',
         pg_temp.w('A', 0, '13:00'),  pg_temp.w('A', 0, '17:00'),  pg_temp.w('A', -1, '20:00'),  'Dijadwalkan', 5, '', 1),
    (11, 'PRJ-011', 'Product Photography', 'Kerajinan Lumbung Rasa', 'Studio Foto Internal',
         pg_temp.w('A', 3, '10:00'),  pg_temp.w('A', 3, '17:00'),  pg_temp.w('A', 2, '20:00'),   'Dijadwalkan', 6, 'Foto katalog 40 produk.', 1),
    (12, 'PRJ-012', 'Prewedding Adit & Nabila', 'Adit & Nabila', 'Hutan Pinus dan Pantai Selatan',
         pg_temp.w('X', 0, '05:30'),  pg_temp.w('X', 1, '10:00'),  pg_temp.w('X', -1, '20:00'),  'Draf',        7, 'Konsep sunrise; kebutuhan alat menunggu PIC.', 1);

-- Kru (PIC tidak dicatat di sini). Yoga (kini Nonaktif) pernah menjadi kru Wedding Baskoro.
INSERT INTO anggota_proyek (id, proyek_id, pengguna_id) VALUES
    (1, 1, 3), (2, 1, 9),
    (3, 2, 6), (4, 2, 7),
    (5, 3, 6),
    (6, 4, 7),
    (7, 5, 5),
    (8, 6, 3),
    (9, 7, 4),
    (10, 8, 5), (11, 8, 6),
    (12, 9, 4),
    (13, 10, 3),
    (14, 11, 7),
    (15, 12, 5);

-- ---------------------------------------------------------------------------------------------
-- 5. Kebutuhan (60). acuan = model spesifik; acuan '' + nama kategori = Model bebas.
-- ---------------------------------------------------------------------------------------------
INSERT INTO kebutuhan_proyek (id, proyek_id, nama, acuan, kategori_id, jumlah) VALUES
    -- PRJ-001 Wedding Baskoro (dari preset Wedding Basic)
    (1, 1, 'Sony A7 III', 'Sony A7 III', 1, 2),
    (2, 1, 'Sony FE 24-70mm f/2.8 GM II', 'Sony FE 24-70mm f/2.8 GM II', 2, 1),
    (3, 1, 'Sony FE 85mm f/1.8', 'Sony FE 85mm f/1.8', 2, 1),
    (4, 1, 'Godox V1 Flash (Sony)', 'Godox V1 Flash (Sony)', 3, 1),
    (5, 1, 'SanDisk Extreme Pro SD 128GB', 'SanDisk Extreme Pro SD 128GB', 5, 2),
    -- PRJ-002 Wisuda Universitas (Studio + Rental + Milik Kru)
    (6, 2, 'Sony A7 IV', 'Sony A7 IV', 1, 2),
    (7, 2, 'Sony FE 70-200mm f/4 G', 'Sony FE 70-200mm f/4 G', 2, 1),
    (8, 2, 'Sony FE 70-200mm f/2.8 GM II', 'Sony FE 70-200mm f/2.8 GM II', 2, 1),
    (9, 2, 'Penyimpanan', '', 5, 2),
    (10, 2, 'Aksesori', '', 4, 1),
    -- PRJ-003 Commercial Video (dibatalkan)
    (11, 3, 'Sony FX3', 'Sony FX3', 1, 1),
    (12, 3, 'Aputure Amaran 200x S', 'Aputure Amaran 200x S', 3, 2),
    (13, 3, 'Kamera', '', 1, 1),
    -- PRJ-004 Fashion Campaign (diisi PIC)
    (14, 4, 'Canon EOS R6 Mark II', 'Canon EOS R6 Mark II', 1, 2),
    (15, 4, 'Canon RF 24-105mm f/4L', 'Canon RF 24-105mm f/4L', 2, 1),
    (16, 4, 'Canon RF 50mm f/1.8', 'Canon RF 50mm f/1.8', 2, 1),
    (17, 4, 'Kupo C-Stand 40"', 'Kupo C-Stand 40"', 4, 2),
    (18, 4, 'DJI RS 3 Pro Gimbal', 'DJI RS 3 Pro Gimbal', 4, 1),
    (19, 4, 'Profoto B10X Plus', 'Profoto B10X Plus', 3, 2),
    -- PRJ-005 Wedding Dimas & Alya (preset Wedding Basic oleh PIC + Model bebas)
    (20, 5, 'Sony A7 III', 'Sony A7 III', 1, 2),
    (21, 5, 'Sony FE 24-70mm f/2.8 GM II', 'Sony FE 24-70mm f/2.8 GM II', 2, 1),
    (22, 5, 'Sony FE 85mm f/1.8', 'Sony FE 85mm f/1.8', 2, 1),
    (23, 5, 'Godox V1 Flash (Sony)', 'Godox V1 Flash (Sony)', 3, 1),
    (24, 5, 'SanDisk Extreme Pro SD 128GB', 'SanDisk Extreme Pro SD 128GB', 5, 2),
    (25, 5, 'Aksesori', '', 4, 1),
    -- PRJ-006 Dokumentasi Festival (preset Event / Festival + tambahan)
    (26, 6, 'Sony A7 IV', 'Sony A7 IV', 1, 2),
    (27, 6, 'Sony FE 70-200mm f/4 G', 'Sony FE 70-200mm f/4 G', 2, 1),
    (28, 6, 'Sony FE 24-70mm f/2.8 GM II', 'Sony FE 24-70mm f/2.8 GM II', 2, 1),
    (29, 6, 'Samsung T7 SSD 1TB', 'Samsung T7 SSD 1TB', 5, 1),
    (30, 6, 'Manfrotto 055 Tripod', 'Manfrotto 055 Tripod', 4, 1),
    (31, 6, 'Sony FE 200-600mm G', 'Sony FE 200-600mm G', 2, 1),
    (32, 6, 'Lensa', '', 2, 1),
    -- PRJ-007 Graduation Session
    (33, 7, 'Sony A7 III', 'Sony A7 III', 1, 1),
    (34, 7, 'Sony FE 24-70mm f/2.8 GM II', 'Sony FE 24-70mm f/2.8 GM II', 2, 1),
    (35, 7, 'Godox AD200 Pro', 'Godox AD200 Pro', 3, 1),
    (36, 7, 'Penyimpanan', '', 5, 1),
    -- PRJ-008 Wedding Reza & Putri (preset Wedding Basic oleh PIC + Model bebas)
    (37, 8, 'Sony A7 III', 'Sony A7 III', 1, 2),
    (38, 8, 'Sony FE 24-70mm f/2.8 GM II', 'Sony FE 24-70mm f/2.8 GM II', 2, 1),
    (39, 8, 'Sony FE 85mm f/1.8', 'Sony FE 85mm f/1.8', 2, 1),
    (40, 8, 'Godox V1 Flash (Sony)', 'Godox V1 Flash (Sony)', 3, 1),
    (41, 8, 'SanDisk Extreme Pro SD 128GB', 'SanDisk Extreme Pro SD 128GB', 5, 2),
    (42, 8, 'Aksesori', '', 4, 1),
    -- PRJ-009 Gathering Corporate
    (43, 9, 'Fujifilm X-T5', 'Fujifilm X-T5', 1, 1),
    (44, 9, 'Fujinon XF 16-55mm f/2.8', 'Fujinon XF 16-55mm f/2.8', 2, 1),
    (45, 9, 'Aputure Amaran 200x S', 'Aputure Amaran 200x S', 3, 1),
    (46, 9, 'Aputure LS 600d Pro', 'Aputure LS 600d Pro', 3, 1),
    (47, 9, 'Manfrotto 055 Tripod', 'Manfrotto 055 Tripod', 4, 1),
    (48, 9, 'DJI RS 3 Pro Gimbal', 'DJI RS 3 Pro Gimbal', 4, 1),
    -- PRJ-010 Company Profile Arunika (preset Company Profile oleh PIC; terpenuhi sebagian)
    (49, 10, 'Sony FX3', 'Sony FX3', 1, 1),
    (50, 10, 'Sony FE 16-35mm f/4 G', 'Sony FE 16-35mm f/4 G', 2, 1),
    (51, 10, 'Aputure Amaran 200x S', 'Aputure Amaran 200x S', 3, 2),
    (52, 10, 'Benro Video Tripod A673', 'Benro Video Tripod A673', 4, 1),
    (53, 10, 'DJI RS 3 Pro Gimbal', 'DJI RS 3 Pro Gimbal', 4, 1),
    -- PRJ-011 Product Photography (preset Product Photography oleh PIC + tambahan)
    (54, 11, 'Canon EOS R6 Mark II', 'Canon EOS R6 Mark II', 1, 1),
    (55, 11, 'Canon RF 24-105mm f/4L', 'Canon RF 24-105mm f/4L', 2, 1),
    (56, 11, 'Godox SL60W', 'Godox SL60W', 3, 1),
    (57, 11, 'Manfrotto 055 Tripod', 'Manfrotto 055 Tripod', 4, 1),
    (58, 11, 'Manfrotto 1004BAC Light Stand', 'Manfrotto 1004BAC Light Stand', 4, 1),
    (59, 11, 'Laowa 100mm f/2.8 Macro (RF)', 'Laowa 100mm f/2.8 Macro (RF)', 2, 1),
    (60, 11, 'Aksesori', '', 4, 1);

-- ---------------------------------------------------------------------------------------------
-- 6. Alokasi (72). tgl_mulai/tgl_selesai = rentang_alokasi(): tanggal batas persiapan s.d. tanggal selesai acara.
--    Reservasi eksklusif FIX-05: setiap unit Studio paling banyak diikat satu alokasi (dipinjam atau reservasi aktif),
--    dan setiap alokasi dibuat saat unitnya tidak terikat proyek lain (lihat waktu pembuatan di bagian 11).
-- ---------------------------------------------------------------------------------------------
INSERT INTO alokasi_barang (id, kebutuhan_id, sumber, perlengkapan_id, nama_barang, vendor, pemilik_id, jumlah, tgl_mulai, tgl_selesai,
                            status, catatan, diperiksa, diterima_pada, diterima_oleh, kondisi_terima, catatan_terima, sewa_mulai,
                            jatuh_tempo_vendor, kontak_vendor, dikembalikan_vendor_pada, dikembalikan_vendor_oleh, kondisi_kembali_vendor,
                            catatan_kembali_vendor)
SELECT v.id, v.kebutuhan_id, v.sumber, v.perlengkapan_id, v.nama_barang, v.vendor, v.pemilik_id, v.jumlah,
       LEAST(p.deadline_persiapan::date, p.mulai::date), p.selesai::date,
       v.status, v.catatan, v.diperiksa, v.diterima_pada, v.diterima_oleh, v.kondisi_terima, '', v.sewa_mulai,
       v.jatuh_tempo_vendor, v.kontak_vendor, v.dikembalikan_vendor_pada, v.dikembalikan_vendor_oleh, v.kondisi_kembali_vendor, ''
FROM (VALUES
    -- PRJ-001 Wedding Baskoro (semua kembali; CAM-012 kembali Rusak)
    (1,  1,  'Studio', 1,    '', '', NULL::int, 1, 'Dikonfirmasi', '', true, NULL::timestamp, NULL::int, NULL, NULL::date, NULL::date, '', NULL::timestamp, NULL::int, NULL),
    (2,  1,  'Studio', 12,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (3,  2,  'Studio', 13,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (4,  3,  'Studio', 16,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (5,  4,  'Studio', 31,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (6,  5,  'Studio', 45,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (7,  5,  'Studio', 46,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    -- PRJ-002 Wisuda Universitas (Rental sudah dikembalikan ke vendor; MEM-003 hilang, diselesaikan Tidak Ditemukan)
    (8,  6,  'Studio', 4,    '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (9,  6,  'Studio', 5,    '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (10, 7,  'Studio', 18,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (11, 8,  'Rental', NULL, 'Sony FE 70-200mm f/2.8 GM II', 'Sewa Kamera Nusantara', NULL, 1, 'Dikonfirmasi', '', true,
         pg_temp.w('W', -2, '15:00'), 2, 'Baik', pg_temp.d('W', -2), pg_temp.d('W', 2), 'Andi · 0812-5550-2101',
         pg_temp.w('W', 2, '11:00'), 2, 'Baik'),
    (12, 9,  'Studio', 47,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (13, 9,  'Studio', 48,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (14, 10, 'Milik Kru', NULL, 'DJI RS 4 Gimbal', '', 3, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    -- PRJ-003 Commercial Video (seluruh alokasi dibatalkan sebelum proyek dibatalkan)
    (15, 11, 'Studio', 9,    '', '', NULL, 1, 'Dibatalkan', '', false, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (16, 12, 'Studio', 28,   '', '', NULL, 1, 'Dibatalkan', '', false, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (17, 12, 'Studio', 29,   '', '', NULL, 1, 'Dibatalkan', '', false, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (18, 13, 'Rental', NULL, 'Sony FX6', 'Rentalin Sinema', NULL, 1, 'Dibatalkan', 'Batal: produksi ditunda klien', false, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    -- PRJ-004 Fashion Campaign (pengembalian bertahap)
    (19, 14, 'Studio', 6,    '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (20, 14, 'Studio', 7,    '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (21, 15, 'Studio', 20,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (22, 16, 'Studio', 21,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (23, 17, 'Studio', 40,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (24, 17, 'Studio', 41,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (25, 18, 'Studio', 35,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (26, 19, 'Rental', NULL, 'Profoto B10X Plus', 'Cahaya Rental Studio', NULL, 2, 'Dikonfirmasi', '', true,
         pg_temp.w('A', -7, '14:00'), 8, 'Baik', pg_temp.d('A', -7), pg_temp.d('A', 1), 'Rina · 0812-5550-2202', NULL, NULL, NULL),
    -- PRJ-005 Wedding Dimas & Alya (LNS-005 dan LGT-006 hilang setelah keluar)
    (27, 20, 'Studio', 2,    '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (28, 20, 'Studio', 3,    '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (29, 21, 'Studio', 14,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (30, 22, 'Studio', 17,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (31, 23, 'Studio', 30,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (32, 24, 'Studio', 45,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (33, 24, 'Studio', 46,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (34, 25, 'Milik Kru', NULL, 'Manfrotto Monopod XPRO', '', 5, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    -- PRJ-006 Dokumentasi Festival (barang di lapangan; rental mendekati jatuh tempo)
    (35, 26, 'Studio', 4,    '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (36, 26, 'Studio', 5,    '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (37, 27, 'Studio', 18,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (38, 28, 'Studio', 15,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (39, 29, 'Studio', 49,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (40, 30, 'Studio', 37,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (41, 31, 'Rental', NULL, 'Sony FE 200-600mm G', 'Sewa Kamera Nusantara', NULL, 1, 'Dikonfirmasi', '', true,
         pg_temp.w('A', -2, '15:00'), 8, 'Baik', pg_temp.d('A', -2), pg_temp.d('A', 2), 'Andi · 0812-5550-2101', NULL, NULL, NULL),
    (42, 32, 'Milik Kru', NULL, 'Sony FE 20mm f/1.8 G', '', 3, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    -- PRJ-007 Graduation Session (recheck lapangan selesai, belum kembali)
    (43, 33, 'Studio', 1,    '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (44, 34, 'Studio', 13,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (45, 35, 'Studio', 32,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (46, 36, 'Studio', 48,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    -- PRJ-008 Wedding Reza & Putri (checklist 4 dari 8; CAM-011 dibatalkan karena Maintenance, diganti CAM-003)
    (47, 37, 'Studio', 11,   '', '', NULL, 1, 'Dibatalkan', 'Diganti CAM-003: unit masuk maintenance', false, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (48, 37, 'Studio', 2,    '', '', NULL, 1, 'Dikonfirmasi', '', false, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (49, 37, 'Studio', 3,    '', '', NULL, 1, 'Dikonfirmasi', '', false, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (50, 38, 'Studio', 14,   '', '', NULL, 1, 'Dikonfirmasi', '', false, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (51, 39, 'Studio', 16,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (52, 40, 'Studio', 31,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (53, 41, 'Studio', 45,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (54, 41, 'Studio', 46,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (55, 42, 'Milik Kru', NULL, 'Monopod Sirui P-326', '', 5, 1, 'Dikonfirmasi', '', false, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    -- PRJ-009 Gathering Corporate (persiapan dikonfirmasi; rental diterima dan diperiksa)
    (56, 43, 'Studio', 8,    '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (57, 44, 'Studio', 22,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (58, 45, 'Studio', 28,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (59, 46, 'Rental', NULL, 'Aputure LS 600d Pro', 'Cahaya Rental Studio', NULL, 1, 'Dikonfirmasi', '', true,
         pg_temp.w('A', -3, '11:00'), 8, 'Baik', pg_temp.d('A', -3), pg_temp.d('A', 4), 'Rina · 0812-5550-2202', NULL, NULL, NULL),
    (60, 47, 'Studio', 38,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (61, 48, 'Studio', 36,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    -- PRJ-010 Company Profile Arunika (terpenuhi sebagian; dua alokasi masih Direncanakan; dua yang Dikonfirmasi sudah dicentang)
    (62, 49, 'Studio', 9,    '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (63, 50, 'Studio', 19,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (64, 51, 'Studio', 29,   '', '', NULL, 1, 'Direncanakan', '', false, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (65, 52, 'Studio', 39,   '', '', NULL, 1, 'Direncanakan', '', false, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    -- PRJ-011 Product Photography (rental menunggu serah terima vendor; satu rental menunggu konfirmasi vendor)
    (66, 54, 'Studio', 7,    '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (67, 55, 'Studio', 20,   '', '', NULL, 1, 'Dikonfirmasi', '', true, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (68, 56, 'Studio', 26,   '', '', NULL, 1, 'Dikonfirmasi', '', false, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (69, 58, 'Studio', 42,   '', '', NULL, 1, 'Dikonfirmasi', '', false, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (70, 57, 'Milik Kru', NULL, 'Tripod Leofoto LS-324C', '', 6, 1, 'Dikonfirmasi', '', false, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL),
    (71, 59, 'Rental', NULL, 'Laowa 100mm f/2.8 Macro (RF)', 'Sewa Kamera Nusantara', NULL, 1, 'Dikonfirmasi', '', false,
         NULL, NULL, NULL, pg_temp.d('A', 2), pg_temp.d('A', 4), 'Andi · 0812-5550-2101', NULL, NULL, NULL),
    (72, 60, 'Rental', NULL, 'Foldio360 Smart Dome', 'Rentalin Studio', NULL, 1, 'Direncanakan', '', false, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, NULL)
) AS v (id, kebutuhan_id, sumber, perlengkapan_id, nama_barang, vendor, pemilik_id, jumlah, status, catatan, diperiksa,
        diterima_pada, diterima_oleh, kondisi_terima, sewa_mulai, jatuh_tempo_vendor, kontak_vendor,
        dikembalikan_vendor_pada, dikembalikan_vendor_oleh, kondisi_kembali_vendor)
JOIN kebutuhan_proyek k ON k.id = v.kebutuhan_id
JOIN proyek p ON p.id = k.proyek_id
ORDER BY v.id;

-- ---------------------------------------------------------------------------------------------
-- 7. Persiapan (1:1 dengan proyek). Konfirmasi tercatat sebelum barang keluar dan sebelum batas persiapan.
--    PRJ-009: konfirmasi pertama dibuka ulang (batal_*), lalu dikonfirmasi lagi setelah kebutuhan tripod ditambah.
--    PRJ-010: checklist disimpan A-1 19.10 (sebelum batas A-1 20.00) tetapi belum lengkap; batas terlewati tanpa konfirmasi.
-- ---------------------------------------------------------------------------------------------
INSERT INTO persiapan_proyek (id, proyek_id, diperbarui_pada, diperbarui_oleh, dikonfirmasi_pada, dikonfirmasi_oleh,
                              batal_pada, batal_oleh, batal_otomatis, batal_alasan, batal_konfirmasi_pada, batal_konfirmasi_oleh) VALUES
    (1,  1,  pg_temp.w('B', -1, '16:00'),  2, pg_temp.w('B', -1, '18:30'),  2, NULL, NULL, NULL, '', NULL, NULL),
    (2,  2,  pg_temp.w('W', -1, '16:30'),  2, pg_temp.w('W', -1, '18:40'),  2, NULL, NULL, NULL, '', NULL, NULL),
    (3,  3,  NULL, NULL, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL),
    (4,  4,  pg_temp.w('A', -6, '15:00'),  8, pg_temp.w('A', -6, '17:30'),  8, NULL, NULL, NULL, '', NULL, NULL),
    (5,  5,  pg_temp.w('A', -4, '14:00'),  2, pg_temp.w('A', -4, '16:10'),  2, NULL, NULL, NULL, '', NULL, NULL),
    (6,  6,  pg_temp.w('A', -2, '16:30'),  8, pg_temp.w('A', -2, '17:45'),  8, NULL, NULL, NULL, '', NULL, NULL),
    (7,  7,  pg_temp.w('A', -2, '17:00'),  2, pg_temp.w('A', -2, '18:30'),  2, NULL, NULL, NULL, '', NULL, NULL),
    (8,  8,  pg_temp.w('A', -1, '16:00'),  2, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL),
    (9,  9,  pg_temp.w('A', -1, '14:00'),  8, pg_temp.w('A', -1, '16:00'),  8,
             pg_temp.w('A', -2, '09:00'), 2, false, 'Klien menambah kebutuhan tripod untuk panggung utama.', pg_temp.w('A', -3, '16:00'), 8),
    (10, 10, pg_temp.w('A', -1, '19:10'),  2, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL),
    (11, 11, pg_temp.w('A', -1, '10:00'),  8, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL),
    (12, 12, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL);

-- ---------------------------------------------------------------------------------------------
-- 8. Serah terima (12 transaksi, kode TRX urut waktu). Satu transaksi Keluar per alokasi; pengembalian bertahap.
--    Kembali: penerima = petugas yang mencatat, penyerah = kru. TRX-012 = barang hilang ditemukan (pulihkan_kehilangan).
-- ---------------------------------------------------------------------------------------------
INSERT INTO transaksi_barang (id, kode, proyek_id, jenis, waktu, petugas_id, penerima, penerima_id, penyerah, penyerah_id, catatan, dicatat_pada) VALUES
    (1,  'TRX-001', 1, 'Keluar',  pg_temp.w('B', 0, '06:30'),  2, 'Sari Dewi', 4, '', NULL, '', pg_temp.w('B', 0, '06:32')),
    (2,  'TRX-002', 1, 'Kembali', pg_temp.w('B', 1, '10:00'),  2, 'Bambang Santoso', NULL, 'Sari Dewi', 4,
         'Layar CAM-012 retak setelah tersenggol tamu.', pg_temp.w('B', 1, '10:03')),
    (3,  'TRX-003', 2, 'Keluar',  pg_temp.w('W', 0, '05:45'),  2, 'Rizky Pratama', 3, '', NULL, '', pg_temp.w('W', 0, '05:47')),
    (4,  'TRX-004', 2, 'Kembali', pg_temp.w('W', 1, '19:30'),  8, 'Wulan Pertiwi', NULL, 'Rizky Pratama', 3,
         'Autofocus LNS-006 sesekali tidak mengunci.', pg_temp.w('W', 1, '19:33')),
    (5,  'TRX-005', 4, 'Keluar',  pg_temp.w('A', -5, '06:30'), 8, 'Sari Dewi', 4, '', NULL, '', pg_temp.w('A', -5, '06:32')),
    (6,  'TRX-006', 4, 'Kembali', pg_temp.w('A', -4, '20:30'), 2, 'Bambang Santoso', NULL, 'Sari Dewi', 4,
         'Gimbal STD-001 jatuh dari meja properti; motor tilt macet.', pg_temp.w('A', -4, '20:33')),
    (7,  'TRX-007', 5, 'Keluar',  pg_temp.w('A', -3, '05:30'), 2, 'Rizky Pratama', 3, '', NULL, '', pg_temp.w('A', -3, '05:32')),
    (8,  'TRX-008', 5, 'Kembali', pg_temp.w('A', -2, '10:00'), 2, 'Bambang Santoso', NULL, 'Rizky Pratama', 3,
         'LNS-005 dan LGT-006 belum ditemukan setelah acara.', pg_temp.w('A', -2, '10:03')),
    (9,  'TRX-009', 7, 'Keluar',  pg_temp.w('A', -1, '08:00'), 2, 'Dimas Arya', 6, '', NULL, '', pg_temp.w('A', -1, '08:02')),
    (10, 'TRX-010', 6, 'Keluar',  pg_temp.w('A', -1, '09:00'), 8, 'Nina Kartika', 7, '', NULL, '', pg_temp.w('A', -1, '09:02')),
    (11, 'TRX-011', 6, 'Keluar',  pg_temp.w('A', -1, '12:30'), 8, 'Rizky Pratama', 3, '', NULL, 'Lensa milik kru dibawa langsung ke lokasi.', pg_temp.w('A', -1, '12:31')),
    (12, 'TRX-012', 4, 'Kembali', pg_temp.w('A', -1, '15:00'), 8, 'Wulan Pertiwi', NULL, '', NULL,
         'Barang hilang ditemukan kembali (INS-006) · Ditemukan di gudang venue dan diantar staf pengelola.', pg_temp.w('A', -1, '15:05'));

INSERT INTO detail_transaksi (id, transaksi_id, alokasi_id, kondisi, jumlah) VALUES
    -- TRX-001 keluar PRJ-001
    (1, 1, 1, 'Baik', 1), (2, 1, 2, 'Baik', 1), (3, 1, 3, 'Baik', 1), (4, 1, 4, 'Baik', 1), (5, 1, 5, 'Baik', 1), (6, 1, 6, 'Baik', 1), (7, 1, 7, 'Baik', 1),
    -- TRX-002 kembali PRJ-001 (seluruhnya; CAM-012 Rusak -> INS-001)
    (8, 2, 1, 'Baik', 1), (9, 2, 2, 'Rusak', 1), (10, 2, 3, 'Baik', 1), (11, 2, 4, 'Baik', 1), (12, 2, 5, 'Baik', 1), (13, 2, 6, 'Baik', 1), (14, 2, 7, 'Baik', 1),
    -- TRX-003 keluar PRJ-002
    (15, 3, 8, 'Baik', 1), (16, 3, 9, 'Baik', 1), (17, 3, 10, 'Baik', 1), (18, 3, 11, 'Baik', 1), (19, 3, 12, 'Baik', 1), (20, 3, 13, 'Baik', 1), (21, 3, 14, 'Baik', 1),
    -- TRX-004 kembali PRJ-002 (tanpa MEM-003; LNS-006 Maintenance -> INS-002)
    (22, 4, 8, 'Baik', 1), (23, 4, 9, 'Baik', 1), (24, 4, 10, 'Maintenance', 1), (25, 4, 11, 'Baik', 1), (26, 4, 13, 'Baik', 1), (27, 4, 14, 'Baik', 1),
    -- TRX-005 keluar PRJ-004
    (28, 5, 19, 'Baik', 1), (29, 5, 20, 'Baik', 1), (30, 5, 21, 'Baik', 1), (31, 5, 22, 'Baik', 1), (32, 5, 23, 'Baik', 1), (33, 5, 24, 'Baik', 1),
    (34, 5, 25, 'Baik', 1), (35, 5, 26, 'Baik', 2),
    -- TRX-006 kembali tahap 1 PRJ-004 (STD-001 Rusak -> INS-005)
    (36, 6, 19, 'Baik', 1), (37, 6, 20, 'Baik', 1), (38, 6, 21, 'Baik', 1), (39, 6, 22, 'Baik', 1), (40, 6, 25, 'Rusak', 1),
    -- TRX-007 keluar PRJ-005
    (41, 7, 27, 'Baik', 1), (42, 7, 28, 'Baik', 1), (43, 7, 29, 'Baik', 1), (44, 7, 30, 'Baik', 1), (45, 7, 31, 'Baik', 1), (46, 7, 32, 'Baik', 1),
    (47, 7, 33, 'Baik', 1), (48, 7, 34, 'Baik', 1),
    -- TRX-008 kembali PRJ-005 (tanpa LNS-005 dan LGT-006)
    (49, 8, 27, 'Baik', 1), (50, 8, 28, 'Baik', 1), (51, 8, 29, 'Baik', 1), (52, 8, 32, 'Baik', 1), (53, 8, 33, 'Baik', 1), (54, 8, 34, 'Baik', 1),
    -- TRX-009 keluar PRJ-007
    (55, 9, 43, 'Baik', 1), (56, 9, 44, 'Baik', 1), (57, 9, 45, 'Baik', 1), (58, 9, 46, 'Baik', 1),
    -- TRX-010 dan TRX-011 keluar PRJ-006
    (59, 10, 35, 'Baik', 1), (60, 10, 36, 'Baik', 1), (61, 10, 37, 'Baik', 1), (62, 10, 38, 'Baik', 1), (63, 10, 39, 'Baik', 1), (64, 10, 40, 'Baik', 1),
    (65, 10, 41, 'Baik', 1),
    (66, 11, 42, 'Baik', 1),
    -- TRX-012 STD-006 ditemukan kembali (INS-006)
    (67, 12, 23, 'Baik', 1);

-- ---------------------------------------------------------------------------------------------
-- 9. Insiden (8, kode INS urut waktu). Kehilangan hanya lewat laporan kehilangan (detail_id = rincian KELUAR),
--    tanpa transaksi Kembali palsu. INS-006 ditemukan lewat transaksi Kembali nyata TRX-012.
-- ---------------------------------------------------------------------------------------------
INSERT INTO laporan_insiden (id, kode, perlengkapan_id, proyek_id, detail_id, jenis, waktu, deskripsi, status, pelapor_id,
                             hasil, diselesaikan_pada, diselesaikan_oleh, catatan_selesai) VALUES
    (1, 'INS-001', 12, 1, 9, 'Rusak', pg_temp.w('B', 1, '10:03'),
        'Layar CAM-012 retak setelah tersenggol tamu. · Dilaporkan saat pengembalian TRX-002 (barang keluar TRX-001).',
        'Ditangani', 2, NULL, NULL, NULL, ''),
    (2, 'INS-002', 18, 2, 24, 'Masalah Teknis', pg_temp.w('W', 1, '19:33'),
        'Autofocus LNS-006 sesekali tidak mengunci. · Dilaporkan saat pengembalian TRX-004 (barang keluar TRX-003).',
        'Selesai', 8, NULL, pg_temp.w('W', 6, '15:00'), 8, ''),
    (3, 'INS-003', 47, 2, 19, 'Hilang', pg_temp.w('W', 2, '09:00'),
        'Kartu tidak ada di tas kartu saat pengembalian; terakhir dipakai di kamera sesi wisuda siang. · Dilaporkan hilang dari PRJ-002 · Wisuda Universitas (barang keluar TRX-003).',
        'Selesai', 2, 'Tidak Ditemukan', pg_temp.w('W', 4, '16:00'), 1,
        'Sudah dicari di auditorium dan dikonfirmasi panitia; kartu tidak ditemukan. Foto sudah dicadangkan ke SSD sebelum hilang.'),
    (4, 'INS-004', 25, NULL, NULL, 'Masalah Teknis', pg_temp.w('A', -6, '09:00'),
        'Kipas pendingin berisik dan lampu mati sendiri setelah sekitar 20 menit menyala.',
        'Dilaporkan', 8, NULL, NULL, NULL, ''),
    (5, 'INS-005', 35, 4, 40, 'Rusak', pg_temp.w('A', -4, '20:33'),
        'Gimbal STD-001 jatuh dari meja properti; motor tilt macet. · Dilaporkan saat pengembalian TRX-006 (barang keluar TRX-005).',
        'Dilaporkan', 2, NULL, NULL, NULL, ''),
    (6, 'INS-006', 40, 4, 32, 'Hilang', pg_temp.w('A', -3, '09:00'),
        'C-stand tidak ada di mobil operasional saat pengecekan pagi. · Dilaporkan hilang dari PRJ-004 · Fashion Campaign (barang keluar TRX-005).',
        'Selesai', 8, 'Ditemukan', pg_temp.w('A', -1, '15:05'), 8,
        'Barang ditemukan dan diterima kembali (TRX-012, kondisi Baik) · Ditemukan di gudang venue dan diantar staf pengelola.'),
    (7, 'INS-007', 17, 5, 44, 'Hilang', pg_temp.w('A', -2, '11:00'),
        'Tidak ditemukan saat recheck lapangan dan pengembalian; terakhir dipakai sesi foto keluarga. · Dilaporkan hilang dari PRJ-005 · Wedding Dimas & Alya (barang keluar TRX-007).',
        'Ditangani', 2, NULL, NULL, NULL, ''),
    (8, 'INS-008', 30, 5, 45, 'Hilang', pg_temp.w('A', -2, '11:05'),
        'Tidak ditemukan saat recheck lapangan; kemungkinan tertinggal di area resepsi. · Dilaporkan hilang dari PRJ-005 · Wedding Dimas & Alya (barang keluar TRX-007).',
        'Dilaporkan', 2, NULL, NULL, NULL, '');

-- ---------------------------------------------------------------------------------------------
-- 10. Recheck lapangan (FIX-08). PRJ-007: seluruh barang ditemukan. PRJ-005: 2 unit tidak ditemukan (dengan catatan),
--     dikonfirmasi sebelum laporan kehilangan. Recheck tidak mengubah saldo maupun kondisi unit.
--     PRJ-006: barang keluar tetapi belum direcheck (tanpa baris).
-- ---------------------------------------------------------------------------------------------
INSERT INTO recheck_lapangan (id, proyek_id, diperiksa_oleh, waktu_konfirmasi, catatan) VALUES
    (1, 5, 3, pg_temp.w('A', -3, '22:40'), 'Pengecekan di area resepsi setelah acara selesai.'),
    (2, 7, 6, pg_temp.w('A', -1, '18:20'), '');

INSERT INTO detail_recheck_lapangan (id, recheck_id, alokasi_id, jumlah_diperiksa, jumlah_ditemukan, catatan) VALUES
    (1, 1, 27, 1, 1, ''),
    (2, 1, 28, 1, 1, ''),
    (3, 1, 29, 1, 1, ''),
    (4, 1, 30, 1, 0, 'Tidak ada di tas lensa; sudah dicari di area resepsi.'),
    (5, 1, 31, 1, 0, 'Flash tidak ada di koper lighting.'),
    (6, 1, 32, 1, 1, ''),
    (7, 1, 33, 1, 1, ''),
    (8, 1, 34, 1, 1, ''),
    (9, 2, 43, 1, 1, ''),
    (10, 2, 44, 1, 1, ''),
    (11, 2, 45, 1, 1, ''),
    (12, 2, 46, 1, 1, '');

-- ---------------------------------------------------------------------------------------------
-- 11. Riwayat aktivitas. Format teks sama dengan yang ditulis aplikasi (catat_riwayat_proyek di data/logic_*.php).
--     Disusun di tabel sementara lalu diberi id urut waktu (penilaian persiapan membaca urutan id log).
--     Baris yang bisa diturunkan dari data (proyek baru, kru, alokasi, barang keluar, konfirmasi persiapan) dibuat dari
--     tabel di atas agar selalu konsisten; sisanya ditulis eksplisit.
-- ---------------------------------------------------------------------------------------------
CREATE TEMP TABLE _r (
    waktu timestamp NOT NULL, urut int NOT NULL DEFAULT 0, pengguna_id int, aksi text NOT NULL,
    objek text NOT NULL, keterangan text NOT NULL, lama text NOT NULL DEFAULT '', baru text NOT NULL DEFAULT ''
) ON COMMIT DROP;

-- Waktu pembuatan proyek (Admin) dan pembuatan/konfirmasi/pembatalan alokasi (Petugas Inventaris).
CREATE TEMP TABLE _proyek_dibuat ON COMMIT DROP AS
SELECT * FROM (VALUES
    (1, pg_temp.w('B', -21, '09:00')), (2, pg_temp.w('A', -40, '10:00')), (3, pg_temp.w('A', -30, '10:00')),
    (4, pg_temp.w('A', -25, '10:00')), (5, pg_temp.w('A', -22, '10:00')), (6, pg_temp.w('A', -20, '09:00')),
    (7, pg_temp.w('A', -18, '10:00')), (8, pg_temp.w('A', -15, '10:00')), (9, pg_temp.w('A', -14, '10:00')),
    (10, pg_temp.w('A', -10, '10:00')), (11, pg_temp.w('A', -8, '10:00')), (12, pg_temp.w('A', -2, '10:00'))
) AS t (proyek_id, waktu);

CREATE TEMP TABLE _alokasi_waktu ON COMMIT DROP AS
SELECT * FROM (VALUES
    -- alokasi_id, dibuat, oleh, status awal, dikonfirmasi (Direncanakan -> Dikonfirmasi), oleh, dibatalkan, oleh
    (1,  pg_temp.w('B', -14, '10:00'), 2, 'Dikonfirmasi', NULL::timestamp, NULL::int, NULL::timestamp, NULL::int),
    (2,  pg_temp.w('B', -14, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (3,  pg_temp.w('B', -14, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (4,  pg_temp.w('B', -14, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (5,  pg_temp.w('B', -14, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (6,  pg_temp.w('B', -14, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (7,  pg_temp.w('B', -14, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (8,  pg_temp.w('W', -10, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (9,  pg_temp.w('W', -10, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (10, pg_temp.w('W', -10, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (11, pg_temp.w('W', -10, '10:20'), 2, 'Direncanakan', pg_temp.w('W', -6, '09:00'), 2, NULL, NULL),
    (12, pg_temp.w('W', -10, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (13, pg_temp.w('W', -10, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (14, pg_temp.w('W', -10, '10:10'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (15, pg_temp.w('A', -20, '11:00'), 2, 'Dikonfirmasi', NULL, NULL, pg_temp.w('A', -5, '09:30'), 2),
    (16, pg_temp.w('A', -20, '11:00'), 2, 'Dikonfirmasi', NULL, NULL, pg_temp.w('A', -5, '09:30'), 2),
    (17, pg_temp.w('A', -20, '11:00'), 2, 'Dikonfirmasi', NULL, NULL, pg_temp.w('A', -5, '09:30'), 2),
    (18, pg_temp.w('A', -20, '11:10'), 2, 'Direncanakan', NULL, NULL, pg_temp.w('A', -5, '09:30'), 2),
    (19, pg_temp.w('A', -12, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (20, pg_temp.w('A', -12, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (21, pg_temp.w('A', -12, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (22, pg_temp.w('A', -12, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (23, pg_temp.w('A', -12, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (24, pg_temp.w('A', -12, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (25, pg_temp.w('A', -12, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (26, pg_temp.w('A', -12, '10:10'), 2, 'Direncanakan', pg_temp.w('A', -10, '09:00'), 2, NULL, NULL),
    (27, pg_temp.w('A', -9, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (28, pg_temp.w('A', -9, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (29, pg_temp.w('A', -9, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (30, pg_temp.w('A', -9, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (31, pg_temp.w('A', -9, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (32, pg_temp.w('A', -9, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (33, pg_temp.w('A', -9, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (34, pg_temp.w('A', -9, '10:10'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (35, pg_temp.w('A', -8, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (36, pg_temp.w('A', -8, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (37, pg_temp.w('A', -8, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (38, pg_temp.w('A', -8, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (39, pg_temp.w('A', -8, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (40, pg_temp.w('A', -8, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (41, pg_temp.w('A', -8, '10:10'), 2, 'Direncanakan', pg_temp.w('A', -6, '11:00'), 8, NULL, NULL),
    (42, pg_temp.w('A', -8, '10:20'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (43, pg_temp.w('A', -7, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (44, pg_temp.w('A', -7, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (45, pg_temp.w('A', -7, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (46, pg_temp.w('A', -7, '10:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (47, pg_temp.w('A', -10, '11:00'), 2, 'Dikonfirmasi', NULL, NULL, pg_temp.w('A', -2, '14:00'), 2),
    (48, pg_temp.w('A', -2, '14:10'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (49, pg_temp.w('A', -2, '14:10'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (50, pg_temp.w('A', -2, '14:10'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (51, pg_temp.w('A', -10, '11:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (52, pg_temp.w('A', -10, '11:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (53, pg_temp.w('A', -2, '14:10'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (54, pg_temp.w('A', -2, '14:10'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (55, pg_temp.w('A', -10, '11:10'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (56, pg_temp.w('A', -4, '10:00'), 8, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (57, pg_temp.w('A', -4, '10:00'), 8, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (58, pg_temp.w('A', -4, '10:00'), 8, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (59, pg_temp.w('A', -4, '10:10'), 8, 'Direncanakan', pg_temp.w('A', -4, '15:00'), 8, NULL, NULL),
    (60, pg_temp.w('A', -2, '09:40'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (61, pg_temp.w('A', -4, '10:00'), 8, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (62, pg_temp.w('A', -3, '13:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (63, pg_temp.w('A', -3, '13:00'), 2, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (64, pg_temp.w('A', -3, '13:00'), 2, 'Direncanakan', NULL, NULL, NULL, NULL),
    (65, pg_temp.w('A', -3, '13:00'), 2, 'Direncanakan', NULL, NULL, NULL, NULL),
    (66, pg_temp.w('A', -3, '10:00'), 8, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (67, pg_temp.w('A', -3, '10:00'), 8, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (68, pg_temp.w('A', -3, '10:00'), 8, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (69, pg_temp.w('A', -3, '10:00'), 8, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (70, pg_temp.w('A', -3, '10:05'), 8, 'Dikonfirmasi', NULL, NULL, NULL, NULL),
    (71, pg_temp.w('A', -3, '10:10'), 8, 'Direncanakan', pg_temp.w('A', -2, '10:00'), 8, NULL, NULL),
    (72, pg_temp.w('A', -3, '10:20'), 8, 'Direncanakan', NULL, NULL, NULL, NULL)
) AS t (alokasi_id, dibuat, dibuat_oleh, status_awal, dikonfirmasi, dikonfirmasi_oleh, dibatalkan, dibatalkan_oleh);

-- 11a. Proyek baru (Admin) dan kru yang ditambahkan 5 menit kemudian.
INSERT INTO _r (waktu, urut, pengguna_id, aksi, objek, keterangan)
SELECT d.waktu, 0, 1, 'Proyek', p.kode || ' · ' || p.nama, 'Proyek baru dibuat'
FROM proyek p JOIN _proyek_dibuat d ON d.proyek_id = p.id;

INSERT INTO _r (waktu, urut, pengguna_id, aksi, objek, keterangan)
SELECT d.waktu + interval '5 minutes', ap.id, 1, 'Tim', p.kode, u.nama || ' ditambahkan sebagai kru'
FROM anggota_proyek ap JOIN proyek p ON p.id = ap.proyek_id JOIN pengguna u ON u.id = ap.pengguna_id
JOIN _proyek_dibuat d ON d.proyek_id = p.id;

-- 11b. Alokasi: dibuat, dikonfirmasi (Direncanakan -> Dikonfirmasi), dibatalkan. Objek/teks sama dengan simpan_alokasi()
--      dan status_alokasi() di data/logic_alokasi.php.
INSERT INTO _r (waktu, urut, pengguna_id, aksi, objek, keterangan)
SELECT w.dibuat, a.id, w.dibuat_oleh, 'Alokasi',
       CASE WHEN a.sumber = 'Studio' THEN u.kode_unit ELSE a.nama_barang END || ' · ' || p.kode,
       a.sumber || ': ' || COALESCE(u.nama, a.nama_barang) || CASE WHEN a.jumlah > 1 THEN ' × ' || a.jumlah ELSE '' END || ' untuk ' || k.nama
FROM alokasi_barang a JOIN _alokasi_waktu w ON w.alokasi_id = a.id
JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id JOIN proyek p ON p.id = k.proyek_id
LEFT JOIN perlengkapan u ON u.id = a.perlengkapan_id;

INSERT INTO _r (waktu, urut, pengguna_id, aksi, objek, keterangan, lama, baru)
SELECT w.dikonfirmasi, a.id, w.dikonfirmasi_oleh, 'Alokasi', COALESCE(u.nama, a.nama_barang) || ' · ' || p.kode,
       'Alokasi dikonfirmasi', 'Direncanakan', 'Dikonfirmasi'
FROM alokasi_barang a JOIN _alokasi_waktu w ON w.alokasi_id = a.id
JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id JOIN proyek p ON p.id = k.proyek_id
LEFT JOIN perlengkapan u ON u.id = a.perlengkapan_id
WHERE w.dikonfirmasi IS NOT NULL;

INSERT INTO _r (waktu, urut, pengguna_id, aksi, objek, keterangan, lama, baru)
SELECT w.dibatalkan, a.id, w.dibatalkan_oleh, 'Alokasi', COALESCE(u.nama, a.nama_barang) || ' · ' || p.kode,
       'Alokasi dibatalkan', CASE WHEN w.dikonfirmasi IS NOT NULL THEN 'Dikonfirmasi' ELSE w.status_awal END, 'Dibatalkan'
FROM alokasi_barang a JOIN _alokasi_waktu w ON w.alokasi_id = a.id
JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id JOIN proyek p ON p.id = k.proyek_id
LEFT JOIN perlengkapan u ON u.id = a.perlengkapan_id
WHERE w.dibatalkan IS NOT NULL;

-- 11c. Barang keluar: "N unit diserahkan ke NAMA (Studio a, Rental b, Milik Kru c)" (catat_barang_keluar).
INSERT INTO _r (waktu, urut, pengguna_id, aksi, objek, keterangan)
SELECT t.dicatat_pada, 0, t.petugas_id, 'Barang Keluar', p.kode || ' · ' || t.kode,
       SUM(d.jumlah) || ' unit diserahkan ke ' || t.penerima || ' ('
       || concat_ws(', ',
              'Studio ' || NULLIF(SUM(d.jumlah) FILTER (WHERE a.sumber = 'Studio'), 0),
              'Rental ' || NULLIF(SUM(d.jumlah) FILTER (WHERE a.sumber = 'Rental'), 0),
              'Milik Kru ' || NULLIF(SUM(d.jumlah) FILTER (WHERE a.sumber = 'Milik Kru'), 0)) || ')'
FROM transaksi_barang t JOIN proyek p ON p.id = t.proyek_id
JOIN detail_transaksi d ON d.transaksi_id = t.id JOIN alokasi_barang a ON a.id = d.alokasi_id
WHERE t.jenis = 'Keluar'
GROUP BY t.id, t.dicatat_pada, t.petugas_id, p.kode, t.kode, t.penerima;

-- 11d. Konfirmasi persiapan terakhir: syarat dihitung dari alokasi aktif proyek (konfirmasi_persiapan()).
INSERT INTO _r (waktu, urut, pengguna_id, aksi, objek, keterangan, lama, baru)
SELECT ps.dikonfirmasi_pada, 0, ps.dikonfirmasi_oleh, 'Persiapan', p.kode,
       'Persiapan dikonfirmasi selesai · ' || (SELECT COUNT(*) FROM kebutuhan_proyek k WHERE k.proyek_id = p.id) || ' kebutuhan, '
       || x.alokasi || ' alokasi (Studio ' || x.studio || ', Rental ' || x.rental || ', Milik Kru ' || x.kru || ' unit)'
       || ' · batas persiapan ' || pg_temp.ymdhm(p.deadline_persiapan),
       'Siap untuk Dikonfirmasi', 'Dikonfirmasi Selesai'
FROM persiapan_proyek ps JOIN proyek p ON p.id = ps.proyek_id
CROSS JOIN LATERAL (
    SELECT COUNT(*) AS alokasi,
           COALESCE(SUM(a.jumlah) FILTER (WHERE a.sumber = 'Studio'), 0) AS studio,
           COALESCE(SUM(a.jumlah) FILTER (WHERE a.sumber = 'Rental'), 0) AS rental,
           COALESCE(SUM(a.jumlah) FILTER (WHERE a.sumber = 'Milik Kru'), 0) AS kru
    FROM alokasi_barang a JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id
    WHERE k.proyek_id = p.id AND a.status <> 'Dibatalkan'
) x
WHERE ps.dikonfirmasi_pada IS NOT NULL;

-- 11e. Riwayat lain (ditulis eksplisit, urut waktu).
INSERT INTO _r (waktu, urut, pengguna_id, aksi, objek, keterangan, lama, baru) VALUES
    -- Akun dan inventaris (sebelum/sepanjang periode demo)
    (pg_temp.w('A', -60, '09:00'), 0, 1, 'Pengguna', 'Wulan Pertiwi', 'Akun baru dibuat sebagai Petugas Inventaris', '', ''),
    (pg_temp.w('A', -58, '09:00'), 0, 1, 'Pengguna', 'Yoga Prasetyo', 'Akun baru dibuat sebagai User', '', ''),
    (pg_temp.w('A', -35, '13:00'), 0, 1, 'Perlengkapan', 'LGT-010 · Godox SL150W', 'Status unit diubah', 'Aktif', 'Nonaktif'),
    (pg_temp.w('A', -32, '10:00'), 0, 2, 'Perlengkapan', 'MEM-006 · Samsung T7 SSD 1TB', 'Unit baru ditambahkan ke inventaris', '', ''),
    (pg_temp.w('A', -30, '11:00'), 0, 2, 'Perlengkapan', 'LNS-012 · Tamron 28-75mm f/2.8 G2', 'Kondisi unit diubah', 'Baik', 'Rusak'),
    (pg_temp.w('A', -28, '13:00'), 0, 1, 'Perlengkapan', 'CAM-010 · Canon EOS 6D Mark II', 'Status unit diubah', 'Aktif', 'Nonaktif'),
    (pg_temp.w('A', -26, '14:00'), 0, 2, 'Perlengkapan', 'STD-009 · Manfrotto 190 Tripod', 'Status unit diubah', 'Aktif', 'Nonaktif'),
    (pg_temp.w('A', -20, '09:00'), 0, 8, 'Perlengkapan', 'LNS-011 · Sony FE 90mm f/2.8 Macro G', 'Kondisi unit diubah', 'Baik', 'Maintenance'),
    (pg_temp.w('A', -20, '14:00'), 0, 2, 'Preset', 'Product Photography', 'Preset baru dibuat', '', ''),
    (pg_temp.w('A', -18, '09:00'), 0, 8, 'Perlengkapan', 'STD-010 · Benro Video Tripod A673', 'Kondisi unit diubah', 'Baik', 'Maintenance'),
    (pg_temp.w('A', -12, '09:00'), 0, 2, 'Perlengkapan', 'LGT-009 · Aputure Amaran 200x S', 'Kondisi unit diubah', 'Baik', 'Maintenance'),
    (pg_temp.w('A', -10, '08:30'), 0, 1, 'Pengguna', 'Yoga Prasetyo', 'Status akun diubah', 'Aktif', 'Nonaktif'),
    (pg_temp.w('A', -6, '10:00'), 0, 2, 'Perlengkapan', 'CAM-011 · Sony A7 IV', 'Kondisi unit diubah', 'Baik', 'Maintenance'),

    -- PRJ-001 Wedding Baskoro
    (pg_temp.w('B', -20, '10:00'), 0, 2, 'Kebutuhan', 'PRJ-001', '5 kebutuhan ditambahkan dari preset Wedding Basic', '', ''),
    (pg_temp.w('B', -1, '16:00'), 0, 2, 'Persiapan', 'PRJ-001', '7 dari 7 barang diperiksa', '', ''),
    (pg_temp.w('B', 0, '06:00'), 0, 1, 'Proyek', 'PRJ-001 · Wedding Baskoro', 'Status proyek diubah', 'Dijadwalkan', 'Berlangsung'),
    (pg_temp.w('B', 1, '10:03'), 1, 2, 'Insiden', 'CAM-012 · Sony A7 III',
        'INS-001 · Layar CAM-012 retak setelah tersenggol tamu. · Dilaporkan saat pengembalian TRX-002 (barang keluar TRX-001).', 'Baik', 'Rusak'),
    (pg_temp.w('B', 1, '10:03'), 2, 2, 'Pengembalian', 'PRJ-001 · TRX-002',
        '7 unit kembali (Studio 7) · kondisi 6 Baik, 1 Rusak · waktu kembali ' || pg_temp.tgl(pg_temp.w('B', 1, '10:00'), 'lengkap')
        || ' · seluruh barang proyek sudah kembali · diserahkan Sari Dewi · insiden INS-001', '', ''),
    (pg_temp.w('B', 1, '13:00'), 0, 1, 'Proyek', 'PRJ-001 · Wedding Baskoro', 'Status proyek diubah', 'Berlangsung', 'Selesai'),
    (pg_temp.w('B', 2, '09:00'), 0, 2, 'Insiden', 'CAM-012 · Sony A7 III', 'INS-001 mulai ditangani', 'Dilaporkan', 'Ditangani'),

    -- PRJ-002 Wisuda Universitas
    (pg_temp.w('A', -39, '10:00'), 0, 2, 'Kebutuhan', 'PRJ-002', 'Sony A7 IV × 2 ditambahkan', '', ''),
    (pg_temp.w('A', -39, '10:01'), 0, 2, 'Kebutuhan', 'PRJ-002', 'Sony FE 70-200mm f/4 G × 1 ditambahkan', '', ''),
    (pg_temp.w('A', -39, '10:02'), 0, 2, 'Kebutuhan', 'PRJ-002', 'Sony FE 70-200mm f/2.8 GM II × 1 ditambahkan', '', ''),
    (pg_temp.w('A', -39, '10:03'), 0, 2, 'Kebutuhan', 'PRJ-002', 'Penyimpanan × 2 ditambahkan', '', ''),
    (pg_temp.w('A', -38, '15:00'), 0, 3, 'Kebutuhan', 'PRJ-002', 'Aksesori × 1 ditambahkan oleh PIC proyek', '', ''),
    (pg_temp.w('W', -6, '09:05'), 0, 2, 'Rental', 'Sony FE 70-200mm f/2.8 GM II · PRJ-002', 'Jatuh tempo vendor diatur', '',
        pg_temp.tgl(pg_temp.d('W', 2), 'pendek')),
    (pg_temp.w('W', -2, '15:00'), 0, 2, 'Rental', 'Sony FE 70-200mm f/2.8 GM II · PRJ-002', '1 unit diterima dari Sewa Kamera Nusantara, kondisi Baik', '', ''),
    (pg_temp.w('W', -1, '16:30'), 0, 2, 'Persiapan', 'PRJ-002', '7 dari 7 barang diperiksa', '', ''),
    (pg_temp.w('W', 0, '06:30'), 0, 1, 'Proyek', 'PRJ-002 · Wisuda Universitas', 'Status proyek diubah', 'Dijadwalkan', 'Berlangsung'),
    (pg_temp.w('W', 1, '19:33'), 1, 8, 'Insiden', 'LNS-006 · Sony FE 70-200mm f/4 G',
        'INS-002 · Autofocus LNS-006 sesekali tidak mengunci. · Dilaporkan saat pengembalian TRX-004 (barang keluar TRX-003).', 'Baik', 'Maintenance'),
    (pg_temp.w('W', 1, '19:33'), 2, 8, 'Pengembalian', 'PRJ-002 · TRX-004',
        '6 unit kembali (Studio 4, Rental 1, Milik Kru 1) · kondisi 5 Baik, 1 Maintenance · waktu kembali '
        || pg_temp.tgl(pg_temp.w('W', 1, '19:30'), 'lengkap') || ' · sisa di proyek 1 unit · diserahkan Rizky Pratama · insiden INS-002', '', ''),
    (pg_temp.w('W', 2, '09:00'), 0, 2, 'Insiden', 'MEM-003 · SanDisk Extreme Pro SD 128GB',
        'INS-003 · Kartu tidak ada di tas kartu saat pengembalian; terakhir dipakai di kamera sesi wisuda siang. · Dilaporkan hilang dari PRJ-002 · Wisuda Universitas (barang keluar TRX-003).',
        'Baik', 'Hilang'),
    (pg_temp.w('W', 2, '10:00'), 0, 2, 'Insiden', 'MEM-003 · SanDisk Extreme Pro SD 128GB', 'INS-003 mulai ditangani (pencarian barang hilang)', 'Dilaporkan', 'Ditangani'),
    (pg_temp.w('W', 2, '11:00'), 0, 2, 'Rental', 'Sony FE 70-200mm f/2.8 GM II · PRJ-002', '1 unit dikembalikan ke Sewa Kamera Nusantara, kondisi Baik', '', ''),
    (pg_temp.w('W', 3, '10:00'), 0, 8, 'Insiden', 'LNS-006 · Sony FE 70-200mm f/4 G', 'INS-002 mulai ditangani', 'Dilaporkan', 'Ditangani'),
    (pg_temp.w('W', 4, '16:00'), 0, 1, 'Insiden', 'MEM-003 · SanDisk Extreme Pro SD 128GB',
        'INS-003 diselesaikan tanpa barang ditemukan (keputusan administratif, PRJ-002) · Sudah dicari di auditorium dan dikonfirmasi panitia; kartu tidak ditemukan. Foto sudah dicadangkan ke SSD sebelum hilang. · unit tetap Hilang dan tidak dapat dialokasikan',
        'Ditangani', 'Selesai · Tidak Ditemukan'),
    (pg_temp.w('W', 4, '17:00'), 0, 1, 'Proyek', 'PRJ-002 · Wisuda Universitas', 'Status proyek diubah', 'Berlangsung', 'Selesai'),
    (pg_temp.w('W', 6, '15:00'), 0, 8, 'Insiden', 'LNS-006 · Sony FE 70-200mm f/4 G', 'INS-002 selesai, unit kembali layak pakai', 'Maintenance', 'Baik'),

    -- PRJ-003 Commercial Video
    (pg_temp.w('A', -29, '10:00'), 0, 2, 'Kebutuhan', 'PRJ-003', 'Sony FX3 × 1 ditambahkan', '', ''),
    (pg_temp.w('A', -29, '10:01'), 0, 2, 'Kebutuhan', 'PRJ-003', 'Aputure Amaran 200x S × 2 ditambahkan', '', ''),
    (pg_temp.w('A', -29, '10:02'), 0, 2, 'Kebutuhan', 'PRJ-003', 'Kamera × 1 ditambahkan', '', ''),
    (pg_temp.w('A', -5, '10:00'), 0, 1, 'Proyek', 'PRJ-003 · Commercial Video', 'Status proyek diubah', 'Dijadwalkan', 'Dibatalkan'),

    -- PRJ-004 Fashion Campaign (kebutuhan diisi PIC)
    (pg_temp.w('A', -24, '13:00'), 0, 4, 'Kebutuhan', 'PRJ-004', 'Canon EOS R6 Mark II × 2 ditambahkan oleh PIC proyek', '', ''),
    (pg_temp.w('A', -24, '13:01'), 0, 4, 'Kebutuhan', 'PRJ-004', 'Canon RF 24-105mm f/4L × 1 ditambahkan oleh PIC proyek', '', ''),
    (pg_temp.w('A', -24, '13:02'), 0, 4, 'Kebutuhan', 'PRJ-004', 'Canon RF 50mm f/1.8 × 1 ditambahkan oleh PIC proyek', '', ''),
    (pg_temp.w('A', -24, '13:03'), 0, 4, 'Kebutuhan', 'PRJ-004', 'Kupo C-Stand 40" × 2 ditambahkan oleh PIC proyek', '', ''),
    (pg_temp.w('A', -24, '13:04'), 0, 4, 'Kebutuhan', 'PRJ-004', 'DJI RS 3 Pro Gimbal × 1 ditambahkan oleh PIC proyek', '', ''),
    (pg_temp.w('A', -24, '13:05'), 0, 4, 'Kebutuhan', 'PRJ-004', 'Profoto B10X Plus × 2 ditambahkan oleh PIC proyek', '', ''),
    (pg_temp.w('A', -10, '09:05'), 0, 2, 'Rental', 'Profoto B10X Plus · PRJ-004', 'Jatuh tempo vendor diatur', '', pg_temp.tgl(pg_temp.d('A', 1), 'pendek')),
    (pg_temp.w('A', -7, '14:00'), 0, 8, 'Rental', 'Profoto B10X Plus · PRJ-004', '2 unit diterima dari Cahaya Rental Studio, kondisi Baik', '', ''),
    (pg_temp.w('A', -6, '15:00'), 0, 8, 'Persiapan', 'PRJ-004', '8 dari 8 barang diperiksa', '', ''),
    (pg_temp.w('A', -5, '06:00'), 0, 1, 'Proyek', 'PRJ-004 · Fashion Campaign', 'Status proyek diubah', 'Dijadwalkan', 'Berlangsung'),
    (pg_temp.w('A', -4, '20:33'), 1, 2, 'Insiden', 'STD-001 · DJI RS 3 Pro Gimbal',
        'INS-005 · Gimbal STD-001 jatuh dari meja properti; motor tilt macet. · Dilaporkan saat pengembalian TRX-006 (barang keluar TRX-005).', 'Baik', 'Rusak'),
    (pg_temp.w('A', -4, '20:33'), 2, 2, 'Pengembalian', 'PRJ-004 · TRX-006',
        '5 unit kembali (Studio 5) · kondisi 4 Baik, 1 Rusak · waktu kembali ' || pg_temp.tgl(pg_temp.w('A', -4, '20:30'), 'lengkap')
        || ' · sisa di proyek 4 unit · diserahkan Sari Dewi · insiden INS-005', '', ''),
    (pg_temp.w('A', -3, '09:00'), 0, 8, 'Insiden', 'STD-006 · Kupo C-Stand 40"',
        'INS-006 · C-stand tidak ada di mobil operasional saat pengecekan pagi. · Dilaporkan hilang dari PRJ-004 · Fashion Campaign (barang keluar TRX-005).',
        'Baik', 'Hilang'),
    (pg_temp.w('A', -1, '15:05'), 1, 8, 'Pengembalian', 'PRJ-004 · TRX-012',
        '1 unit Studio STD-006 ditemukan kembali setelah dilaporkan hilang (INS-006) · kondisi Baik · waktu diterima '
        || pg_temp.tgl(pg_temp.w('A', -1, '15:00'), 'lengkap'), '', ''),
    (pg_temp.w('A', -1, '15:05'), 2, 8, 'Insiden', 'STD-006 · Kupo C-Stand 40"',
        'INS-006 barang ditemukan kembali dan diterima (TRX-012); laporan ditutup dengan hasil Ditemukan', 'Hilang', 'Baik'),

    -- PRJ-005 Wedding Dimas & Alya (kebutuhan dari preset oleh PIC)
    (pg_temp.w('A', -21, '19:00'), 0, 3, 'Kebutuhan', 'PRJ-005', '5 kebutuhan ditambahkan dari preset Wedding Basic oleh PIC proyek', '', ''),
    (pg_temp.w('A', -21, '19:05'), 0, 3, 'Kebutuhan', 'PRJ-005', 'Aksesori × 1 ditambahkan oleh PIC proyek', '', ''),
    (pg_temp.w('A', -4, '14:00'), 0, 2, 'Persiapan', 'PRJ-005', '8 dari 8 barang diperiksa', '', ''),
    (pg_temp.w('A', -3, '06:00'), 0, 1, 'Proyek', 'PRJ-005 · Wedding Dimas & Alya', 'Status proyek diubah', 'Dijadwalkan', 'Berlangsung'),
    (pg_temp.w('A', -3, '22:40'), 0, 3, 'Recheck Lapangan', 'PRJ-005 · Recheck lapangan',
        'Ditemukan 6 dari 8 unit · tidak ditemukan 2 unit (LNS-005, LGT-006) · dikonfirmasi PIC proyek · bukan pengembalian; saldo dan kondisi barang tidak berubah', '', ''),
    (pg_temp.w('A', -2, '10:03'), 0, 2, 'Pengembalian', 'PRJ-005 · TRX-008',
        '6 unit kembali (Studio 5, Milik Kru 1) · kondisi 6 Baik · waktu kembali ' || pg_temp.tgl(pg_temp.w('A', -2, '10:00'), 'lengkap')
        || ' · sisa di proyek 2 unit · diserahkan Rizky Pratama', '', ''),
    (pg_temp.w('A', -2, '11:00'), 0, 2, 'Insiden', 'LNS-005 · Sony FE 85mm f/1.8',
        'INS-007 · Tidak ditemukan saat recheck lapangan dan pengembalian; terakhir dipakai sesi foto keluarga. · Dilaporkan hilang dari PRJ-005 · Wedding Dimas & Alya (barang keluar TRX-007).',
        'Baik', 'Hilang'),
    (pg_temp.w('A', -2, '11:05'), 0, 2, 'Insiden', 'LGT-006 · Godox V1 Flash (Sony)',
        'INS-008 · Tidak ditemukan saat recheck lapangan; kemungkinan tertinggal di area resepsi. · Dilaporkan hilang dari PRJ-005 · Wedding Dimas & Alya (barang keluar TRX-007).',
        'Baik', 'Hilang'),
    (pg_temp.w('A', -2, '13:00'), 0, 2, 'Insiden', 'LNS-005 · Sony FE 85mm f/1.8', 'INS-007 mulai ditangani (pencarian barang hilang)', 'Dilaporkan', 'Ditangani'),

    -- PRJ-006 Dokumentasi Festival
    (pg_temp.w('A', -19, '10:00'), 0, 2, 'Kebutuhan', 'PRJ-006', '5 kebutuhan ditambahkan dari preset Event / Festival', '', ''),
    (pg_temp.w('A', -19, '10:05'), 0, 2, 'Kebutuhan', 'PRJ-006', 'Sony FE 200-600mm G × 1 ditambahkan', '', ''),
    (pg_temp.w('A', -18, '20:00'), 0, 7, 'Kebutuhan', 'PRJ-006', 'Lensa × 1 ditambahkan oleh PIC proyek', '', ''),
    (pg_temp.w('A', -6, '11:05'), 0, 8, 'Rental', 'Sony FE 200-600mm G · PRJ-006', 'Jatuh tempo vendor diatur', '', pg_temp.tgl(pg_temp.d('A', 2), 'pendek')),
    (pg_temp.w('A', -2, '15:00'), 0, 8, 'Rental', 'Sony FE 200-600mm G · PRJ-006', '1 unit diterima dari Sewa Kamera Nusantara, kondisi Baik', '', ''),
    (pg_temp.w('A', -2, '16:30'), 0, 8, 'Persiapan', 'PRJ-006', '8 dari 8 barang diperiksa', '', ''),
    (pg_temp.w('A', -1, '14:00'), 0, 1, 'Proyek', 'PRJ-006 · Dokumentasi Festival', 'Status proyek diubah', 'Dijadwalkan', 'Berlangsung'),

    -- PRJ-007 Graduation Session
    (pg_temp.w('A', -17, '10:00'), 0, 2, 'Kebutuhan', 'PRJ-007', 'Sony A7 III × 1 ditambahkan', '', ''),
    (pg_temp.w('A', -17, '10:01'), 0, 2, 'Kebutuhan', 'PRJ-007', 'Sony FE 24-70mm f/2.8 GM II × 1 ditambahkan', '', ''),
    (pg_temp.w('A', -17, '10:02'), 0, 2, 'Kebutuhan', 'PRJ-007', 'Godox AD200 Pro × 1 ditambahkan', '', ''),
    (pg_temp.w('A', -17, '10:03'), 0, 2, 'Kebutuhan', 'PRJ-007', 'Penyimpanan × 1 ditambahkan', '', ''),
    (pg_temp.w('A', -2, '17:00'), 0, 2, 'Persiapan', 'PRJ-007', '4 dari 4 barang diperiksa', '', ''),
    (pg_temp.w('A', -1, '13:00'), 0, 1, 'Proyek', 'PRJ-007 · Graduation Session', 'Status proyek diubah', 'Dijadwalkan', 'Berlangsung'),
    (pg_temp.w('A', -1, '18:20'), 0, 6, 'Recheck Lapangan', 'PRJ-007 · Recheck lapangan',
        'Ditemukan 4 dari 4 unit · seluruh barang ditemukan · dikonfirmasi PIC proyek · bukan pengembalian; saldo dan kondisi barang tidak berubah', '', ''),

    -- PRJ-008 Wedding Reza & Putri (kebutuhan dari preset oleh PIC; checklist sebagian, belum dikonfirmasi)
    (pg_temp.w('A', -14, '19:30'), 0, 4, 'Kebutuhan', 'PRJ-008', '5 kebutuhan ditambahkan dari preset Wedding Basic oleh PIC proyek', '', ''),
    (pg_temp.w('A', -14, '19:35'), 0, 4, 'Kebutuhan', 'PRJ-008', 'Aksesori × 1 ditambahkan oleh PIC proyek', '', ''),
    (pg_temp.w('A', -1, '16:00'), 0, 2, 'Persiapan', 'PRJ-008', '4 dari 8 barang diperiksa', '', ''),

    -- PRJ-009 Gathering Corporate (konfirmasi pertama dibuka ulang, lalu dikonfirmasi lagi)
    (pg_temp.w('A', -13, '10:00'), 0, 2, 'Kebutuhan', 'PRJ-009', 'Fujifilm X-T5 × 1 ditambahkan', '', ''),
    (pg_temp.w('A', -13, '10:01'), 0, 2, 'Kebutuhan', 'PRJ-009', 'Fujinon XF 16-55mm f/2.8 × 1 ditambahkan', '', ''),
    (pg_temp.w('A', -13, '10:02'), 0, 2, 'Kebutuhan', 'PRJ-009', 'Aputure Amaran 200x S × 1 ditambahkan', '', ''),
    (pg_temp.w('A', -13, '10:03'), 0, 2, 'Kebutuhan', 'PRJ-009', 'Aputure LS 600d Pro × 1 ditambahkan', '', ''),
    (pg_temp.w('A', -13, '10:04'), 0, 2, 'Kebutuhan', 'PRJ-009', 'DJI RS 3 Pro Gimbal × 1 ditambahkan', '', ''),
    (pg_temp.w('A', -4, '15:05'), 0, 8, 'Rental', 'Aputure LS 600d Pro · PRJ-009', 'Jatuh tempo vendor diatur', '', pg_temp.tgl(pg_temp.d('A', 4), 'pendek')),
    (pg_temp.w('A', -3, '11:00'), 0, 8, 'Rental', 'Aputure LS 600d Pro · PRJ-009', '1 unit diterima dari Cahaya Rental Studio, kondisi Baik', '', ''),
    (pg_temp.w('A', -3, '14:00'), 0, 8, 'Persiapan', 'PRJ-009', '5 dari 5 barang diperiksa', '', ''),
    (pg_temp.w('A', -3, '16:00'), 0, 8, 'Persiapan', 'PRJ-009',
        'Persiapan dikonfirmasi selesai · 5 kebutuhan, 5 alokasi (Studio 4, Rental 1, Milik Kru 0 unit) · batas persiapan '
        || pg_temp.ymdhm(pg_temp.w('A', 1, '20:00')), 'Siap untuk Dikonfirmasi', 'Dikonfirmasi Selesai'),
    (pg_temp.w('A', -2, '09:00'), 0, 2, 'Persiapan', 'PRJ-009', 'Persiapan dibuka ulang: Klien menambah kebutuhan tripod untuk panggung utama.',
        'Dikonfirmasi Selesai', 'Dibuka ulang'),
    (pg_temp.w('A', -2, '09:30'), 0, 2, 'Kebutuhan', 'PRJ-009', 'Manfrotto 055 Tripod × 1 ditambahkan', '', ''),
    (pg_temp.w('A', -1, '14:00'), 0, 8, 'Persiapan', 'PRJ-009', '6 dari 6 barang diperiksa', '', ''),

    -- PRJ-010 Company Profile Arunika (kebutuhan dari preset oleh PIC; terpenuhi sebagian; checklist belum lengkap saat batas)
    (pg_temp.w('A', -9, '20:00'), 0, 5, 'Kebutuhan', 'PRJ-010', '5 kebutuhan ditambahkan dari preset Company Profile oleh PIC proyek', '', ''),
    (pg_temp.w('A', -1, '19:10'), 0, 2, 'Persiapan', 'PRJ-010', '2 dari 4 barang diperiksa', '', ''),

    -- PRJ-011 Product Photography (kebutuhan dari preset oleh PIC + tambahan PIC)
    (pg_temp.w('A', -7, '19:00'), 0, 6, 'Kebutuhan', 'PRJ-011', '5 kebutuhan ditambahkan dari preset Product Photography oleh PIC proyek', '', ''),
    (pg_temp.w('A', -7, '19:05'), 0, 6, 'Kebutuhan', 'PRJ-011', 'Laowa 100mm f/2.8 Macro (RF) × 1 ditambahkan oleh PIC proyek', '', ''),
    (pg_temp.w('A', -7, '19:06'), 0, 6, 'Kebutuhan', 'PRJ-011', 'Aksesori × 1 ditambahkan oleh PIC proyek', '', ''),
    (pg_temp.w('A', -2, '10:05'), 0, 8, 'Rental', 'Laowa 100mm f/2.8 Macro (RF) · PRJ-011', 'Jatuh tempo vendor diatur', '', pg_temp.tgl(pg_temp.d('A', 4), 'pendek')),
    (pg_temp.w('A', -1, '10:00'), 0, 8, 'Persiapan', 'PRJ-011', '2 dari 7 barang diperiksa', '', ''),

    -- INS-004 laporan manual (tanpa proyek)
    (pg_temp.w('A', -6, '09:00'), 0, 8, 'Insiden', 'LGT-001 · Godox SL60W',
        'INS-004 · Kipas pendingin berisik dan lampu mati sendiri setelah sekitar 20 menit menyala.', 'Baik', 'Maintenance');

INSERT INTO riwayat_aktivitas (id, waktu, pengguna_id, aksi, objek, keterangan, lama, baru)
SELECT row_number() OVER (ORDER BY waktu, urut, aksi, objek), waktu, pengguna_id, aksi, objek, keterangan, lama, baru
FROM _r;

-- ---------------------------------------------------------------------------------------------
-- 12. Selaraskan sequence (transaksional): identity = MAX(id) + 1, kode dokumen = nomor tertinggi + 1.
--     Dokumen baru sesudah seed: PRJ-013, TRX-013, INS-009.
-- ---------------------------------------------------------------------------------------------
DO $$
DECLARE
    t text;
    berikut bigint;
BEGIN
    FOREACH t IN ARRAY ARRAY['pengguna', 'kategori_perlengkapan', 'perlengkapan', 'proyek', 'anggota_proyek', 'preset_perlengkapan',
                             'detail_preset', 'kebutuhan_proyek', 'alokasi_barang', 'persiapan_proyek', 'transaksi_barang',
                             'detail_transaksi', 'laporan_insiden', 'riwayat_aktivitas', 'recheck_lapangan', 'detail_recheck_lapangan'] LOOP
        EXECUTE format('SELECT COALESCE(MAX(id), 0) + 1 FROM %I', t) INTO berikut;
        EXECUTE format('ALTER SEQUENCE %s RESTART WITH %s', pg_get_serial_sequence(t, 'id'), berikut);
    END LOOP;
    SELECT COALESCE(MAX(substring(kode FROM 5)::int), 0) + 1 INTO berikut FROM proyek;
    EXECUTE format('ALTER SEQUENCE seq_kode_proyek RESTART WITH %s', berikut);
    SELECT COALESCE(MAX(substring(kode FROM 5)::int), 0) + 1 INTO berikut FROM transaksi_barang;
    EXECUTE format('ALTER SEQUENCE seq_kode_transaksi RESTART WITH %s', berikut);
    SELECT COALESCE(MAX(substring(kode FROM 5)::int), 0) + 1 INTO berikut FROM laporan_insiden;
    EXECUTE format('ALTER SEQUENCE seq_kode_insiden RESTART WITH %s', berikut);
END $$;
