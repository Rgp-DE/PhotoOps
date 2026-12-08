<?php
defined('ROOT') || exit;

// ---------------------------------------------------------------------------------------------
// FIX-09 Kalender proyek di Dashboard (Admin, Petugas Inventaris, User/Kru). Hanya visualisasi dan navigasi jadwal:
// tidak membuat, mengubah, atau menjadwalkan ulang proyek.
//   - Jadwal = tanggal proyek.mulai sampai proyek.selesai, keduanya inklusif (proyek 24-29 Des menandai 6 tanggal).
//     Batas persiapan, masa sewa Rental, dan pengembalian barang BUKAN jadwal kegiatan proyek.
//   - Status yang tampil: Dijadwalkan, Berlangsung, Selesai (histori). Draf (jadwal belum pasti) dan Dibatalkan tidak.
//   - Hak akses sama dengan proyek_terlihat(): pemegang 'proyek.semua' (Admin, Petugas Inventaris) melihat semua proyek;
//     User/Kru hanya proyek yang ia ikuti sebagai PIC (proyek.pic_id) atau kru (anggota_proyek). Filter dijalankan di SQL,
//     memakai id akun dari sesi (wajib_login), sebelum HTML dibuat; parameter request hanya bulan dan tanggal.
//   - Satu query per bulan: proyek yang rentangnya beririsan dengan bulan yang ditampilkan (bukan per tanggal, tanpa N+1).
// ---------------------------------------------------------------------------------------------

const STATUS_KALENDER = ['Dijadwalkan', 'Berlangsung', 'Selesai'];
const HARI_KALENDER = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];

// 'YYYY-MM' yang sah (tahun 2000-2100), selain itu bulan berjalan (zona Asia/Jakarta, lewat HARI_INI).
function bulan_kalender(string $bulan): string
{
    if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $bulan, $m) && (int) $m[1] >= 2000 && (int) $m[1] <= 2100) {
        return $bulan;
    }
    return substr(HARI_INI, 0, 7);
}

// Proyek yang boleh dilihat pengguna dan rentang tanggalnya beririsan dengan [$awal, $akhir] (YYYY-MM-DD, inklusif).
// mulai/selesai bertipe TIMESTAMP: tanggal(mulai) <= akhir  <=>  mulai < akhir + 1 hari; tanggal(selesai) >= awal  <=>  selesai >= awal.
function proyek_kalender(array $pengguna, string $awal, string $akhir): array
{
    $param = ['awal' => $awal, 'akhir' => $akhir];
    $saring = '';
    if (!boleh('proyek.semua')) {
        $saring = ' AND (pic_id = :pengguna OR EXISTS (SELECT 1 FROM anggota_proyek a WHERE a.proyek_id = proyek.id AND a.pengguna_id = :pengguna_a))';
        $param += ['pengguna' => (int) $pengguna['id'], 'pengguna_a' => (int) $pengguna['id']];
    }
    $hasil = [];
    foreach (sql_semua('SELECT ' . KOLOM_PROYEK . " FROM proyek
                        WHERE status IN ('Dijadwalkan', 'Berlangsung', 'Selesai')
                          AND mulai < CAST(:akhir AS date) + 1 AND selesai >= CAST(:awal AS date)" . $saring . '
                        ORDER BY mulai, kode', $param) as $baris) {
        $baris = proyek_dari_baris($baris);
        $hasil[$baris['id']] = $baris;
    }
    return $hasil;
}

// Data satu bulan kalender untuk pengguna yang login. $bulan_minta/$tanggal_minta dari query string (divalidasi di sini).
// Tanggal terpilih: tanggal yang diminta bila sah dan ada di bulan itu; selain itu hari ini (bila bulan berjalan) atau tanggal 1.
function data_kalender(array $pengguna, string $bulan_minta = '', string $tanggal_minta = ''): array
{
    $bulan = bulan_kalender($bulan_minta);
    $awal = new DateTimeImmutable($bulan . '-01', new DateTimeZone('Asia/Jakarta'));
    $akhir = $awal->modify('last day of this month');
    $jumlah_hari = (int) $awal->format('t');
    $t = DateTimeImmutable::createFromFormat('!Y-m-d', $tanggal_minta);
    if ($t && $t->format('Y-m-d') === $tanggal_minta && substr($tanggal_minta, 0, 7) === $bulan) {
        $pilih = $tanggal_minta;
    } else {
        $pilih = substr(HARI_INI, 0, 7) === $bulan ? HARI_INI : $bulan . '-01';
    }
    $proyek = proyek_kalender($pengguna, $awal->format('Y-m-d'), $akhir->format('Y-m-d'));

    // Tanggal -> id proyek. Rentang dipotong ke bulan ini; proyek lintas bulan/tahun muncul di setiap bulan yang dilaluinya.
    $per_tanggal = [];
    for ($h = 1; $h <= $jumlah_hari; $h++) {
        $per_tanggal[$bulan . '-' . str_pad((string) $h, 2, '0', STR_PAD_LEFT)] = [];
    }
    foreach ($proyek as $p) {
        $dari = max(substr($p['mulai'], 0, 10), $awal->format('Y-m-d'));
        $sampai = min(substr($p['selesai'], 0, 10), $akhir->format('Y-m-d'));
        for ($d = new DateTimeImmutable($dari); $d->format('Y-m-d') <= $sampai; $d = $d->modify('+1 day')) {
            $per_tanggal[$d->format('Y-m-d')][] = $p['id'];
        }
    }
    $sebelum = $awal->modify('-1 month');
    $sesudah = $awal->modify('+1 month');
    return [
        'bulan' => $bulan,
        'judul' => nama_bulan((int) $awal->format('n')) . ' ' . $awal->format('Y'),
        'sebelum' => $sebelum->format('Y-m'),
        'sebelum_judul' => nama_bulan((int) $sebelum->format('n')) . ' ' . $sebelum->format('Y'),
        'sesudah' => $sesudah->format('Y-m'),
        'sesudah_judul' => nama_bulan((int) $sesudah->format('n')) . ' ' . $sesudah->format('Y'),
        'bulan_ini' => substr(HARI_INI, 0, 7),
        'hari_ini' => HARI_INI,
        'kosong_awal' => (int) $awal->format('w'),
        'jumlah_hari' => $jumlah_hari,
        'pilih' => $pilih,
        'proyek' => $proyek,
        'per_tanggal' => $per_tanggal,
    ];
}

// "Kamis, 24 Desember 2026" untuk judul daftar dan label tombol tanggal.
function judul_tanggal_kalender(string $tanggal): string
{
    return tgl($tanggal, 'panjang');
}

// Jadwal ringkas proyek: "24 Des 2026 · 08.00 – 29 Des 2026 · 17.00", atau "24 Des 2026 · 08.00–17.00" bila satu hari.
function jadwal_kalender(array $proyek): string
{
    if (substr($proyek['mulai'], 0, 10) === substr($proyek['selesai'], 0, 10)) {
        return tgl($proyek['mulai'], 'lengkap') . '–' . tgl($proyek['selesai'], 'jam');
    }
    return tgl($proyek['mulai'], 'lengkap') . ' – ' . tgl($proyek['selesai'], 'lengkap');
}

function teks_jumlah_kalender(int $jumlah): string
{
    return $jumlah ? $jumlah . ' proyek' : 'Tidak ada proyek';
}
