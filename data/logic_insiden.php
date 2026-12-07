<?php
defined('ROOT') || exit;

// ---------------------------------------------------------------------------------------------
// Laporan insiden (Sprint Backend 4C) di PostgreSQL: tabel laporan_insiden, kode dari seq_kode_insiden.
//   - Insiden hanya untuk unit Studio (perlengkapan_id wajib). Insiden otomatis dari pengembalian Rusak/Maintenance
//     menunjuk rincian pengembaliannya (detail_id, UNIQUE: satu insiden per rincian transaksi).
//   - Status: Dilaporkan -> Ditangani -> Selesai; "Selesai" juga boleh langsung dari Dilaporkan (alur yang sudah ada).
//   - Kondisi unit (perlengkapan.kondisi) diubah di transaksi yang sama dengan laporannya. Saat insiden diselesaikan dan
//     tidak ada insiden lain yang masih terbuka untuk unit itu, kondisi unit kembali Baik (aturan yang sudah berlaku di
//     aplikasi dan tertulis di dialog "Tandai selesai"). Bila masih ada insiden terbuka, kondisi unit tidak diubah.
//   - Urutan kunci: unit (perlengkapan) -> laporan_insiden. Pengembalian (4A) mengunci proyek -> alokasi -> unit lebih dulu
//     dan hanya menambah baris insiden baru, jadi tidak ada siklus kunci.
//   - FIX-06 kehilangan (jenis 'Hilang', kondisi unit 'Hilang'): hanya untuk unit Studio yang sudah keluar ke proyek dan belum
//     kembali. detail_id laporan kehilangan menunjuk rincian transaksi KELUAR unit itu (UNIQUE: satu laporan per barang keluar),
//     jadi tidak ada transaksi Kembali palsu. Hasil penyelesaian disimpan di baris laporan (hasil, diselesaikan_pada/oleh,
//     catatan_selesai): 'Tidak Ditemukan' = keputusan administratif Super Admin (unit tetap Hilang, kewajiban proyek selesai);
//     'Ditemukan' = barang diterima kembali lewat transaksi Kembali yang sah. Barang yang ditemukan SETELAH kasus diselesaikan
//     dicatat sebagai transaksi Kembali baru tanpa menimpa hasil penyelesaiannya. Saldo fisik/kewajiban: v_saldo_alokasi.
//     Urutan kunci kehilangan: proyek -> alokasi -> unit -> laporan_insiden (sama dengan pengembalian).
// ---------------------------------------------------------------------------------------------

const KOLOM_INSIDEN = "i.id, i.kode, i.perlengkapan_id, i.proyek_id, i.detail_id, d.transaksi_id, d.alokasi_id, i.jenis,
    TO_CHAR(i.waktu, 'YYYY-MM-DD HH24:MI') AS waktu, i.deskripsi, i.status, i.pelapor_id, i.hasil,
    TO_CHAR(i.diselesaikan_pada, 'YYYY-MM-DD HH24:MI') AS diselesaikan_pada, i.diselesaikan_oleh, i.catatan_selesai";
const DARI_INSIDEN = ' FROM laporan_insiden i LEFT JOIN detail_transaksi d ON d.id = i.detail_id';

function insiden_dari_baris(array $baris): array
{
    foreach (['id', 'perlengkapan_id', 'pelapor_id'] as $kolom) {
        $baris[$kolom] = (int) $baris[$kolom];
    }
    foreach (['proyek_id', 'detail_id', 'transaksi_id', 'alokasi_id', 'diselesaikan_oleh'] as $kolom) {
        $baris[$kolom] = $baris[$kolom] === null ? null : (int) $baris[$kolom];
    }
    return $baris;
}

// Semua laporan insiden, ber-key id. Dibaca sekali per request; $muat_ulang = true sesudah ada perubahan.
function semua_insiden(bool $muat_ulang = false): array
{
    static $daftar = null;
    if ($daftar === null || $muat_ulang) {
        $daftar = [];
        foreach (sql_semua('SELECT ' . KOLOM_INSIDEN . DARI_INSIDEN . ' ORDER BY i.id') as $baris) {
            $baris = insiden_dari_baris($baris);
            $daftar[$baris['id']] = $baris;
        }
    }
    return $daftar;
}

