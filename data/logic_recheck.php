<?php
defined('ROOT') || exit;

// ---------------------------------------------------------------------------------------------
// FIX-08 Recheck lapangan: pemeriksaan perlengkapan oleh PIC proyek sebelum meninggalkan lokasi proyek.
//   - Tabel recheck_lapangan (kepala, satu recheck final per proyek) dan detail_recheck_lapangan (rincian per alokasi).
//     Hak aplikasi hanya SELECT, INSERT: hasil yang sudah dikonfirmasi adalah histori dan tidak diubah lagi.
//   - Daftar barang diambil dari transaksi nyata (v_saldo_alokasi), bukan dari kebutuhan/alokasi: alokasi yang sudah keluar,
//     bukan Dibatalkan, dan masih menjadi tanggungan proyek (sisa_kewajiban > 0). Yang sudah kembali fisik seluruhnya atau
//     kehilangannya sudah diselesaikan Super Admin tidak ikut. Kehilangan yang masih ditangani tetap ikut (barangnya masih
//     tanggungan proyek) dengan konteks laporannya; recheck tidak membuat laporan baru.
//     jumlah_diperiksa = saldo fisik di proyek (keluar - kembali). Studio selalu per unit fisik (1), Rental/Milik Kru per jumlah.
//   - Recheck BUKAN pengembalian, BUKAN pemeriksaan kondisi, dan BUKAN penetapan kehilangan: tidak membuat transaksi, tidak
//     mengubah saldo, kondisi unit, reservasi, insiden, maupun status proyek.
//   - Hanya PIC proyek (akun User/Kru Aktif yang tercatat di proyek.pic_id saat itu) yang mengisi dan mengonfirmasi. Super
//     Admin dan Petugas Inventaris melihat hasilnya; kru melihat ringkasannya lewat akses proyek yang sudah ada. Pemeriksaan
//     PIC TIDAK memakai aturan kebutuhan FIX-07 (tolak_pic_db menolak setelah barang keluar; recheck justru setelah keluar).
//   - Status recheck dihitung (tidak disimpan di proyek): Belum dapat diperiksa / Belum diperiksa / Recheck selesai.
//   - Urutan kunci sama dengan alur lain: proyek (FOR UPDATE) -> akun PIC (FOR SHARE). Semua penulis saldo (barang keluar,
//     pengembalian, kehilangan, penggantian PIC, penutupan proyek) mengunci baris proyek lebih dulu, jadi daftar barang yang
//     dibaca setelah kunci tidak bisa berubah sampai COMMIT.
// ---------------------------------------------------------------------------------------------

