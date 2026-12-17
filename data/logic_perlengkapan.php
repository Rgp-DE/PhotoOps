<?php
defined('ROOT') || exit;

// Inventaris Studio (kategori dan unit) dibaca dan ditulis di PostgreSQL: tabel kategori_perlengkapan dan perlengkapan.
// Modul lain (alokasi, persiapan, serah terima, insiden) membaca unit lewat semua_perlengkapan() / cari_perlengkapan(),
// sehingga hanya ada satu sumber data inventaris.

// Semua kategori, ber-key id. Dibaca sekali per request lalu disimpan sementara.
function semua_kategori(): array
{
    static $daftar = null;
    if ($daftar === null) {
        $daftar = [];
        foreach (sql_semua('SELECT id, nama, kode_awalan, deskripsi, nomor_terakhir FROM kategori_perlengkapan ORDER BY id') as $baris) {
            $baris['id'] = (int) $baris['id'];
            $baris['nomor_terakhir'] = (int) $baris['nomor_terakhir'];
            $daftar[$baris['id']] = $baris;
        }
    }
    return $daftar;
}

function cari_kategori($id): ?array
{
    return semua_kategori()[(int) $id] ?? null;
}

// Semua unit Studio, ber-key id. $muat_ulang = true dipakai sesudah unit diubah agar request ini membaca data terbaru.
function semua_perlengkapan(bool $muat_ulang = false): array
{
    static $daftar = null;
    if ($daftar === null || $muat_ulang) {
        $daftar = [];
        versi_data_unit(true);
        foreach (sql_semua('SELECT id, kode_unit, nama, merek, kategori_id, kondisi, status_aktif, catatan FROM perlengkapan ORDER BY id') as $baris) {
            $baris['id'] = (int) $baris['id'];
            $baris['kategori_id'] = (int) $baris['kategori_id'];
            $daftar[$baris['id']] = $baris;
        }
    }
    return $daftar;
}

function cari_perlengkapan($id): ?array
{
    return $id ? (semua_perlengkapan()[(int) $id] ?? null) : null;
}

// Penanda bahwa kondisi/status unit berubah pada request ini. Bootstrap memakainya untuk menjalankan
// sinkron_konfirmasi_persiapan() sesudah POST (konfirmasi persiapan yang syaratnya tidak lagi terpenuhi dicabut).
// inventaris_berubah(true) = tandai, inventaris_berubah(false) = hapus tanda (dipakai bila perubahan dibatalkan).
function inventaris_berubah(?bool $atur = null): bool
{
    static $berubah = false;
    if ($atur !== null) {
        $berubah = $atur;
    }
    return $berubah;
}

// Transaksi PostgreSQL untuk proses yang mengubah kondisi unit (insiden, pengembalian, penanganan insiden).
// Bila gagal, semua perubahan di-ROLLBACK dan tanda inventaris_berubah() dihapus agar sinkron persiapan tidak berjalan
// dari data yang dibatalkan.
function transaksi_inventaris(callable $kerja)
{
    try {
        return sql_transaksi($kerja);
    } catch (Throwable $e) {
        semua_perlengkapan(true);
        inventaris_berubah(false);
        throw $e;
    }
}