function daftar_insiden(): array
{
    $baris = array_values(semua_insiden());
    usort($baris, fn ($a, $b) => strcmp($b['waktu'], $a['waktu']) ?: $b['id'] <=> $a['id']);
    return $baris;
}

function insiden_terbuka(): array
{
    return array_values(array_filter(daftar_insiden(), fn ($i) => $i['status'] !== 'Selesai'));
}

function muat_ulang_insiden(): void
{
    semua_insiden(true);
    semua_perlengkapan(true);
}

// Laporan kehilangan (jenis Hilang) per alokasi dan per unit, dari data yang sudah dibaca semua_insiden() (tanpa query
// tambahan). 'alokasi' => [alokasi_id => [laporan, urut id]], 'unit' => [unit_id => laporan kehilangan TERAKHIR].
function indeks_kehilangan(): array
{
    static $cache = null;
    static $tanda = '';
    $semua = semua_insiden();
    $tanda_baru = versi_data_unit() . ':' . count($semua);
    if ($cache !== null && $tanda === $tanda_baru) {
        return $cache;
    }
    $cache = ['alokasi' => [], 'unit' => []];
    foreach ($semua as $i) {
        if ($i['jenis'] !== 'Hilang') {
            continue;
        }
        if ($i['alokasi_id']) {
            $cache['alokasi'][$i['alokasi_id']][] = $i;
        }
        $cache['unit'][$i['perlengkapan_id']] = $i;
    }
    $tanda = $tanda_baru;
    return $cache;
}

function insiden_hilang_unit(int $unit_id): ?array
{
    return indeks_kehilangan()['unit'][$unit_id] ?? null;
}

// Status penanganan laporan kehilangan untuk tampilan: Dalam penanganan / Diselesaikan tanpa barang ditemukan / Ditemukan.
function teks_status_kehilangan(array $insiden): string
{
    if ($insiden['status'] !== 'Selesai') {
        return $insiden['kode'] . ' dalam penanganan';
    }
    return $insiden['kode'] . ($insiden['hasil'] === 'Ditemukan' ? ' selesai: barang ditemukan' : ' diselesaikan tanpa barang ditemukan');
}

// Ringkasan kehilangan untuk dashboard. unit_hilang = unit berkondisi Hilang (satu unit dihitung sekali walau punya beberapa
// laporan), ditangani = laporan kehilangan terbuka, diselesaikan = laporan yang ditutup Super Admin tanpa barang ditemukan
// dan barangnya masih belum kembali (operasional, sama dengan SUM(v_saldo_alokasi.hilang_selesai)). Kasus yang barangnya
// kemudian ditemukan tidak dihitung lagi; riwayatnya tetap di laporan insiden ('riwayat_ditemukan' = jumlah kasus itu).
function ringkasan_kehilangan(): array
{
    $hasil = ['unit_hilang' => 0, 'ditangani' => 0, 'diselesaikan' => 0, 'riwayat_ditemukan' => 0];
    foreach (semua_perlengkapan() as $u) {
        if ($u['kondisi'] === 'Hilang') {
            $hasil['unit_hilang']++;
        }
    }
    foreach (semua_insiden() as $i) {
        if ($i['jenis'] === 'Hilang') {
            if ($i['status'] !== 'Selesai') {
                $hasil['ditangani']++;
            } elseif ($i['hasil'] === 'Tidak Ditemukan' && (serah_alokasi((int) $i['alokasi_id'])['sisa'] ?? 0) > 0) {
                $hasil['diselesaikan']++;
            } else {
                $hasil['riwayat_ditemukan']++;
            }
        }
    }
    return $hasil;
}

