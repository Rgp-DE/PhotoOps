<?php
// Pembersihan data uji yang dipakai uji_kebutuhan_alokasi.php dan uji_serah_terima.php (hanya untuk database _test).
// Membutuhkan fungsi satu(), semua(), dan jalankan() dari berkas uji pemanggil.
//
// Sejak Sprint Backend 4A serah terima tersimpan di PostgreSQL. Transaksi serah terima hanya boleh ditambah (aplikasi tidak
// punya hak DELETE pada transaksi_barang/detail_transaksi) dan dirujuk FOREIGN KEY tanpa CASCADE, sehingga proyek uji yang
// sudah punya transaksi TIDAK bisa dihapus — sama dengan aturan di aplikasi. Proyek seperti itu diarsipkan:
//   1. sisa barang yang masih keluar dicatat kembali (kondisi Baik) agar unit tidak tertahan "Dipinjam";
//   2. alokasinya dibatalkan agar jadwal unit bebas untuk putaran uji berikutnya;
//   3. proyek diganti nama 'ARSIP-UJI <kode>' dan berstatus Dibatalkan.
// Proyek uji lain (tanpa transaksi) dihapus; kebutuhan, alokasi, kru, dan persiapannya ikut terhapus (CASCADE).
if (PHP_SAPI !== 'cli') {
    exit;
}
require_once __DIR__ . '/bantu_admin_uji.php';

// FIX-05 reservasi eksklusif: syarat SQL (alias unit "u") untuk unit yang tidak sedang dipinjam dan tidak terikat
// reservasi aktif, sama dengan ikatan_unit_db() di aplikasi. Data contoh memesan sebagian besar unit, jadi data uji
// harus memilih unit yang benar-benar bebas, bukan sekadar yang jadwalnya tidak beririsan.
const SYARAT_UNIT_BEBAS_UJI = "NOT EXISTS (SELECT 1 FROM alokasi_barang a JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id
        JOIN proyek p ON p.id = k.proyek_id LEFT JOIN v_saldo_alokasi v ON v.alokasi_id = a.id
        WHERE a.perlengkapan_id = u.id AND (v.sisa > 0 OR (v.alokasi_id IS NULL AND a.status <> 'Dibatalkan' AND p.status NOT IN ('Selesai', 'Dibatalkan'))))";