// Semua recheck dan rinciannya (dua query per request, tanpa N+1):
// ['proyek' => [proyek_id => kepala + 'detail' => [alokasi_id => rincian]], 'alokasi' => [alokasi_id => rincian + kepala]].
function indeks_recheck(bool $muat_ulang = false): array
{
    static $cache = null;
    if ($cache !== null && !$muat_ulang) {
        return $cache;
    }
    $cache = ['proyek' => [], 'alokasi' => []];
    $kepala = [];
    foreach (sql_semua("SELECT id, proyek_id, diperiksa_oleh, TO_CHAR(waktu_konfirmasi, 'YYYY-MM-DD HH24:MI') AS waktu, catatan
                        FROM recheck_lapangan ORDER BY id") as $k) {
        foreach (['id', 'proyek_id', 'diperiksa_oleh'] as $kolom) {
            $k[$kolom] = (int) $k[$kolom];
        }
        $k['detail'] = [];
        $k['diperiksa'] = 0;
        $k['ditemukan'] = 0;
        $kepala[$k['id']] = $k;
    }
    foreach (sql_semua('SELECT id, recheck_id, alokasi_id, jumlah_diperiksa, jumlah_ditemukan, catatan FROM detail_recheck_lapangan ORDER BY id') as $d) {
        foreach (['id', 'recheck_id', 'alokasi_id', 'jumlah_diperiksa', 'jumlah_ditemukan'] as $kolom) {
            $d[$kolom] = (int) $d[$kolom];
        }
        if (!isset($kepala[$d['recheck_id']])) {
            continue;
        }
        $d['tidak_ditemukan'] = $d['jumlah_diperiksa'] - $d['jumlah_ditemukan'];
        $d['kembali_sebelum'] = 0;
        $kepala[$d['recheck_id']]['detail'][$d['alokasi_id']] = $d;
        $kepala[$d['recheck_id']]['diperiksa'] += $d['jumlah_diperiksa'];
        $kepala[$d['recheck_id']]['ditemukan'] += $d['jumlah_ditemukan'];
    }
    // Cakupan: unit yang tercatat keluar SEBELUM recheck dikonfirmasi (waktu pencatatan server, sama dengan jam recheck; data
    // lama tanpa dicatat_pada memakai waktu transaksi) dikurangi unit yang diperiksa = unit yang sudah kembali atau kehilangannya
    // sudah diselesaikan sebelum recheck. Unit itu tidak ikut diperiksa PIC, jadi hasil recheck hanya mencakup sebagian barang
    // proyek dan tidak boleh dibaca sebagai bukti bahwa seluruh barang diperiksa sebelum meninggalkan lokasi.
    foreach ($kepala as &$k) {
        $k['keluar_sebelum'] = 0;
        $k['tidak_tercakup'] = 0;
    }
    unset($k);
    foreach (sql_semua("SELECT r.id AS recheck_id, d.alokasi_id, SUM(d.jumlah) AS keluar
                        FROM recheck_lapangan r
                        JOIN transaksi_barang t ON t.proyek_id = r.proyek_id AND t.jenis = 'Keluar'
                             AND COALESCE(t.dicatat_pada, t.waktu) <= r.waktu_konfirmasi
                        JOIN detail_transaksi d ON d.transaksi_id = t.id
                        GROUP BY r.id, d.alokasi_id") as $c) {
        $rid = (int) $c['recheck_id'];
        $aid = (int) $c['alokasi_id'];
        if (!isset($kepala[$rid])) {
            continue;
        }
        $sebelum = max(0, (int) $c['keluar'] - ($kepala[$rid]['detail'][$aid]['jumlah_diperiksa'] ?? 0));
        $kepala[$rid]['keluar_sebelum'] += (int) $c['keluar'];
        $kepala[$rid]['tidak_tercakup'] += $sebelum;
        if (isset($kepala[$rid]['detail'][$aid])) {
            $kepala[$rid]['detail'][$aid]['kembali_sebelum'] = $sebelum;
        }
    }
    foreach ($kepala as $k) {
        $k['tidak_ditemukan'] = $k['diperiksa'] - $k['ditemukan'];
        $cache['proyek'][$k['proyek_id']] = $k;
        foreach ($k['detail'] as $aid => $d) {
            $cache['alokasi'][$aid] = $d + ['recheck' => array_diff_key($k, ['detail' => true])];
        }
    }
    return $cache;
}

function recheck_proyek(int $proyek_id): ?array
{
    return indeks_recheck()['proyek'][$proyek_id] ?? null;
}

// Rincian recheck satu alokasi (dengan kepala di 'recheck'), atau null bila alokasi itu tidak ikut recheck.
function recheck_alokasi(int $alokasi_id): ?array
{
    return indeks_recheck()['alokasi'][$alokasi_id] ?? null;
}

// Waktu recheck untuk teks informasi, mis. "5 Desember 2026, 17.00 WIB" (jam aplikasi = Asia/Jakarta).
function waktu_recheck(string $waktu): string
{
    $t = strtotime($waktu);
    return $t === false ? '—' : date('j', $t) . ' ' . nama_bulan((int) date('n', $t)) . ' ' . date('Y', $t) . ', ' . date('H.i', $t) . ' WIB';
}

// Barang yang harus diperiksa PIC sekarang (data per request): alokasi proyek yang sudah keluar, bukan Dibatalkan, dan masih
// tanggungan proyek. 'jumlah' = saldo fisik di proyek. Urut: Studio dulu (per kode unit), lalu Rental, lalu Milik Kru.
function barang_recheck(int $proyek_id): array
{
    $hasil = [];
    foreach (alokasi_proyek($proyek_id) as $a) {
        if ($a['status'] === 'Dibatalkan') {
            continue;
        }
        $serah = serah_alokasi((int) $a['id']);
        if (!isset($serah['keluar']) || ($serah['kewajiban'] ?? 0) < 1 || ($serah['sisa'] ?? 0) < 1) {
            continue;
        }
        $hasil[] = [
            'alokasi' => $a,
            'unit' => $a['sumber'] === 'Studio' ? cari_perlengkapan((int) $a['perlengkapan_id']) : null,
            'jumlah' => (int) $serah['sisa'],
            'jumlah_keluar' => (int) $serah['jumlah_keluar'],
            'jumlah_kembali' => (int) ($serah['jumlah_kembali'] ?? 0),
            'hilang' => $serah['hilang'] ?? null,
        ];
    }
    $urutan = ['Studio' => 0, 'Rental' => 1, 'Milik Kru' => 2];
    usort($hasil, fn ($x, $y) => [$urutan[$x['alokasi']['sumber']], $x['unit']['kode_unit'] ?? '', $x['alokasi']['id']]
        <=> [$urutan[$y['alokasi']['sumber']], $y['unit']['kode_unit'] ?? '', $y['alokasi']['id']]);
    return $hasil;
}

// Sama dengan barang_recheck(), dibaca langsung dari PostgreSQL di dalam transaksi setelah proyek dikunci:
// [alokasi_id => ['sumber' => ..., 'jumlah' => saldo fisik]].
function barang_recheck_db(int $proyek_id): array
{
    $hasil = [];
    foreach (sql_semua("SELECT v.alokasi_id, a.sumber, v.sisa
                        FROM v_saldo_alokasi v JOIN alokasi_barang a ON a.id = v.alokasi_id
                        WHERE v.proyek_id = :p AND a.status <> 'Dibatalkan' AND v.sisa_kewajiban > 0 AND v.sisa > 0
                        ORDER BY v.alokasi_id", ['p' => $proyek_id]) as $b) {
        $hasil[(int) $b['alokasi_id']] = ['sumber' => $b['sumber'], 'jumlah' => (int) $b['sisa']];
    }
    return $hasil;
}

// PIC proyek ini yang sedang login (akun User/Kru Aktif = proyek.pic_id). Hanya dia yang mengisi dan mengonfirmasi recheck;
// Super Admin/Petugas tidak bisa mengonfirmasi atas nama PIC. Dicek ulang di dalam transaksi (konfirmasi_recheck()).
function pic_recheck(array $proyek): bool
{
    $pengguna = pengguna_masuk();
    return $pengguna && $pengguna['status'] === 'Aktif' && $pengguna['peran'] === 'us' && (int) $proyek['pic_id'] === (int) $pengguna['id'];
}

// Status recheck proyek (dihitung, tidak disimpan):
//   'selesai'    = recheck sudah dikonfirmasi (apa pun yang terjadi sesudahnya);
//   'belum'      = proyek masih berjalan dan ada barang keluar yang masih tanggungan proyek;
//   'tidak_bisa' = belum ada barang keluar, semua barang sudah kembali/diselesaikan, atau proyek sudah ditutup.
// 'label' = teks pendek untuk badge/ringkasan, 'ket' = penjelasan.
function status_recheck(array $proyek, ?array $barang = null): array
{
    $rekam = recheck_proyek((int) $proyek['id']);
    if ($rekam) {
        // Cakupan sebagian (ada unit yang sudah kembali/diselesaikan sebelum recheck): label tidak boleh berbunyi "seluruh barang".
        $sebagian = $rekam['tidak_tercakup'] > 0;
        $label = 'Recheck selesai' . ($sebagian ? ' (cakupan sebagian)' : '') . ' — ' . ($rekam['tidak_ditemukan'] > 0 ? $rekam['tidak_ditemukan'] . ' unit tidak ditemukan'
            : ($sebagian ? 'semua yang diperiksa ditemukan' : 'seluruh barang ditemukan'));
        $ket = 'Recheck oleh ' . nama_pengguna($rekam['diperiksa_oleh']) . ', ' . waktu_recheck($rekam['waktu']) . ' · Ditemukan ' . $rekam['ditemukan']
            . ' dari ' . $rekam['diperiksa'] . ' unit' . ($rekam['tidak_ditemukan'] > 0 ? ' · Tidak ditemukan ' . $rekam['tidak_ditemukan'] . ' unit' : '')
            . ($sebagian ? ' · ' . $rekam['tidak_tercakup'] . ' unit sudah kembali/diselesaikan sebelum recheck dan tidak ikut diperiksa' : '');
        return ['kode' => 'selesai', 'label' => $label, 'ket' => $ket, 'rekam' => $rekam];
    }
    $barang = $barang ?? barang_recheck((int) $proyek['id']);
    if (!proyek_aktif($proyek)) {
        $ket = 'Proyek berstatus ' . $proyek['status'] . ' tanpa recheck lapangan. Recheck hanya untuk proyek yang masih berjalan.';
        return ['kode' => 'tidak_bisa', 'label' => 'Belum dapat diperiksa', 'ket' => $ket, 'rekam' => null];
    }
    if (!$barang) {
        $pernah = ringkasan_barang_proyek((int) $proyek['id'])['pernah_keluar'];
        $ket = $pernah ? 'Seluruh barang yang keluar sudah kembali atau sudah diselesaikan, tanpa recheck lapangan.' : 'Belum ada barang proyek yang tercatat keluar.';
        return ['kode' => 'tidak_bisa', 'label' => 'Belum dapat diperiksa', 'ket' => $ket, 'rekam' => null];
    }
    return ['kode' => 'belum', 'label' => 'Belum diperiksa', 'ket' => 'PIC belum mengonfirmasi recheck lapangan.', 'rekam' => null];
}

// Badge status recheck untuk tampilan.
function badge_recheck(array $status): string
{
    $warna = $status['kode'] === 'selesai' ? ($status['rekam']['tidak_ditemukan'] > 0 ? 'merah' : ($status['rekam']['tidak_tercakup'] > 0 ? 'kuning' : 'hijau')) :($status['kode'] === 'belum' ? 'kuning' : 'abu');
    return '<span class="badge badge-' . $warna . '" data-status-recheck="' . e($status['kode']) . '">' . e($status['label']) . '</span>';
}

// Badge hasil recheck satu alokasi: "Recheck lapangan: Ada" / "Recheck lapangan: Tidak ditemukan" (Studio), atau
// "Recheck lapangan: ditemukan x dari y" (Rental/Milik Kru). '' bila alokasi tidak ikut recheck.
function badge_recheck_alokasi(array $alokasi): string
{
    $d = recheck_alokasi((int) $alokasi['id']);
    if (!$d) {
        return '';
    }
    if ($alokasi['sumber'] === 'Studio') {
        $teks = 'Recheck lapangan: ' . ($d['tidak_ditemukan'] > 0 ? 'Tidak ditemukan' : 'Ada');
    } else {
        $teks = 'Recheck lapangan: ' . ($d['tidak_ditemukan'] > 0 ? 'ditemukan ' . $d['jumlah_ditemukan'] . ' dari ' . $d['jumlah_diperiksa'] : 'Ada (' . $d['jumlah_diperiksa'] . ')');
    }
    return '<span class="badge badge-' . ($d['tidak_ditemukan'] > 0 ? 'merah' : 'hijau') . '" data-recheck-alokasi="' . (int) $alokasi['id'] . '"'
        . ($d['catatan'] !== '' ? ' title="' . e($d['catatan']) . '"' : '') . '>' . e($teks) . '</span>';
}

// Teks konteks recheck untuk laporan kehilangan unit Studio (FIX-06), atau '' bila unit tidak ikut recheck.
function konteks_recheck_kehilangan(int $alokasi_id): string
{
    $d = recheck_alokasi($alokasi_id);
    if (!$d) {
        return '';
    }
    $oleh = nama_pengguna($d['recheck']['diperiksa_oleh']);
    if ($d['tidak_ditemukan'] > 0) {
        return 'Pada recheck lapangan tanggal ' . waktu_recheck($d['recheck']['waktu']) . ' unit ini dilaporkan tidak ditemukan oleh PIC (' . $oleh . ')'
            . ($d['catatan'] !== '' ? ': ' . $d['catatan'] : '') . '.';
    }
    return 'Pada recheck lapangan tanggal ' . waktu_recheck($d['recheck']['waktu']) . ' unit ini dilaporkan ada oleh PIC (' . $oleh . ').';
}

// Validasi isian formulir recheck (tanpa database). $daftar = barang_recheck() saat halaman/permintaan dibaca.
// Masukan: $diperiksa [aid => jumlah saat formulir dibuka], $hasil [aid => 'ada'|'tidak'] (Studio), $ditemukan [aid => angka]
// (Rental/Milik Kru), $catatan [aid => teks]. Hasil: ['item' => [aid => ['diperiksa', 'ditemukan', 'catatan']],
// 'galat' => [kunci => pesan] (kunci 'recheck', 'item_<aid>', 'catatan_<aid>'),
// 'berubah' => bool (daftar/saldo berbeda dari formulir)].
function validasi_recheck(array $daftar, $diperiksa, $hasil, $ditemukan, $catatan): array
{
    $keluaran = ['item' => [], 'galat' => [], 'berubah' => false];
    if (!is_array($diperiksa) || !$diperiksa || !is_array($hasil) || !is_array($ditemukan) || !is_array($catatan)) {
        $keluaran['galat']['recheck'] = 'Data recheck tidak valid. Muat ulang halaman lalu isi kembali.';
        return $keluaran;
    }
    $sekarang = [];
    foreach ($daftar as $b) {
        $sekarang[(int) $b['alokasi']['id']] = $b;
    }
    $kirim = [];
    foreach ($diperiksa as $aid => $jumlah) {
        if (!preg_match('/^\d{1,9}$/', (string) $aid) || !is_string($jumlah) || !preg_match('/^\d{1,6}$/', $jumlah)) {
            $keluaran['galat']['recheck'] = 'Data recheck tidak valid. Muat ulang halaman lalu isi kembali.';
            return $keluaran;
        }
        $kirim[(int) $aid] = (int) $jumlah;
    }
    ksort($kirim);
    $acuan = array_map(fn ($b) => $b['jumlah'], $sekarang);
    ksort($acuan);
    if ($kirim !== $acuan) {
        $keluaran['berubah'] = true;
        return $keluaran;
    }
    foreach ($sekarang as $aid => $b) {
        $nama = $b['alokasi']['sumber'] === 'Studio' ? ($b['unit']['kode_unit'] ?? '?') . ' · ' . nama_barang_alokasi($b['alokasi']) : nama_barang_alokasi($b['alokasi']);
        $cat = $catatan[$aid] ?? '';
        $cat = is_string($cat) ? trim($cat) : '';
        if ($b['alokasi']['sumber'] === 'Studio') {
            $h = $hasil[$aid] ?? '';
            if (!is_string($h) || !in_array($h, ['ada', 'tidak'], true)) {
                $keluaran['galat']['item_' . $aid] = 'Pilih Ada atau Tidak ditemukan untuk ' . $nama . '.';
                continue;
            }
            $temu = $h === 'ada' ? 1 : 0;
        } else {
            $j = $ditemukan[$aid] ?? '';
            $j = is_string($j) ? trim($j) : '';
            if ($j === '') {
                $keluaran['galat']['item_' . $aid] = 'Isi jumlah ditemukan untuk ' . $nama . '.';
                continue;
            }
            if (!preg_match('/^\d{1,6}$/', $j)) {
                $keluaran['galat']['item_' . $aid] = 'Jumlah ditemukan ' . $nama . ' harus bilangan bulat 0 atau lebih.';
                continue;
            }
            $temu = (int) $j;
            if ($temu > $b['jumlah']) {
                $keluaran['galat']['item_' . $aid] = 'Jumlah ditemukan ' . $nama . ' tidak boleh melebihi ' . $b['jumlah'] . ' unit.';
                continue;
            }
        }
        if (mb_strlen($cat) > 300) {
            $keluaran['galat']['catatan_' . $aid] = 'Catatan maksimal 300 karakter.';
            continue;
        }
        if ($temu < $b['jumlah'] && mb_strlen($cat) < 5) {
            $keluaran['galat']['catatan_' . $aid] = 'Tulis catatan minimal 5 karakter: di mana barang terakhir terlihat dan siapa yang membawanya.';
            continue;
        }
        $keluaran['item'][$aid] = ['diperiksa' => $b['jumlah'], 'ditemukan' => $temu, 'catatan' => $cat];
    }
    return $keluaran;
}

// Konfirmasi recheck dalam SATU transaksi PostgreSQL: kunci proyek -> akun PIC, periksa ulang semua syarat dari database,
// bandingkan dengan isi formulir, lalu kepala + rincian + riwayat. Tidak menyentuh transaksi, saldo, kondisi, atau insiden.
// $item: [alokasi_id => ['diperiksa' => n, 'ditemukan' => n, 'catatan' => teks]] (sudah lolos validasi_recheck()).
// Hasil: ['status' => ok | tidak_ada | ditutup | bukan_pic | sudah | kosong | berubah | tidak_sah, ...].
function konfirmasi_recheck(int $proyek_id, int $pengguna_id, array $item, string $catatan): array
{
    $hasil = sql_transaksi(function () use ($proyek_id, $pengguna_id, $item, $catatan) {
        $proyek = kunci_proyek($proyek_id);
        if (!$proyek) {
            return ['status' => 'tidak_ada'];
        }
        if ((int) $proyek['pic_id'] !== $pengguna_id || kunci_pengguna_kru($pengguna_id) === null) {
            return ['status' => 'bukan_pic'];
        }
        $ada = sql_satu("SELECT diperiksa_oleh, TO_CHAR(waktu_konfirmasi, 'YYYY-MM-DD HH24:MI') AS waktu FROM recheck_lapangan WHERE proyek_id = :p", ['p' => $proyek_id]);
        if ($ada) {
            return ['status' => 'sudah', 'oleh' => (int) $ada['diperiksa_oleh'], 'waktu' => $ada['waktu']];
        }
        if (!proyek_aktif($proyek)) {
            return ['status' => 'ditutup', 'proyek' => $proyek];
        }
        $db = barang_recheck_db($proyek_id);
        if (!$db) {
            return ['status' => 'kosong'];
        }
        $acuan = array_map(fn ($b) => $b['jumlah'], $db);
        $kirim = array_map(fn ($i) => (int) $i['diperiksa'], $item);
        ksort($acuan);
        ksort($kirim);
        if ($acuan !== $kirim) {
            return ['status' => 'berubah'];
        }
        foreach ($item as $aid => $i) {
            // Hubungan alokasi-proyek dicek ulang per barang: hanya alokasi milik proyek yang dikunci dan masih di luar.
            if (!isset($db[$aid])) {
                return ['status' => 'berubah'];
            }
            $temu = (int) $i['ditemukan'];
            if ($temu < 0 || $temu > $db[$aid]['jumlah'] || ($db[$aid]['sumber'] === 'Studio' && $db[$aid]['jumlah'] !== 1)
                || ($temu < $db[$aid]['jumlah'] && mb_strlen(trim($i['catatan'])) < 5)) {
                return ['status' => 'tidak_sah'];
            }
        }
        $waktu = sekarang();
        $rid = (int) sql_satu('INSERT INTO recheck_lapangan (proyek_id, diperiksa_oleh, waktu_konfirmasi, catatan) VALUES (:p, :u, :w, :c) RETURNING id',
            ['p' => $proyek_id, 'u' => $pengguna_id, 'w' => $waktu, 'c' => $catatan])['id'];
        $nilai = [];
        $param = ['r' => $rid];
        $n = 0;
        foreach ($item as $aid => $i) {
            $nilai[] = "(:r, :a$n, :d$n, :t$n, :c$n)";
            $param += ["a$n" => $aid, "d$n" => (int) $i['diperiksa'], "t$n" => (int) $i['ditemukan'], "c$n" => $i['catatan']];
            $n++;
        }
        sql_jalankan('INSERT INTO detail_recheck_lapangan (recheck_id, alokasi_id, jumlah_diperiksa, jumlah_ditemukan, catatan) VALUES ' . implode(', ', $nilai), $param);
        $diperiksa = array_sum(array_column($item, 'diperiksa'));
        $ditemukan = array_sum(array_column($item, 'ditemukan'));
        $hilang = [];
        foreach ($item as $aid => $i) {
            if ($i['ditemukan'] < $i['diperiksa']) {
                $a = cari_alokasi($aid);
                $nama = $a && $a['sumber'] === 'Studio' ? (cari_perlengkapan((int) $a['perlengkapan_id'])['kode_unit'] ?? '?') : ($a ? nama_barang_alokasi($a) : '#' . $aid);
                $hilang[] = $nama . ($a && $a['sumber'] !== 'Studio' ? ' ' . ($i['diperiksa'] - $i['ditemukan']) . ' unit' : '');
            }
        }
        $ket = 'Ditemukan ' . $ditemukan . ' dari ' . $diperiksa . ' unit';
        $ket .= $hilang ? ' · tidak ditemukan ' . ($diperiksa - $ditemukan) . ' unit (' . implode(', ', $hilang) . ')' : ' · seluruh barang ditemukan';
        $ket .= ' · dikonfirmasi PIC proyek · bukan pengembalian; saldo dan kondisi barang tidak berubah';
        catat_riwayat_proyek('Recheck Lapangan', $proyek['kode'] . ' · Recheck lapangan', $ket);
        return ['status' => 'ok', 'diperiksa' => $diperiksa, 'ditemukan' => $ditemukan, 'waktu' => $waktu];
    });
    if ($hasil['status'] === 'ok') {
        indeks_recheck(true);
    }
    return $hasil;
}