// Teks judul/sub dialog tindak lanjut kehilangan (selesaikan / barang ditemukan) untuk satu laporan.
function teks_dialog_kehilangan(array $insiden): array
{
    $u = cari_perlengkapan((int) $insiden['perlengkapan_id']);
    $p = $insiden['proyek_id'] ? cari_proyek((int) $insiden['proyek_id']) : null;
    $trx = $insiden['transaksi_id'] ? cari_transaksi((int) $insiden['transaksi_id']) : null;
    return [
        '_unit' => label_unit($u),
        '_proyek' => $p ? $p['kode'] . ' · ' . $p['nama'] . ' (' . $p['status'] . ')' : '—',
        '_laporan' => $insiden['kode'] . ' · dilaporkan ' . tgl($insiden['waktu'], 'lengkap') . ' oleh ' . nama_pengguna($insiden['pelapor_id'])
            . ($trx ? ' · barang keluar ' . $trx['kode'] : ''),
        '_status' => teks_status_kehilangan($insiden),
        // FIX-08: hasil recheck lapangan PIC untuk unit ini (informasi; keputusan tetap oleh Super Admin/Petugas).
        '_recheck' => ($insiden['alokasi_id'] ? konteks_recheck_kehilangan((int) $insiden['alokasi_id']) : '') ?: 'Tidak ada recheck lapangan untuk unit ini.',
    ];
}

// Laporan kehilangan yang barangnya masih bisa dicatat "Barang ditemukan": belum ditemukan, unit masih Hilang, dan unit
// masih tercatat di luar secara fisik untuk alokasi asalnya (sisa fisik >= 1). Dicek ulang di pulihkan_kehilangan().
function bisa_pulihkan_kehilangan(array $insiden): bool
{
    if ($insiden['jenis'] !== 'Hilang' || $insiden['hasil'] === 'Ditemukan' || !$insiden['alokasi_id']) {
        return false;
    }
    $u = cari_perlengkapan((int) $insiden['perlengkapan_id']);
    return $u && $u['kondisi'] === 'Hilang' && (serah_alokasi((int) $insiden['alokasi_id'])['sisa'] ?? 0) >= 1;
}

// Kode unik dari sequence (aman untuk request bersamaan; bukan MAX + 1).
function kode_insiden_baru(): string
{
    $nomor = (int) sql_satu("SELECT nextval('seq_kode_insiden') AS nomor")['nomor'];
    return 'INS-' . str_pad((string) $nomor, 3, '0', STR_PAD_LEFT);
}

// Catat insiden, ubah kondisi unit, dan catat riwayat. HARUS dipanggil di dalam transaksi (catat_insiden_manual() atau
// proses_pengembalian()), sehingga ketiganya tersimpan atau batal bersama. Hasil: ['id' => ..., 'kode' => ...] atau null
// bila unit tidak ada.
function lapor_insiden(int $unit_id, ?int $proyek_id, string $jenis, string $deskripsi, string $kondisi_baru, ?int $detail_id = null): ?array
{
    $unit = sql_satu('SELECT id, kode_unit, nama, kondisi FROM perlengkapan WHERE id = :id FOR UPDATE', ['id' => $unit_id]);
    if (!$unit) {
        return null;
    }
    $kode = kode_insiden_baru();
    $id = (int) sql_satu("INSERT INTO laporan_insiden (kode, perlengkapan_id, proyek_id, detail_id, jenis, waktu, deskripsi, status, pelapor_id)
                          VALUES (:kode, :unit, :proyek, :detail, :jenis, :waktu, :deskripsi, 'Dilaporkan', :pelapor) RETURNING id", [
        'kode' => $kode, 'unit' => $unit_id, 'proyek' => $proyek_id, 'detail' => $detail_id, 'jenis' => $jenis,
        'waktu' => sekarang(), 'deskripsi' => $deskripsi, 'pelapor' => (int) ($_SESSION['user_id'] ?? 0),
    ])['id'];
    if ($unit['kondisi'] !== $kondisi_baru) {
        ubah_kondisi_unit($unit_id, $kondisi_baru);
    }
    catat_riwayat_proyek('Insiden', label_unit($unit), $kode . ' · ' . $deskripsi, $unit['kondisi'], $kondisi_baru);
    return ['id' => $id, 'kode' => $kode];
}