// Tambah unit baru. Nomor kode diambil dari kategori_perlengkapan.nomor_terakhir di dalam satu transaksi:
// UPDATE mengunci baris kategori sampai COMMIT, jadi dua petugas yang menambah unit bersamaan mendapat nomor berbeda.
// Nomor tidak pernah turun, sehingga kode unit lama tidak dipakai ulang. Hasil: kode unit baru, atau null bila kategori tidak ada.
function tambah_unit(int $kategori_id, array $isi): ?string
{
    $kode = sql_transaksi(function () use ($kategori_id, $isi) {
        $nomor = sql_satu('UPDATE kategori_perlengkapan SET nomor_terakhir = nomor_terakhir + 1
                           WHERE id = :id
                           RETURNING kode_awalan, nomor_terakhir', ['id' => $kategori_id]);
        if (!$nomor) {
            return null;
        }
        $kode = $nomor['kode_awalan'] . '-' . str_pad((string) $nomor['nomor_terakhir'], 3, '0', STR_PAD_LEFT);
        sql_jalankan('INSERT INTO perlengkapan (kode_unit, nama, merek, kategori_id, kondisi, status_aktif, catatan)
                      VALUES (:kode_unit, :nama, :merek, :kategori_id, :kondisi, :status_aktif, :catatan)',
            ['kode_unit' => $kode, 'kategori_id' => $kategori_id] + $isi);
        catat_riwayat_perlengkapan($kode . ' · ' . $isi['nama'], 'Unit baru ditambahkan ke inventaris');
        return $kode;
    });
    semua_perlengkapan(true);
    return $kode;
}

// Ubah data unit. Kategori dan kode unit tidak ikut diubah (aturan aplikasi).
// SELECT ... FOR UPDATE membaca kondisi/status terbaru sebagai nilai "lama" di riwayat. Hasil: false bila unit tidak ada.
// Kode insiden yang masih terbuka (Dilaporkan/Ditangani) untuk unit ini. Dipanggil di dalam transaksi SESUDAH baris unit
// dikunci: semua jalur yang menambah atau menutup insiden (lapor_insiden, ubah_status_insiden) mengunci baris unit lebih dulu,
// sehingga hasilnya tidak bisa berubah sampai COMMIT.
function insiden_terbuka_unit(int $unit_id): array
{
    return array_column(sql_semua("SELECT kode FROM laporan_insiden WHERE perlengkapan_id = :u AND status <> 'Selesai' ORDER BY id",
        ['u' => $unit_id]), 'kode');
}

// Hasil: ['status' => ok | tidak_ada | insiden_terbuka | hilang, 'insiden' => kode insiden terbuka].
// Kondisi tidak boleh diubah MENJADI Baik selama unit masih punya insiden terbuka (selesaikan insidennya dengan kondisi akhir
// Baik). Perubahan data lain, atau kondisi yang memang sudah Baik, tetap boleh.
// FIX-06: kondisi Hilang tidak bisa dipasang atau dilepas lewat form unit (status 'hilang'); Hilang hanya dicatat lewat
// catat_kehilangan() dan dilepas lewat pulihkan_kehilangan(). Data lain unit Hilang (nama, catatan, status aktif) tetap bisa diubah.
function ubah_unit(int $id, array $isi): array
{
    $hasil = sql_transaksi(function () use ($id, $isi) {
        $lama = sql_satu('SELECT kode_unit, kondisi, status_aktif FROM perlengkapan WHERE id = :id FOR UPDATE', ['id' => $id]);
        if (!$lama) {
            return ['status' => 'tidak_ada'];
        }
        if (($lama['kondisi'] === 'Hilang') !== ($isi['kondisi'] === 'Hilang')) {
            return ['status' => 'hilang', 'kondisi_lama' => $lama['kondisi']];
        }
        if ($isi['kondisi'] === 'Baik' && $lama['kondisi'] !== 'Baik') {
            $terbuka = insiden_terbuka_unit($id);
            if ($terbuka) {
                return ['status' => 'insiden_terbuka', 'insiden' => $terbuka];
            }
        }
        sql_jalankan('UPDATE perlengkapan
                      SET nama = :nama, merek = :merek, kondisi = :kondisi, status_aktif = :status_aktif, catatan = :catatan
                      WHERE id = :id', $isi + ['id' => $id]);
        $label = $lama['kode_unit'] . ' · ' . $isi['nama'];
        if ($lama['kondisi'] !== $isi['kondisi']) {
            catat_riwayat_perlengkapan($label, 'Kondisi unit diubah', $lama['kondisi'], $isi['kondisi']);
        } elseif ($lama['status_aktif'] !== $isi['status_aktif']) {
            catat_riwayat_perlengkapan($label, 'Status unit diubah', $lama['status_aktif'], $isi['status_aktif']);
        } else {
            catat_riwayat_perlengkapan($label, 'Data unit diperbarui');
        }
        return ['status' => 'ok'];
    });
    if ($hasil['status'] === 'ok') {
        semua_perlengkapan(true);
        inventaris_berubah(true);
    }
    return $hasil;
}

// Ubah kondisi unit dari alur Insiden/Pengembalian (dipanggil di dalam transaksi pemanggil). Riwayatnya dicatat pemanggil
// sebagai aksi 'Insiden', jadi di sini tidak dicatat lagi agar tidak tampil ganda.
// Dipanggil di dalam transaksi insiden SESUDAH baris unit dikunci. Pengaman terakhir: kondisi tidak pernah menjadi Baik selama
// masih ada insiden terbuka untuk unit itu (pengecualian membatalkan seluruh transaksi pemanggil).
// FIX-06: unit Hilang hanya boleh berubah kondisi lewat pemulihan barang ditemukan ($pemulihan = true, pulihkan_kehilangan()).
function ubah_kondisi_unit(int $id, string $kondisi, bool $pemulihan = false): void
{
    if ($kondisi === 'Baik' && insiden_terbuka_unit($id)) {
        throw new LogicException('Kondisi unit #' . $id . ' tidak boleh menjadi Baik selama masih ada insiden terbuka.');
    }
    $kini = sql_satu('SELECT kondisi FROM perlengkapan WHERE id = :id', ['id' => $id]);
    if (!$pemulihan && ($kini['kondisi'] ?? '') === 'Hilang' && $kondisi !== 'Hilang') {
        throw new LogicException('Kondisi unit #' . $id . ' Hilang hanya bisa diubah lewat pemulihan barang ditemukan.');
    }
    sql_jalankan('UPDATE perlengkapan SET kondisi = :kondisi WHERE id = :id', ['kondisi' => $kondisi, 'id' => $id]);
    semua_perlengkapan(true);
    inventaris_berubah(true);
}

function opsi_kategori(): array
{
    $hasil = [];
    foreach (semua_kategori() as $kategori) {
        $hasil[$kategori['id']] = $kategori['nama'];
    }
    return $hasil;
}

function nama_kategori($id): string
{
    return cari_kategori($id)['nama'] ?? '—';
}

function label_unit(?array $unit): string
{
    return $unit ? $unit['kode_unit'] . ' · ' . $unit['nama'] : 'Unit tidak ditemukan';
}

// Kondisi hasil pemeriksaan fisik (pengembalian, rental, penutupan insiden, form unit). Barang hilang tidak diperiksa,
// jadi Hilang bukan bagian daftar ini.
function daftar_kondisi(): array
{
    return ['Baik', 'Maintenance', 'Rusak'];
}

// Semua kondisi unit Studio (perlengkapan.kondisi), untuk tampilan dan saringan. Hilang hanya dicatat lewat catat_kehilangan().
function daftar_kondisi_unit(): array
{
    return ['Baik', 'Maintenance', 'Rusak', 'Hilang'];
}

function indeks_serah(): array
{
    static $cache = null;
    static $tanda = '';
    $tanda_baru = count(semua_transaksi()) . ':' . count(semua_detail_transaksi()) . ':' . versi_data_unit() . ':' . count(semua_insiden());
    if ($cache !== null && $tanda === $tanda_baru) {
        return $cache;
    }
    // Sprint 3C: satu detail Keluar per alokasi; pengembalian boleh beberapa baris (sebagian / per kondisi).
    // Baris lama tanpa field jumlah dihitung 1 unit. 'kembali' hanya diisi bila seluruh jumlah keluar sudah kembali.
    // FIX-06 (sama dengan v_saldo_alokasi): 'sisa' tetap saldo FISIK (keluar - kembali fisik). 'hilang' = laporan kehilangan
    // yang masih ditangani, 'hilang_selesai' = laporan yang diselesaikan tanpa barang ditemukan DAN barangnya masih belum kembali
    // fisik (nilai operasional; bila barang kemudian ditemukan dan diterima kembali menjadi null), 'kewajiban' = sisa fisik
    // dikurangi kehilangan yang diselesaikan itu (minimal 0). Riwayat semua laporan kehilangan tetap di 'laporan_hilang'.
    $cache = [];
    $transaksi = semua_transaksi();
    foreach (semua_detail_transaksi() as $detail) {
        $trx = $transaksi[$detail['transaksi_id']] ?? null;
        if (!$trx) {
            continue;
        }
        $aid = $detail['alokasi_id'];
        $jumlah = max(1, (int) ($detail['jumlah'] ?? 1));
        if ($trx['jenis'] === 'Keluar') {
            $cache[$aid]['keluar'] = $trx['waktu'];
            $cache[$aid]['trx_keluar'] = $trx['id'];
            $cache[$aid]['jumlah_keluar'] = $jumlah;
            continue;
        }
        $kondisi = (string) $detail['kondisi'];
        $cache[$aid]['jumlah_kembali'] = ($cache[$aid]['jumlah_kembali'] ?? 0) + $jumlah;
        $cache[$aid]['kondisi_rincian'][$kondisi] = ($cache[$aid]['kondisi_rincian'][$kondisi] ?? 0) + $jumlah;
        if (!isset($cache[$aid]['kembali_terakhir']) || $trx['waktu'] >= $cache[$aid]['kembali_terakhir']) {
            $cache[$aid]['kembali_terakhir'] = $trx['waktu'];
            $cache[$aid]['trx_kembali_terakhir'] = $trx['id'];
        }
        if (!in_array($trx['id'], $cache[$aid]['trx_kembali_daftar'] ?? [], true)) {
            $cache[$aid]['trx_kembali_daftar'][] = $trx['id'];
        }
    }
    $kehilangan = indeks_kehilangan()['alokasi'];
    foreach ($cache as $aid => $s) {
        $keluar = $s['jumlah_keluar'] ?? 0;
        $kembali = $s['jumlah_kembali'] ?? 0;
        $cache[$aid]['jumlah_kembali'] = $kembali;
        $cache[$aid]['sisa'] = max(0, $keluar - $kembali);
        $cache[$aid]['hilang'] = null;
        $cache[$aid]['hilang_selesai'] = null;
        foreach ($kehilangan[$aid] ?? [] as $ins) {
            if ($ins['status'] !== 'Selesai') {
                $cache[$aid]['hilang'] = $ins;
            } elseif ($ins['hasil'] === 'Tidak Ditemukan' && $cache[$aid]['sisa'] > 0) {
                $cache[$aid]['hilang_selesai'] = $ins;
            }
        }
        $cache[$aid]['laporan_hilang'] = $kehilangan[$aid] ?? [];
        $cache[$aid]['kewajiban'] = max(0, $cache[$aid]['sisa'] - ($cache[$aid]['hilang_selesai'] ? 1 : 0));
        $rincian = $s['kondisi_rincian'] ?? [];
        $cache[$aid]['kondisi_ringkas'] = !empty($rincian['Rusak']) ? 'Rusak' : (!empty($rincian['Maintenance']) ? 'Maintenance' : ($kembali ? 'Baik' : ''));
        if (isset($s['keluar'])) {
            $cache[$aid]['status_kembali'] = $kembali === 0 ? 'Belum Kembali' : ($kembali < $keluar ? 'Kembali Sebagian' : 'Sudah Kembali');
            if ($kembali > 0 && $kembali >= $keluar) {
                $cache[$aid]['kembali'] = $s['kembali_terakhir'];
                $cache[$aid]['trx_kembali'] = $s['trx_kembali_terakhir'];
                $cache[$aid]['kondisi_kembali'] = $cache[$aid]['kondisi_ringkas'];
            }
        }
    }
    $tanda = $tanda_baru;
    return $cache;
}

function serah_alokasi(int $alokasi_id): array
{
    return indeks_serah()[$alokasi_id] ?? [];
}

// Barang masih menjadi tanggungan proyek: sudah keluar dan kewajibannya belum selesai (belum kembali fisik, dan bukan
// kehilangan yang sudah diselesaikan Super Admin). Kehilangan yang masih ditangani tetap terhitung.
function sedang_keluar(array $alokasi): bool
{
    $serah = serah_alokasi($alokasi['id']);
    return isset($serah['keluar']) && ($serah['kewajiban'] ?? 0) > 0;
}

function sudah_kembali(array $alokasi): bool
{
    return isset(serah_alokasi($alokasi['id'])['kembali']);
}

// ---------------------------------------------------------------------------------------------
// FIX-05 Status pemakaian & reservasi eksklusif unit Studio. Dihitung dinamis dari alokasi_barang + serah terima
// (tidak ada kolom status di database), dengan satu sumber logika untuk inventaris, dropdown alokasi, proyek, dan dashboard:
//   Dipinjam       = alokasi unit ini sudah keluar (transaksi Keluar) dan belum kembali seluruhnya. Tidak bergantung
//                    status/tanggal proyek: hanya pengembalian fisik yang mengakhirinya.
//   Dialokasikan   = reservasi aktif: alokasi selain Dibatalkan yang belum pernah keluar, milik proyek yang masih aktif
//                    (Draf/Dijadwalkan/Berlangsung). Berlaku sejak alokasi disimpan (Direncanakan maupun Dikonfirmasi),
//                    tidak berakhir karena tanggal proyek lewat.
//   Tidak Tersedia = tidak dipinjam/dialokasikan, tetapi Nonaktif atau kondisi bukan Baik. FIX-06: unit berkondisi Hilang
//                    SELALU Tidak Tersedia (prioritas tertinggi), juga bila masih tercatat keluar atau punya reservasi lama;
//                    konteks proyek dan laporan kehilangannya tampil di keterangan_status_unit().
//   Tersedia       = selain itu.
// Reservasi lepas bila alokasinya dibatalkan/dihapus, proyeknya Selesai/Dibatalkan, atau barangnya sudah keluar lalu
// kembali penuh. Pemeriksaan yang mengikat (di dalam transaksi, setelah baris unit dikunci) ada di ikatan_unit_db().
// ---------------------------------------------------------------------------------------------

// Versi data per request: dinaikkan setiap kali unit, proyek, atau alokasi dibaca ulang dari database,
// agar indeks_status_unit() tidak memakai hasil lama sesudah ada perubahan di request yang sama.
function versi_data_unit(bool $naik = false): int
{
    static $versi = 0;
    if ($naik) {
        $versi++;
    }
    return $versi;
}

// Indeks status semua unit: [unit_id => ['status' => ..., 'pinjam' => [alokasi], 'reservasi' => [alokasi]]].
// Satu kali lintasan atas data yang sudah dimuat per request (semua_alokasi, semua_proyek, indeks_serah): tanpa query per unit.
// 'reservasi' bisa berisi lebih dari satu alokasi untuk data lama (sebelum kebijakan eksklusif); semuanya ditampilkan.
function indeks_status_unit(): array
{
    static $cache = null;
    static $tanda = '';
    $tanda_baru = versi_data_unit() . ':' . count(semua_transaksi()) . ':' . count(semua_detail_transaksi());
    if ($cache !== null && $tanda === $tanda_baru) {
        return $cache;
    }
    $ikat = [];
    foreach (semua_alokasi() as $a) {
        if ($a['sumber'] !== 'Studio' || !$a['perlengkapan_id']) {
            continue;
        }
        $serah = serah_alokasi($a['id']);
        if (isset($serah['keluar'])) {
            // FIX-06: kehilangan yang sudah diselesaikan tidak lagi dihitung sebagai peminjaman (sedang_keluar()).
            if (sedang_keluar($a)) {
                $ikat[$a['perlengkapan_id']]['pinjam'][] = $a;
            }
            continue;
        }
        $proyek = cari_proyek($a['proyek_id']);
        if ($a['status'] !== 'Dibatalkan' && $proyek && proyek_aktif($proyek)) {
            $ikat[$a['perlengkapan_id']]['reservasi'][] = $a;
        }
    }
    $cache = [];
    foreach (semua_perlengkapan() as $id => $unit) {
        $pinjam = $ikat[$id]['pinjam'] ?? [];
        $reservasi = $ikat[$id]['reservasi'] ?? [];
        usort($reservasi, fn ($a, $b) => [$a['tgl_mulai'], $a['id']] <=> [$b['tgl_mulai'], $b['id']]);
        $layak = $unit['status_aktif'] === 'Aktif' && $unit['kondisi'] === 'Baik';
        $cache[$id] = [
            'status' => $unit['kondisi'] === 'Hilang' ? 'Tidak Tersedia' : ($pinjam ? 'Dipinjam' : ($reservasi ? 'Dialokasikan' : ($layak ? 'Tersedia' : 'Tidak Tersedia'))),
            'pinjam' => $pinjam,
            'reservasi' => $reservasi,
        ];
    }
    $tanda = $tanda_baru;
    return $cache;
}

function info_status_unit(int $unit_id): array
{
    return indeks_status_unit()[$unit_id] ?? ['status' => 'Tidak Tersedia', 'pinjam' => [], 'reservasi' => []];
}

function status_pemakaian(array $unit): string
{
    return info_status_unit((int) $unit['id'])['status'];
}

// Alokasi yang membuat unit ini masih di luar studio (barang keluar, belum kembali penuh), atau null.
function alokasi_keluar_unit(int $unit_id): ?array
{
    return info_status_unit($unit_id)['pinjam'][0] ?? null;
}

// Keterangan proyek untuk status pemakaian (nama acara dari relasi proyek, bukan kode). Data lama bisa memiliki lebih dari
// satu reservasi atau reservasi di samping peminjaman; semuanya disebut agar konflik terlihat, tidak dipilih salah satu.
// Hasil: ['utama' => keterangan|null, 'lain' => [keterangan...], 'konflik' => bool]. Satu keterangan = ['awal' => teks,
// 'proyek_id' => id proyek dari alokasi sumber status (null = tanpa nama proyek), 'akhir' => teks]; halaman menyisipkan nama
// proyeknya di antara kedua teks lewat nama_proyek_tertaut().
// FIX-06: unit Hilang memakai laporan kehilangan terakhirnya sebagai konteks utama ('hilang' => laporan): nama proyek tempat
// barang hilang dan status penanganannya. Reservasi lain yang masih tercatat ditampilkan sebagai peringatan (unit tidak bisa
// dipakai; alokasinya perlu dibatalkan atau diganti), bukan sebagai konflik data lama.
function keterangan_status_unit(int $unit_id): array
{
    $info = info_status_unit($unit_id);
    $teks = fn (string $isi) => ['awal' => $isi, 'proyek_id' => null, 'akhir' => ''];
    $di_proyek = fn (string $awal, array $a, string $akhir = '') => ['awal' => $awal, 'proyek_id' => (int) $a['proyek_id'], 'akhir' => $akhir];
    $unit = cari_perlengkapan($unit_id);
    if ($unit && $unit['kondisi'] === 'Hilang') {
        $ins = insiden_hilang_unit($unit_id);
        $p = $ins && $ins['proyek_id'] ? cari_proyek($ins['proyek_id']) : null;
        $hasil = ['utama' => null, 'lain' => [], 'konflik' => false, 'hilang' => $ins];
        if ($ins) {
            $hasil['utama'] = $teks('Hilang saat ' . ($p['nama'] ?? 'proyek tidak ditemukan') . ' · ' . teks_status_kehilangan($ins)
                . ($ins['status'] !== 'Selesai' ? ' · masih menjadi tanggungan proyek' : ''));
        }
        foreach ($info['reservasi'] as $a) {
            $hasil['lain'][] = $teks('Masih dialokasikan untuk ' . (cari_proyek($a['proyek_id'])['nama'] ?? 'proyek tidak ditemukan') . ' · ' . rentang_tgl($a['tgl_mulai'], $a['tgl_selesai']) . ' — unit hilang, ganti atau batalkan alokasinya');
        }
        return $hasil;
    }
    $hasil = ['utama' => null, 'lain' => [], 'konflik' => count($info['pinjam']) + count($info['reservasi']) > 1, 'hilang' => null];
    if ($info['pinjam']) {
        $p = $info['pinjam'][0];
        $hasil['utama'] = $di_proyek('Masih di ', $p, ' · jadwal selesai ' . tgl($p['tgl_selesai'], 'singkat'));
        foreach (array_slice($info['pinjam'], 1) as $a) {
            $hasil['lain'][] = $di_proyek('Juga tercatat keluar di ', $a);
        }
    } elseif ($info['reservasi']) {
        $r = array_shift($info['reservasi']);
        $hasil['utama'] = $di_proyek('Untuk ', $r, ' · ' . rentang_tgl($r['tgl_mulai'], $r['tgl_selesai']));
    }
    foreach ($info['reservasi'] as $a) {
        $hasil['lain'][] = $di_proyek('Juga dialokasikan untuk ', $a, ' · ' . rentang_tgl($a['tgl_mulai'], $a['tgl_selesai']));
    }
    return $hasil;
}

function tumpang_tindih(string $a_mulai, string $a_selesai, string $b_mulai, string $b_selesai): bool
{
    return $a_mulai <= $b_selesai && $b_mulai <= $a_selesai;
}

function rentang_alokasi(array $proyek): array
{
    $mulai = min(substr($proyek['deadline_persiapan'], 0, 10), substr($proyek['mulai'], 0, 10));
    return [$mulai, substr($proyek['selesai'], 0, 10)];
}

// Kelayakan unit untuk alokasi baru di proyek ini (FIX-05). Hasil: ['blokir' => alasan, atau '' bila boleh].
// Aturannya sama dengan pemeriksaan di dalam transaksi tambah_alokasi() (kondisi/status unit, ikatan_unit_db(), lalu
// bentrok_unit_db()), sehingga dropdown hanya menawarkan unit yang memang akan diterima server:
//   1. Unit Aktif dan kondisi Baik.
//   2. Unit belum dipakai di proyek ini (termasuk alokasi yang barangnya sudah kembali).
//   3. Unit tidak sedang dipinjam (barang keluar belum kembali penuh), di proyek mana pun.
//   4. Unit tidak terikat reservasi aktif proyek lain, berapa pun jaraknya dari jadwal proyek ini (reservasi eksklusif).
//   5. Pengaman lama: jadwal tidak bertabrakan dengan alokasi proyek aktif lain (termasuk yang barangnya sudah kembali).
function cek_unit_untuk_proyek(array $unit, array $proyek): array
{
    if ($unit['status_aktif'] !== 'Aktif') {
        return ['blokir' => 'Unit nonaktif'];
    }
    if ($unit['kondisi'] !== 'Baik') {
        return ['blokir' => 'Kondisi ' . $unit['kondisi']];
    }
    $pid = (int) $proyek['id'];
    $jadwal = jadwal_unit($unit['id']);
    foreach ($jadwal as $alokasi) {
        if ($alokasi['proyek_id'] === $pid) {
            return ['blokir' => 'Sudah dipakai di proyek ini'];
        }
    }
    $info = info_status_unit((int) $unit['id']);
    $nama = fn (array $a) => cari_proyek($a['proyek_id'])['nama'] ?? 'proyek lain';
    foreach ($info['pinjam'] as $a) {
        if ($a['proyek_id'] !== $pid) {
            return ['blokir' => 'Sedang dipinjam di ' . $nama($a)];
        }
    }
    foreach ($info['reservasi'] as $a) {
        if ($a['proyek_id'] !== $pid) {
            return ['blokir' => 'Sudah dialokasikan untuk ' . $nama($a)];
        }
    }
    [$mulai, $selesai] = rentang_alokasi($proyek);
    foreach ($jadwal as $alokasi) {
        if (tumpang_tindih($mulai, $selesai, $alokasi['tgl_mulai'], $alokasi['tgl_selesai'])) {
            $lain = cari_proyek($alokasi['proyek_id']);
            return ['blokir' => 'Bentrok dengan ' . ($lain['kode'] ?? '?') . ' (' . rentang_tgl($alokasi['tgl_mulai'], $alokasi['tgl_selesai']) . ')'];
        }
    }
    return ['blokir' => ''];
}

// Unit kandidat untuk dropdown alokasi kebutuhan: hanya unit kategori kebutuhan yang lolos cek_unit_untuk_proyek().
// Unit dengan model sama dengan acuan kebutuhan diletakkan di atas; model lain dalam kategori yang sama tetap ditawarkan.
function kandidat_unit_alokasi(array $kebutuhan, array $proyek): array
{
    $hasil = array_values(array_filter(semua_perlengkapan(), fn ($u) => (int) $u['kategori_id'] === (int) $kebutuhan['kategori_id']
        && cek_unit_untuk_proyek($u, $proyek)['blokir'] === ''));
    usort($hasil, fn ($a, $b) => [$kebutuhan['acuan'] !== '' && $a['nama'] === $kebutuhan['acuan'] ? 0 : 1, $a['kode_unit']]
        <=> [$kebutuhan['acuan'] !== '' && $b['nama'] === $kebutuhan['acuan'] ? 0 : 1, $b['kode_unit']]);
    return $hasil;
}

// Reservasi unit Studio (alokasi selain Dibatalkan milik proyek yang masih aktif), urut tanggal mulai. Sama dengan
// bentrok_unit_db(): reservasi proyek Selesai/Dibatalkan tidak memblokir jadwal.
function jadwal_unit(int $unit_id): array
{
    $hasil = array_values(array_filter(semua_alokasi(), fn ($a) => $a['sumber'] === 'Studio' && $a['perlengkapan_id'] === $unit_id && $a['status'] !== 'Dibatalkan'
        && proyek_aktif(cari_proyek($a['proyek_id']) ?? ['status' => 'Dibatalkan'])));
    usort($hasil, fn ($a, $b) => strcmp($a['tgl_mulai'], $b['tgl_mulai']));
    return $hasil;
}

// Stok per nama model: unit Studio aktif (PostgreSQL) dan yang tersedia SAAT INI menurut status_pemakaian() (FIX-05:
// kondisi Baik, tidak dipinjam, dan tidak terikat reservasi aktif). Kelayakan per proyek diperiksa saat alokasi (cek_unit_untuk_proyek).
function stok_model(): array
{
    $hasil = [];
    foreach (semua_perlengkapan() as $unit) {
        if ($unit['status_aktif'] !== 'Aktif') {
            continue;
        }
        $nama = $unit['nama'];
        $hasil[$nama] = $hasil[$nama] ?? ['kategori_id' => $unit['kategori_id'], 'total' => 0, 'tersedia' => 0];
        $hasil[$nama]['total']++;
        if (status_pemakaian($unit) === 'Tersedia') {
            $hasil[$nama]['tersedia']++;
        }
    }
    ksort($hasil);
    return $hasil;
}

// Nama model per kategori dari unit Studio aktif (PostgreSQL, dibaca lewat semua_perlengkapan()): [kategori_id => [model, ...]].
// Satu nama model hanya muncul sekali per kategori (DISTINCT, bukan kode unit) dan tidak dibatasi ketersediaan hari ini.
// Dipakai dropdown Model perlengkapan di form kebutuhan dan validasinya (validasi_kebutuhan).
function model_per_kategori(): array
{
    $hasil = [];
    foreach (semua_perlengkapan() as $unit) {
        if ($unit['status_aktif'] === 'Aktif') {
            $hasil[$unit['kategori_id']][$unit['nama']] = true;
        }
    }
    foreach ($hasil as $kategori_id => $model) {
        $model = array_map('strval', array_keys($model));
        sort($model, SORT_NATURAL | SORT_FLAG_CASE);
        $hasil[$kategori_id] = $model;
    }
    ksort($hasil);
    return $hasil;
}

function ringkasan_pemakaian(): array
{
    $hasil = ['Tersedia' => 0, 'Dialokasikan' => 0, 'Dipinjam' => 0, 'Tidak Tersedia' => 0];
    foreach (semua_perlengkapan() as $unit) {
        $hasil[status_pemakaian($unit)]++;
    }
    return $hasil;
}

// Pesan bila kondisi Hilang dipasang/dilepas lewat form unit (ditolak validasi_unit() dan ubah_unit()).
function pesan_kondisi_hilang(bool $sudah_hilang): string
{
    return $sudah_hilang
        ? 'Unit ini tercatat hilang. Kondisinya hanya berubah lewat "Barang ditemukan" di laporan kehilangannya (tab Insiden), setelah barang diterima dan diperiksa.'
        : 'Kondisi Hilang hanya dicatat lewat "Catat kehilangan" di Serah Terima untuk unit yang sedang keluar ke proyek.';
}

// $lama = unit tersimpan (null untuk unit baru). Kondisi Hilang hanya boleh tetap Hilang (unit yang memang hilang).
function validasi_unit(array $data, ?array $lama = null): array
{
    // Batas panjang mengikuti kolom di database/001_schema.sql (nama 60, merek 30, catatan 120).
    $galat = [];
    if (!preg_match('/^\d+$/', (string) $data['kategori_id']) || !cari_kategori($data['kategori_id'])) {
        $galat['kategori_id'] = 'Pilih kategori.';
    }
    if (mb_strlen($data['nama']) < 2) {
        $galat['nama'] = 'Nama model wajib diisi.';
    } elseif (mb_strlen($data['nama']) > 60) {
        $galat['nama'] = 'Nama model maksimal 60 karakter.';
    }
    if ($data['merek'] === '') {
        $galat['merek'] = 'Merek wajib diisi.';
    } elseif (mb_strlen($data['merek']) > 30) {
        $galat['merek'] = 'Merek maksimal 30 karakter.';
    }
    $sudah_hilang = ($lama['kondisi'] ?? '') === 'Hilang';
    if (!in_array($data['kondisi'], daftar_kondisi_unit(), true)) {
        $galat['kondisi'] = 'Pilih kondisi.';
    } elseif (($data['kondisi'] === 'Hilang') !== $sudah_hilang) {
        $galat['kondisi'] = pesan_kondisi_hilang($sudah_hilang);
    }
    if (!in_array($data['status_aktif'], ['Aktif', 'Nonaktif'], true)) {
        $galat['status_aktif'] = 'Pilih status unit.';
    }
    if (mb_strlen($data['catatan']) > 120) {
        $galat['catatan'] = 'Catatan maksimal 120 karakter.';
    }
    return $galat;
}

function daftar_barang_eksternal(): array
{
    $diperiksa = [];
    $hasil = [];
    foreach (semua_alokasi() as $alokasi) {
        if ($alokasi['sumber'] === 'Studio') {
            continue;
        }
        $pid = (int) $alokasi['proyek_id'];
        $diperiksa[$pid] = $diperiksa[$pid] ?? id_diperiksa($pid);
        $proyek = cari_proyek($pid);
        $hasil[] = [
            'alokasi' => $alokasi,
            'proyek' => $proyek,
            'kebutuhan' => cari_kebutuhan((int) $alokasi['kebutuhan_id']),
            'jumlah' => jumlah_alokasi($alokasi),
            'asal' => $alokasi['sumber'] === 'Rental' ? $alokasi['vendor'] : nama_pengguna($alokasi['pemilik_id']),
            'diperiksa' => alokasi_diperiksa($alokasi, $diperiksa[$pid]),
            'centang_tersimpan' => in_array((int) $alokasi['id'], $diperiksa[$pid], true),
            'diperiksa_aktif' => alokasi_siap($alokasi, $diperiksa[$pid]),
            'proyek_aktif' => $proyek && proyek_aktif($proyek),
            'serah' => serah_alokasi((int) $alokasi['id']),
        ];
    }
    usort($hasil, fn ($a, $b) => [$a['alokasi']['status'] === 'Dibatalkan', !$a['proyek_aktif'], $a['alokasi']['tgl_mulai'], $a['alokasi']['id']]
        <=> [$b['alokasi']['status'] === 'Dibatalkan', !$b['proyek_aktif'], $b['alokasi']['tgl_mulai'], $b['alokasi']['id']]);
    return $hasil;
}

// Barang eksternal per proyek (FIX-04). $tampil = baris yang lolos saringan, $semua = seluruh baris daftar_barang_eksternal()
// (keduanya sudah dibaca sekali per request, tanpa query tambahan). Dikelompokkan menurut proyek_id dengan urutan kemunculan
// pertama di $tampil; proyek tanpa baris tampil tidak dibuat kelompoknya. Ringkasan unit dihitung dari SEMUA baris proyek
// itu (tidak ikut saringan) dan hanya alokasi yang tidak Dibatalkan: unit = jumlah_alokasi(), bukan jumlah baris.
function kelompok_eksternal(array $tampil, array $semua): array
{
    $grup = [];
    foreach ($tampil as $b) {
        $pid = (int) $b['alokasi']['proyek_id'];
        $grup[$pid] = $grup[$pid] ?? ['proyek_id' => $pid, 'proyek' => $b['proyek'], 'item' => [], 'unit_rental' => 0, 'unit_kru' => 0, 'batal' => 0, 'total' => 0, 'sewa' => ''];
        $grup[$pid]['item'][] = $b;
    }
    $urutan_sewa = ['Terlambat' => 3, 'Tempo Vendor Lewat' => 2, 'Mendekati Jatuh Tempo' => 1];
    foreach ($semua as $b) {
        $a = $b['alokasi'];
        $pid = (int) $a['proyek_id'];
        if (!isset($grup[$pid])) {
            continue;
        }
        $grup[$pid]['total']++;
        if ($a['status'] === 'Dibatalkan') {
            $grup[$pid]['batal']++;
            continue;
        }
        $grup[$pid][$a['sumber'] === 'Rental' ? 'unit_rental' : 'unit_kru'] += $b['jumlah'];
        if ($a['sumber'] === 'Rental') {
            $sewa = info_rental($a)['status_sewa'];
            if (($urutan_sewa[$sewa] ?? 0) > ($urutan_sewa[$grup[$pid]['sewa']] ?? 0)) {
                $grup[$pid]['sewa'] = $sewa;
            }
        }
    }
    return array_values($grup);
}

// Tujuan redirect sesudah aksi Rental di Barang eksternal: kembali ke kelompok proyek alokasi itu (proyek=...) dan barisnya
// (#alokasi-...), dengan saringan yang sedang dipakai tetap dipertahankan.
function url_kelompok_eksternal(array $get, int $proyek_id, int $alokasi_id = 0): string
{
    $q = ['tab' => 'eksternal'];
    foreach (['sumber', 'status', 'q'] as $kunci) {
        if (isset($get[$kunci]) && is_string($get[$kunci]) && $get[$kunci] !== '') {
            $q[$kunci] = $get[$kunci];
        }
    }
    $q['proyek'] = $proyek_id;
    return url('pages/perlengkapan.php?' . http_build_query($q)) . ($alokasi_id ? '#alokasi-' . $alokasi_id : '#eks-proyek-' . $proyek_id);
}

function ringkasan_eksternal(array $daftar): array
{
    $hasil = ['alokasi_aktif' => 0, 'unit_rental' => 0, 'unit_kru' => 0, 'direncanakan' => 0, 'unit_direncanakan' => 0];
    foreach ($daftar as $baris) {
        $status = $baris['alokasi']['status'];
        if ($status === 'Dibatalkan') {
            continue;
        }
        $hasil['alokasi_aktif']++;
        $hasil[$baris['alokasi']['sumber'] === 'Rental' ? 'unit_rental' : 'unit_kru'] += $baris['jumlah'];
        if ($status === 'Direncanakan') {
            $hasil['direncanakan']++;
            $hasil['unit_direncanakan'] += $baris['jumlah'];
        }
    }
    return $hasil;
}

function tanggal_tegas(string $nilai): ?string
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $nilai, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return null;
    }
    return $nilai;
}

