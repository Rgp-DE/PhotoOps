<?php
// Uji FIX-06: kehilangan perlengkapan Studio (catat kehilangan, blokir unit Hilang, saldo fisik vs kewajiban, penyelesaian
// Super Admin, pemulihan barang ditemukan, aturan penyelesaian proyek, hak akses, dan uji bersamaan).
// HANYA untuk database uji (nama berakhiran _test), karena uji ini menambah dan mengubah data:
//   PHOTOOPS_DB_NAME=photoops_si3_test php tests/uji_kehilangan.php
//
// - Proyek uji berawalan "UJIKH" (jadwal Januari 2028) dibuat sendiri; yang bertransaksi diarsipkan oleh
//   tests/bantu_bersihkan.php, sisanya dihapus.
// - Unit yang tetap Hilang di akhir uji (kasus diselesaikan tanpa barang ditemukan) sengaja dibiarkan: kondisi Hilang hanya
//   berubah lewat pemulihan, sama dengan aturan aplikasi. Database _test di-reset oleh tests/jalankan_uji.php --reset.
// Setiap request = proses PHP terpisah dengan session tertentu (= browser); uji bersamaan memakai dua proses sekaligus
// (masing-masing koneksi PostgreSQL sendiri) yang mulai pada saat yang sama.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('AKAR_UJI', dirname(__DIR__));
define('FOLDER_SESI', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'photoops_ujikh_sesi');
require __DIR__ . '/tanggal_uji.php';
require __DIR__ . '/bantu_sidik_uji.php'; // FIX-10 F-05: sidik kata sandi untuk session uji