// Laporan insiden manual dari halaman Inventaris: laporan, kondisi unit, dan riwayat dalam SATU transaksi.
// Unit berkondisi Hilang ditolak (dibaca setelah baris unit dikunci): fisiknya tidak ada untuk diperiksa, dan kondisinya hanya
// berubah lewat pemulihan barang ditemukan. Hasil: ['status' => ok, 'id', 'kode'] | ['status' => tidak_ada | hilang].
function catat_insiden_manual(int $unit_id, ?int $proyek_id, string $jenis, string $deskripsi, string $kondisi): array
{
    $hasil = transaksi_inventaris(function () use ($unit_id, $proyek_id, $jenis, $deskripsi, $kondisi) {
        $unit = sql_satu('SELECT kondisi FROM perlengkapan WHERE id = :id FOR UPDATE', ['id' => $unit_id]);
        if (!$unit) {
            return ['status' => 'tidak_ada'];
        }
        if ($unit['kondisi'] === 'Hilang') {
            return ['status' => 'hilang'];
        }
        // Laporan kehilangan hanya lewat catat_kehilangan() (merujuk rincian barang keluar); jalur manual hanya kerusakan.
        if (!in_array($jenis, ['Rusak', 'Masalah Teknis'], true)) {
            return ['status' => 'jenis_tidak_sah'];
        }
        return ['status' => 'ok'] + lapor_insiden($unit_id, $proyek_id, $jenis, $deskripsi, $kondisi);
    });
    if ($hasil['status'] === 'ok') {
        muat_ulang_insiden();
    }
    return $hasil;
}