function waktu_tegas(string $nilai): ?string
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})$/', $nilai, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[4] > 23 || (int) $m[5] > 59) {
        return null;
    }
    return $m[1] . '-' . $m[2] . '-' . $m[3] . ' ' . $m[4] . ':' . $m[5];
}

function info_rental(array $alokasi): array
{
    $jatuh_tempo = $alokasi['jatuh_tempo_vendor'] ?? null;
    $diterima = $alokasi['diterima_pada'] ?? null;
    $dikembalikan = $alokasi['dikembalikan_vendor_pada'] ?? null;
    $sisa = $jatuh_tempo ? (int) round((strtotime($jatuh_tempo) - strtotime(HARI_INI)) / 86400) : null;
    $batal = $alokasi['status'] === 'Dibatalkan';
    $dipakai = isset($alokasi['id']) && sedang_keluar($alokasi);
    if ($batal) {
        $status = '';
        $ket = 'Alokasi dibatalkan';
    } elseif ($dikembalikan) {
        $status = 'Sudah Dikembalikan';
        $ket = 'Diserahkan ke vendor ' . tgl($dikembalikan, 'singkat_jam');
    } elseif (!$jatuh_tempo) {
        $status = 'Belum Dicatat';
        $ket = 'Jatuh tempo vendor belum diatur';
    } elseif ($sisa < 0 && $diterima === null) {
        $status = 'Tempo Vendor Lewat';
        $ket = 'Belum diterima · lewat ' . abs($sisa) . ' hari';
    } elseif ($sisa < 0) {
        $status = 'Terlambat';
        $ket = 'Terlambat ' . abs($sisa) . ' hari';
    } elseif ($sisa <= 2) {
        $status = 'Mendekati Jatuh Tempo';
        $ket = $sisa === 0 ? 'Jatuh tempo hari ini' : $sisa . ' hari lagi';
    } else {
        $status = 'Dalam Masa Sewa';
        $ket = $sisa . ' hari lagi';
    }
    return [
        'jatuh_tempo' => $jatuh_tempo,
        'sisa_hari' => $sisa,
        'status_sewa' => $status,
        'keterangan' => $ket,
        'diterima' => $diterima !== null,
        'dikembalikan' => $dikembalikan !== null,
        'bisa_terima' => $alokasi['status'] === 'Dikonfirmasi' && $diterima === null,
        'bisa_tempo' => !$batal && $dikembalikan === null,
        'bisa_kembali' => !$batal && $diterima !== null && $dikembalikan === null && !$dipakai,
        'dipakai_proyek' => $dipakai,
    ];
}