// $n unit bebas (aktif, Baik, tanpa ikatan, tanpa insiden terbuka) di kategori $kategori_id. Bila kurang, unit uji baru
// ditambahkan dengan nama/merek model pertama kategori itu dan nomor kode dari kategori_perlengkapan (sama dengan tambah_unit()).
// Unit tidak bisa dihapus aplikasi, jadi unit tambahan tetap ada di database _test sampai --reset berikutnya.
// Hasil: [['id' => .., 'kode_unit' => ..], ...] urut id.
function unit_bebas_uji(int $kategori_id, int $n): array
{
    $pilih = fn () => semua("SELECT u.id, u.kode_unit FROM perlengkapan u WHERE u.kategori_id = :k AND u.status_aktif = 'Aktif' AND u.kondisi = 'Baik'
        AND " . SYARAT_UNIT_BEBAS_UJI . " AND NOT EXISTS (SELECT 1 FROM laporan_insiden i WHERE i.perlengkapan_id = u.id AND i.status <> 'Selesai')
        ORDER BY u.id LIMIT " . $n, ['k' => $kategori_id]);
    $unit = $pilih();
    $contoh = satu('SELECT nama || \'|\' || merek FROM perlengkapan WHERE kategori_id = :k ORDER BY id LIMIT 1', ['k' => $kategori_id]);
    [$nama, $merek] = explode('|', (string) $contoh) + [1 => 'Uji'];
    for ($i = count($unit); $i < $n; $i++) {
        $kode = satu("UPDATE kategori_perlengkapan SET nomor_terakhir = nomor_terakhir + 1 WHERE id = :k
                      RETURNING kode_awalan || '-' || LPAD(nomor_terakhir::text, 3, '0')", ['k' => $kategori_id]);
        jalankan("INSERT INTO perlengkapan (kode_unit, nama, merek, kategori_id, kondisi, status_aktif, catatan)
                  VALUES (:kode, :nama, :merek, :k, 'Baik', 'Aktif', 'Unit tambahan data uji (FIX-05)')",
            ['kode' => $kode, 'nama' => $nama !== '' ? $nama : 'Unit Uji', 'merek' => $merek, 'k' => $kategori_id]);
    }
    return $i > count($unit) ? $pilih() : $unit;
}

// FIX-05: simulasi data lama — alokasi Studio yang dibuat sebelum reservasi eksklusif (satu unit di beberapa proyek).
// Aplikasi kini menolaknya, jadi kebutuhan dan alokasi ditulis langsung (hanya database _test). Periode alokasi mengikuti
// rentang_alokasi(): tanggal batas persiapan s.d. tanggal selesai proyek. Hasil: id alokasi.
function alokasi_lama_uji(int $proyek_id, string $nama, int $unit_id): int
{
    $kid = (int) satu('INSERT INTO kebutuhan_proyek (proyek_id, nama, kategori_id, jumlah)
                       SELECT :p, :n, kategori_id, 1 FROM perlengkapan WHERE id = :u RETURNING id', ['p' => $proyek_id, 'n' => $nama, 'u' => $unit_id]);
    return (int) satu("INSERT INTO alokasi_barang (kebutuhan_id, sumber, perlengkapan_id, jumlah, tgl_mulai, tgl_selesai, status, catatan)
                       SELECT :k, 'Studio', :u, 1, p.deadline_persiapan::date, p.selesai::date, 'Dikonfirmasi', 'Data lama (simulasi uji FIX-05)'
                       FROM proyek p WHERE p.id = :p RETURNING id", ['k' => $kid, 'u' => $unit_id, 'p' => $proyek_id]);
}

function arsipkan_proyek_uji(string $awalan): void
{
    $proyek = semua("SELECT DISTINCT p.id FROM proyek p JOIN transaksi_barang t ON t.proyek_id = p.id WHERE p.nama LIKE :n", ['n' => $awalan . '%']);
    foreach ($proyek as $p) {
        $sisa = semua('SELECT alokasi_id, sisa FROM v_saldo_alokasi WHERE proyek_id = :p AND sisa > 0', ['p' => $p['id']]);
        if ($sisa) {
            $trx = satu("INSERT INTO transaksi_barang (kode, proyek_id, jenis, waktu, petugas_id, penerima, catatan, dicatat_pada)
                         VALUES ('TRX-' || LPAD(nextval('seq_kode_transaksi')::text, 3, '0'), :p, 'Kembali', NOW(), 1, 'Pembersihan uji',
                                 'Pembersihan data uji otomatis', NOW()) RETURNING id", ['p' => $p['id']]);
            foreach ($sisa as $s) {
                jalankan("INSERT INTO detail_transaksi (transaksi_id, alokasi_id, kondisi, jumlah) VALUES (:t, :a, 'Baik', :j)",
                    ['t' => $trx, 'a' => $s['alokasi_id'], 'j' => $s['sisa']]);
            }
        }
        jalankan("UPDATE alokasi_barang SET status = 'Dibatalkan', diperiksa = FALSE
                  WHERE kebutuhan_id IN (SELECT id FROM kebutuhan_proyek WHERE proyek_id = :p)", ['p' => $p['id']]);
        jalankan("UPDATE proyek SET nama = 'ARSIP-UJI ' || kode, status = 'Dibatalkan' WHERE id = :p", ['p' => $p['id']]);
    }
    // FIX-10 F-04: role aplikasi tidak punya DELETE pada proyek (migrasi 008); pembersihan data uji lewat koneksi admin uji.
    jalankan_admin_uji('DELETE FROM proyek WHERE nama LIKE :n', ['n' => $awalan . '%']);
}