// Ubah status insiden ($aksi = tangani | selesaikan) beserta kondisi unit dan riwayatnya dalam SATU transaksi.
// Baris unit lalu baris insiden dikunci, sehingga dua perubahan bersamaan berjalan bergantian dan yang kedua melihat
// status terbaru (misalnya "tangani" kedua ditolak karena insiden sudah Ditangani).
// "Selesai" menutup laporan, bukan bukti barang sudah diperbaiki: petugas memilih $kondisi_akhir (Baik/Maintenance/Rusak).
// Kondisi itu dipakai bila ini insiden terbuka terakhir unit tersebut; bila masih ada insiden lain, kondisi unit tidak diubah.
// Hasil: ['status' => ok | tidak_ada | transisi_tidak_sah | kondisi_tidak_sah, 'insiden' => ..., 'unit' => ..., 'masih_terbuka' => n, 'kondisi_baru' => ...].
function ubah_status_insiden(int $id, string $aksi, string $kondisi_akhir = ''): array
{
    if ($aksi === 'selesaikan' && !in_array($kondisi_akhir, daftar_kondisi(), true)) {
        return ['status' => 'kondisi_tidak_sah'];
    }
    $hasil = transaksi_inventaris(function () use ($id, $aksi, $kondisi_akhir) {
        $awal = sql_satu('SELECT perlengkapan_id FROM laporan_insiden WHERE id = :id', ['id' => $id]);
        if (!$awal) {
            return ['status' => 'tidak_ada'];
        }
        $unit = sql_satu('SELECT id, kode_unit, nama, kondisi FROM perlengkapan WHERE id = :id FOR UPDATE', ['id' => $awal['perlengkapan_id']]);
        $ins = sql_satu('SELECT id, kode, status, jenis FROM laporan_insiden WHERE id = :id FOR UPDATE', ['id' => $id]);
        $boleh = $aksi === 'tangani' ? $ins['status'] === 'Dilaporkan' : ($aksi === 'selesaikan' && $ins['status'] !== 'Selesai');
        if (!$boleh) {
            return ['status' => 'transisi_tidak_sah', 'insiden' => $ins];
        }
        if ($aksi === 'tangani') {
            sql_jalankan("UPDATE laporan_insiden SET status = 'Ditangani' WHERE id = :id", ['id' => $id]);
            catat_riwayat_proyek('Insiden', label_unit($unit), $ins['kode'] . ($ins['jenis'] === 'Hilang' ? ' mulai ditangani (pencarian barang hilang)' : ' mulai ditangani'), $ins['status'], 'Ditangani');
            return ['status' => 'ok', 'insiden' => $ins, 'unit' => $unit];
        }
        // FIX-06: laporan kehilangan hanya ditutup lewat selesaikan_kehilangan() (Super Admin, tanpa barang) atau
        // pulihkan_kehilangan() (barang ditemukan dan diterima kembali), tidak lewat "Selesai" biasa yang memilih kondisi akhir.
        if ($ins['jenis'] === 'Hilang') {
            return ['status' => 'jalur_kehilangan', 'insiden' => $ins];
        }
        $masih = (int) sql_satu("SELECT COUNT(*) AS n FROM laporan_insiden WHERE perlengkapan_id = :u AND id <> :id AND status <> 'Selesai'",
            ['u' => $unit['id'], 'id' => $id])['n'];
        sql_jalankan("UPDATE laporan_insiden SET status = 'Selesai', diselesaikan_pada = :waktu, diselesaikan_oleh = :oleh WHERE id = :id",
            ['id' => $id, 'waktu' => sekarang(), 'oleh' => (int) ($_SESSION['user_id'] ?? 0)]);
        // Unit Hilang tidak berubah kondisi saat insiden lain (mis. kerusakan lama) ditutup: kondisinya hanya berubah lewat
        // pemulihan barang ditemukan.
        $kondisi_baru = $masih || $unit['kondisi'] === 'Hilang' ? $unit['kondisi'] : $kondisi_akhir;
        if ($kondisi_baru !== $unit['kondisi']) {
            ubah_kondisi_unit((int) $unit['id'], $kondisi_baru);
        }
        if ($masih) {
            $ket = ', unit masih punya ' . $masih . ' insiden terbuka';
        } elseif ($unit['kondisi'] === 'Hilang') {
            $ket = ', unit tetap tercatat Hilang';
        } else {
            $ket = $kondisi_baru === 'Baik' ? ', unit kembali layak pakai' : ', kondisi akhir unit ' . $kondisi_baru . ' (belum layak pakai)';
        }
        catat_riwayat_proyek('Insiden', label_unit($unit), $ins['kode'] . ' selesai' . $ket, $unit['kondisi'], $kondisi_baru);
        return ['status' => 'ok', 'insiden' => $ins, 'unit' => $unit, 'masih_terbuka' => $masih, 'kondisi_baru' => $kondisi_baru];
    });
    if ($hasil['status'] === 'ok') {
        muat_ulang_insiden();
    }
    return $hasil;
}

// ---------------------------------------------------------------------------------------------
// FIX-06 Kehilangan unit Studio dalam konteks proyek.
// ---------------------------------------------------------------------------------------------