function rental_punya_catatan_vendor(array $alokasi): bool
{
    return $alokasi['sumber'] === 'Rental' && !empty($alokasi['diterima_pada']);
}

function ringkasan_rental_teks(array $alokasi): string
{
    if ($alokasi['status'] === 'Dibatalkan') {
        return '';
    }
    $info = info_rental($alokasi);
    $teks = $info['diterima'] ? 'Diterima dari vendor ' . tgl($alokasi['diterima_pada'], 'singkat_jam') : 'Penerimaan vendor belum dicatat';
    $teks .= ' · jatuh tempo ' . ($info['jatuh_tempo'] ? tgl($info['jatuh_tempo']) : 'belum dicatat');
    return $teks . ' · ' . $info['status_sewa'] . ($info['status_sewa'] !== 'Belum Dicatat' ? ' (' . $info['keterangan'] . ')' : '');
}

function proses_aksi_rental(string $aksi, array $alokasi, array $pengguna): array
{
    $info = info_rental($alokasi);
    $galat = [];
    $nama = $alokasi['nama_barang'] . ' (' . $alokasi['vendor'] . ')';
    $kini = date('Y-m-d H:i', strtotime(sekarang()));
    $jumlah = jumlah_alokasi($alokasi);
    $label = $alokasi['nama_barang'] . ' · ' . (cari_proyek((int) $alokasi['proyek_id'])['kode'] ?? '?');

    if ($aksi === 'terima_rental' || $aksi === 'kembalikan_vendor') {
        $terima = $aksi === 'terima_rental';
        if ($terima && !$info['bisa_terima']) {
            return ['umum' => $info['diterima'] ? $nama . ' sudah tercatat diterima pada ' . tgl($alokasi['diterima_pada'], 'lengkap') . '.' : 'Penerimaan hanya untuk alokasi Rental yang sudah Dikonfirmasi.'];
        }
        if (!$terima && $info['dipakai_proyek']) {
            $serah = serah_alokasi((int) $alokasi['id']);
            $trx = cari_transaksi($serah['trx_keluar'] ?? 0);
            return ['umum' => $nama . ' masih tercatat digunakan proyek ' . (cari_proyek((int) $alokasi['proyek_id'])['kode'] ?? '?') . ' (barang keluar ' . ($trx['kode'] ?? '?') . ', ' . tgl($serah['keluar'], 'lengkap') . '): ' . (int) ($serah['sisa'] ?? 0) . ' dari ' . (int) ($serah['jumlah_keluar'] ?? 0) . ' unit belum kembali dari proyek. Catat pengembalian dari proyek terlebih dahulu di Serah Terima; pengembalian ke vendor baru bisa setelah seluruh unit kembali.'];
        }
        if (!$terima && !$info['bisa_kembali']) {
            return ['umum' => $info['dikembalikan'] ? $nama . ' sudah tercatat dikembalikan ke vendor pada ' . tgl($alokasi['dikembalikan_vendor_pada'], 'lengkap') . '.' : $nama . ' belum tercatat diterima dari vendor, jadi belum bisa dikembalikan.'];
        }
        if (input('jumlah') !== (string) $jumlah) {
            $galat['jumlah'] = 'Pencatatan sebagian belum didukung. Catat seluruh ' . $jumlah . ' unit sekaligus.';
        }
        $waktu = waktu_tegas(input('waktu'));
        if (!$waktu) {
            $galat['waktu'] = 'Isi waktu dengan tanggal dan jam yang valid.';
        } elseif ($waktu > $kini) {
            $galat['waktu'] = 'Waktu tidak boleh melewati saat ini (' . tgl($kini, 'lengkap') . ').';
        } elseif (!$terima && $waktu < $alokasi['diterima_pada']) {
            $galat['waktu'] = 'Waktu pengembalian tidak boleh sebelum penerimaan (' . tgl($alokasi['diterima_pada'], 'lengkap') . ').';
        }
        $kondisi = input('kondisi');
        if (!in_array($kondisi, daftar_kondisi(), true)) {
            $galat['kondisi'] = 'Pilih kondisi barang.';
        }
        $catatan = input('catatan');
        if ($kondisi !== 'Baik' && in_array($kondisi, daftar_kondisi(), true) && mb_strlen($catatan) < 5) {
            $galat['catatan'] = 'Jelaskan kondisi barang yang tidak baik.';
        } elseif (mb_strlen($catatan) > 120) {
            $galat['catatan'] = 'Catatan maksimal 120 karakter.';
        }
        if (input('konfirmasi') !== '1') {
            $galat['konfirmasi'] = $terima ? 'Centang konfirmasi bahwa barang sudah diterima secara fisik.' : 'Centang konfirmasi bahwa barang sudah diserahkan kepada vendor.';
        }
        if ($galat) {
            return ['galat' => $galat];
        }
        // Sejak Sprint Backend 3C catatan rental disimpan di baris alokasi_barang (PostgreSQL). Syarat UPDATE mencegah dua
        // browser mencatat penerimaan/pengembalian yang sama dua kali.
        if ($terima) {
            // Centang persiapan dari sebelum penerimaan dilepas di UPDATE yang sama (barang harus diperiksa ulang).
            $centang_lama = !empty($alokasi['diperiksa']);
            $ok = simpan_catatan_rental((int) $alokasi['id'],
                ['diterima_pada' => $waktu, 'diterima_oleh' => $pengguna['id'], 'kondisi_terima' => $kondisi, 'catatan_terima' => $catatan],
                "status = 'Dikonfirmasi' AND diterima_pada IS NULL", [],
                [$label, $jumlah . ' unit diterima dari ' . $alokasi['vendor'] . ', kondisi ' . $kondisi . ($catatan !== '' ? ' · ' . $catatan : '') . ($centang_lama ? ' · centang persiapan lama (sebelum penerimaan) direset' : '')],
                true);
            if (!$ok) {
                return ['umum' => $nama . ' sudah diubah pengguna lain (misalnya sudah tercatat diterima atau alokasinya berubah). Muat ulang halaman.'];
            }
            return ['sukses' => $nama . ': penerimaan ' . $jumlah . ' unit dicatat. ' . ($centang_lama ? 'Centang persiapan lama dari sebelum penerimaan direset; periksa barang lalu centang ulang di Persiapan proyek.' : 'Centang di Persiapan proyek setelah barang diperiksa.')];
        }
        $ok = simpan_catatan_rental((int) $alokasi['id'],
            ['dikembalikan_vendor_pada' => $waktu, 'dikembalikan_vendor_oleh' => $pengguna['id'], 'kondisi_kembali_vendor' => $kondisi, 'catatan_kembali_vendor' => $catatan],
            "status <> 'Dibatalkan' AND diterima_pada IS NOT NULL AND dikembalikan_vendor_pada IS NULL"
                . ' AND NOT EXISTS (SELECT 1 FROM v_saldo_alokasi v WHERE v.alokasi_id = alokasi_barang.id AND v.sisa > 0)', [],
            [$label, $jumlah . ' unit dikembalikan ke ' . $alokasi['vendor'] . ', kondisi ' . $kondisi . ($catatan !== '' ? ' · ' . $catatan : '')]);
        if (!$ok) {
            return ['umum' => $nama . ' sudah diubah pengguna lain (misalnya sudah tercatat dikembalikan ke vendor, atau barangnya baru tercatat keluar ke proyek). Muat ulang halaman.'];
        }
        return ['sukses' => $nama . ': pengembalian ' . $jumlah . ' unit ke vendor dicatat.'];
    }

    if ($aksi === 'atur_jatuh_tempo' || $aksi === 'perpanjang_rental') {
        $atur = $aksi === 'atur_jatuh_tempo';
        if (!$info['bisa_tempo']) {
            return ['umum' => $info['dikembalikan'] ? $nama . ' sudah dikembalikan ke vendor, jadi jatuh temponya tidak bisa diubah lagi.' : 'Jatuh tempo hanya untuk alokasi Rental yang aktif.'];
        }
        if ($atur && $info['jatuh_tempo']) {
            return ['umum' => $nama . ' sudah punya jatuh tempo ' . tgl($info['jatuh_tempo']) . '. Gunakan Perpanjang rental.'];
        }
        if (!$atur && !$info['jatuh_tempo']) {
            return ['umum' => $nama . ' belum punya jatuh tempo. Gunakan Atur jatuh tempo.'];
        }
        $baru = tanggal_tegas(input('jatuh_tempo'));
        $mulai = null;
        if ($atur && input('sewa_mulai') !== '') {
            $mulai = tanggal_tegas(input('sewa_mulai'));
            if (!$mulai) {
                $galat['sewa_mulai'] = 'Tanggal mulai sewa tidak valid.';
            }
        }
        if (!$baru) {
            $galat['jatuh_tempo'] = 'Isi tanggal jatuh tempo yang valid.';
        } elseif (!$atur && $baru <= $info['jatuh_tempo']) {
            $galat['jatuh_tempo'] = 'Jatuh tempo baru harus setelah ' . tgl($info['jatuh_tempo']) . '.';
        } elseif ($mulai && $baru < $mulai) {
            $galat['jatuh_tempo'] = 'Jatuh tempo tidak boleh sebelum tanggal mulai sewa.';
        }
        $kontak = input('kontak_vendor');
        $alasan = input('alasan');
        if (mb_strlen($kontak) > 60) {
            $galat['kontak_vendor'] = 'Kontak vendor maksimal 60 karakter.';
        }
        if (mb_strlen($alasan) > 120) {
            $galat['alasan'] = 'Alasan maksimal 120 karakter.';
        }
        if ($galat) {
            return ['galat' => $galat];
        }
        $berubah = $nama . ' sudah diubah pengguna lain (jatuh tempo atau status pengembaliannya berubah). Muat ulang halaman.';
        if ($atur) {
            $ok = simpan_catatan_rental((int) $alokasi['id'], ['jatuh_tempo_vendor' => $baru, 'sewa_mulai' => $mulai, 'kontak_vendor' => $kontak],
                "status <> 'Dibatalkan' AND dikembalikan_vendor_pada IS NULL AND jatuh_tempo_vendor IS NULL", [],
                [$label, 'Jatuh tempo vendor diatur', '', tgl($baru)]);
            return $ok ? ['sukses' => $nama . ': jatuh tempo vendor diatur ke ' . tgl($baru, 'panjang') . '.'] : ['umum' => $berubah];
        }
        $ok = simpan_catatan_rental((int) $alokasi['id'], ['jatuh_tempo_vendor' => $baru],
            "status <> 'Dibatalkan' AND dikembalikan_vendor_pada IS NULL AND jatuh_tempo_vendor = :tempo_lama", ['tempo_lama' => $info['jatuh_tempo']],
            [$label, 'Masa sewa diperpanjang' . ($alasan !== '' ? ' · ' . $alasan : ''), tgl($info['jatuh_tempo']), tgl($baru)]);
        return $ok ? ['sukses' => $nama . ': masa sewa diperpanjang sampai ' . tgl($baru, 'panjang') . '.'] : ['umum' => $berubah];
    }
    return ['umum' => 'Aksi rental tidak dikenal.'];
}
