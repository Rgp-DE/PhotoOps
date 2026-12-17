<?php
// Uji FIX-05: ketersediaan dan reservasi eksklusif unit Studio di PostgreSQL.
// HANYA untuk database uji (nama berakhiran _test), karena uji ini menambah dan mengubah data:
//   PHOTOOPS_DB_NAME=photoops_si3_test php tests/uji_reservasi_unit.php
//
// - Proyek uji berawalan "UJIRU" (jadwal Desember 2027) dibuat sendiri; yang bertransaksi diarsipkan oleh
//   tests/bantu_bersihkan.php (transaksi tidak boleh dihapus), sisanya dihapus.
// - Unit yang dipakai diambil dengan unit_bebas_uji() (aktif, Baik, tanpa ikatan); kondisi/status unit yang diubah uji
//   dikembalikan saat selesai. Unit yang dikembalikan Rusak (insiden otomatis) tetap Rusak, sama dengan aturan aplikasi.
// Setiap request = proses PHP terpisah dengan session tertentu (= browser); uji bersamaan memakai dua proses sekaligus.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('AKAR_UJI', dirname(__DIR__));
define('FOLDER_SESI', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'photoops_ujiru_sesi');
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

// Mode anak: memanggil tambah_alokasi() langsung (uji bersamaan).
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
    try {
        if ($argv[2] === 'alokasi_studio') {
            // argv: proyek_id, kebutuhan_id, unit_id
            echo json_encode(tambah_alokasi((int) $argv[3], (int) $argv[4], ['sumber' => 'Studio', 'perlengkapan_id' => (int) $argv[5], 'nama_barang' => '',
                'vendor' => '', 'pemilik_id' => null, 'jumlah' => 1, 'status' => 'Dikonfirmasi', 'catatan' => ''])['status']);
        } elseif ($argv[2] === 'batalkan') {
            // argv: proyek_id, alokasi_id — langsung ke logika (tanpa pemeriksaan halaman)
            echo json_encode(ubah_status_alokasi((int) $argv[3], (int) $argv[4], 'batalkan')['status']);
        } elseif ($argv[2] === 'nama_proyek') {
            // argv: proyek_id, pengguna_id — nama proyek sebagaimana dilihat pengguna itu
            $_SESSION['user_id'] = (int) $argv[4];
            $_SESSION['_sidik'] = sidik_uji($_SESSION['user_id']);
            echo json_encode(nama_proyek_tertaut((int) $argv[3], ['id' => (int) $argv[4]]));
        }
    } catch (PDOException $e) {
        echo json_encode('GAGAL_PDO:' . $e->getCode());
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
// Kondisi/status asli unit yang diubah langsung oleh uji (Maintenance/Nonaktif), dipulihkan saat selesai.
$pulihkan = [];
function bersihkan(): void
{
    global $pulihkan;
    arsipkan_proyek_uji('UJIRU');
    foreach ($pulihkan as $id => [$kondisi, $aktif]) {
        jalankan('UPDATE perlengkapan SET kondisi = :k, status_aktif = :s WHERE id = :id', ['k' => $kondisi, 's' => $aktif, 'id' => $id]);
    }
    $pulihkan = [];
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

function paralel(array $arg_a, array $arg_b): array
{
    $pr = [proses_anak(array_merge(['--fungsi'], $arg_a)), proses_anak(array_merge(['--fungsi'], $arg_b))];
    $hasil = [];
    foreach ($pr as [$proses, $pipa]) {
        fclose($pipa[0]);
        $hasil[] = (string) json_decode(trim(stream_get_contents($pipa[1]) . stream_get_contents($pipa[2])), true);
        proc_close($proses);
    }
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

function buat_proyek_uji(string $nama, string $tanggal, string $status = 'Dijadwalkan'): int
{
    global $L, $D;
    $sebelum = date('Y-m-d', strtotime($tanggal . ' -1 day'));
    minta('admin', SA, $L, [], ['aksi' => 'simpan_proyek', 'id' => '', 'nama' => $nama, 'klien' => 'Klien Uji', 'lokasi' => 'Malang',
        'mulai' => $tanggal . 'T08:00', 'selesai' => $tanggal . 'T17:00', 'deadline_persiapan' => $sebelum . 'T20:00', 'pic_id' => (string) RIZKY,
        'status' => $status, 'catatan' => '']);
    $pid = (int) satu('SELECT id FROM proyek WHERE nama = :n', ['n' => $nama]);
    minta('admin', SA, $D, ['id' => (string) $pid], ['aksi' => 'tambah_anggota', 'pengguna_id' => (string) NINA]);
    return $pid;
}

function nama_kategori_uji(int $id): string
{
    return (string) satu('SELECT nama FROM kategori_perlengkapan WHERE id = :k', ['k' => $id]);
}

// Kebutuhan baru (1 unit) di proyek. Hasil: id kebutuhan.
function kebutuhan_uji(int $pid, string $nama, int $kategori): int
{
    global $D;
    minta('admin', SA, $D, ['id' => (string) $pid], ['aksi' => 'simpan_kebutuhan', 'id' => '', 'acuan' => '', 'kategori_id' => (string) $kategori, 'jumlah' => '1']);
    $kid = (int) satu('SELECT id FROM kebutuhan_proyek WHERE proyek_id = :p ORDER BY id DESC LIMIT 1', ['p' => $pid]);
    jalankan('UPDATE kebutuhan_proyek SET nama = :n WHERE id = :k', ['n' => $nama, 'k' => $kid]);
    return $kid;
}

// Alokasi Studio lewat form proyek (POST seperti browser). Hasil: [alokasi_id (0 bila ditolak), pesan + galat].
function alokasi_studio(int $pid, int $kid, int $unit, string $status = 'Dikonfirmasi'): array
{
    global $D;
    $h = minta('admin', SA, $D, ['id' => (string) $pid], ['aksi' => 'tambah_alokasi', 'kebutuhan_id' => (string) $kid, 'sumber' => 'Studio',
        'perlengkapan_id' => (string) $unit, 'nama_barang' => '', 'vendor' => '', 'pemilik_id' => '', 'jumlah' => '1', 'status' => $status, 'catatan' => '']);
    return [(int) satu("SELECT id FROM alokasi_barang WHERE kebutuhan_id = :k AND status <> 'Dibatalkan' ORDER BY id DESC LIMIT 1", ['k' => $kid]),
        $h['pesan'] . $h['galat']];
}

function aksi_alokasi(int $pid, int $aid, string $aksi): array
{
    global $D;
    return minta('admin', SA, $D, ['id' => (string) $pid], ['aksi' => $aksi, 'id' => (string) $aid]);
}

// Isi <select> unit pada dialog alokasi sebuah kebutuhan (halaman proyek, tab Kebutuhan).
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

// Baris unit di Perlengkapan › Unit inventaris (dengan saringan opsional). Hasil: HTML <tr> atau ''.
function baris_unit(string $kode, array $saring = []): string
{
    global $P;
    $h = minta('admin', SA, $P, ['tab' => 'unit'] + $saring);
    return preg_match('/<tr>\s*<td data-label="Unit">\s*<strong>' . preg_quote($kode, '/') . '<\/strong>.*?<\/tr>/s', $h['html'], $m) ? $m[0] : '';
}

// Persiapan mensyaratkan semua kebutuhan terpenuhi: kebutuhan uji yang tidak punya alokasi aktif dibuang dulu (database uji),
// lalu semua alokasi aktif proyek dicentang dan persiapan dikonfirmasi lewat halaman.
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

function keluarkan(int $pid, int $aid): array
{
    global $S;
    return minta('admin', SA, $S, [], ['aksi' => 'checkout', 'proyek_id' => (string) $pid, 'alokasi' => [(string) $aid], 'jumlah' => [$aid => '1'],
        'penerima_id' => (string) RIZKY, 'waktu' => waktu_kini(), 'catatan' => '', 'konfirmasi' => '1']);
}

function kembalikan(int $pid, int $aid, string $kondisi): array
{
    global $S;
    return minta('admin', SA, $S, [], ['aksi' => 'checkin', 'proyek_id' => (string) $pid, 'alokasi' => [(string) $aid], 'saldo' => [$aid => '1'],
        'kondisi' => [$aid => $kondisi], 'jumlah' => [], 'penyerah_id' => (string) NINA, 'waktu' => waktu_kini(), 'catatan' => $kondisi === 'Baik' ? '' : 'UJIRU kembali ' . $kondisi,
        'konfirmasi' => '1']);
}

function sisa_keluar(int $aid): int
{
    return (int) satu('SELECT COALESCE(SUM(sisa), 0) FROM v_saldo_alokasi WHERE alokasi_id = :a', ['a' => $aid]);
}

// Badge status pemakaian di baris unit inventaris.
function badge_di(string $baris, string $status, string $warna): bool
{
    return (bool) preg_match('/<td data-label="Pemakaian">\s*<span class="badge badge-' . preg_quote($warna, '/') . '">' . preg_quote($status, '/') . '<\/span>/', $baris);
}

// Keterangan di baris unit: teks awal lalu nama proyek yang tertaut ke Detail Proyek dengan ID itu, tab Kebutuhan & Alokasi.
function tertaut_di(string $baris, string $awal, string $nama, int $pid, string $tab = '&amp;tab=kebutuhan'): bool
{
    return (bool) preg_match('/' . preg_quote($awal, '/') . '<a class="tautan-kecil" href="[^"]*pages\/proyek-detail\.php\?id=' . $pid . preg_quote($tab, '/') . '">' . preg_quote($nama, '/') . '<\/a>/', $baris);
}

echo "Database uji: {$k['dbname']}\n\n== Persiapan data uji\n";
$kamera = unit_bebas_uji(1, 7);
if (count($kamera) < 7) {
    echo "[BERHENTI] Database uji tidak punya 7 unit Kamera yang bebas.\n";
    exit(1);
}
[$U1, $U2, $U3, $U4, $U5, $U6, $U7] = array_map(fn ($u) => (int) $u['id'], $kamera);
[$K1, $K2, $K3, $K4, $K5, $K6, $K7] = array_column($kamera, 'kode_unit');
$aks = (int) satu("SELECT u.id FROM perlengkapan u WHERE u.kategori_id <> 1 AND u.status_aktif = 'Aktif' AND u.kondisi = 'Baik' AND " . SYARAT_UNIT_BEBAS_UJI . " ORDER BY u.id LIMIT 1");

$pA = buat_proyek_uji('UJIRU Alfa', '2027-12-06', 'Draf');
$pB = buat_proyek_uji('UJIRU Beta', '2027-12-20');
$pC = buat_proyek_uji('UJIRU Gamma', '2027-12-13');
cek('R00 data uji: 7 unit Kamera bebas, proyek Alfa (Draf), Beta, Gamma pada tanggal yang tidak beririsan',
    $pA && $pB && $pC && satu('SELECT status FROM proyek WHERE id = :p', ['p' => $pA]) === 'Draf' && $aks > 0);

echo "\n== R01–R06 FIX-05A/B: hanya unit tersedia, reservasi eksklusif\n";
$kA1 = kebutuhan_uji($pA, 'UJIRU Kamera A1', 1);
$opsi = pilihan_unit($pA, $kA1);
cek('R01a dropdown berisi unit bebas dengan label "KODE · Nama" saja (tanpa status, tanpa disabled)',
    ada_opsi($opsi, $U1) && (bool) preg_match('/<option value="' . $U1 . '">' . preg_quote($K1, '/') . ' · [^<—]+<\/option>/u', $opsi) && !str_contains($opsi, 'disabled'), $K1);
[$aA1, $m] = alokasi_studio($pA, $kA1, $U1, 'Direncanakan');
cek('R01b proyek Draf + status Direncanakan: alokasi tersimpan dan langsung mengunci unit', $aA1 > 0, $m);
$baris = baris_unit($K1);
cek('R01c inventaris: ' . $K1 . ' berstatus Dialokasikan (kuning) dengan "Untuk UJIRU Alfa" (tertaut ke proyeknya) dan jadwalnya',
    badge_di($baris, 'Dialokasikan', 'kuning') && tertaut_di($baris, 'Untuk ', 'UJIRU Alfa', $pA) && str_contains(strip_tags($baris), 'Untuk UJIRU Alfa · ') && !str_contains($baris, 'data-unit-konflik'), strip_tags($baris));

$kB1 = kebutuhan_uji($pB, 'UJIRU Kamera B1', 1);
$opsi = pilihan_unit($pB, $kB1);
cek('R02a dropdown proyek lain TIDAK menampilkan unit yang sudah dialokasikan (walau tanggal tidak beririsan)', $opsi !== '' && !ada_opsi($opsi, $U1) && ada_opsi($opsi, $U2));
[$x, $m] = alokasi_studio($pB, $kB1, $U1);
cek('R02b POST langsung unit milik Alfa ke Beta ditolak: "Sudah dialokasikan untuk UJIRU Alfa"', $x === 0 && str_contains($m, $K1 . ': Sudah dialokasikan untuk UJIRU Alfa'), $m);

$kA2 = kebutuhan_uji($pA, 'UJIRU Kamera A2', 1);
cek('R03a kebutuhan lain di proyek yang sama juga TIDAK menawarkan unit itu', !ada_opsi(pilihan_unit($pA, $kA2), $U1));
[$x, $m] = alokasi_studio($pA, $kA2, $U1);
cek('R03b unit yang sama untuk kebutuhan lain di proyek yang sama ditolak ("Sudah dipakai di proyek ini")', $x === 0 && str_contains($m, $K1 . ': Sudah dipakai di proyek ini'), $m);

// Unit Maintenance dan Nonaktif (diubah langsung di database uji, dipulihkan saat selesai).
$pulihkan[$U5] = ['Baik', 'Aktif'];
$pulihkan[$U6] = ['Baik', 'Aktif'];
jalankan("UPDATE perlengkapan SET kondisi = 'Maintenance' WHERE id = :u", ['u' => $U5]);
jalankan("UPDATE perlengkapan SET status_aktif = 'Nonaktif' WHERE id = :u", ['u' => $U6]);
$opsi = pilihan_unit($pA, $kA2);
cek('R04a unit Maintenance dan Nonaktif tidak ditampilkan di dropdown', $opsi !== '' && !ada_opsi($opsi, $U5) && !ada_opsi($opsi, $U6));
[$x, $m] = alokasi_studio($pA, $kA2, $U5);
[$y, $n] = alokasi_studio($pA, $kA2, $U6);
cek('R04b POST langsung unit Maintenance / Nonaktif ditolak backend', $x === 0 && $y === 0 && str_contains($m, 'Kondisi Maintenance') && str_contains($n, 'Unit nonaktif'), $m . ' | ' . $n);
[$x, $m] = alokasi_studio($pA, $kA2, $aks);
[$y, $n] = alokasi_studio($pA, $kA2, 999999);
cek('R04c ID dimanipulasi: unit kategori lain dan ID yang tidak ada ditolak', $x === 0 && $y === 0 && str_contains($m, 'berkategori') && str_contains($n, 'Pilih unit'), $m . ' | ' . $n);

// Kategori tanpa unit tersedia -> keadaan kosong, Rental/Milik Kru tetap bisa dipakai. Aplikasi tidak berhak menambah
// atau menghapus kategori, jadi dipakai kategori selain Kamera dengan unit bebas paling sedikit: unit bebasnya dibuat
// Maintenance sementara (dipulihkan sesudah R05a dan saat selesai).
$kat_kosong = (int) satu("SELECT k.id FROM kategori_perlengkapan k WHERE k.id <> 1 AND EXISTS (SELECT 1 FROM perlengkapan u WHERE u.kategori_id = k.id)
    ORDER BY (SELECT COUNT(*) FROM perlengkapan u WHERE u.kategori_id = k.id AND u.status_aktif = 'Aktif' AND u.kondisi = 'Baik' AND " . SYARAT_UNIT_BEBAS_UJI . "), k.id LIMIT 1");
$sementara = semua("SELECT u.id, u.kondisi, u.status_aktif FROM perlengkapan u WHERE u.kategori_id = :k AND u.status_aktif = 'Aktif' AND u.kondisi = 'Baik'", ['k' => $kat_kosong]);
foreach ($sementara as $u) {
    $pulihkan[(int) $u['id']] = [$u['kondisi'], $u['status_aktif']];
    jalankan("UPDATE perlengkapan SET kondisi = 'Maintenance' WHERE id = :u", ['u' => $u['id']]);
}
$kA3 = kebutuhan_uji($pA, 'UJIRU Kosong A3', $kat_kosong);
$h = minta('admin', SA, $D, ['id' => (string) $pA, 'tab' => 'kebutuhan']);
$dialog = preg_match('/<dialog[^>]*id="dialog-alokasi-' . $kA3 . '".*?<\/dialog>/s', $h['html'], $mm) ? $mm[0] : '';
$select = preg_match('/<select id="dialog-alokasi-' . $kA3 . '-unit".*?<\/select>/s', $dialog, $mm) ? $mm[0] : '';
cek('R05a tidak ada unit layak: teks "Tidak ada unit Studio yang tersedia untuk dialokasikan." + pilihan Rental/Milik Kru tetap ada',
    bersih($h) && str_contains($dialog, 'Tidak ada unit Studio yang tersedia untuk dialokasikan.') && str_contains($dialog, 'value="Rental"') && str_contains($dialog, 'value="Milik Kru"')
    && $select !== '' && !preg_match('/<option value="\d+"/', $select) && str_contains($select, 'Tidak ada unit tersedia'), nama_kategori_uji($kat_kosong));
foreach ($sementara as $u) {
    jalankan('UPDATE perlengkapan SET kondisi = :k WHERE id = :u', ['k' => $u['kondisi'], 'u' => $u['id']]);
    unset($pulihkan[(int) $u['id']]);
}
$h = minta('admin', SA, $D, ['id' => (string) $pA], ['aksi' => 'tambah_alokasi', 'kebutuhan_id' => (string) $kA3, 'sumber' => 'Rental', 'perlengkapan_id' => '',
    'nama_barang' => 'UJIRU Barang Sewa', 'vendor' => 'Vendor Uji', 'pemilik_id' => '', 'jumlah' => '1', 'status' => 'Dikonfirmasi', 'catatan' => '']);
cek('R05b kebutuhan tanpa unit Studio tetap bisa dipenuhi dengan Rental', (int) satu("SELECT COUNT(*) FROM alokasi_barang WHERE kebutuhan_id = :k AND sumber = 'Rental'", ['k' => $kA3]) === 1, $h['pesan'] . $h['galat']);

// Model acuan: unit dengan model yang sama tampil lebih dulu, model lain tetap boleh dipilih.
$acuan = (string) satu('SELECT nama FROM perlengkapan WHERE id = :u', ['u' => $U4]);
minta('admin', SA, $D, ['id' => (string) $pB], ['aksi' => 'simpan_kebutuhan', 'id' => '', 'acuan' => $acuan, 'kategori_id' => '1', 'jumlah' => '1']);
$kB2 = (int) satu('SELECT id FROM kebutuhan_proyek WHERE proyek_id = :p ORDER BY id DESC LIMIT 1', ['p' => $pB]);
preg_match_all('/<option value="(\d+)">/', pilihan_unit($pB, $kB2), $mm);
$nama_opsi = array_map(fn ($id) => (string) satu('SELECT nama FROM perlengkapan WHERE id = :u', ['u' => (int) $id]), $mm[1]);
$pertama_lain = array_search(true, array_map(fn ($n) => $n !== $acuan, $nama_opsi), true);
cek('R06 model acuan tetap fleksibel: unit model acuan di atas, model lain tetap ditawarkan',
    $nama_opsi && $nama_opsi[0] === $acuan && ($pertama_lain === false || !in_array($acuan, array_slice($nama_opsi, (int) $pertama_lain), true)), implode(', ', $nama_opsi));

echo "\n== R07–R08 Bersamaan\n";
$kG1 = kebutuhan_uji($pC, 'UJIRU Kamera G1', 1);
[$x, $y] = paralel(['alokasi_studio', (string) $pB, (string) $kB1, (string) $U2], ['alokasi_studio', (string) $pC, (string) $kG1, (string) $U2]);
$st = [$x, $y];
sort($st);
cek('R07 dua proyek (tanggal berbeda) mengalokasikan unit yang sama BERSAMAAN -> satu tersimpan, satu ditolak "dialokasikan"',
    $st === ['dialokasikan', 'ok'] && (int) satu("SELECT COUNT(*) FROM alokasi_barang WHERE perlengkapan_id = :u AND status <> 'Dibatalkan'", ['u' => $U2]) === 1, json_encode([$x, $y]));
$kA4 = kebutuhan_uji($pA, 'UJIRU Kamera A4', 1);
[$x, $y] = paralel(['alokasi_studio', (string) $pA, (string) $kA2, (string) $U3], ['alokasi_studio', (string) $pA, (string) $kA4, (string) $U3]);
$st = [$x, $y];
sort($st);
cek('R08 dua kebutuhan di proyek yang sama memilih unit yang sama BERSAMAAN -> satu tersimpan, satu ditolak',
    $st === ['ok', 'sudah_di_proyek'] && (int) satu("SELECT COUNT(*) FROM alokasi_barang WHERE perlengkapan_id = :u AND status <> 'Dibatalkan'", ['u' => $U3]) === 1, json_encode([$x, $y]));
$pemilik_u2 = (int) satu("SELECT k.proyek_id FROM alokasi_barang a JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id WHERE a.perlengkapan_id = :u AND a.status <> 'Dibatalkan'", ['u' => $U2]);
$aU2 = (int) satu("SELECT id FROM alokasi_barang WHERE perlengkapan_id = :u AND status <> 'Dibatalkan'", ['u' => $U2]);
$aU3 = (int) satu("SELECT id FROM alokasi_barang WHERE perlengkapan_id = :u AND status <> 'Dibatalkan'", ['u' => $U3]);

echo "\n== R09–R12 FIX-05E: reservasi dilepas saat dibatalkan/dihapus\n";
$lawan = $pemilik_u2 === $pB ? [$pC, $kG1] : [$pB, $kB1];
aksi_alokasi($pemilik_u2, $aU2, 'batalkan_alokasi');
$baris = baris_unit($K2);
cek('R09a membatalkan alokasi (sebelum checkout) melepas reservasi: unit kembali Tersedia (hijau), tanpa teks proyek',
    satu('SELECT status FROM alokasi_barang WHERE id = :a', ['a' => $aU2]) === 'Dibatalkan' && badge_di($baris, 'Tersedia', 'hijau') && !str_contains($baris, 'data-unit-di-proyek'), strip_tags($baris));
[$aU2b, $m] = alokasi_studio($lawan[0], $lawan[1], $U2);
cek('R09b unit yang dilepas bisa dialokasikan proyek lain; riwayat alokasi lama tetap ada (Dibatalkan, tidak dihapus)',
    $aU2b > 0 && (int) satu('SELECT COUNT(*) FROM alokasi_barang WHERE id = :a', ['a' => $aU2]) === 1, $m);

aksi_alokasi($pA, $aU3, 'hapus_alokasi');
cek('R10 menghapus alokasi melepas reservasi', (int) satu('SELECT COUNT(*) FROM alokasi_barang WHERE id = :a', ['a' => $aU3]) === 0
    && ada_opsi(pilihan_unit($pB, $kB2), $U3));

$pD = buat_proyek_uji('UJIRU Delta', '2027-12-27');
$kD1 = kebutuhan_uji($pD, 'UJIRU Kamera D1', 1);
[$aD1, $m] = alokasi_studio($pD, $kD1, $U3);
aksi_alokasi($pD, $aD1, 'batalkan_alokasi');
$h = minta('admin', SA, $D, ['id' => (string) $pD], ['aksi' => 'hapus_kebutuhan', 'id' => (string) $kD1]);
cek('R11 kebutuhan dihapus (setelah alokasinya dibatalkan) -> unit bebas', $aD1 > 0 && (int) satu('SELECT COUNT(*) FROM kebutuhan_proyek WHERE id = :k', ['k' => $kD1]) === 0
    && badge_di(baris_unit($K3), 'Tersedia', 'hijau'), $h['pesan']);

$kD2 = kebutuhan_uji($pD, 'UJIRU Kamera D2', 1);
[$aD2, $m] = alokasi_studio($pD, $kD2, $U3);
$h = minta('admin', SA, $D, ['id' => (string) $pD], ['aksi' => 'simpan_proyek', 'id' => (string) $pD, 'nama' => 'UJIRU Delta', 'klien' => 'Klien Uji', 'lokasi' => 'Malang',
    'mulai' => '2027-12-27T08:00', 'selesai' => '2027-12-27T17:00', 'deadline_persiapan' => '2027-12-26T20:00', 'pic_id' => (string) RIZKY, 'status' => 'Dibatalkan', 'catatan' => '']);
cek('R12 proyek dibatalkan sebelum checkout -> unit Tersedia lagi; baris alokasi tidak dihapus/diubah',
    satu('SELECT status FROM proyek WHERE id = :p', ['p' => $pD]) === 'Dibatalkan' && satu('SELECT status FROM alokasi_barang WHERE id = :a', ['a' => $aD2]) === 'Dikonfirmasi'
    && badge_di(baris_unit($K3), 'Tersedia', 'hijau') && ada_opsi(pilihan_unit($pB, $kB2), $U3), $h['pesan'] . $h['galat']);

echo "\n== R13–R17 FIX-05F: siklus Dialokasikan -> Dipinjam -> kembali\n";
[$aB2, $m] = alokasi_studio($pB, $kB2, $U4);
cek('R13a alokasi Beta: ' . $K4 . ' Dialokasikan "Untuk UJIRU Beta"', $aB2 > 0 && str_contains(strip_tags($baris = baris_unit($K4)), 'Untuk UJIRU Beta · ') && tertaut_di($baris, 'Untuk ', 'UJIRU Beta', $pB), $m);
siapkan_proyek_uji($pB);
$h = keluarkan($pB, $aB2);
cek('R13b checkout reservasi milik proyek sendiri TIDAK terblokir', sisa_keluar($aB2) === 1, $h['pesan'] . $h['galat']);
$baris = baris_unit($K4);
cek('R13c sesudah checkout: Dipinjam (biru) dengan "Masih di UJIRU Beta" + jadwal selesai', badge_di($baris, 'Dipinjam', 'biru') && str_contains(strip_tags($baris), 'Masih di UJIRU Beta · jadwal selesai')
    && tertaut_di($baris, 'Masih di ', 'UJIRU Beta', $pB), strip_tags($baris));
// Rizky = PIC Beta; kru lain di luar tim Beta tidak boleh melihat proyeknya.
$luar_tim = (int) satu("SELECT id FROM pengguna u WHERE peran = 'us' AND status = 'Aktif' AND id <> :r
    AND NOT EXISTS (SELECT 1 FROM anggota_proyek a WHERE a.proyek_id = :p AND a.pengguna_id = u.id) ORDER BY id LIMIT 1", ['r' => RIZKY, 'p' => $pB]);
[$milik, $asing] = paralel(['nama_proyek', (string) $pB, (string) RIZKY], ['nama_proyek', (string) $pB, (string) $luar_tim]);
[$tiada] = paralel(['nama_proyek', '999999', (string) SA], ['nama_proyek', '999999', (string) PI]);
cek('R13f nama proyek hanya tertaut bila proyeknya ada dan boleh dilihat; selain itu teks biasa', $luar_tim > 0 && tertaut_di($milik, '', 'UJIRU Beta', $pB, '')
    && $asing === 'UJIRU Beta' && $tiada === 'proyek tidak ditemukan', json_encode([$milik, $asing, $tiada]));
$h = minta('admin', SA, $D, ['id' => (string) $pB, 'tab' => 'kebutuhan']);
$h2 = minta('admin', SA, $D, ['id' => (string) $pB]);
cek('R13g tujuan tautan membuka tab Kebutuhan & Alokasi; Detail Proyek tanpa tab tetap membuka Ringkasan', bersih($h) && bersih($h2)
    && (bool) preg_match('/tab=kebutuhan" class="tab aktif"/', $h['html']) && (bool) preg_match('/tab=ringkasan" class="tab aktif"/', $h2['html']));
cek('R13e tautan proyek sama di mode satu kategori', tertaut_di(baris_unit($K4, ['kategori' => '1']), 'Masih di ', 'UJIRU Beta', $pB));
$h = aksi_alokasi($pB, $aB2, 'batalkan_alokasi');
// Setelah checkout persiapan beku (P20a), jadi halaman menolak lebih dulu; logika ubah_status_alokasi() juga menolak sendiri.
[$r] = paralel(['batalkan', (string) $pB, (string) $aB2], ['batalkan', (string) $pB, (string) $aB2]);
cek('R13d alokasi yang sudah checkout tidak bisa dibatalkan, baik lewat halaman maupun langsung lewat logika (pembatalan tidak dibuka setelah checkout)',
    satu('SELECT status FROM alokasi_barang WHERE id = :a', ['a' => $aB2]) === 'Dikonfirmasi' && str_contains($h['pesan'], 'dikunci') && $r !== 'ok' && sisa_keluar($aB2) === 1,
    $h['pesan'] . ' | logika: ' . $r);
$kG2 = kebutuhan_uji($pC, 'UJIRU Kamera G2', 1);
[$x, $m] = alokasi_studio($pC, $kG2, $U4);
cek('R14 unit Dipinjam tidak ditawarkan dan POST langsung ditolak "Sedang dipinjam di UJIRU Beta"',
    !ada_opsi(pilihan_unit($pC, $kG2), $U4) && $x === 0 && str_contains($m, $K4 . ': Sedang dipinjam di UJIRU Beta'), $m);
$h = minta('admin', SA, $D, ['id' => (string) $pB], ['aksi' => 'simpan_proyek', 'id' => (string) $pB, 'nama' => 'UJIRU Beta', 'klien' => 'Klien Uji', 'lokasi' => 'Malang',
    'mulai' => '2027-12-20T08:00', 'selesai' => '2027-12-20T17:00', 'deadline_persiapan' => '2027-12-19T20:00', 'pic_id' => (string) RIZKY, 'status' => 'Selesai', 'catatan' => '']);
$baris = baris_unit($K4, ['status' => 'Dipinjam']);
// FIX-06 (aturan penyelesaian proyek): sebelumnya proyek boleh ditandai Selesai walau unit Studio belum kembali (R15 lama).
// Sekarang ditolak dengan alasan yang menyebut unitnya; unit tetap Dipinjam.
cek('R15 proyek TIDAK bisa ditandai Selesai saat unit Studio belum kembali (FIX-06); unit tetap Dipinjam',
    satu('SELECT status FROM proyek WHERE id = :p', ['p' => $pB]) !== 'Selesai' && str_contains($h['galat'], 'belum bisa ditandai Selesai') && str_contains($h['galat'], $K4)
    && badge_di($baris, 'Dipinjam', 'biru') && tertaut_di($baris, 'Masih di ', 'UJIRU Beta', $pB), $h['pesan'] . $h['galat']);
$h = kembalikan($pB, $aB2, 'Baik');
$baris = baris_unit($K4);
cek('R16 dikembalikan Baik -> reservasi lepas, unit Tersedia dan bisa dialokasikan lagi',
    sisa_keluar($aB2) === 0 && badge_di($baris, 'Tersedia', 'hijau') && ada_opsi(pilihan_unit($pC, $kG2), $U4), $h['pesan'] . $h['galat']);

[$aG2, $m] = alokasi_studio($pC, $kG2, $U4);
siapkan_proyek_uji($pC);
keluarkan($pC, $aG2);
$h = kembalikan($pC, $aG2, 'Rusak');
$kE1 = kebutuhan_uji($pA, 'UJIRU Kamera A5', 1);
[$x, $m] = alokasi_studio($pA, $kE1, $U4);
$baris = baris_unit($K4);
cek('R17 dikembalikan Rusak -> kondisi Rusak tetap memblokir: tidak ditawarkan, POST ditolak; pemakaian "Tidak Tersedia" (kondisi terpisah)',
    sisa_keluar($aG2) === 0 && satu('SELECT kondisi FROM perlengkapan WHERE id = :u', ['u' => $U4]) === 'Rusak' && !ada_opsi(pilihan_unit($pA, $kE1), $U4)
    && $x === 0 && str_contains($m, 'Kondisi Rusak') && badge_di($baris, 'Tidak Tersedia', 'merah') && str_contains($baris, 'badge-merah">Rusak'), $h['pesan'] . ' | ' . $m);

echo "\n== R18–R19 Inventaris: saringan dan ringkasan\n";
$h = minta('admin', SA, $P, ['tab' => 'unit', 'status' => 'Dialokasikan']);
preg_match_all('/<tr>\s*<td data-label="Unit">\s*<strong>([^<]+)<\/strong>.*?<\/tr>/s', $h['html'], $mm);
$semua_dialokasikan = array_reduce($mm[0], fn ($ok, $b) => $ok && badge_di($b, 'Dialokasikan', 'kuning'), true);
cek('R18 saringan Pemakaian = Dialokasikan hanya menampilkan unit Dialokasikan (termasuk ' . $K1 . ', tanpa ' . $K3 . ')',
    bersih($h) && $mm[1] && $semua_dialokasikan && in_array($K1, $mm[1], true) && !in_array($K3, $mm[1], true)
    && str_contains($h['html'], '<option value="Dialokasikan" selected>Dialokasikan</option>'), implode(',', $mm[1]));
$h = minta('admin', SA, $P, ['tab' => 'unit']);
preg_match('/data-kpi-dialokasikan>.*?<p class="kpi-angka[^"]*">(\d+)<\/p>/s', $h['html'], $kpi);
cek('R19 kartu ringkasan "Dialokasikan" = jumlah unit pada saringan Dialokasikan', isset($kpi[1]) && (int) $kpi[1] === count($mm[1]), ($kpi[1] ?? '?') . ' vs ' . count($mm[1]));

echo "\n== R20–R22 Data lama (konflik sebelum FIX-05)\n";
$pE = buat_proyek_uji('UJIRU Epsilon', '2027-12-08');
$aE = alokasi_lama_uji($pE, 'UJIRU Kamera E lama', $U1);
$baris = baris_unit($K1);
cek('R20 unit dengan dua reservasi lama: semua proyek disebut (tidak dipilih salah satu) + catatan konflik',
    badge_di($baris, 'Dialokasikan', 'kuning') && tertaut_di($baris, 'Untuk ', 'UJIRU Alfa', $pA) && tertaut_di($baris, 'Juga dialokasikan untuk ', 'UJIRU Epsilon', $pE)
    && str_contains($baris, 'data-unit-konflik-catatan'), strip_tags($baris));
$kE2 = kebutuhan_uji($pE, 'UJIRU Kamera E2', 1);
cek('R20b unit konflik tidak ditawarkan ke proyek mana pun, termasuk proyek pemegang reservasi lama', ($o1 = pilihan_unit($pE, $kE2)) !== '' && !ada_opsi($o1, $U1) && ($o2 = pilihan_unit($pA, $kE1)) !== '' && !ada_opsi($o2, $U1));

// Unit keluar di Zeta + reservasi lama di Eta: proyek peminjam jadi konteks utama, pengembalian tidak terblokir.
$pZ = buat_proyek_uji('UJIRU Zeta', '2027-12-02');
$pH = buat_proyek_uji('UJIRU Eta', '2027-12-23');
$kZ = kebutuhan_uji($pZ, 'UJIRU Kamera Z', 1);
[$aZ, $m] = alokasi_studio($pZ, $kZ, $U7);
siapkan_proyek_uji($pZ);
keluarkan($pZ, $aZ);
$aH = alokasi_lama_uji($pH, 'UJIRU Kamera H lama', $U7);
$baris = baris_unit($K7);
cek('R21a unit dipinjam + reservasi lama: Dipinjam "Masih di UJIRU Zeta" sebagai konteks utama, reservasi Eta tetap disebut',
    sisa_keluar($aZ) === 1 && badge_di($baris, 'Dipinjam', 'biru') && tertaut_di($baris, 'Masih di ', 'UJIRU Zeta', $pZ) && tertaut_di($baris, 'Juga dialokasikan untuk ', 'UJIRU Eta', $pH)
    && str_contains($baris, 'data-unit-konflik-catatan'), strip_tags($baris));
$h = kembalikan($pZ, $aZ, 'Baik');
$baris = baris_unit($K7);
cek('R21b pengembalian unit data lama tidak terblokir; unit lalu Dialokasikan "Untuk UJIRU Eta"',
    sisa_keluar($aZ) === 0 && badge_di($baris, 'Dialokasikan', 'kuning') && tertaut_di($baris, 'Untuk ', 'UJIRU Eta', $pH) && !str_contains($baris, 'data-unit-konflik-catatan'), $h['pesan'] . $h['galat']);
siapkan_proyek_uji($pH);
$h = keluarkan($pH, $aH);
cek('R22 proyek pemegang reservasi lama tetap bisa checkout unitnya sendiri', sisa_keluar($aH) === 1 && tertaut_di(baris_unit($K7), 'Masih di ', 'UJIRU Eta', $pH), $h['pesan'] . $h['galat']);
kembalikan($pH, $aH, 'Baik');

echo "\n== R23 Hak akses dan CSRF\n";
$kA6 = kebutuhan_uji($pA, 'UJIRU Kamera A6', 1);
$h = minta('rizky', RIZKY, $D, ['id' => (string) $pA], ['aksi' => 'tambah_alokasi', 'kebutuhan_id' => (string) $kA6, 'sumber' => 'Studio', 'perlengkapan_id' => (string) $U3,
    'nama_barang' => '', 'vendor' => '', 'pemilik_id' => '', 'jumlah' => '1', 'status' => 'Dikonfirmasi', 'catatan' => '']);
$h2 = minta('admin', SA, $D, ['id' => (string) $pA], ['aksi' => 'tambah_alokasi', 'kebutuhan_id' => (string) $kA6, 'sumber' => 'Studio', 'perlengkapan_id' => (string) $U3,
    'nama_barang' => '', 'vendor' => '', 'pemilik_id' => '', 'jumlah' => '1', 'status' => 'Dikonfirmasi', 'catatan' => ''], false);
cek('R23 alokasi oleh User/Kru dan tanpa token CSRF ditolak; unit tetap Tersedia',
    (int) satu('SELECT COUNT(*) FROM alokasi_barang WHERE kebutuhan_id = :k', ['k' => $kA6]) === 0 && str_contains($h['pesan'], 'tidak memiliki izin')
    && str_contains($h2['pesan'], 'kedaluwarsa') && badge_di(baris_unit($K3), 'Tersedia', 'hijau'), $h['pesan'] . ' | ' . $h2['pesan']);

$h = minta('admin', SA, $P, ['tab' => 'unit']);
cek('R24 halaman inventaris dan proyek tanpa galat PHP', bersih($h) && bersih(minta('admin', SA, $D, ['id' => (string) $pA, 'tab' => 'kebutuhan'])));

echo PHP_EOL . ($gagal ? "GAGAL: $gagal" : 'OK') . " ($lulus lulus, $gagal gagal)" . PHP_EOL;
exit($gagal ? 1 : 0);