// Rincian transaksi KELUAR satu alokasi (satu transaksi Keluar per alokasi), atau null bila belum pernah keluar.
function detail_keluar_alokasi(int $alokasi_id): ?array
{
    return sql_satu("SELECT d.id, t.kode, TO_CHAR(t.waktu, 'YYYY-MM-DD HH24:MI') AS waktu
                     FROM detail_transaksi d JOIN transaksi_barang t ON t.id = d.transaksi_id
                     WHERE d.alokasi_id = :a AND t.jenis = 'Keluar' ORDER BY d.id LIMIT 1", ['a' => $alokasi_id]);
}

// Catat kehilangan unit Studio yang sudah keluar ke proyek dan belum kembali secara fisik. Satu transaksi PostgreSQL:
// laporan insiden (jenis Hilang, detail_id = rincian keluar), kondisi unit -> Hilang, dan riwayat. Tidak membuat transaksi
// Kembali. Semua syarat dicek setelah proyek -> alokasi dikunci (urutan sama dengan pengembalian), sehingga dua laporan
// bersamaan atau laporan yang bersamaan dengan pengembalian berjalan bergantian; UNIQUE (detail_id) menjadi pengaman terakhir.
// Hasil: ['status' => ok | tidak_ada | bukan_studio | belum_keluar | sudah_kembali | sudah_dilaporkan, 'kode' => ...].
function catat_kehilangan(int $proyek_id, int $alokasi_id, string $kronologi): array
{
    $hasil = transaksi_inventaris(function () use ($proyek_id, $alokasi_id, $kronologi) {
        $proyek = kunci_proyek($proyek_id);
        $a = $proyek ? (kunci_alokasi_proyek($proyek_id, [$alokasi_id])[$alokasi_id] ?? null) : null;
        if (!$a) {
            return ['status' => 'tidak_ada'];
        }
        if ($a['sumber'] !== 'Studio' || !$a['perlengkapan_id']) {
            return ['status' => 'bukan_studio'];
        }
        $saldo = saldo_alokasi_db([$alokasi_id])[$alokasi_id] ?? null;
        $keluar = $saldo ? detail_keluar_alokasi($alokasi_id) : null;
        if (!$saldo || !$keluar) {
            return ['status' => 'belum_keluar'];
        }
        if ($saldo['sisa'] < 1) {
            return ['status' => 'sudah_kembali'];
        }
        $ada = sql_satu('SELECT kode FROM laporan_insiden WHERE detail_id = :d', ['d' => $keluar['id']]);
        if ($ada) {
            return ['status' => 'sudah_dilaporkan', 'kode' => $ada['kode']];
        }
        $deskripsi = $kronologi . ' · Dilaporkan hilang dari ' . $proyek['kode'] . ' · ' . $proyek['nama'] . ' (barang keluar ' . $keluar['kode'] . ').';
        $ins = lapor_insiden((int) $a['perlengkapan_id'], $proyek_id, 'Hilang', $deskripsi, 'Hilang', (int) $keluar['id']);
        return ['status' => 'ok', 'kode' => $ins['kode'], 'id' => $ins['id']];
    });
    if ($hasil['status'] === 'ok') {
        muat_ulang_insiden();
        muat_ulang_serah();
    }
    return $hasil;
}

// Kunci data satu laporan kehilangan dengan urutan proyek -> alokasi -> unit -> laporan. Dipanggil di dalam transaksi.
// Hasil: ['status' => ok, 'proyek', 'alokasi', 'unit', 'insiden'] atau ['status' => tidak_ada | bukan_kehilangan].
function kunci_kehilangan(int $id): array
{
    $awal = sql_satu('SELECT i.jenis, d.alokasi_id, k.proyek_id FROM laporan_insiden i
                      LEFT JOIN detail_transaksi d ON d.id = i.detail_id
                      LEFT JOIN alokasi_barang a ON a.id = d.alokasi_id
                      LEFT JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id
                      WHERE i.id = :id', ['id' => $id]);
    if (!$awal) {
        return ['status' => 'tidak_ada'];
    }
    if ($awal['jenis'] !== 'Hilang' || !$awal['proyek_id']) {
        return ['status' => 'bukan_kehilangan'];
    }
    $pid = (int) $awal['proyek_id'];
    $proyek = kunci_proyek($pid);
    $a = kunci_alokasi_proyek($pid, [(int) $awal['alokasi_id']])[(int) $awal['alokasi_id']] ?? null;
    $unit = $a ? sql_satu('SELECT id, kode_unit, nama, kondisi FROM perlengkapan WHERE id = :id FOR UPDATE', ['id' => $a['perlengkapan_id']]) : null;
    $ins = sql_satu("SELECT id, kode, status, hasil, TO_CHAR(waktu, 'YYYY-MM-DD HH24:MI') AS waktu FROM laporan_insiden WHERE id = :id FOR UPDATE", ['id' => $id]);
    if (!$proyek || !$a || !$unit || !$ins) {
        return ['status' => 'tidak_ada'];
    }
    return ['status' => 'ok', 'proyek' => $proyek, 'alokasi' => $a, 'unit' => $unit, 'insiden' => $ins];
}

// Super Admin menyelesaikan kehilangan TANPA barang ditemukan (keputusan administratif). Menutup laporan (hasil Tidak
// Ditemukan, siapa, kapan, catatan) sehingga kewajiban unit di proyek selesai (v_saldo_alokasi.sisa_kewajiban), tanpa
// transaksi Kembali, tanpa mengubah kondisi Hilang, dan tanpa mengubah status proyek.
// Hasil: ['status' => ok | tidak_ada | bukan_kehilangan | transisi_tidak_sah, 'insiden' => ..., 'unit' => ..., 'proyek' => ...].
function selesaikan_kehilangan(int $id, string $catatan): array
{
    $hasil = transaksi_inventaris(function () use ($id, $catatan) {
        $k = kunci_kehilangan($id);
        if ($k['status'] !== 'ok') {
            return $k;
        }
        $ins = $k['insiden'];
        if ($ins['status'] === 'Selesai') {
            return ['status' => 'transisi_tidak_sah', 'insiden' => $ins];
        }
        sql_jalankan("UPDATE laporan_insiden SET status = 'Selesai', hasil = 'Tidak Ditemukan', diselesaikan_pada = :waktu,
                      diselesaikan_oleh = :oleh, catatan_selesai = :catatan WHERE id = :id",
            ['id' => $id, 'waktu' => sekarang(), 'oleh' => (int) ($_SESSION['user_id'] ?? 0), 'catatan' => $catatan]);
        catat_riwayat_proyek('Insiden', label_unit($k['unit']), $ins['kode'] . ' diselesaikan tanpa barang ditemukan (keputusan administratif, '
            . $k['proyek']['kode'] . ') · ' . $catatan . ' · unit tetap Hilang dan tidak dapat dialokasikan', $ins['status'], 'Selesai · Tidak Ditemukan');
        return ['status' => 'ok', 'insiden' => $ins, 'unit' => $k['unit'], 'proyek' => $k['proyek']];
    });
    if ($hasil['status'] === 'ok') {
        muat_ulang_insiden();
        muat_ulang_serah();
    }
    return $hasil;
}

// Barang yang dilaporkan hilang ditemukan dan DITERIMA SECARA FISIK. Satu transaksi PostgreSQL:
//   - transaksi Kembali yang sah untuk alokasi asal (kondisi hasil pemeriksaan: Baik/Maintenance/Rusak);
//   - laporan masih terbuka -> ditutup dengan hasil Ditemukan; laporan sudah diselesaikan tanpa barang -> tidak diubah
//     (bukti penyelesaian sebelumnya tetap), penemuan tercatat sebagai transaksi Kembali dan riwayat;
//   - kondisi unit Hilang -> hasil pemeriksaan; Maintenance/Rusak tercatat sebagai insiden baru (sama dengan pengembalian);
//   - riwayat Pengembalian dan Insiden. Status proyek tidak diubah (proyek Selesai tidak dibuka kembali).
// Pemulihan ganda ditolak: setelah dikunci, sisa fisik alokasi harus masih 1 dan unit masih Hilang.
// Hasil: ['status' => ok | tidak_ada | bukan_kehilangan | sudah_ditemukan | sudah_kembali | kondisi_berubah | waktu_tidak_sah
//         | insiden_terbuka, ...].
function pulihkan_kehilangan(int $id, string $kondisi, string $waktu, string $catatan): array
{
    if (!in_array($kondisi, daftar_kondisi(), true)) {
        return ['status' => 'kondisi_tidak_sah'];
    }
    $hasil = transaksi_inventaris(function () use ($id, $kondisi, $waktu, $catatan) {
        $k = kunci_kehilangan($id);
        if ($k['status'] !== 'ok') {
            return $k;
        }
        $ins = $k['insiden'];
        $unit = $k['unit'];
        $aid = (int) $k['alokasi']['id'];
        $pid = (int) $k['proyek']['id'];
        if ($ins['hasil'] === 'Ditemukan') {
            return ['status' => 'sudah_ditemukan', 'insiden' => $ins];
        }
        $saldo = saldo_alokasi_db([$aid])[$aid] ?? null;
        if (!$saldo || $saldo['sisa'] < 1) {
            return ['status' => 'sudah_kembali', 'insiden' => $ins];
        }
        if ($unit['kondisi'] !== 'Hilang') {
            return ['status' => 'kondisi_berubah', 'insiden' => $ins, 'unit' => $unit];
        }
        // Barang tidak bisa diterima kembali sebelum keluar, sebelum pengembalian sebelumnya, atau sebelum dilaporkan hilang.
        $batas = max((string) $saldo['waktu_keluar'], (string) $saldo['kembali_terakhir'], (string) $ins['waktu']);
        if ($waktu < $batas) {
            return ['status' => 'waktu_tidak_sah', 'batas' => $batas];
        }
        $lain = array_values(array_diff(insiden_terbuka_unit((int) $unit['id']), [$ins['kode']]));
        if ($kondisi === 'Baik' && $lain) {
            return ['status' => 'insiden_terbuka', 'insiden' => $ins, 'lain' => $lain];
        }
        $sebelum_selesai = $ins['status'] === 'Selesai';
        $kode = kode_transaksi_baru();
        $catatan_trx = 'Barang hilang ditemukan kembali (' . $ins['kode'] . ')' . ($catatan !== '' ? ' · ' . $catatan : '');
        $trx_id = tambah_transaksi([
            'kode' => $kode,
            'proyek_id' => $pid,
            'jenis' => 'Kembali',
            'waktu' => $waktu,
            'petugas_id' => (int) ($_SESSION['user_id'] ?? 0),
            'penerima' => nama_pengguna($_SESSION['user_id'] ?? null),
            'catatan' => mb_substr($catatan_trx, 0, 300),
        ]);
        $detail_id = tambah_detail_transaksi($trx_id, $aid, $kondisi, 1);
        if (!$sebelum_selesai) {
            sql_jalankan("UPDATE laporan_insiden SET status = 'Selesai', hasil = 'Ditemukan', diselesaikan_pada = :waktu,
                          diselesaikan_oleh = :oleh, catatan_selesai = :catatan WHERE id = :id", [
                'id' => $id, 'waktu' => sekarang(), 'oleh' => (int) ($_SESSION['user_id'] ?? 0),
                'catatan' => 'Barang ditemukan dan diterima kembali (' . $kode . ', kondisi ' . $kondisi . ')' . ($catatan !== '' ? ' · ' . $catatan : ''),
            ]);
        }
        ubah_kondisi_unit((int) $unit['id'], $kondisi, true);
        $ins_baru = null;
        if ($kondisi !== 'Baik') {
            $ins_baru = lapor_insiden((int) $unit['id'], $pid, $kondisi === 'Rusak' ? 'Rusak' : 'Masalah Teknis',
                ($catatan !== '' ? $catatan . ' · ' : '') . 'Diperiksa saat barang hilang ' . $ins['kode'] . ' ditemukan kembali (' . $kode . ').', $kondisi, $detail_id);
        }
        catat_riwayat_proyek('Pengembalian', $k['proyek']['kode'] . ' · ' . $kode, '1 unit Studio ' . $unit['kode_unit'] . ' ditemukan kembali setelah dilaporkan hilang ('
            . $ins['kode'] . ') · kondisi ' . $kondisi . ' · waktu diterima ' . tgl($waktu, 'lengkap') . ($ins_baru ? ' · insiden ' . $ins_baru['kode'] : ''));
        catat_riwayat_proyek('Insiden', label_unit($unit), $ins['kode'] . ' barang ditemukan kembali dan diterima (' . $kode . ')'
            . ($sebelum_selesai ? '; kasus sudah diselesaikan sebelumnya tanpa barang, hasil penyelesaian itu tetap tercatat' : '; laporan ditutup dengan hasil Ditemukan'),
            'Hilang', $kondisi);
        return ['status' => 'ok', 'kode' => $kode, 'insiden' => $ins, 'unit' => $unit, 'proyek' => $k['proyek'], 'kondisi' => $kondisi,
            'setelah_selesai' => $sebelum_selesai, 'insiden_baru' => $ins_baru['kode'] ?? null];
    });
    if ($hasil['status'] === 'ok') {
        muat_ulang_serah();
        muat_ulang_insiden();
    }
    return $hasil;
}