// Mode anak: satu request halaman, hasilnya dicetak sebagai JSON.
if (($argv[1] ?? '') === '--permintaan') {
    $r = json_decode(stream_get_contents(STDIN), true);
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
    ini_set('session.save_path', FOLDER_SESI);
    session_name('photoops');
    session_id($r['sid']);
    session_start();
    if ($r['user_id'] === null) {
        unset($_SESSION['user_id']);
    } else {
        $_SESSION['user_id'] = $r['user_id'];
        $_SESSION['_sidik'] = sidik_uji($_SESSION['user_id']);
    }
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    unset($_SESSION['flash']);
    if ($r['post'] !== null) {
        unset($_SESSION['_form']);
    }
    $_SERVER['REQUEST_METHOD'] = $r['post'] === null ? 'GET' : 'POST';
    $_SERVER['SCRIPT_FILENAME'] = AKAR_UJI . '/' . $r['halaman'];
    $_SERVER['SCRIPT_NAME'] = '/photoops/' . $r['halaman'];
    $_SERVER['REQUEST_URI'] = '/photoops/' . $r['halaman'] . ($r['get'] ? '?' . http_build_query($r['get']) : '');
    $_GET = $r['get'];
    $_POST = $r['post'] ?? [];
    if ($r['post'] !== null && $r['csrf'] !== false) {
        $_POST['csrf'] = $r['csrf'] === true ? $_SESSION['csrf'] : $r['csrf'];
    }
    ob_start();
    register_shutdown_function(function () {
        register_shutdown_function(function () {
            $html = '';
            while (ob_get_level() > 0) {
                $html = ob_get_clean() . $html;
            }
            echo "\n@@HASIL@@" . json_encode(['flash' => $_SESSION['flash'] ?? [], 'form' => $_SESSION['_form'] ?? null, 'html' => $html],
                JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        });
    });
    chdir(dirname($_SERVER['SCRIPT_FILENAME']));
    require $_SERVER['SCRIPT_FILENAME'];
    exit;
}

// Mode anak: memanggil logika langsung (uji bersamaan). argv[2] = nama aksi, argv terakhir = waktu mulai (microtime) agar
// dua proses mulai bersamaan setelah keduanya selesai memuat aplikasi dan membuka koneksi.
if (($argv[1] ?? '') === '--fungsi') {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
    ini_set('session.save_path', FOLDER_SESI);
    session_name('photoops');
    session_id('fungsi' . getmypid() . mt_rand());
    session_start();
    require AKAR_UJI . '/includes/bootstrap.php';
    restore_exception_handler();
    $_SESSION['user_id'] = 1;
    $_SESSION['_sidik'] = sidik_uji($_SESSION['user_id']);
    $arg = array_slice($argv, 2);
    $mulai = (float) array_pop($arg);
    sql_satu('SELECT 1 AS siap');
    while (microtime(true) < $mulai) {
        usleep(2000);
    }
    try {
        switch ($arg[0]) {
            case 'catat':
                $h = catat_kehilangan((int) $arg[1], (int) $arg[2], 'UJIKH bersamaan: barang tidak ditemukan di lokasi acara');
                break;
            case 'kembali':
                $proyek = cari_proyek((int) $arg[1]);
                $a = cari_alokasi((int) $arg[2]);
                $serah = serah_alokasi((int) $arg[2]);
                $h = catat_pengembalian($proyek, [['alokasi' => $a, 'per_kondisi' => ['Baik' => 1, 'Maintenance' => 0, 'Rusak' => 0],
                    'trx_asal' => (int) $serah['trx_keluar']]], null, $arg[3], '');
                break;
            case 'pulihkan':
                $h = pulihkan_kehilangan((int) $arg[1], $arg[2], $arg[3], 'UJIKH bersamaan: ditemukan');
                break;
            case 'selesaikan':
                $h = selesaikan_kehilangan((int) $arg[1], 'UJIKH bersamaan: diputuskan tidak ditemukan');
                break;
            case 'keluar':
                // Langsung ke logika barang keluar (tanpa gerbang halaman): argv proyek_id, alokasi_id.
                $h = catat_barang_keluar(cari_proyek((int) $arg[1]), [['alokasi' => cari_alokasi((int) $arg[2]), 'jumlah' => 1]], cari_pengguna(3),
                    sekarang(), '');
                break;
            case 'batalkan':
                // Ubah status proyek menjadi Dibatalkan lewat logika yang sama dengan form (data lain tetap).
                $p = cari_proyek((int) $arg[1]);
                $isi = array_intersect_key($p, array_flip(['nama', 'klien', 'lokasi', 'mulai', 'selesai', 'deadline_persiapan', 'pic_id', 'catatan']));
                $h = ubah_proyek((int) $arg[1], ['status' => 'Dibatalkan'] + $isi);
                break;
            case 'alokasi_studio':
                $h = tambah_alokasi((int) $arg[1], (int) $arg[2], ['sumber' => 'Studio', 'perlengkapan_id' => (int) $arg[3], 'nama_barang' => '',
                    'vendor' => '', 'pemilik_id' => null, 'jumlah' => 1, 'status' => 'Dikonfirmasi', 'catatan' => '']);
                break;
            default:
                $h = ['status' => 'aksi_tidak_dikenal'];
        }
        echo json_encode($h['status']);
    } catch (PDOException $e) {
        echo json_encode('GAGAL_PDO:' . $e->getCode());
    } catch (Throwable $e) {
        echo json_encode('GALAT:' . get_class($e) . ':' . $e->getMessage());
    }
    exit;
}

// ---------------------------------------------------------------------------------------------
// Mode utama
// ---------------------------------------------------------------------------------------------
date_default_timezone_set('Asia/Jakarta');
$k = require AKAR_UJI . '/config/database.local.php';
if (getenv('PHOTOOPS_DB_NAME')) {
    $k['dbname'] = getenv('PHOTOOPS_DB_NAME');
}
if (!preg_match('/_test$/', $k['dbname'])) {
    echo "[BERHENTI] Uji ini mengubah data. Jalankan dengan PHOTOOPS_DB_NAME=photoops_si3_test (sekarang: {$k['dbname']}).\n";
    exit(1);
}
$pdo = new PDO("pgsql:host={$k['host']};port={$k['port']};dbname={$k['dbname']}", $k['user'], $k['password'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
if ($pdo->query('SELECT current_database()')->fetchColumn() !== $k['dbname']) {
    echo "[BERHENTI] Koneksi bukan ke {$k['dbname']}.\n";
    exit(1);
}

function satu(string $sql, array $p = [])
{
    global $pdo;
    $s = $pdo->prepare($sql);
    $s->execute($p);
    return $s->fetchColumn();
}

function semua(string $sql, array $p = []): array
{
    global $pdo;
    $s = $pdo->prepare($sql);
    $s->execute($p);
    return $s->fetchAll();
}

function jalankan(string $sql, array $p = []): void
{
    global $pdo;
    $pdo->prepare($sql)->execute($p);
}

require __DIR__ . '/bantu_bersihkan.php';
function bersihkan(): void
{
    arsipkan_proyek_uji('UJIKH');
}
bersihkan();
register_shutdown_function('bersihkan');
define('RIWAYAT_AWAL', (int) satu('SELECT COALESCE(MAX(id), 0) FROM riwayat_aktivitas'));
if (!is_dir(FOLDER_SESI)) {
    mkdir(FOLDER_SESI);
}
foreach (glob(FOLDER_SESI . '/sess_*') as $lama) {
    unlink($lama);
}

$lulus = 0;
$gagal = 0;
function cek(string $nama, bool $hasil, string $info = ''): void
{
    global $lulus, $gagal;
    echo ($hasil ? '[LULUS] ' : '[GAGAL] ') . $nama . ($info !== '' ? ' — ' . $info : '') . PHP_EOL;
    $hasil ? $lulus++ : $gagal++;
}

function proses_anak(array $arg): array
{
    $perintah = array_merge([PHP_BINARY, __FILE__], $arg);
    return [proc_open($perintah, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipa, AKAR_UJI, getenv()), $pipa];
}

function minta(string $sid, ?int $user, string $halaman, array $get = [], ?array $post = null, $csrf = true): array
{
    $post = form_jadwal($post);
    [$proses, $pipa] = proses_anak(['--permintaan']);
    fwrite($pipa[0], json_encode(['sid' => $sid, 'user_id' => $user, 'halaman' => $halaman, 'get' => $get, 'post' => $post, 'csrf' => $csrf]));
    fclose($pipa[0]);
    $keluar = stream_get_contents($pipa[1]);
    $galat = stream_get_contents($pipa[2]);
    proc_close($proses);
    $pos = strrpos($keluar, '@@HASIL@@');
    $hasil = $pos === false ? ['flash' => [], 'form' => null, 'html' => ''] : json_decode(substr($keluar, $pos + 9), true);
    $hasil['mentah'] = ($pos === false ? $keluar : substr($keluar, 0, $pos)) . $galat;
    $hasil['pesan'] = implode(' | ', array_column($hasil['flash'], 'pesan'));
    $hasil['galat'] = implode(' | ', $hasil['form']['galat'] ?? []);
    return $hasil;
}

// Dua pemanggilan logika di dua proses (dua koneksi PostgreSQL) yang mulai pada saat yang sama. Hasil: [status A, status B].
// $tunda_a (detik): proses A mulai sekian lebih lambat, untuk menguji urutan sebaliknya (B lebih dulu).
function paralel(array $arg_a, array $arg_b, float $tunda_a = 0.0): array
{
    $mulai = microtime(true) + 1.5;
    $pr = [proses_anak(array_merge(['--fungsi'], $arg_a, [(string) ($mulai + $tunda_a)])), proses_anak(array_merge(['--fungsi'], $arg_b, [(string) $mulai]))];
    $hasil = [];
    foreach ($pr as [$proses, $pipa]) {
        fclose($pipa[0]);
        $hasil[] = (string) json_decode(trim(stream_get_contents($pipa[1]) . stream_get_contents($pipa[2])), true);
        proc_close($proses);
    }
    return $hasil;
}

// Satu pemanggilan logika di proses terpisah (tanpa halaman). Hasil: status.
function fungsi(array $arg): string
{
    [$proses, $pipa] = proses_anak(array_merge(['--fungsi'], $arg, ['0']));
    fclose($pipa[0]);
    $hasil = (string) json_decode(trim(stream_get_contents($pipa[1]) . stream_get_contents($pipa[2])), true);
    proc_close($proses);
    return $hasil;
}

function bersih(array $h): bool
{
    return !preg_match('/(Warning|Notice|Deprecated|Fatal error|Uncaught|Parse error)\b|Layanan database PhotoOps sedang tidak tersedia/', $h['html'] . $h['mentah']);
}

const SA = 1, PI = 2, RIZKY = 3, NINA = 7;
$L = 'pages/proyek.php';
$D = 'pages/proyek-detail.php';
$S = 'pages/serah-terima.php';
$P = 'pages/perlengkapan.php';

function buat_proyek_uji(string $nama, string $tanggal): int
{
    global $L, $D;
    $sebelum = date('Y-m-d', strtotime($tanggal . ' -1 day'));
    minta('admin', SA, $L, [], ['aksi' => 'simpan_proyek', 'id' => '', 'nama' => $nama, 'klien' => 'Klien Uji', 'lokasi' => 'Malang',
        'mulai' => $tanggal . 'T08:00', 'selesai' => $tanggal . 'T17:00', 'deadline_persiapan' => $sebelum . 'T20:00', 'pic_id' => (string) RIZKY,
        'status' => 'Dijadwalkan', 'catatan' => '']);
    $pid = (int) satu('SELECT id FROM proyek WHERE nama = :n', ['n' => $nama]);
    minta('admin', SA, $D, ['id' => (string) $pid], ['aksi' => 'tambah_anggota', 'pengguna_id' => (string) NINA]);
    return $pid;
}

function proyek_db(int $pid): array
{
    return semua("SELECT id, kode, nama, klien, lokasi, status, pic_id, catatan, TO_CHAR(mulai, 'YYYY-MM-DD HH24:MI') AS mulai,
                  TO_CHAR(selesai, 'YYYY-MM-DD HH24:MI') AS selesai, TO_CHAR(deadline_persiapan, 'YYYY-MM-DD HH24:MI') AS deadline
                  FROM proyek WHERE id = :p", ['p' => $pid])[0];
}

function ubah_status_proyek(int $pid, string $status, int $user = SA, string $sid = 'admin'): array
{
    global $D;
    $p = proyek_db($pid);
    $t = fn ($w) => str_replace(' ', 'T', $w);
    return minta($sid, $user, $D, ['id' => (string) $pid], ['aksi' => 'simpan_proyek', 'id' => (string) $pid, 'nama' => $p['nama'], 'klien' => $p['klien'],
        'lokasi' => $p['lokasi'], 'mulai' => $t($p['mulai']), 'selesai' => $t($p['selesai']), 'deadline_persiapan' => $t($p['deadline']),
        'pic_id' => (string) $p['pic_id'], 'status' => $status, 'catatan' => $p['catatan']]);
}

function kebutuhan_uji(int $pid, string $nama, int $kategori): int
{
    global $D;
    minta('admin', SA, $D, ['id' => (string) $pid], ['aksi' => 'simpan_kebutuhan', 'id' => '', 'acuan' => '', 'kategori_id' => (string) $kategori, 'jumlah' => '1']);
    $kid = (int) satu('SELECT id FROM kebutuhan_proyek WHERE proyek_id = :p ORDER BY id DESC LIMIT 1', ['p' => $pid]);
    jalankan('UPDATE kebutuhan_proyek SET nama = :n WHERE id = :k', ['n' => $nama, 'k' => $kid]);
    return $kid;
}

function alokasi_studio(int $pid, int $kid, int $unit): array
{
    global $D;
    $h = minta('admin', SA, $D, ['id' => (string) $pid], ['aksi' => 'tambah_alokasi', 'kebutuhan_id' => (string) $kid, 'sumber' => 'Studio',
        'perlengkapan_id' => (string) $unit, 'nama_barang' => '', 'vendor' => '', 'pemilik_id' => '', 'jumlah' => '1', 'status' => 'Dikonfirmasi', 'catatan' => '']);
    return [(int) satu("SELECT id FROM alokasi_barang WHERE kebutuhan_id = :k AND status <> 'Dibatalkan' ORDER BY id DESC LIMIT 1", ['k' => $kid]),
        $h['pesan'] . $h['galat']];
}

function pilihan_unit(int $pid, int $kid): string
{
    global $D;
    $h = minta('admin', SA, $D, ['id' => (string) $pid, 'tab' => 'kebutuhan']);
    return preg_match('/<select id="dialog-alokasi-' . $kid . '-unit".*?<\/select>/s', $h['html'], $m) ? $m[0] : '';
}

function ada_opsi(string $select, int $unit_id): bool
{
    return str_contains($select, '<option value="' . $unit_id . '"');
}

function baris_unit(string $kode, array $saring = []): string
{
    global $P;
    $h = minta('admin', SA, $P, ['tab' => 'unit'] + $saring);
    return preg_match('/<tr>\s*<td data-label="Unit">\s*<strong>' . preg_quote($kode, '/') . '<\/strong>.*?<\/tr>/s', $h['html'], $m) ? $m[0] : '';
}

function siapkan_proyek_uji(int $pid): void
{
    global $D;
    jalankan("DELETE FROM kebutuhan_proyek k WHERE k.proyek_id = :p
              AND NOT EXISTS (SELECT 1 FROM alokasi_barang a WHERE a.kebutuhan_id = k.id AND a.status <> 'Dibatalkan')", ['p' => $pid]);
    $aids = array_column(semua("SELECT a.id FROM alokasi_barang a JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id
                                WHERE k.proyek_id = :p AND a.status <> 'Dibatalkan'", ['p' => $pid]), 'id');
    minta('admin', SA, $D, ['id' => (string) $pid], ['aksi' => 'simpan_persiapan', 'diperiksa' => array_map('strval', $aids)]);
    minta('admin', SA, $D, ['id' => (string) $pid], ['aksi' => 'konfirmasi_persiapan', 'proyek_id' => (string) $pid, 'konfirmasi' => '1']);
}

function waktu_kini(): string
{
    return TANGGAL_UJI . 'T' . date('H:i');
}

function keluarkan(int $pid, array $aids): array
{
    global $S;
    $jumlah = [];
    foreach ($aids as $a) {
        $jumlah[$a] = '1';
    }
    return minta('admin', SA, $S, [], ['aksi' => 'checkout', 'proyek_id' => (string) $pid, 'alokasi' => array_map('strval', $aids), 'jumlah' => $jumlah,
        'penerima_id' => (string) RIZKY, 'waktu' => waktu_kini(), 'catatan' => '', 'konfirmasi' => '1']);
}

function kembalikan(int $pid, array $aids, string $kondisi = 'Baik', int $user = SA, string $sid = 'admin'): array
{
    global $S;
    $saldo = $k = [];
    foreach ($aids as $a) {
        $saldo[$a] = '1';
        $k[$a] = $kondisi;
    }
    return minta($sid, $user, $S, [], ['aksi' => 'checkin', 'proyek_id' => (string) $pid, 'alokasi' => array_map('strval', $aids), 'saldo' => $saldo,
        'kondisi' => $k, 'jumlah' => [], 'penyerah_id' => (string) NINA, 'waktu' => waktu_kini(), 'catatan' => $kondisi === 'Baik' ? '' : 'UJIKH kembali ' . $kondisi,
        'konfirmasi' => '1']);
}

function catat_hilang(int $pid, int $aid, string $kronologi = 'UJIKH: tas kamera tertinggal di lokasi acara, sudah dicari panitia', int $user = SA, string $sid = 'admin', string $konfirmasi = '1', $csrf = true): array
{
    global $S;
    return minta($sid, $user, $S, [], ['aksi' => 'catat_kehilangan', 'proyek_id' => (string) $pid, 'alokasi_id' => (string) $aid, 'kronologi' => $kronologi,
        'konfirmasi' => $konfirmasi], $csrf);
}

function selesaikan_hilang(int $ins, string $catatan = 'UJIKH: pencarian 7 hari tidak berhasil, penggantian ditanggung klien', int $user = SA, string $sid = 'admin', string $konfirmasi = '1'): array
{
    global $P;
    return minta($sid, $user, $P, ['tab' => 'insiden'], ['aksi' => 'selesaikan_kehilangan', 'id' => (string) $ins, 'catatan' => $catatan, 'konfirmasi' => $konfirmasi]);
}

function pulihkan_hilang(int $ins, string $kondisi, int $user = SA, string $sid = 'admin', ?string $waktu = null, string $catatan = '', string $konfirmasi = '1'): array
{
    global $P;
    return minta($sid, $user, $P, ['tab' => 'insiden'], ['aksi' => 'pulihkan_kehilangan', 'id' => (string) $ins, 'kondisi' => $kondisi,
        'waktu' => $waktu ?? waktu_kini(), 'catatan' => $catatan, 'konfirmasi' => $konfirmasi]);
}

function saldo(int $aid): array
{
    $b = semua('SELECT jumlah_keluar, jumlah_kembali, sisa, hilang_ditangani, hilang_selesai, sisa_kewajiban FROM v_saldo_alokasi WHERE alokasi_id = :a', ['a' => $aid]);
    return $b ? array_map('intval', $b[0]) : [];
}

function saldo_proyek(int $pid): array
{
    return array_map('intval', semua('SELECT COALESCE(SUM(jumlah_keluar), 0) AS keluar, COALESCE(SUM(jumlah_kembali), 0) AS kembali, COALESCE(SUM(sisa), 0) AS sisa,
        COALESCE(SUM(hilang_ditangani), 0) AS ditangani, COALESCE(SUM(hilang_selesai), 0) AS selesai, COALESCE(SUM(sisa_kewajiban), 0) AS kewajiban,
        COUNT(*) FILTER (WHERE sisa < 0 OR sisa_kewajiban < 0) AS negatif FROM v_saldo_alokasi WHERE proyek_id = :p', ['p' => $pid])[0]);
}

function insiden_hilang(int $aid): array
{
    return semua("SELECT i.id, i.kode, i.status, i.hasil, i.pelapor_id, i.diselesaikan_oleh, i.catatan_selesai, i.deskripsi, i.detail_id, i.proyek_id,
                         i.diselesaikan_pada IS NOT NULL AS ada_waktu_selesai
                  FROM laporan_insiden i JOIN detail_transaksi d ON d.id = i.detail_id WHERE i.jenis = 'Hilang' AND d.alokasi_id = :a ORDER BY i.id", ['a' => $aid]);
}

function kondisi_unit(int $u): string
{
    return (string) satu('SELECT kondisi FROM perlengkapan WHERE id = :u', ['u' => $u]);
}

function jumlah_trx(int $pid, string $jenis): int
{
    return (int) satu('SELECT COUNT(*) FROM transaksi_barang WHERE proyek_id = :p AND jenis = :j', ['p' => $pid, 'j' => $jenis]);
}

function riwayat_baru(string $aksi, string $like): int
{
    return (int) satu('SELECT COUNT(*) FROM riwayat_aktivitas WHERE aksi = :a AND keterangan LIKE :k AND id > :awal',
        ['a' => $aksi, 'k' => $like, 'awal' => RIWAYAT_AWAL]);
}

function kembali_db(int $pid, int $aid): int
{
    return (int) satu("SELECT COUNT(*) FROM detail_transaksi d JOIN transaksi_barang t ON t.id = d.transaksi_id
                       WHERE t.proyek_id = :p AND t.jenis = 'Kembali' AND d.alokasi_id = :a", ['p' => $pid, 'a' => $aid]);
}

// Baris <li> unit pada daftar Pengembalian (Serah Terima).
function baris_kembali(string $html, int $aid): string
{
    return preg_match('/<li data-saldo-alokasi="' . $aid . '".*?<\/li>/s', $html, $m) ? $m[0] : '';
}

// Baris <tr> laporan insiden di Perlengkapan › Insiden.
function baris_insiden(string $html, int $ins): string
{
    return preg_match('/<tr id="insiden-' . $ins . '".*?<\/tr>/s', $html, $m) ? $m[0] : '';
}

echo "Database uji: {$k['dbname']}\n\n== Persiapan data uji\n";
$kamera = unit_bebas_uji(1, 14);
if (count($kamera) < 14) {
    echo "[BERHENTI] Database uji tidak punya 14 unit Kamera yang bebas.\n";
    exit(1);
}
$U = array_map(fn ($u) => (int) $u['id'], $kamera);
$KD = array_column($kamera, 'kode_unit');

// Proyek Alfa: 5 unit keluar (skenario 5 keluar / 4 kembali / 1 hilang). Unit ke-6 hanya dialokasikan (tidak keluar).
$pA = buat_proyek_uji('UJIKH Alfa', '2028-01-10');
$aA = [];
for ($i = 0; $i < 5; $i++) {
    $kid = kebutuhan_uji($pA, 'UJIKH Kamera A' . ($i + 1), 1);
    [$aA[$i]] = alokasi_studio($pA, $kid, $U[$i]);
}
siapkan_proyek_uji($pA);
$h = keluarkan($pA, $aA);
$pB = buat_proyek_uji('UJIKH Beta', '2028-01-17');
$kB6 = kebutuhan_uji($pB, 'UJIKH Kamera B6', 1);
[$aB6] = alokasi_studio($pB, $kB6, $U[5]);
cek('K00 data uji: proyek Alfa dengan 5 unit Studio keluar, proyek Beta dengan 1 alokasi belum keluar',
    jumlah_trx($pA, 'Keluar') === 1 && saldo_proyek($pA)['keluar'] === 5 && saldo_proyek($pA)['sisa'] === 5 && $aB6 > 0, $h['pesan'] . $h['galat']);

echo "\n== A. Catat kehilangan (FIX-06C)\n";
$h = minta('admin', SA, $S);
$li1 = baris_kembali($h['html'], $aA[0]);
cek('K01a Serah Terima menampilkan aksi "Catat kehilangan" pada unit Studio yang sedang keluar (Super Admin)',
    str_contains($li1, 'data-buka="dialog-kehilangan"') && str_contains($li1, 'Catat kehilangan') && bersih($h), substr($li1, 0, 300));
cek('K01b dialog berisi kode unit, proyek, transaksi keluar, PIC (diisi dari tombol), kronologi wajib, dan teks konfirmasi yang diminta',
    str_contains($li1, $KD[0]) && str_contains($li1, 'UJIKH Alfa') && str_contains($li1, 'TRX-') && str_contains($li1, '&quot;_pic&quot;')
    && str_contains($h['html'], 'name="kronologi"') && str_contains($h['html'], 'Perlengkapan akan dicatat sebagai hilang dan tidak dapat dialokasikan kembali sampai ditemukan serta diperiksa. Lanjutkan?'));
$h = minta('petugas', PI, $S);
cek('K01c Petugas Inventaris juga melihat aksi "Catat kehilangan"', str_contains(baris_kembali($h['html'], $aA[0]), 'Catat kehilangan'));
$h = minta('rizky', RIZKY, $S);
cek('K02a User/Kru tidak bisa membuka Serah Terima', !str_contains($h['html'], 'Catat kehilangan') && str_contains($h['pesan'], 'tidak termasuk hak akses'), $h['pesan']);
$h = catat_hilang($pA, $aA[0], 'UJIKH: dilaporkan oleh kru tanpa hak', RIZKY, 'rizky');
cek('K02b User/Kru tidak bisa mencatat kehilangan lewat POST langsung (backend menolak)', !insiden_hilang($aA[0]) && kondisi_unit($U[0]) === 'Baik', $h['pesan']);
$h = catat_hilang($pA, $aA[0], 'UJIKH: tanpa token CSRF', SA, 'admin', '1', false);
cek('K03 tanpa token CSRF ditolak', !insiden_hilang($aA[0]) && str_contains($h['pesan'], 'kedaluwarsa'), $h['pesan']);
$h = catat_hilang($pA, $aA[0], 'hilang');
cek('K04a kronologi kurang dari 10 karakter ditolak, dialog dibuka lagi dengan pesan', !insiden_hilang($aA[0]) && str_contains($h['galat'], 'kronologi')
    && ($h['form']['modal'] ?? '') === 'dialog-kehilangan', $h['galat']);
$h = catat_hilang($pA, $aA[0], 'UJIKH: kronologi lengkap tetapi tidak dicentang', SA, 'admin', '');
cek('K04b tanpa centang konfirmasi ditolak', !insiden_hilang($aA[0]) && str_contains($h['galat'], 'Centang pernyataan'), $h['galat']);
$h = catat_hilang($pB, $aA[0]);
cek('K05 alokasi milik proyek lain ditolak', !insiden_hilang($aA[0]) && str_contains($h['pesan'], 'bukan milik proyek'), $h['pesan']);
$h = catat_hilang($pB, $aB6);
cek('K06 unit yang belum keluar tidak bisa dicatat hilang (tidak ada laporan, kondisi tetap Baik)', !insiden_hilang($aB6) && kondisi_unit($U[5]) === 'Baik'
    && str_contains($h['pesan'], 'belum pernah tercatat keluar'), $h['pesan']);

$trx_kembali_awal = jumlah_trx($pA, 'Kembali');
$h = catat_hilang($pA, $aA[0], 'UJIKH: tas kamera tertinggal di gedung acara, sudah dicari bersama panitia', PI, 'petugas');
$ins1 = insiden_hilang($aA[0]);
$detail_keluar = (int) satu("SELECT d.id FROM detail_transaksi d JOIN transaksi_barang t ON t.id = d.transaksi_id WHERE t.jenis = 'Keluar' AND d.alokasi_id = :a", ['a' => $aA[0]]);
cek('K07a Petugas Inventaris mencatat kehilangan: satu laporan jenis Hilang, merujuk rincian barang keluar, pelapor dari sesi',
    count($ins1) === 1 && (int) $ins1[0]['detail_id'] === $detail_keluar && (int) $ins1[0]['pelapor_id'] === PI && $ins1[0]['status'] === 'Dilaporkan'
    && (int) $ins1[0]['proyek_id'] === $pA && $ins1[0]['hasil'] === null && str_contains($h['pesan'], 'dicatat hilang'), $h['pesan'] . $h['galat']);
cek('K07b deskripsi memuat kronologi, proyek, dan transaksi keluar', $ins1 && str_contains($ins1[0]['deskripsi'], 'tas kamera tertinggal')
    && str_contains($ins1[0]['deskripsi'], 'UJIKH Alfa') && str_contains($ins1[0]['deskripsi'], 'TRX-'));
cek('K07c kondisi unit menjadi Hilang; tidak ada transaksi Kembali yang dibuat', kondisi_unit($U[0]) === 'Hilang' && jumlah_trx($pA, 'Kembali') === $trx_kembali_awal);
cek('K07d saldo: sisa fisik tetap 1, hilang ditangani 1, kewajiban tetap 1', saldo($aA[0]) === ['jumlah_keluar' => 1, 'jumlah_kembali' => 0, 'sisa' => 1,
    'hilang_ditangani' => 1, 'hilang_selesai' => 0, 'sisa_kewajiban' => 1], json_encode(saldo($aA[0])));
cek('K07e riwayat Insiden mencatat kondisi Baik -> Hilang', (int) satu("SELECT COUNT(*) FROM riwayat_aktivitas WHERE aksi = 'Insiden' AND lama = 'Baik' AND baru = 'Hilang'
    AND keterangan LIKE :k AND id > :awal", ['k' => $ins1[0]['kode'] . '%', 'awal' => RIWAYAT_AWAL]) === 1);
$h = catat_hilang($pA, $aA[0]);
cek('K08 laporan kedua untuk barang keluar yang sama ditolak (tidak dobel)', count(insiden_hilang($aA[0])) === 1 && str_contains($h['pesan'], 'sudah dilaporkan hilang'), $h['pesan']);

echo "\n== B. Unit Hilang tidak pernah tampak tersedia (FIX-06A/B)\n";
$baris = baris_unit($KD[0]);
cek('K09a inventaris: badge kondisi Hilang merah, pemakaian Tidak Tersedia, unit tetap tampil', str_contains($baris, '<td data-label="Kondisi"><span class="badge badge-merah">Hilang</span>')
    && str_contains($baris, 'Tidak Tersedia'), substr($baris, 0, 400));
cek('K09b inventaris: konteks proyek, status penanganan, dan tautan ke laporan insiden', str_contains($baris, 'Hilang saat UJIKH Alfa') && str_contains($baris, $ins1[0]['kode'] . ' dalam penanganan')
    && str_contains($baris, 'tab=insiden#insiden-' . $ins1[0]['id']));
cek('K09c saringan Kondisi = Hilang menampilkan unit ini; Kondisi = Baik tidak', baris_unit($KD[0], ['kondisi' => 'Hilang']) !== '' && baris_unit($KD[0], ['kondisi' => 'Baik']) === '');
cek('K09d saringan Pemakaian = Tersedia tidak memuat unit Hilang', baris_unit($KD[0], ['status' => 'Tersedia']) === '');
$h = minta('admin', SA, $P, ['tab' => 'unit']);
cek('K09e KPI "Tidak tersedia" menyebut hilang', str_contains($h['html'], 'Maintenance, rusak, hilang, atau nonaktif') && str_contains($h['html'], 'data-kpi-unit-hilang'));
$kG = kebutuhan_uji($pB, 'UJIKH Kamera B-ganti', 1);
cek('K10a dropdown alokasi tidak menawarkan unit Hilang', !ada_opsi(pilihan_unit($pB, $kG), $U[0]));
[$x, $m] = alokasi_studio($pB, $kG, $U[0]);
cek('K10b alokasi unit Hilang lewat POST langsung ditolak backend', $x === 0, $m);
$h = minta('admin', SA, $P, ['tab' => 'insiden']);
$sel = preg_match('/<select id="insiden-unit"[^>]*>(.*?)<\/select>/s', $h['html'], $m) ? $m[1] : '';
cek('K10c dialog lapor insiden tidak menawarkan unit Hilang (unit lain tetap ditawarkan)', $sel !== '' && !str_contains($sel, '<option value="' . $U[0] . '"')
    && str_contains($sel, '<option value="' . $U[1] . '"'));
$h = minta('admin', SA, $P, ['tab' => 'insiden'], ['aksi' => 'lapor_insiden', 'perlengkapan_id' => (string) $U[0], 'jenis' => 'Rusak', 'kondisi' => 'Rusak', 'proyek_id' => '', 'deskripsi' => 'UJIKH rusak saat hilang']);
cek('K10d laporan kerusakan manual untuk unit Hilang ditolak (kondisi tetap Hilang)', kondisi_unit($U[0]) === 'Hilang' && str_contains($h['galat'], 'tercatat hilang'), $h['galat'] . $h['pesan']);
$unit0 = semua('SELECT nama, merek, kategori_id, status_aktif, catatan FROM perlengkapan WHERE id = :u', ['u' => $U[0]])[0];
$h = minta('admin', SA, $P, ['tab' => 'unit'], ['aksi' => 'simpan_unit', 'id' => (string) $U[0], 'nama' => $unit0['nama'], 'merek' => $unit0['merek'], 'kondisi' => 'Baik', 'status_aktif' => 'Aktif', 'catatan' => '']);
cek('K11a form unit tidak bisa mengubah Hilang menjadi Baik', kondisi_unit($U[0]) === 'Hilang' && str_contains($h['galat'], 'Barang ditemukan'), $h['galat']);
$h = minta('admin', SA, $P, ['tab' => 'unit'], ['aksi' => 'simpan_unit', 'id' => (string) $U[0], 'nama' => $unit0['nama'], 'merek' => $unit0['merek'], 'kondisi' => 'Hilang', 'status_aktif' => 'Aktif', 'catatan' => 'UJIKH catatan unit hilang']);
cek('K11b data lain unit Hilang tetap bisa diubah (kondisi tetap Hilang)', kondisi_unit($U[0]) === 'Hilang' && satu('SELECT catatan FROM perlengkapan WHERE id = :u', ['u' => $U[0]]) === 'UJIKH catatan unit hilang', $h['galat'] . $h['pesan']);
$unit6 = semua('SELECT nama, merek FROM perlengkapan WHERE id = :u', ['u' => $U[6]])[0];
$h = minta('admin', SA, $P, ['tab' => 'unit'], ['aksi' => 'simpan_unit', 'id' => (string) $U[6], 'nama' => $unit6['nama'], 'merek' => $unit6['merek'], 'kondisi' => 'Hilang', 'status_aktif' => 'Aktif', 'catatan' => '']);
cek('K11c kondisi Hilang tidak bisa dipilih manual di form unit', kondisi_unit($U[6]) === 'Baik' && str_contains($h['galat'], 'Catat kehilangan'), $h['galat']);
jalankan("UPDATE alokasi_barang SET status = 'Dibatalkan' WHERE kebutuhan_id = :k", ['k' => $kG]);
jalankan('DELETE FROM kebutuhan_proyek WHERE id = :k', ['k' => $kG]);

// Reservasi lama: unit Hilang masih teralokasi di proyek lain (data sebelum FIX-06). Tidak dihapus otomatis.
$pC = buat_proyek_uji('UJIKH Gamma', '2028-01-24');
$aLama = alokasi_lama_uji($pC, 'UJIKH Kamera lama', $U[0]);
$baris = baris_unit($KD[0]);
cek('K12a reservasi lama unit Hilang tetap ada (tidak dihapus) dan inventaris memberi peringatan', satu('SELECT status FROM alokasi_barang WHERE id = :a', ['a' => $aLama]) === 'Dikonfirmasi'
    && str_contains($baris, 'Masih dialokasikan untuk UJIKH Gamma') && str_contains($baris, 'unit hilang, ganti atau batalkan alokasinya') && str_contains($baris, 'Tidak Tersedia'), substr($baris, 0, 600));
minta('admin', SA, $D, ['id' => (string) $pC], ['aksi' => 'simpan_persiapan', 'diperiksa' => [(string) $aLama]]);
$h = minta('admin', SA, $D, ['id' => (string) $pC, 'tab' => 'persiapan']);
cek('K12b checklist persiapan: alokasi unit Hilang tidak bisa dicentang dan diberi alasan', !(bool) satu('SELECT diperiksa FROM alokasi_barang WHERE id = :a', ['a' => $aLama])
    && str_contains($h['html'], 'data-alokasi-unit-hilang') && preg_match('/value="' . $aLama . '"[^>]*disabled/', $h['html']) === 1, '');
$h = minta('admin', SA, $D, ['id' => (string) $pC], ['aksi' => 'konfirmasi_persiapan', 'proyek_id' => (string) $pC, 'konfirmasi' => '1']);
cek('K12c persiapan tidak bisa dikonfirmasi', !satu('SELECT dikonfirmasi_pada FROM persiapan_proyek WHERE proyek_id = :p', ['p' => $pC]), $h['pesan']);
$h = keluarkan($pC, [$aLama]);
$r = fungsi(['keluar', (string) $pC, (string) $aLama]);
cek('K12d barang keluar unit Hilang ditolak oleh halaman dan oleh logika transaksi (dipanggil langsung)', jumlah_trx($pC, 'Keluar') === 0 && $r !== 'ok',
    $h['pesan'] . ' | logika: ' . $r);
$h = minta('admin', SA, $D, ['id' => (string) $pC], ['aksi' => 'batalkan_alokasi', 'id' => (string) $aLama]);
cek('K12e reservasi lama unit Hilang tetap bisa dibatalkan', satu('SELECT status FROM alokasi_barang WHERE id = :a', ['a' => $aLama]) === 'Dibatalkan', $h['pesan'] . $h['galat']);

$h = kembalikan($pA, [$aA[0]]);
cek('K13a pengembalian biasa unit yang dilaporkan hilang ditolak (arahkan ke "Barang ditemukan")', kembali_db($pA, $aA[0]) === 0 && str_contains($h['pesan'] . $h['galat'], 'tercatat hilang'), $h['pesan']);
$h = minta('admin', SA, $S);
cek('K13b daftar Pengembalian: unit Hilang diberi badge, status penanganan, dan tautan laporan; tidak ada di dialog Terima kembali',
    str_contains(baris_kembali($h['html'], $aA[0]), 'badge-merah">Hilang') && str_contains(baris_kembali($h['html'], $aA[0]), 'insiden-' . $ins1[0]['id'])
    && !str_contains($h['html'], 'data-kembali-alokasi="' . $aA[0] . '"') && str_contains($h['html'], 'data-kembali-alokasi="' . $aA[1] . '"'));
cek('K13c KPI Serah Terima menyebut unit yang dilaporkan hilang', str_contains($h['html'], 'data-kpi-hilang'));
$h = minta('admin', SA, $P, ['tab' => 'insiden'], ['aksi' => 'selesaikan_insiden', 'id' => (string) $ins1[0]['id'], 'kondisi_akhir' => 'Baik']);
cek('K13d tombol "Selesai" biasa tidak bisa menutup laporan kehilangan (kondisi tidak menjadi Baik)', insiden_hilang($aA[0])[0]['status'] === 'Dilaporkan'
    && kondisi_unit($U[0]) === 'Hilang' && str_contains($h['pesan'], 'laporan kehilangan'), $h['pesan']);
$h = minta('petugas', PI, $P, ['tab' => 'insiden'], ['aksi' => 'tangani_insiden', 'id' => (string) $ins1[0]['id']]);
cek('K13e laporan kehilangan bisa ditandai ditangani (pencarian), kondisi tetap Hilang', insiden_hilang($aA[0])[0]['status'] === 'Ditangani' && kondisi_unit($U[0]) === 'Hilang', $h['pesan']);

echo "\n== C. Saldo fisik vs kewajiban & penyelesaian proyek (FIX-06D)\n";
$h = kembalikan($pA, [$aA[1], $aA[2], $aA[3], $aA[4]]);
$sp = saldo_proyek($pA);
cek('K14a 5 keluar / 4 kembali / 1 hilang: keluar 5, kembali fisik 4, sisa fisik 1, hilang ditangani 1, kewajiban 1',
    $sp['keluar'] === 5 && $sp['kembali'] === 4 && $sp['sisa'] === 1 && $sp['ditangani'] === 1 && $sp['selesai'] === 0 && $sp['kewajiban'] === 1 && $sp['negatif'] === 0, json_encode($sp) . $h['pesan']);
$h = minta('admin', SA, $D, ['id' => (string) $pA, 'tab' => 'serah']);
cek('K14b detail proyek: Keluar 5 · kembali fisik 4 · belum kembali 0 · hilang ditangani 1 · hilang diselesaikan 0', bersih($h)
    && preg_match('/Keluar <strong>5<\/strong> · kembali fisik <strong>4<\/strong> · belum kembali <strong>0<\/strong> · hilang ditangani <strong[^>]*>1<\/strong> · hilang diselesaikan <strong>0<\/strong>/', $h['html']) === 1);
cek('K14c detail proyek: baris unit menampilkan badge Hilang dan status penanganan', preg_match('/<tr id="serah-' . $aA[0] . '">.*?badge-merah">Hilang.*?dalam penanganan.*?<\/tr>/s', $h['html']) === 1);
$h = ubah_status_proyek($pA, 'Selesai');
cek('K15 proyek tidak bisa ditandai Selesai selama kehilangan masih ditangani (alasan menyebut unit dan laporannya)', proyek_db($pA)['status'] !== 'Selesai'
    && str_contains($h['galat'], 'kehilangan masih ditangani') && str_contains($h['galat'], $KD[0] . ' (' . $ins1[0]['kode'] . ')'), $h['galat']);

echo "\n== D. Penyelesaian tanpa barang ditemukan (FIX-06E)\n";
$h = minta('petugas', PI, $P, ['tab' => 'insiden']);
$tr = baris_insiden($h['html'], $ins1[0]['id']);
cek('K16a Petugas Inventaris tidak melihat "Selesaikan kehilangan", tetapi melihat "Barang ditemukan"', $tr !== '' && !str_contains($tr, 'Selesaikan kehilangan') && str_contains($tr, 'Barang ditemukan')
    && !str_contains($h['html'], 'id="dialog-selesaikan-kehilangan"'));
$h = selesaikan_hilang($ins1[0]['id'], 'UJIKH: petugas mencoba menyelesaikan', PI, 'petugas');
cek('K16b Petugas Inventaris tidak bisa menyelesaikan kehilangan lewat POST langsung', insiden_hilang($aA[0])[0]['status'] === 'Ditangani' && str_contains($h['pesan'], 'tidak memiliki izin'), $h['pesan']);
$h = minta('admin', SA, $P, ['tab' => 'insiden']);
$tr = baris_insiden($h['html'], $ins1[0]['id']);
cek('K16c Super Admin melihat "Selesaikan kehilangan" dan "Barang ditemukan"; tombol "Selesai" biasa tidak ada', str_contains($tr, 'Selesaikan kehilangan') && str_contains($tr, 'Barang ditemukan')
    && !str_contains($tr, 'dialog-selesai-insiden') && bersih($h));
$h = selesaikan_hilang($ins1[0]['id'], 'singkat');
cek('K17a catatan keputusan wajib (minimal 10 karakter)', insiden_hilang($aA[0])[0]['status'] === 'Ditangani' && str_contains($h['galat'], 'dasar keputusan'), $h['galat']);
$h = selesaikan_hilang($ins1[0]['id'], 'UJIKH: catatan lengkap tanpa konfirmasi', SA, 'admin', '');
cek('K17b konfirmasi wajib', insiden_hilang($aA[0])[0]['status'] === 'Ditangani' && str_contains($h['galat'], 'Centang'), $h['galat']);
$h = selesaikan_hilang($ins1[0]['id']);
$ins1 = insiden_hilang($aA[0]);
cek('K18a Super Admin menyelesaikan: status Selesai, hasil Tidak Ditemukan, siapa/kapan/catatan tersimpan', $ins1[0]['status'] === 'Selesai' && $ins1[0]['hasil'] === 'Tidak Ditemukan'
    && (int) $ins1[0]['diselesaikan_oleh'] === SA && $ins1[0]['ada_waktu_selesai'] && str_contains($ins1[0]['catatan_selesai'], 'pencarian 7 hari'), $h['pesan']);
cek('K18b kondisi unit TETAP Hilang; tidak ada transaksi Kembali palsu', kondisi_unit($U[0]) === 'Hilang' && kembali_db($pA, $aA[0]) === 0);
cek('K18c saldo: sisa fisik tetap 1, hilang diselesaikan 1, kewajiban 0', saldo($aA[0]) === ['jumlah_keluar' => 1, 'jumlah_kembali' => 0, 'sisa' => 1,
    'hilang_ditangani' => 0, 'hilang_selesai' => 1, 'sisa_kewajiban' => 0], json_encode(saldo($aA[0])));
cek('K18d riwayat mencatat keputusan administratif', riwayat_baru('Insiden', $ins1[0]['kode'] . ' diselesaikan tanpa barang ditemukan%') === 1);
$h = selesaikan_hilang($ins1[0]['id']);
cek('K18e penyelesaian kedua ditolak', str_contains($h['pesan'], 'sudah selesai'), $h['pesan']);
$h = minta('admin', SA, $S);
cek('K19a unit yang kasusnya diselesaikan tidak lagi tampil sebagai barang di luar', baris_kembali($h['html'], $aA[0]) === '');
$baris = baris_unit($KD[0]);
cek('K19b inventaris: tetap Hilang dan Tidak Tersedia, keterangan "diselesaikan tanpa barang ditemukan"', str_contains($baris, 'badge-merah">Hilang') && str_contains($baris, 'Tidak Tersedia')
    && str_contains($baris, 'diselesaikan tanpa barang ditemukan'));
$h = ubah_status_proyek($pA, 'Selesai');
cek('K20 setelah kehilangan diselesaikan dan unit lain kembali, proyek bisa ditandai Selesai', proyek_db($pA)['status'] === 'Selesai', $h['galat'] . $h['pesan']);
$h = minta('admin', SA, $D, ['id' => (string) $pA, 'tab' => 'serah']);
cek('K20b detail proyek: hilang ditangani 0 · hilang diselesaikan 1', preg_match('/belum kembali <strong>0<\/strong> · hilang ditangani <strong[^>]*>0<\/strong> · hilang diselesaikan <strong>1<\/strong>/', $h['html']) === 1);

echo "\n== E. Barang ditemukan SETELAH kasus diselesaikan, proyek Selesai (FIX-06F skenario B)\n";
$h = minta('rizky', RIZKY, $P, ['tab' => 'insiden'], ['aksi' => 'pulihkan_kehilangan', 'id' => (string) $ins1[0]['id'], 'kondisi' => 'Baik', 'waktu' => waktu_kini(), 'catatan' => '', 'konfirmasi' => '1']);
cek('K21a User/Kru tidak bisa mencatat barang ditemukan', kondisi_unit($U[0]) === 'Hilang' && kembali_db($pA, $aA[0]) === 0, $h['pesan']);
$h = pulihkan_hilang($ins1[0]['id'], 'Baik', PI, 'petugas', TANGGAL_UJI . 'T00:00');
cek('K21b waktu diterima sebelum barang keluar/laporan ditolak', kembali_db($pA, $aA[0]) === 0 && str_contains($h['galat'], 'tidak boleh sebelum'), $h['galat']);
$h = pulihkan_hilang($ins1[0]['id'], 'Baik', PI, 'petugas', '2030-01-01T10:00');
cek('K21c waktu di masa depan ditolak', kembali_db($pA, $aA[0]) === 0 && str_contains($h['galat'], 'melewati saat ini'), $h['galat']);
$h = pulihkan_hilang($ins1[0]['id'], 'Hilang', PI, 'petugas');
cek('K21d kondisi hasil pemeriksaan harus Baik/Maintenance/Rusak (tidak bisa Hilang)', kembali_db($pA, $aA[0]) === 0 && str_contains($h['galat'], 'Pilih kondisi'), $h['galat']);
$h = pulihkan_hilang($ins1[0]['id'], 'Baik', PI, 'petugas', null, '', '');
cek('K21e konfirmasi penerimaan fisik wajib', kembali_db($pA, $aA[0]) === 0 && str_contains($h['galat'], 'Centang'), $h['galat']);
$riw_awal = (int) satu('SELECT COALESCE(MAX(id), 0) FROM riwayat_aktivitas');
$h = pulihkan_hilang($ins1[0]['id'], 'Baik', PI, 'petugas', null, 'UJIKH ditemukan di gudang klien');
$ins1b = insiden_hilang($aA[0]);
cek('K22a Petugas Inventaris mencatat barang ditemukan: transaksi Kembali sah untuk alokasi asal, kondisi Baik', kembali_db($pA, $aA[0]) === 1
    && kondisi_unit($U[0]) === 'Baik' && str_contains($h['pesan'], 'ditemukan dan diterima kembali'), $h['pesan'] . $h['galat']);
cek('K22b hasil penyelesaian sebelumnya tetap (Tidak Ditemukan, penyelesai Super Admin) — riwayat tidak ditimpa', $ins1b[0]['hasil'] === 'Tidak Ditemukan'
    && (int) $ins1b[0]['diselesaikan_oleh'] === SA && str_contains($ins1b[0]['catatan_selesai'], 'pencarian 7 hari'));
cek('K22c status proyek tetap Selesai (tidak dibuka kembali)', proyek_db($pA)['status'] === 'Selesai');
cek('K22d saldo alokasi setelah ditemukan: keluar 1, kembali fisik 1, sisa 0, hilang ditangani 0, hilang diselesaikan 0, kewajiban 0',
    saldo($aA[0]) === ['jumlah_keluar' => 1, 'jumlah_kembali' => 1, 'sisa' => 0, 'hilang_ditangani' => 0, 'hilang_selesai' => 0, 'sisa_kewajiban' => 0],
    json_encode(saldo($aA[0])));
$sp = saldo_proyek($pA);
cek('K22f saldo proyek 5 keluar / 5 kembali fisik: sisa 0, hilang ditangani 0, hilang diselesaikan 0, kewajiban 0, tidak negatif',
    $sp === ['keluar' => 5, 'kembali' => 5, 'sisa' => 0, 'ditangani' => 0, 'selesai' => 0, 'kewajiban' => 0, 'negatif' => 0], json_encode($sp));
$h = minta('admin', SA, $D, ['id' => (string) $pA, 'tab' => 'serah']);
cek('K22g detail proyek: Keluar 5 · kembali fisik 5 · belum kembali 0 · hilang ditangani 0 · hilang diselesaikan 0', bersih($h)
    && preg_match('/Keluar <strong>5<\/strong> · kembali fisik <strong>5<\/strong> · belum kembali <strong>0<\/strong> · hilang ditangani <strong[^>]*>0<\/strong> · hilang diselesaikan <strong>0<\/strong>/', $h['html']) === 1
    && str_contains($h['html'], 'Ditemukan setelah dilaporkan hilang (' . $ins1[0]['kode'] . ')'));
cek('K22e riwayat: Pengembalian (ditemukan kembali) dan Insiden (Hilang -> Baik) tercatat berurutan',
    (int) satu("SELECT COUNT(*) FROM riwayat_aktivitas WHERE aksi = 'Pengembalian' AND keterangan LIKE '%ditemukan kembali setelah dilaporkan hilang%' AND id > :a", ['a' => $riw_awal]) === 1
    && (int) satu("SELECT COUNT(*) FROM riwayat_aktivitas WHERE aksi = 'Insiden' AND lama = 'Hilang' AND baru = 'Baik' AND id > :a", ['a' => $riw_awal]) === 1);
$h = pulihkan_hilang($ins1[0]['id'], 'Baik');
cek('K23 pemulihan kedua ditolak (tidak ada transaksi Kembali ganda)', kembali_db($pA, $aA[0]) === 1 && str_contains($h['pesan'], 'Tidak dicatat dua kali'), $h['pesan']);
$baris = baris_unit($KD[0]);
cek('K24a unit yang ditemukan dalam kondisi Baik kembali Tersedia', str_contains($baris, 'badge-hijau">Tersedia'), substr($baris, 0, 300));
$kH = kebutuhan_uji($pB, 'UJIKH Kamera B-pulih', 1);
cek('K24b unit itu kembali ditawarkan di dropdown alokasi', ada_opsi(pilihan_unit($pB, $kH), $U[0]));
$h = minta('admin', SA, $P, ['tab' => 'insiden']);
cek('K24c laporan menandai barang kemudian ditemukan; tombol "Barang ditemukan" hilang', str_contains(baris_insiden($h['html'], $ins1[0]['id']), 'Barang kemudian ditemukan')
    && !str_contains(baris_insiden($h['html'], $ins1[0]['id']), 'Barang ditemukan</span>'));
jalankan('DELETE FROM kebutuhan_proyek WHERE id = :k', ['k' => $kH]);

echo "\n== F. Barang ditemukan SEBELUM kasus diselesaikan, kondisi Rusak (FIX-06F skenario A)\n";
$pD = buat_proyek_uji('UJIKH Delta', '2028-01-31');
$kD1 = kebutuhan_uji($pD, 'UJIKH Kamera D1', 1);
[$aD1] = alokasi_studio($pD, $kD1, $U[6]);
siapkan_proyek_uji($pD);
keluarkan($pD, [$aD1]);
catat_hilang($pD, $aD1);
$insD = insiden_hilang($aD1);
$h = pulihkan_hilang($insD[0]['id'], 'Rusak', SA, 'admin', null, '');
cek('K25a kondisi Rusak wajib catatan', kembali_db($pD, $aD1) === 0 && str_contains($h['galat'], 'Jelaskan masalah'), $h['galat']);
$h = pulihkan_hilang($insD[0]['id'], 'Rusak', SA, 'admin', null, 'UJIKH lensa retak saat ditemukan');
$insD = insiden_hilang($aD1);
$baru = semua("SELECT kode, jenis, status FROM laporan_insiden WHERE perlengkapan_id = :u AND jenis = 'Rusak' AND status <> 'Selesai'", ['u' => $U[6]]);
cek('K25b laporan kehilangan ditutup dengan hasil Ditemukan (penyelesai & waktu dicatat)', $insD[0]['status'] === 'Selesai' && $insD[0]['hasil'] === 'Ditemukan'
    && (int) $insD[0]['diselesaikan_oleh'] === SA && $insD[0]['ada_waktu_selesai'], $h['pesan'] . $h['galat']);
cek('K25c transaksi Kembali kondisi Rusak, unit Rusak (bukan langsung Baik), insiden kerusakan baru tercatat', kembali_db($pD, $aD1) === 1 && kondisi_unit($U[6]) === 'Rusak'
    && count($baru) === 1 && str_contains($h['pesan'], $baru[0]['kode']), $h['pesan']);
cek('K25d saldo Delta: sisa 0, hilang ditangani 0, hilang selesai 0, kewajiban 0', saldo($aD1) === ['jumlah_keluar' => 1, 'jumlah_kembali' => 1, 'sisa' => 0,
    'hilang_ditangani' => 0, 'hilang_selesai' => 0, 'sisa_kewajiban' => 0], json_encode(saldo($aD1)));
$h = ubah_status_proyek($pD, 'Selesai');
cek('K25e proyek Delta bisa ditandai Selesai', proyek_db($pD)['status'] === 'Selesai', $h['galat']);

echo "\n== G. Monitoring (FIX-06G)\n";
// Unit Hilang yang diselesaikan dan tidak ditemukan untuk pemantauan: proyek Epsilon.
$pE = buat_proyek_uji('UJIKH Epsilon', '2028-02-07');
$kE = kebutuhan_uji($pE, 'UJIKH Kamera E1', 1);
[$aE1] = alokasi_studio($pE, $kE, $U[7]);
siapkan_proyek_uji($pE);
keluarkan($pE, [$aE1]);
catat_hilang($pE, $aE1);
// "Diselesaikan" di dashboard = operasional (barang masih belum kembali, = SUM(v_saldo_alokasi.hilang_selesai)), bukan
// jumlah historis keputusan Tidak Ditemukan: kasus Alfa yang kemudian ditemukan tidak dihitung lagi.
$ringkas = [(int) satu("SELECT COUNT(*) FROM perlengkapan WHERE kondisi = 'Hilang'"),
    (int) satu("SELECT COUNT(*) FROM laporan_insiden WHERE jenis = 'Hilang' AND status <> 'Selesai'"),
    (int) satu('SELECT COALESCE(SUM(hilang_selesai), 0) FROM v_saldo_alokasi')];
$riwayat_td = (int) satu("SELECT COUNT(*) FROM laporan_insiden WHERE jenis = 'Hilang' AND hasil = 'Tidak Ditemukan'");
$h = minta('admin', SA, 'pages/dashboard-admin.php');
cek('K26a dashboard Super Admin: baris Hilang (unit hilang, kehilangan ditangani, diselesaikan) sesuai database', bersih($h)
    && preg_match('/data-kondisi-hilang>.*?' . $ringkas[1] . ' kehilangan masih ditangani · ' . $ringkas[2] . ' diselesaikan tanpa barang ditemukan.*?badge-merah">' . $ringkas[0] . '</s', $h['html']) === 1,
    json_encode($ringkas));
cek('K26d statistik operasional terpisah dari riwayat: kasus yang kemudian ditemukan tidak dihitung "diselesaikan", keputusannya tetap tersimpan',
    $riwayat_td >= $ringkas[2] + 1 && insiden_hilang($aA[0])[0]['hasil'] === 'Tidak Ditemukan' && saldo($aA[0])['hilang_selesai'] === 0,
    'riwayat Tidak Ditemukan=' . $riwayat_td . ' operasional=' . $ringkas[2]);
$h = minta('petugas', PI, 'pages/dashboard-petugas.php');
cek('K26b dashboard Petugas: KPI menyebut kehilangan ditangani dan unit Hilang tampil di antrean dengan tautan laporan', bersih($h)
    && str_contains($h['html'], 'data-kpi-hilang-ditangani') && str_contains($h['html'], 'Hilang · ' . insiden_hilang($aE1)[0]['kode'] . ' dalam penanganan'));
$h = minta('admin', SA, 'pages/riwayat.php');
cek('K26c halaman riwayat memuat urutan kejadian kehilangan', bersih($h) && str_contains($h['html'], $ins1[0]['kode']));

echo "\n== I. Pembatalan proyek tidak menjadi jalan pintas kewajiban (final review)\n";
// Epsilon: kehilangan U7 masih ditangani.
$insE = insiden_hilang($aE1)[0];
$h = ubah_status_proyek($pE, 'Dibatalkan');
cek('K27a proyek dengan kehilangan yang masih ditangani tidak bisa Dibatalkan (alasan menyebut unit dan laporannya)', proyek_db($pE)['status'] !== 'Dibatalkan'
    && str_contains($h['galat'], 'belum bisa ditandai Dibatalkan') && str_contains($h['galat'], $KD[7] . ' (' . $insE['kode'] . ')'), $h['galat'] . $h['pesan']);
// Theta: unit U0 (sudah ditemukan, Baik) keluar lagi dan belum kembali.
$pT = buat_proyek_uji('UJIKH Theta', '2028-02-28');
$kT = kebutuhan_uji($pT, 'UJIKH Kamera T1', 1);
[$aT] = alokasi_studio($pT, $kT, $U[0]);
siapkan_proyek_uji($pT);
keluarkan($pT, [$aT]);
$h = ubah_status_proyek($pT, 'Dibatalkan');
cek('K27b proyek dengan unit Studio yang belum kembali tidak bisa Dibatalkan', proyek_db($pT)['status'] !== 'Dibatalkan'
    && str_contains($h['galat'], 'belum bisa ditandai Dibatalkan') && str_contains($h['galat'], 'belum kembali (' . $KD[0]), $h['galat'] . $h['pesan']);
cek('K27c unit yang masih di luar tetap Dipinjam, tidak tampak tersedia', str_contains(baris_unit($KD[0]), 'Dipinjam') && baris_unit($KD[0], ['status' => 'Tersedia']) === '');
// Setelah kehilangan Epsilon diselesaikan Super Admin, pembatalan boleh; barang yang kemudian ditemukan tetap bisa diterima.
selesaikan_hilang($insE['id']);
$h = ubah_status_proyek($pE, 'Dibatalkan');
cek('K27d setelah kehilangan diselesaikan, proyek boleh Dibatalkan; unit tetap Hilang', proyek_db($pE)['status'] === 'Dibatalkan' && kondisi_unit($U[7]) === 'Hilang',
    $h['galat'] . $h['pesan']);
$h = pulihkan_hilang($insE['id'], 'Baik', PI, 'petugas', null, 'UJIKH ditemukan setelah proyek batal');
cek('K27e barang ditemukan setelah proyek Dibatalkan tetap bisa diterima: saldo lengkap benar, proyek tetap Dibatalkan, keputusan tetap tercatat',
    saldo($aE1) === ['jumlah_keluar' => 1, 'jumlah_kembali' => 1, 'sisa' => 0, 'hilang_ditangani' => 0, 'hilang_selesai' => 0, 'sisa_kewajiban' => 0]
    && kondisi_unit($U[7]) === 'Baik' && proyek_db($pE)['status'] === 'Dibatalkan' && insiden_hilang($aE1)[0]['hasil'] === 'Tidak Ditemukan',
    json_encode(saldo($aE1)) . $h['pesan'] . $h['galat']);
// Data lama: proyek yang SUDAH Dibatalkan sebelum aturan ini, dengan unit masih di luar (diset langsung di database).
jalankan("UPDATE proyek SET status = 'Dibatalkan' WHERE id = :p", ['p' => $pT]);
$h = minta('admin', SA, $S);
cek('K28a proyek lama yang sudah Dibatalkan: unit masih tampil di Pengembalian dan bisa dicatat hilang', str_contains(baris_kembali($h['html'], $aT), 'Catat kehilangan')
    && str_contains(baris_unit($KD[0]), 'Dipinjam'));
$h = catat_hilang($pT, $aT);
$insT = insiden_hilang($aT);
cek('K28b kehilangan di proyek Dibatalkan tercatat dan tetap menjadi kewajiban', count($insT) === 1 && kondisi_unit($U[0]) === 'Hilang'
    && saldo($aT)['sisa_kewajiban'] === 1 && saldo($aT)['hilang_ditangani'] === 1, $h['pesan'] . $h['galat']);
$h = minta('admin', SA, 'pages/dashboard-admin.php');
$n_ditangani = (int) satu("SELECT COUNT(*) FROM laporan_insiden WHERE jenis = 'Hilang' AND status <> 'Selesai'");
cek('K28c dashboard tetap menghitung kehilangan proyek Dibatalkan sebagai masih ditangani', preg_match('/data-kondisi-hilang>.*?' . $n_ditangani . ' kehilangan masih ditangani/s', $h['html']) === 1
    && $n_ditangani >= 1);
$h = pulihkan_hilang($insT[0]['id'], 'Baik', PI, 'petugas', null, 'UJIKH ditemukan di proyek batal');
cek('K28d barang ditemukan (sebelum diselesaikan) di proyek Dibatalkan: kembali fisik, laporan Ditemukan, proyek tetap Dibatalkan',
    saldo($aT) === ['jumlah_keluar' => 1, 'jumlah_kembali' => 1, 'sisa' => 0, 'hilang_ditangani' => 0, 'hilang_selesai' => 0, 'sisa_kewajiban' => 0]
    && insiden_hilang($aT)[0]['hasil'] === 'Ditemukan' && kondisi_unit($U[0]) === 'Baik' && proyek_db($pT)['status'] === 'Dibatalkan',
    json_encode(saldo($aT)) . $h['pesan'] . $h['galat']);

echo "\n== H. Uji bersamaan (dua proses, dua koneksi PostgreSQL)\n";
// H1: dua laporan kehilangan untuk unit yang sama.
$pF = buat_proyek_uji('UJIKH Zeta', '2028-02-14');
$aF = [];
foreach ([8, 9, 10, 11, 12, 13] as $i) {
    $kid = kebutuhan_uji($pF, 'UJIKH Kamera F' . $i, 1);
    [$aF[$i]] = alokasi_studio($pF, $kid, $U[$i]);
}
siapkan_proyek_uji($pF);
keluarkan($pF, array_values($aF));
$r = paralel(['catat', (string) $pF, (string) $aF[8]], ['catat', (string) $pF, (string) $aF[8]]);
sort($r);
cek('C01 dua laporan kehilangan bersamaan: tepat satu berhasil, yang lain ditolak; hanya satu laporan tersimpan',
    $r === ['ok', 'sudah_dilaporkan'] && count(insiden_hilang($aF[8])) === 1 && kondisi_unit($U[8]) === 'Hilang', json_encode($r));
// H2: kehilangan vs pengembalian unit yang sama.
$r = paralel(['catat', (string) $pF, (string) $aF[9]], ['kembali', (string) $pF, (string) $aF[9], TANGGAL_UJI . ' ' . date('H:i')]);
$ins9 = insiden_hilang($aF[9]);
$kem9 = kembali_db($pF, $aF[9]);
$konsisten = ($r[0] === 'ok' && $r[1] !== 'ok' && count($ins9) === 1 && $kem9 === 0 && kondisi_unit($U[9]) === 'Hilang')
    || ($r[1] === 'ok' && $r[0] === 'sudah_kembali' && count($ins9) === 0 && $kem9 === 1 && kondisi_unit($U[9]) === 'Baik');
cek('C02 kehilangan vs pengembalian bersamaan: hanya satu yang berlaku, data konsisten (tidak hilang sekaligus kembali)', $konsisten,
    json_encode($r) . ' laporan=' . count($ins9) . ' kembali=' . $kem9 . ' kondisi=' . kondisi_unit($U[9]));
// H3: dua pemulihan bersamaan untuk laporan yang sama.
$insF8 = (int) insiden_hilang($aF[8])[0]['id'];
$w = TANGGAL_UJI . ' ' . date('H:i');
$r = paralel(['pulihkan', (string) $insF8, 'Baik', $w], ['pulihkan', (string) $insF8, 'Baik', $w]);
$tolak = array_values(array_diff($r, ['ok']));
cek('C03 dua "Barang ditemukan" bersamaan: tepat satu berhasil; satu transaksi Kembali; sisa tidak negatif',
    count($tolak) === 1 && in_array($tolak[0], ['sudah_ditemukan', 'sudah_kembali'], true) && kembali_db($pF, $aF[8]) === 1 && saldo($aF[8])['sisa'] === 0, json_encode($r));
// H4: penyelesaian Super Admin vs pemulihan bersamaan.
catat_hilang($pF, $aF[10]);
$ins10 = (int) insiden_hilang($aF[10])[0]['id'];
$w = TANGGAL_UJI . ' ' . date('H:i');
$r = paralel(['selesaikan', (string) $ins10], ['pulihkan', (string) $ins10, 'Baik', $w]);
$i10 = insiden_hilang($aF[10])[0];
$s10 = saldo($aF[10]);
$konsisten = $r[1] === 'ok' && kembali_db($pF, $aF[10]) === 1 && kondisi_unit($U[10]) === 'Baik' && $s10['sisa'] === 0 && $s10['sisa_kewajiban'] === 0
    && (($r[0] === 'ok' && $i10['hasil'] === 'Tidak Ditemukan') || ($r[0] === 'transisi_tidak_sah' && $i10['hasil'] === 'Ditemukan'));
cek('C04 penyelesaian vs pemulihan bersamaan: pemulihan tercatat sekali, hasil laporan sesuai urutan, kewajiban 0 tanpa negatif', $konsisten,
    json_encode($r) . ' hasil=' . $i10['hasil'] . ' saldo=' . json_encode($s10));
// H5: pemulihan (Hilang -> Baik) vs alokasi unit yang sama di proyek lain.
catat_hilang($pF, $aF[11]);
$ins11 = (int) insiden_hilang($aF[11])[0]['id'];
$pG = buat_proyek_uji('UJIKH Eta', '2028-02-21');
$kG1 = kebutuhan_uji($pG, 'UJIKH Kamera G1', 1);
$w = TANGGAL_UJI . ' ' . date('H:i');
$r = paralel(['pulihkan', (string) $ins11, 'Baik', $w], ['alokasi_studio', (string) $pG, (string) $kG1, (string) $U[11]]);
$alok11 = (int) satu("SELECT COUNT(*) FROM alokasi_barang WHERE kebutuhan_id = :k AND status <> 'Dibatalkan'", ['k' => $kG1]);
$konsisten = $r[0] === 'ok' && kondisi_unit($U[11]) === 'Baik' && (($r[1] === 'ok' && $alok11 === 1) || ($r[1] !== 'ok' && !str_starts_with($r[1], 'G') && $alok11 === 0));
cek('C05 pemulihan vs alokasi bersamaan: alokasi hanya berhasil bila sudah melihat unit Baik (tidak ada alokasi untuk unit Hilang)', $konsisten,
    json_encode($r) . ' alokasi=' . $alok11);
// Urutan sebaliknya (proses A ditunda 300 ms) agar cabang hasil yang lain juga teruji.
$r = paralel(['catat', (string) $pF, (string) $aF[12]], ['kembali', (string) $pF, (string) $aF[12], TANGGAL_UJI . ' ' . date('H:i')], 0.3);
cek('C02b kehilangan vs pengembalian, pengembalian lebih dulu: laporan kehilangan ditolak (sudah kembali), unit Baik',
    $r === ['sudah_kembali', 'ok'] && count(insiden_hilang($aF[12])) === 0 && kembali_db($pF, $aF[12]) === 1 && kondisi_unit($U[12]) === 'Baik', json_encode($r));
catat_hilang($pF, $aF[13]);
$ins13 = (int) insiden_hilang($aF[13])[0]['id'];
$w = TANGGAL_UJI . ' ' . date('H:i');
$r = paralel(['pulihkan', (string) $ins13, 'Baik', $w], ['selesaikan', (string) $ins13], 0.3);
$i13 = insiden_hilang($aF[13])[0];
cek('C04b penyelesaian lebih dulu, lalu pemulihan: keduanya sah (skenario B), hasil Tidak Ditemukan tetap, kewajiban 0',
    $r === ['ok', 'ok'] && $i13['hasil'] === 'Tidak Ditemukan' && kembali_db($pF, $aF[13]) === 1 && saldo($aF[13])['sisa'] === 0 && saldo($aF[13])['sisa_kewajiban'] === 0
    && kondisi_unit($U[13]) === 'Baik', json_encode($r) . ' hasil=' . $i13['hasil']);
// H6: pembatalan proyek vs pengembalian unit terakhirnya. Pembatalan hanya boleh berhasil bila sudah melihat pengembalian.
$pK = [];
$aK = [];
foreach ([12, 13] as $i) {
    $pK[$i] = buat_proyek_uji('UJIKH Kappa' . $i, '2028-03-0' . ($i - 6));
    [$aK[$i]] = alokasi_studio($pK[$i], kebutuhan_uji($pK[$i], 'UJIKH Kamera K' . $i, 1), $U[$i]);
    siapkan_proyek_uji($pK[$i]);
    keluarkan($pK[$i], [$aK[$i]]);
}
$cek_batal = function (int $pid, int $aid, array $r): bool {
    $batal = proyek_db($pid)['status'] === 'Dibatalkan';
    $s = saldo($aid);
    return $r[1] === 'ok' && $s['sisa'] === 0 && $s['sisa_kewajiban'] === 0
        && (($r[0] === 'ok' && $batal) || ($r[0] === 'tanggungan_terbuka' && !$batal));
};
$r = paralel(['batalkan', (string) $pK[12]], ['kembali', (string) $pK[12], (string) $aK[12], TANGGAL_UJI . ' ' . date('H:i')]);
cek('C08 pembatalan vs pengembalian bersamaan: pengembalian tercatat; proyek hanya Dibatalkan bila unit sudah kembali', $cek_batal($pK[12], $aK[12], $r),
    json_encode($r) . ' status=' . proyek_db($pK[12])['status']);
$r = paralel(['batalkan', (string) $pK[13]], ['kembali', (string) $pK[13], (string) $aK[13], TANGGAL_UJI . ' ' . date('H:i')], 0.3);
cek('C08b pengembalian lebih dulu, lalu pembatalan: keduanya berhasil', $r === ['ok', 'ok'] && $cek_batal($pK[13], $aK[13], $r), json_encode($r));
cek('C06 invarian akhir: tidak ada alokasi aktif belum keluar untuk unit Hilang di proyek aktif, dan tidak ada saldo negatif',
    (int) satu("SELECT COUNT(*) FROM alokasi_barang a JOIN perlengkapan u ON u.id = a.perlengkapan_id JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id
                JOIN proyek p ON p.id = k.proyek_id LEFT JOIN v_saldo_alokasi v ON v.alokasi_id = a.id
                WHERE u.kondisi = 'Hilang' AND a.status <> 'Dibatalkan' AND v.alokasi_id IS NULL AND p.status NOT IN ('Selesai', 'Dibatalkan') AND p.nama LIKE 'UJIKH%'") === 0
    && (int) satu('SELECT COUNT(*) FROM v_saldo_alokasi WHERE sisa < 0 OR sisa_kewajiban < 0 OR sisa <> sisa_kewajiban + hilang_selesai') === 0);
cek('C07 semua laporan kehilangan merujuk rincian KELUAR alokasi Studio untuk unit dan proyek yang sama; data penyelesaian lengkap',
    (int) satu("SELECT COUNT(*) FROM laporan_insiden i LEFT JOIN detail_transaksi d ON d.id = i.detail_id LEFT JOIN transaksi_barang t ON t.id = d.transaksi_id
                LEFT JOIN alokasi_barang a ON a.id = d.alokasi_id LEFT JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id
                WHERE i.jenis = 'Hilang' AND (t.jenis IS DISTINCT FROM 'Keluar' OR a.sumber IS DISTINCT FROM 'Studio' OR a.perlengkapan_id IS DISTINCT FROM i.perlengkapan_id
                      OR i.proyek_id IS DISTINCT FROM k.proyek_id
                      OR (i.status = 'Selesai') IS DISTINCT FROM (i.hasil IS NOT NULL AND i.diselesaikan_oleh IS NOT NULL AND i.catatan_selesai <> ''))") === 0);

echo PHP_EOL . ($gagal ? "GAGAL: $gagal" : 'OK') . " ($lulus lulus, $gagal gagal)" . PHP_EOL;
exit($gagal ? 1 : 0);
