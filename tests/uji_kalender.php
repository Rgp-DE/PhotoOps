<?php
// Uji FIX-09 Kalender proyek di Dashboard dan label peran Admin: perhitungan tanggal, rentang proyek (inklusif, lintas
// bulan/tahun), status yang tampil, hak akses per peran (tanpa kebocoran di HTML/fragmen), endpoint fragmen, fallback GET
// tanpa JavaScript, label "Admin" di antarmuka, dan RBAC/role internal yang tidak berubah.
// HANYA untuk database uji (nama berakhiran _test), karena uji ini membuat proyek uji:
//   PHOTOOPS_DB_NAME=photoops_si3_test php tests/uji_kalender.php
// Tanggal "hari ini" uji = 2026-11-07 (tests/tanggal_uji.php). Proyek uji berawalan "UJIKL" dan dihapus di akhir (tanpa transaksi).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('AKAR_UJI', dirname(__DIR__));
define('FOLDER_SESI', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'photoops_ujikl_sesi');
require __DIR__ . '/tanggal_uji.php';
require __DIR__ . '/bantu_sidik_uji.php'; // FIX-10 F-05: sidik kata sandi untuk session uji

// ---------------------------------------------------------------------------------------------
// Mode anak: satu request halaman (GET/POST), hasilnya dicetak sebagai JSON.
// ---------------------------------------------------------------------------------------------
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
    $_SERVER['REQUEST_METHOD'] = $r['post'] === null ? 'GET' : 'POST';
    $_SERVER['SCRIPT_FILENAME'] = AKAR_UJI . '/' . $r['halaman'];
    $_SERVER['SCRIPT_NAME'] = '/photoops/' . $r['halaman'];
    $_SERVER['REQUEST_URI'] = '/photoops/' . $r['halaman'] . ($r['get'] ? '?' . http_build_query($r['get']) : '');
    $_GET = $r['get'];
    $_POST = $r['post'] ?? [];
    if ($r['post'] !== null) {
        $_POST['csrf'] = $_SESSION['csrf'];
    }
    ob_start();
    register_shutdown_function(function () {
        register_shutdown_function(function () {
            $html = '';
            while (ob_get_level() > 0) {
                $html = ob_get_clean() . $html;
            }
            echo "\n@@HASIL@@" . json_encode([
                'flash' => $_SESSION['flash'] ?? [],
                'html' => $html,
                'kode' => http_response_code(),
                'lokasi' => implode(' ', array_filter(headers_list(), fn ($h) => stripos($h, 'Location:') === 0)),
                'header' => headers_list(),
            ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        });
    });
    chdir(dirname($_SERVER['SCRIPT_FILENAME']));
    require $_SERVER['SCRIPT_FILENAME'];
    exit;
}

// Mode anak: logika kalender langsung sebagai pengguna tertentu. Argumen: user_id, bulan, tanggal.
// Mencetak data_kalender() dan, sebagai pembanding independen, proyek_terlihat() yang disaring rentang & status di PHP.
if (($argv[1] ?? '') === '--kalender') {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
    ini_set('session.save_path', FOLDER_SESI);
    session_name('photoops');
    session_id('kal' . getmypid() . mt_rand());
    session_start();
    require AKAR_UJI . '/includes/bootstrap.php';
    $_SESSION['user_id'] = (int) $argv[2];
    $_SESSION['_sidik'] = sidik_uji($_SESSION['user_id']);
    $pengguna = pengguna_masuk();
    $k = data_kalender($pengguna, $argv[3] ?? '', $argv[4] ?? '');
    $awal = $k['bulan'] . '-01';
    $akhir = date('Y-m-t', strtotime($awal));
    $pembanding = [];
    foreach (proyek_terlihat($pengguna) as $p) {
        if (in_array($p['status'], ['Dijadwalkan', 'Berlangsung', 'Selesai'], true) && substr($p['mulai'], 0, 10) <= $akhir && substr($p['selesai'], 0, 10) >= $awal) {
            $pembanding[] = $p['id'];
        }
    }
    sort($pembanding);
    $ids = array_keys($k['proyek']);
    sort($ids);
    echo json_encode([
        'bulan' => $k['bulan'], 'judul' => $k['judul'], 'sebelum' => $k['sebelum'], 'sesudah' => $k['sesudah'], 'kosong_awal' => $k['kosong_awal'],
        'jumlah_hari' => $k['jumlah_hari'], 'pilih' => $k['pilih'], 'ids' => $ids, 'pembanding' => $pembanding,
        'hitung' => array_map('count', $k['per_tanggal']), 'per_tanggal' => $k['per_tanggal'],
    ]);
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
    arsipkan_proyek_uji('UJIKL');
}
bersihkan();
register_shutdown_function('bersihkan');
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

function minta(string $sid, ?int $user, string $halaman, array $get = [], ?array $post = null): array
{
    $post = form_jadwal($post);
    [$proses, $pipa] = proses_anak(['--permintaan']);
    fwrite($pipa[0], json_encode(['sid' => $sid, 'user_id' => $user, 'halaman' => $halaman, 'get' => $get, 'post' => $post]));
    fclose($pipa[0]);
    $keluar = stream_get_contents($pipa[1]);
    $galat = stream_get_contents($pipa[2]);
    proc_close($proses);
    $pos = strrpos($keluar, '@@HASIL@@');
    $hasil = $pos === false ? ['flash' => [], 'html' => '', 'kode' => 0, 'lokasi' => '', 'header' => []] : json_decode(substr($keluar, $pos + 9), true);
    $hasil['mentah'] = ($pos === false ? $keluar : substr($keluar, 0, $pos)) . $galat;
    $hasil['pesan'] = implode(' | ', array_column($hasil['flash'], 'pesan'));
    return $hasil;
}

function kalender(int $user, string $bulan = '', string $tanggal = ''): array
{
    [$proses, $pipa] = proses_anak(['--kalender', (string) $user, $bulan, $tanggal]);
    fclose($pipa[0]);
    $keluar = stream_get_contents($pipa[1]) . stream_get_contents($pipa[2]);
    proc_close($proses);
    return json_decode(trim($keluar), true) ?? ['GALAT' => $keluar];
}

function bersih(array $h): bool
{
    return !preg_match('/(Warning|Notice|Deprecated|Fatal error|Uncaught|Parse error)\b|Layanan database PhotoOps sedang tidak tersedia/', $h['html'] . $h['mentah']);
}

// Tanggal bertanda (jumlah > 0) dari data kalender: ['2026-11-01' => 1, ...].
function bertanda(array $kal): array
{
    return array_filter($kal['hitung'] ?? [], fn ($n) => $n > 0);
}

// Kartu kalender dari HTML halaman.
function kartu_kalender(string $html): string
{
    return preg_match('/<section class="kartu kalender".*?<\/section>/s', $html, $m) ? $m[0] : '';
}

// [tanggal => [jumlah, aria-pressed, hari ini?, jumlah titik, ada "+"]] dari tombol tanggal di HTML.
function tombol_tanggal(string $kartu): array
{
    preg_match_all('/<button type="submit" name="tanggal" value="([\d-]+)" class="([^"]*)" data-tanggal="[\d-]+" data-jumlah="(\d+)"[^>]*aria-pressed="(true|false)"([^>]*)>\s*<span class="kalender-angka">\d+<\/span>\s*<span class="kalender-titik" aria-hidden="true">(.*?)<\/span>/s', $kartu, $m, PREG_SET_ORDER);
    $hasil = [];
    foreach ($m as $x) {
        $hasil[$x[1]] = ['jumlah' => (int) $x[3], 'pilih' => $x[4] === 'true', 'hari_ini' => str_contains($x[5], 'aria-current="date"'),
            'titik' => substr_count($x[6], '<i></i>'), 'plus' => str_contains($x[6], '<b>+</b>'), 'kelas' => $x[2]];
    }
    return $hasil;
}

// Baris proyek yang TERLIHAT (tanpa hidden) di daftar tanggal terpilih: [id proyek].
function proyek_tampil(string $kartu): array
{
    preg_match_all('/<li data-kalender-proyek="(\d+)" data-mulai="[\d-]+" data-selesai="[\d-]+"( hidden)?>/', $kartu, $m, PREG_SET_ORDER);
    return array_values(array_map(fn ($x) => (int) $x[1], array_filter($m, fn ($x) => ($x[2] ?? '') === '')));
}

function semua_proyek_kartu(string $kartu): array
{
    preg_match_all('/data-kalender-proyek="(\d+)"/', $kartu, $m);
    return array_map('intval', $m[1]);
}

const SA = 1, PI = 2, RIZKY = 3, SARI = 4, BAGAS = 5, DIMAS = 6, NINA = 7;
$L = 'pages/proyek.php';
$D = 'pages/proyek-detail.php';
$DA = 'pages/dashboard-admin.php';
$DP = 'pages/dashboard-petugas.php';
$DU = 'pages/dashboard-user.php';
$KAL = 'pages/kalender.php';

function buat_proyek_uji(string $nama, string $mulai, string $selesai, int $pic = BAGAS, array $kru = [NINA]): int
{
    global $L, $D;
    minta('admin', SA, $L, [], ['aksi' => 'simpan_proyek', 'id' => '', 'nama' => $nama, 'klien' => 'Klien Uji', 'lokasi' => 'Malang',
        'mulai' => $mulai, 'selesai' => $selesai, 'deadline_persiapan' => date('Y-m-d', strtotime(substr($mulai, 0, 10) . ' -2 day')) . 'T20:00',
        'pic_id' => (string) $pic, 'status' => 'Dijadwalkan', 'catatan' => '']);
    $pid = (int) satu('SELECT id FROM proyek WHERE nama = :n ORDER BY id DESC LIMIT 1', ['n' => $nama]);
    foreach ($kru as $u) {
        minta('admin', SA, $D, ['id' => (string) $pid], ['aksi' => 'tambah_anggota', 'pengguna_id' => (string) $u]);
    }
    return $pid;
}

// Ubah proyek lewat form Ubah proyek (fitur existing); $ubah menimpa field yang dikirim.
function ubah_proyek_uji(int $pid, array $ubah): array
{
    global $D;
    $p = semua("SELECT nama, klien, lokasi, TO_CHAR(mulai, 'YYYY-MM-DD\"T\"HH24:MI') AS mulai, TO_CHAR(selesai, 'YYYY-MM-DD\"T\"HH24:MI') AS selesai,
                       TO_CHAR(deadline_persiapan, 'YYYY-MM-DD\"T\"HH24:MI') AS deadline_persiapan, status, pic_id, catatan FROM proyek WHERE id = :id", ['id' => $pid])[0];
    $form = ['aksi' => 'simpan_proyek', 'id' => (string) $pid] + array_map('strval', $p);
    return minta('admin', SA, $D, ['id' => (string) $pid], array_merge($form, $ubah));
}

function potret_data(): string
{
    return md5(json_encode([
        semua('SELECT * FROM proyek ORDER BY id'), semua('SELECT * FROM anggota_proyek ORDER BY id'),
        semua('SELECT id, nama, username, email, peran, jenis_anggota, status, password_hash FROM pengguna ORDER BY id'),
        semua('SELECT * FROM riwayat_aktivitas ORDER BY id'),
    ]));
}

echo "Database uji: {$k['dbname']} · hari ini " . TANGGAL_UJI . "\n";

echo "\n== A. Perhitungan tanggal dan navigasi bulan\n";
$kal = kalender(SA);
cek('A01 default: bulan berjalan (Asia/Jakarta / tanggal aplikasi) November 2026, hari ini terpilih', ($kal['bulan'] ?? '') === '2026-11'
    && $kal['judul'] === 'November 2026' && $kal['pilih'] === TANGGAL_UJI, json_encode([$kal['bulan'] ?? $kal, $kal['pilih'] ?? '']));
$kasus = ['2027-02' => [28, 'Februari 2027'], '2028-02' => [29, 'Februari 2028'], '2100-02' => [28, 'Februari 2100'], '2027-04' => [30, 'April 2027'],
    '2027-01' => [31, 'Januari 2027'], '2026-12' => [31, 'Desember 2026']];
$semua_benar = true;
$info = [];
foreach ($kasus as $bulan => [$hari, $judul]) {
    $x = kalender(SA, $bulan);
    $harap_awal = (int) (new DateTime($bulan . '-01'))->format('w');
    $ok = $x['bulan'] === $bulan && $x['jumlah_hari'] === $hari && count($x['hitung']) === $hari && $x['judul'] === $judul && $x['kosong_awal'] === $harap_awal
        && array_key_first($x['hitung']) === $bulan . '-01' && array_key_last($x['hitung']) === $bulan . '-' . $hari;
    $semua_benar = $semua_benar && $ok;
    $info[] = $bulan . ':' . $x['jumlah_hari'] . '/' . $x['kosong_awal'];
}
cek('A02 jumlah hari dan posisi hari pertama: Feb 28 (2027), Feb 29 kabisat (2028), Feb 28 (2100 bukan kabisat), 30 dan 31 hari', $semua_benar, implode(' ', $info));
$des = kalender(SA, '2026-12');
$jan = kalender(SA, '2027-01');
cek('A03 navigasi lintas tahun: Desember 2026 → berikutnya 2027-01; Januari 2027 → sebelumnya 2026-12', $des['sesudah'] === '2027-01' && $des['sebelum'] === '2026-11'
    && $jan['sebelum'] === '2026-12' && $jan['sesudah'] === '2027-02');
$mar = kalender(SA, '2027-03');
cek('A04 navigasi dari Maret (tanpa luapan akhir bulan): sebelumnya Februari, berikutnya April', $mar['sebelum'] === '2027-02' && $mar['sesudah'] === '2027-04');
$salah = [];
foreach (['2026-13', '2026-00', 'abc', '1999-01', '2101-01', '2026-1', "2026-12'--", '2026-12-01'] as $nilai) {
    $x = kalender(SA, $nilai);
    if ($x['bulan'] !== '2026-11') {
        $salah[] = $nilai . '=>' . $x['bulan'];
    }
}
cek('A05 parameter bulan tidak sah (13, 00, teks, di luar 2000-2100, sisipan SQL) kembali ke bulan berjalan', !$salah, implode(', ', $salah));
$x1 = kalender(SA, '2026-12', '2026-12-24');
$x2 = kalender(SA, '2026-12', '2026-11-30');
$x3 = kalender(SA, '2026-12', '2026-12-32');
$x4 = kalender(SA, '2026-12');
cek('A06 tanggal terpilih: sah di bulan itu dipakai; di luar bulan/tidak sah → tanggal 1 (bulan lain) atau hari ini (bulan berjalan)',
    $x1['pilih'] === '2026-12-24' && $x2['pilih'] === '2026-12-01' && $x3['pilih'] === '2026-12-01' && $x4['pilih'] === '2026-12-01'
    && kalender(SA, '2026-11', 'x')['pilih'] === TANGGAL_UJI);

echo "\n== B. Rentang proyek dan status (data contoh + proyek uji UJIKL)\n";
$nov = kalender(SA, '2026-11');
$t = bertanda($nov);
cek('B01 data contoh November (Admin): 1-2 (PRJ-020), 6-7 (PRJ-025), 7-8 (PRJ-021), 12 (PRJ-022); tanggal 7 berisi 2 proyek',
    $t === ['2026-11-01' => 1, '2026-11-02' => 1, '2026-11-06' => 1, '2026-11-07' => 2, '2026-11-08' => 1, '2026-11-12' => 1], json_encode($t));
cek('B02 proyek Dibatalkan (PRJ-024, 14 Nov) dan Draf (PRJ-023, 15-16 Nov) tidak menghasilkan penanda',
    !isset($t['2026-11-14']) && !isset($t['2026-11-15']) && !isset($t['2026-11-16']) && !in_array(6, $nov['ids'], true) && !in_array(5, $nov['ids'], true));
cek('B03 batas persiapan bukan jadwal proyek: 11 Nov (deadline PRJ-022) dan 5 Nov (deadline PRJ-025) tidak bertanda',
    !isset($t['2026-11-11']) && !isset($t['2026-11-05']) && !isset($t['2026-10-31']));
$okt = kalender(SA, '2026-10');
cek('B04 proyek Selesai tetap terlihat di jadwal historis (Oktober 2026: 5, 10-11, 17, 24)',
    bertanda($okt) === ['2026-10-05' => 1, '2026-10-10' => 1, '2026-10-11' => 1, '2026-10-17' => 1, '2026-10-24' => 1], json_encode(bertanda($okt)));

$pW = buat_proyek_uji('UJIKL Wedding Baskoro', '2026-12-24T08:00', '2026-12-29T17:00');
$pY = buat_proyek_uji('UJIKL Tahun Baru', '2026-12-31T18:00', '2027-01-02T02:00');
$pM = buat_proyek_uji('UJIKL Pameran Lintas Bulan', '2027-01-30T09:00', '2027-02-02T17:00', SARI, []);
$pS = buat_proyek_uji('UJIKL Sesi Satu Hari', '2027-02-10T08:00', '2027-02-10T12:00', BAGAS, []);
$pP = [];
for ($i = 1; $i <= 4; $i++) {
    $pP[] = buat_proyek_uji('UJIKL Padat ' . $i, '2027-02-15T0' . $i . ':00', '2027-02-15T1' . $i . ':00', BAGAS, []);
}
$pB = buat_proyek_uji('UJIKL Batal', '2027-02-20T08:00', '2027-02-21T17:00', BAGAS, [NINA]);
$hb = ubah_proyek_uji($pB, ['status' => 'Dibatalkan']);
cek('B00 data uji: 9 proyek UJIKL dibuat lewat halaman (Admin), satu dibatalkan lewat form Ubah proyek', min($pW, $pY, $pM, $pS, ...$pP) > 0
    && satu('SELECT status FROM proyek WHERE id = :p', ['p' => $pB]) === 'Dibatalkan', $hb['pesan']);

$des = kalender(SA, '2026-12');
$tD = bertanda($des);
cek('B05 proyek beberapa hari (24-29 Des) bertanda di setiap tanggal termasuk mulai dan selesai (inklusif)',
    array_intersect_key($tD, array_flip(['2026-12-23', '2026-12-24', '2026-12-25', '2026-12-26', '2026-12-27', '2026-12-28', '2026-12-29', '2026-12-30']))
    === ['2026-12-24' => 1, '2026-12-25' => 1, '2026-12-26' => 1, '2026-12-27' => 1, '2026-12-28' => 1, '2026-12-29' => 1], json_encode($tD));
$jan = kalender(SA, '2027-01');
$tJ = bertanda($jan);
cek('B06 proyek lintas tahun (31 Des 2026 - 2 Jan 2027) tampil di Desember (31) dan Januari (1, 2)', ($tD['2026-12-31'] ?? 0) === 1
    && ($tJ['2027-01-01'] ?? 0) === 1 && ($tJ['2027-01-02'] ?? 0) === 1 && !isset($tJ['2027-01-03']) && in_array($pY, $des['ids'], true) && in_array($pY, $jan['ids'], true));
$feb = kalender(SA, '2027-02');
$tF = bertanda($feb);
cek('B07 proyek lintas bulan (30 Jan - 2 Feb 2027) tampil di Januari (30, 31) dan Februari (1, 2)', ($tJ['2027-01-30'] ?? 0) === 1 && ($tJ['2027-01-31'] ?? 0) === 1
    && ($tF['2027-02-01'] ?? 0) === 1 && ($tF['2027-02-02'] ?? 0) === 1 && !isset($tF['2027-02-03']));
cek('B08 proyek satu hari hanya menandai satu tanggal (10 Feb 2027)', ($tF['2027-02-10'] ?? 0) === 1 && !isset($tF['2027-02-09']) && !isset($tF['2027-02-11']));
cek('B09 empat proyek pada tanggal sama dihitung 4, tanpa duplikasi', ($tF['2027-02-15'] ?? 0) === 4 && count(array_unique($feb['per_tanggal']['2027-02-15'])) === 4);
cek('B10 proyek Dibatalkan (UJIKL Batal, 20-21 Feb) tidak bertanda dan tidak ada di data', !isset($tF['2027-02-20']) && !isset($tF['2027-02-21']) && !in_array($pB, $feb['ids'], true));
$h = ubah_proyek_uji($pS, ['mulai' => '2027-02-11T08:00', 'selesai' => '2027-02-11T12:00', 'deadline_persiapan' => '2027-02-09T20:00']);
$tF2 = bertanda(kalender(SA, '2027-02'));
cek('B11 perubahan jadwal lewat Ubah proyek tercermin setelah dimuat ulang (10 Feb → 11 Feb)', !isset($tF2['2027-02-10']) && ($tF2['2027-02-11'] ?? 0) === 1, $h['pesan']);

echo "\n== C. Hak akses kalender (disaring di server)\n";
$harap = [
    'Admin' => [SA, ['2026-11-01', '2026-11-02', '2026-11-06', '2026-11-07', '2026-11-08', '2026-11-12']],
    'Petugas' => [PI, ['2026-11-01', '2026-11-02', '2026-11-06', '2026-11-07', '2026-11-08', '2026-11-12']],
    'Sari (PIC PRJ-022, kru PRJ-021)' => [SARI, ['2026-11-07', '2026-11-08', '2026-11-12']],
    'Nina (kru PRJ-020, PRJ-025; PIC PRJ-024 dibatalkan)' => [NINA, ['2026-11-01', '2026-11-02', '2026-11-06', '2026-11-07']],
    'Rizky (PIC PRJ-021, kru PRJ-022/023 draf)' => [RIZKY, ['2026-11-07', '2026-11-08', '2026-11-12']],
];
foreach ($harap as $nama => [$uid, $tanggal]) {
    $x = kalender($uid, '2026-11');
    cek('C01 ' . $nama . ': tanggal bertanda November sesuai keanggotaan', array_keys(bertanda($x)) === $tanggal, implode(',', array_keys(bertanda($x))));
}
$beda = [];
foreach ([SA, PI, RIZKY, SARI, BAGAS, DIMAS, NINA] as $uid) {
    foreach (['2026-10', '2026-11', '2026-12', '2027-01', '2027-02'] as $bulan) {
        $x = kalender($uid, $bulan);
        if ($x['ids'] !== $x['pembanding']) {
            $beda[] = $uid . '@' . $bulan;
        }
    }
}
cek('C02 untuk 7 akun x 5 bulan, isi kalender (SQL) sama persis dengan proyek_terlihat() yang beririsan & berstatus tampil', !$beda, implode(' ', $beda));
$sar = kalender(SARI, '2026-12');
$bag = kalender(BAGAS, '2026-12');
$nin = kalender(NINA, '2027-02');
cek('C03 PIC (Bagas) melihat Wedding Baskoro miliknya; kru (Nina) tidak melihat proyek Februari yang bukan miliknya; Sari tidak melihat Desember',
    in_array($pW, $bag['ids'], true) && !in_array($pS, $nin['ids'], true) && !in_array($pP[0], $nin['ids'], true) && $sar['ids'] === [] && bertanda($sar) === []);
$g = minta('sari', SARI, $DU, ['bulan' => '2026-12', 'tanggal' => '2026-12-24']);
$kartu = kartu_kalender($g['html']);
$tb = tombol_tanggal($kartu);
// Sari adalah PIC "UJIKL Pameran Lintas Bulan" (Jan-Feb) sehingga proyek itu sah tampil di "Jadwal saya"; yang diperiksa kartu kalender Desember.
cek('C04 tanpa kebocoran di kartu kalender User (Sari, Desember): tidak ada nama/kode/id proyek orang lain, semua data-jumlah 0, tanpa titik',
    bersih($g) && $kartu !== '' && !str_contains($kartu, 'UJIKL') && !str_contains($kartu, 'PRJ-') && !str_contains($kartu, 'data-kalender-proyek=')
    && array_sum(array_column($tb, 'jumlah')) === 0 && array_sum(array_column($tb, 'titik')) === 0 && count($tb) === 31
    && str_contains($kartu, 'Tidak ada jadwal proyek pada tanggal ini.'));
$f = minta('sari', SARI, $KAL, ['bulan' => '2026-12', 'user_id' => '1', 'peran' => 'sa', 'pengguna_id' => (string) BAGAS]);
cek('C05 fragmen pages/kalender.php: parameter user_id/peran/pengguna_id palsu diabaikan; Sari tetap tidak melihat proyek lain',
    bersih($f) && str_contains($f['html'], 'data-kalender-bulan="2026-12"') && !str_contains($f['html'], 'UJIKL') && !str_contains($f['html'], 'data-kalender-proyek='));
$f = minta('bagas', BAGAS, $KAL, ['bulan' => '2027-02']);
cek('C06 fragmen untuk Bagas (PIC) memuat proyeknya di Februari dan tidak memuat proyek Sari (Pameran Lintas Bulan)', bersih($f)
    && str_contains($f['html'], 'UJIKL Sesi Satu Hari') && !str_contains($f['html'], 'UJIKL Pameran Lintas Bulan') && !str_contains($f['html'], 'UJIKL Batal'));
$f = minta('anon', null, $KAL, ['bulan' => '2026-12']);
cek('C07 fragmen tanpa login: dialihkan (302) ke halaman masuk dengan pesan masuk, tanpa isi kalender', $f['kode'] === 302 && str_contains($f['pesan'], 'Silakan masuk')
    && !str_contains($f['html'], 'data-kalender'), $f['kode'] . ' ' . $f['pesan']);
jalankan("UPDATE pengguna SET status = 'Nonaktif' WHERE id = :u", ['u' => BAGAS]);
$f = minta('bagas', BAGAS, $KAL, ['bulan' => '2026-12']);
jalankan("UPDATE pengguna SET status = 'Aktif' WHERE id = :u", ['u' => BAGAS]);
cek('C08 fragmen untuk akun yang dinonaktifkan: ditolak (302 ke halaman masuk), tanpa isi kalender', $f['kode'] === 302 && !str_contains($f['html'], 'UJIKL')
    && !str_contains($f['html'], 'data-kalender'), (string) $f['kode']);
$f = minta('admin', SA, $KAL, ['bulan' => '2026-12'], ['bulan' => '2026-12']);
cek('C09 fragmen hanya GET: POST ditolak 405 tanpa isi', $f['kode'] === 405 && !str_contains($f['html'], 'data-kalender'), (string) $f['kode']);
// Header HTTP tidak tersedia di PHP CLI (headers_list() kosong); di sini dipastikan kodenya, dan header sebenarnya diperiksa lewat HTTP
// (php -S + curl) pada uji browser.
$isi_kal = file_get_contents(AKAR_UJI . '/pages/kalender.php');
cek('C10 fragmen mengirim Cache-Control: no-store, private dan text/html (kode; header nyata diuji lewat HTTP)', str_contains($isi_kal, "header('Cache-Control: no-store, private');")
    && str_contains($isi_kal, "header('Content-Type: text/html; charset=utf-8');") && strpos($isi_kal, 'wajib_login()') < strpos($isi_kal, 'data_kalender('));
$g = minta('sari', SARI, $D, ['id' => (string) $pW]);
cek('C11 pintasan ke Detail Proyek tetap memakai otorisasi existing: Sari membuka Wedding Baskoro (bukan anggotanya) ditolak', str_contains($g['pesan'], 'tidak ditugaskan')
    && !str_contains($g['html'], 'UJIKL Wedding Baskoro'), $g['pesan']);

echo "\n== D. Tampilan dan interaksi (HTML server, fallback tanpa JavaScript)\n";
$g = minta('admin', SA, $DA);
$kartu = kartu_kalender($g['html']);
$tb = tombol_tanggal($kartu);
preg_match_all('/<span class="kalender-hari" aria-hidden="true">([^<]+)<\/span>/', $kartu, $hari);
cek('D01 Dashboard Admin: kartu kalender tampil setelah KPI, judul "November 2026", header Min..Sab, 30 tombol tanggal, 0 sel kosong (1 Nov = Minggu)',
    bersih($g) && strpos($g['html'], 'data-kpi-proyek-aktif') < strpos($g['html'], 'id="kalender"') && str_contains($kartu, '>November 2026</h3>')
    && $hari[1] === ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'] && count($tb) === 30 && substr_count($kartu, 'kalender-sel-kosong') === 0);
cek('D02 hari ini (7 Nov) bertanda aria-current="date" dan terpilih (aria-pressed=true); hanya satu yang terpilih',
    ($tb['2026-11-07']['hari_ini'] ?? false) && ($tb['2026-11-07']['pilih'] ?? false) && count(array_filter(array_column($tb, 'pilih'))) === 1);
cek('D03 titik penanda: 7 Nov = 2 titik; tanggal tanpa jadwal tanpa titik; label tombol menyebut jumlah ("2 proyek, hari ini")',
    ($tb['2026-11-07']['titik'] ?? 0) === 2 && ($tb['2026-11-03']['titik'] ?? 1) === 0 && str_contains($kartu, 'aria-label="Sabtu, 7 November 2026, 2 proyek, hari ini"')
    && str_contains($kartu, 'aria-label="Selasa, 3 November 2026, tidak ada proyek"'));
$tampil = proyek_tampil($kartu);
sort($tampil);
cek('D04 daftar tanggal terpilih: PRJ-021 dan PRJ-025 tampil (kode, nama, lokasi, jadwal, badge, tautan Detail Proyek); jumlah "2 proyek"',
    $tampil === [3, 7] && str_contains($kartu, 'href="/photoops/pages/proyek-detail.php?id=3"') && str_contains($kartu, 'PRJ-021 · ') && str_contains($kartu, 'Wedding Arunika &amp; Dimas')
    && str_contains($kartu, '7 Nov 2026 · 08.00 – 8 Nov 2026 · 22.00') && str_contains($kartu, 'badge badge-biru">Dijadwalkan') && str_contains($kartu, 'data-kalender-jumlah aria-live="polite">2 proyek'),
    json_encode($tampil));
cek('D05 satu daftar per bulan (proyek multi-hari tidak diduplikasi): 4 proyek November masing-masing sekali',
    count(semua_proyek_kartu($kartu)) === 4 && count(array_unique(semua_proyek_kartu($kartu))) === 4);
$g = minta('admin', SA, $DA, ['bulan' => '2027-02', 'tanggal' => '2027-02-15']);
$kartu = kartu_kalender($g['html']);
$tb = tombol_tanggal($kartu);
cek('D06 fallback GET tanpa JavaScript (?bulan=2027-02&tanggal=2027-02-15): tanggal 15 terpilih, 4 proyek tampil, titik maks. 3 + tanda "+"',
    ($tb['2027-02-15']['pilih'] ?? false) && count(proyek_tampil($kartu)) === 4 && ($tb['2027-02-15']['titik'] ?? 0) === 3 && ($tb['2027-02-15']['plus'] ?? false)
    && str_contains($kartu, '>Februari 2027</h3>') && substr_count($kartu, 'kalender-sel-kosong') === 1);
cek('D07 tombol navigasi: bulan sebelumnya/berikutnya dengan label bulan tujuan; Hari ini ke bulan berjalan; form GET ke dashboard#kalender',
    str_contains($kartu, 'name="bulan" value="2027-01" data-kalender-aksi="sebelum" aria-label="Bulan sebelumnya, Januari 2027"')
    && str_contains($kartu, 'name="bulan" value="2027-03" data-kalender-aksi="sesudah" aria-label="Bulan berikutnya, Maret 2027"')
    && str_contains($kartu, 'name="bulan" value="2026-11" data-kalender-aksi="hari-ini"') && str_contains($kartu, 'action="/photoops/pages/dashboard-admin.php#kalender"'));
$g = minta('admin', SA, $DA, ['bulan' => '2027-03']);
$kartu = kartu_kalender($g['html']);
$g = minta('admin', SA, $DA, ['bulan' => ['2026-12'], 'tanggal' => ['x']]);
cek('D07b parameter berbentuk array diabaikan (kembali ke bulan berjalan), tanpa galat', bersih($g) && str_contains(kartu_kalender($g['html']), 'data-kalender-bulan="2026-11"'));
cek('D08 bulan tanpa proyek: empty state jelas, bukan galat', str_contains($kartu, 'Tidak ada jadwal proyek pada tanggal ini.') && str_contains($kartu, 'Belum ada jadwal proyek di Maret 2027.')
    && !str_contains($kartu, 'data-kalender-proyek='));
$g = minta('petugas', PI, $DP, ['bulan' => '2026-12', 'tanggal' => '2026-12-25']);
$kartu = kartu_kalender($g['html']);
cek('D09 Dashboard Petugas: kalender tampil (setelah KPI), Wedding Baskoro tampil pada 25 Des, tautan Detail Proyek', bersih($g)
    && strpos($g['html'], 'data-kpi-siap-keluar') < strpos($g['html'], 'id="kalender"') && proyek_tampil($kartu) === [$pW]
    && str_contains($kartu, 'proyek-detail.php?id=' . $pW) && str_contains($kartu, 'action="/photoops/pages/dashboard-petugas.php#kalender"'));
$g = minta('nina', NINA, $DU);
$kartu = kartu_kalender($g['html']);
cek('D10 Dashboard User (Nina): kalender tampil sebelum "Jadwal saya", teks khusus User, 7 Nov hanya PRJ-025', bersih($g)
    && strpos($g['html'], 'id="kalender"') < strpos($g['html'], '<h2>Jadwal saya</h2>') && str_contains($kartu, 'Jadwal proyek yang Anda ikuti sebagai PIC atau kru.')
    && proyek_tampil($kartu) === [7]);
$sebelum = potret_data();
foreach ([[SA, $DA], [PI, $DP], [NINA, $DU]] as [$uid, $hal]) {
    foreach (['2026-10', '2026-11', '2026-12', '2027-02', 'rusak'] as $bulan) {
        minta('u' . $uid, $uid, $hal, ['bulan' => $bulan, 'tanggal' => $bulan . '-15']);
        minta('u' . $uid, $uid, $KAL, ['bulan' => $bulan]);
    }
}
cek('D11 melihat/menavigasi kalender (30 request) tidak mengubah data proyek, tim, pengguna, maupun riwayat', potret_data() === $sebelum);
$bersih_semua = true;
foreach ([[SA, $DA], [PI, $DP], [RIZKY, $DU], [SARI, $DU], [NINA, $DU], [BAGAS, $DU]] as [$uid, $hal]) {
    foreach (['', '2026-02', '2028-02', '2026-12'] as $bulan) {
        $g = minta('b' . $uid, $uid, $hal, $bulan === '' ? [] : ['bulan' => $bulan]);
        $bersih_semua = $bersih_semua && bersih($g) && str_contains($g['html'], 'data-kalender-bulan=');
    }
}
cek('D12 tiga dashboard untuk 6 akun x 4 bulan tampil tanpa warning/galat PHP', $bersih_semua);

echo "\n== E. Label peran Admin (presentasi saja)\n";
$g = minta('admin', SA, $DA);
cek('E01 Dashboard Admin: sapaan tetap memakai nama ("Selamat datang, Fiki"), label peran "Admin", tanpa "Super Admin"',
    str_contains($g['html'], 'Selamat datang, Fiki') && str_contains($g['html'], '<span class="redup">Admin</span>') && str_contains($g['html'], 'Fiki Azka')
    && !str_contains($g['html'], 'Super Admin'));
$g = minta('admin', SA, 'pages/pengguna.php');
cek('E02 Manajemen Pengguna: chip saring "Admin", badge peran "Admin", opsi peran value="sa" berlabel Admin; tanpa "Super Admin"',
    bersih($g) && preg_match('/class="chip[^"]*">Admin <span class="chip-angka">1<\/span>/', $g['html']) === 1 && str_contains($g['html'], 'badge badge-tinta">Admin<')
    && str_contains($g['html'], '<option value="sa">Admin</option>') && !str_contains($g['html'], 'Super Admin'));
$g = minta('admin', SA, 'pages/pengguna.php', ['peran' => 'sa']);
cek('E03 saring peran ?peran=sa tetap bekerja (kode internal sa): hanya akun Fiki Azka', str_contains($g['html'], 'fiki.cantik') && !str_contains($g['html'], 'budi.santoso'));
$g = minta('anon', null, 'index.php');
cek('E04 halaman masuk: "Gunakan akun yang diberikan Admin" dan "Hubungi Admin"', str_contains($g['html'], 'Gunakan akun yang diberikan Admin.')
    && str_contains($g['html'], 'Lupa kata sandi? Hubungi Admin.') && !str_contains($g['html'], 'Super Admin'));
$g = minta('petugas', PI, $D, ['id' => '3', 'tab' => 'kebutuhan']);
cek('E05 Detail Proyek: "Admin atau Petugas Inventaris menentukan kebutuhan"', str_contains($g['html'], 'Admin atau Petugas Inventaris menentukan kebutuhan')
    && !str_contains($g['html'], 'Super Admin'));
$g = minta('petugas', PI, $DA);
cek('E06 RBAC tetap: Petugas membuka dashboard Admin ditolak dengan pesan peran Petugas Inventaris', str_contains($g['pesan'], 'tidak termasuk hak akses Petugas Inventaris')
    && !str_contains($g['html'], 'data-kpi-proyek-aktif'), $g['pesan']);
$g = minta('nina', NINA, 'pages/pengguna.php');
cek('E07 RBAC tetap: User/Kru tidak bisa membuka Manajemen Pengguna', str_contains($g['pesan'], 'tidak termasuk hak akses User') && !str_contains($g['html'], 'fiki.cantik'), $g['pesan']);
cek('E08 identitas akun admin tidak berubah: id 1, nama "Fiki Azka", username "fiki.cantik", peran internal "sa", Aktif',
    semua('SELECT id, nama, username, peran, status FROM pengguna WHERE id = 1')[0] === ['id' => 1, 'nama' => 'Fiki Azka', 'username' => 'fiki.cantik', 'peran' => 'sa', 'status' => 'Aktif']);
cek('E09 peran lain tidak berubah: 1 sa, 1 pi, 5 us; tidak ada nilai peran baru', semua('SELECT peran, COUNT(*) AS n FROM pengguna GROUP BY peran ORDER BY peran')
    === [['peran' => 'pi', 'n' => 1], ['peran' => 'sa', 'n' => 1], ['peran' => 'us', 'n' => 5]]);
$isi_akses = file_get_contents(AKAR_UJI . '/includes/akses.php');
$isi_pengguna = file_get_contents(AKAR_UJI . '/data/logic_pengguna.php');
cek('E10 kode RBAC: hak_akses() masih memakai kode sa/pi/us (dashboard.admin, pengguna.kelola, kehilangan.selesaikan hanya sa); peta peran sa => Admin',
    str_contains($isi_akses, "'dashboard.admin' => ['sa']") && str_contains($isi_akses, "'pengguna.kelola' => ['sa']") && str_contains($isi_akses, "'kehilangan.selesaikan' => ['sa']")
    && str_contains($isi_akses, "'proyek.semua' => ['sa', 'pi']") && str_contains($isi_pengguna, "['sa' => 'Admin', 'pi' => 'Petugas Inventaris', 'us' => 'User']"));
$riw = (int) satu("SELECT COUNT(*) FROM riwayat_aktivitas WHERE keterangan LIKE '%Super Admin%' OR objek LIKE '%Super Admin%'");
cek('E11 riwayat tersimpan tidak ditulis ulang (tidak ada UPDATE riwayat oleh fitur ini; hak aplikasi tetap tanpa UPDATE)', $riw === 0
    && !(bool) satu("SELECT has_table_privilege('photoops_si3_app', 'riwayat_aktivitas', 'UPDATE')"));

echo PHP_EOL . ($gagal ? "GAGAL: $gagal" : 'OK') . " ($lulus lulus, $gagal gagal)" . PHP_EOL;
exit($gagal ? 1 : 0);
