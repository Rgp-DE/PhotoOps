<?php
// Uji FIX-07 PIC Project Access: PIC proyek (User/Kru yang tercatat di proyek.pic_id) mengelola kebutuhan proyeknya sendiri.
// HANYA untuk database uji (nama berakhiran _test), karena uji ini menambah dan mengubah data:
//   PHOTOOPS_DB_NAME=photoops_si3_test php tests/uji_pic_proyek.php
//
// - Proyek uji berawalan "UJIPIC" (jadwal Juni 2027) dibuat sendiri dan dihapus/diarsipkan lagi di awal dan akhir uji.
// - Setiap request = proses PHP terpisah dengan session tertentu (= browser), lewat halaman sungguhan (CSRF, redirect, flash).
// - Uji bersamaan memakai proses anak yang menahan kunci baris proyek di dalam transaksi, sama seperti ubah_proyek()/tambah_alokasi().
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('AKAR_UJI', dirname(__DIR__));
define('FOLDER_SESI', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'photoops_ujipic_sesi');
require __DIR__ . '/tanggal_uji.php';
require __DIR__ . '/bantu_sidik_uji.php'; // FIX-10 F-05: sidik kata sandi untuk session uji

// ---------------------------------------------------------------------------------------------
// Mode anak: satu request halaman, hasilnya dicetak sebagai JSON (sama dengan uji_kebutuhan_alokasi.php).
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
            echo "\n@@HASIL@@" . json_encode([
                'flash' => $_SESSION['flash'] ?? [],
                'form' => $_SESSION['_form'] ?? null,
                'html' => $html,
            ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        });
    });
    chdir(dirname($_SERVER['SCRIPT_FILENAME']));
    require $_SERVER['SCRIPT_FILENAME'];
    exit;
}

// Mode anak: memanggil fungsi PHP langsung (PIC basi di dalam transaksi, uji bersamaan).
// Argumen: jenis, user_id session, lalu angka sesuai jenis.
if (($argv[1] ?? '') === '--fungsi') {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
    ini_set('session.save_path', FOLDER_SESI);
    session_name('photoops');
    session_id('fungsi' . getmypid());
    session_start();
    require AKAR_UJI . '/includes/bootstrap.php';
    restore_exception_handler();
    $jenis = $argv[2];
    $_SESSION['user_id'] = (int) $argv[3];
    $_SESSION['_sidik'] = sidik_uji($_SESSION['user_id']);
    $a = array_map('intval', array_slice($argv, 4));
    $mulai = microtime(true);
    if ($jenis === 'simpan') {          // pid, kid (0 = tambah), kategori, jumlah, pic_id
        $h = simpan_kebutuhan($a[0], $a[1], ['acuan' => '', 'kategori_id' => $a[2], 'jumlah' => $a[3]], $a[4]);
    } elseif ($jenis === 'hapus') {     // pid, kid, pic_id
        $h = hapus_kebutuhan($a[0], $a[1], $a[2]);
    } elseif ($jenis === 'preset') {    // pid, preset_id, pic_id
        $h = isi_kebutuhan_dari_preset($a[0], $a[1], $a[2]);
    } elseif ($jenis === 'penilaian') { // pid
        $np = penilaian_persiapan(cari_proyek($a[0]));
        $h = ['status' => $np['status'], 'boleh_konfirmasi' => $np['boleh_konfirmasi'], 'kurang' => $np['syarat']['kurang']];
    } elseif ($jenis === 'tahan_ganti_pic' || $jenis === 'tahan_alokasi') {
        // Kunci baris proyek (FOR UPDATE) seperti ubah_proyek()/tambah_alokasi(), tulis perubahan, beri tahu induk lewat stdout,
        // lalu tahan kunci $a[2] detik sebelum COMMIT. Proses lain yang mengubah kebutuhan proyek ini harus menunggu.
        $h = sql_transaksi(function () use ($jenis, $a) {
            kunci_proyek($a[0]);
            if ($jenis === 'tahan_ganti_pic') {
                sql_jalankan('UPDATE proyek SET pic_id = :pic WHERE id = :id', ['pic' => $a[1], 'id' => $a[0]]);
            } else {
                sql_jalankan("INSERT INTO alokasi_barang (kebutuhan_id, sumber, nama_barang, vendor, jumlah, tgl_mulai, tgl_selesai, status)
                              VALUES (:k, 'Rental', 'UJIPIC Sewa Paralel', 'Vendor Uji', 1, '2027-06-14', '2027-06-16', 'Dikonfirmasi')", ['k' => $a[1]]);
            }
            echo "KUNCI\n";
            flush();
            sql_satu('SELECT pg_sleep(:d)', ['d' => $a[2]]);
            return ['status' => 'ok'];
        });
    } else {
        $h = ['status' => 'jenis_tidak_dikenal'];
    }
    echo json_encode(['status' => $h['status'] ?? null, 'hasil' => $h, 'detik' => round(microtime(true) - $mulai, 2)], JSON_UNESCAPED_UNICODE);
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
    arsipkan_proyek_uji('UJIPIC');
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

function fungsi(array $arg): array
{
    [$proses, $pipa] = proses_anak(array_merge(['--fungsi'], array_map('strval', $arg)));
    fclose($pipa[0]);
    $keluar = stream_get_contents($pipa[1]) . stream_get_contents($pipa[2]);
    proc_close($proses);
    $baris = array_values(array_filter(explode("\n", trim($keluar)), fn ($b) => $b !== 'KUNCI'));
    return json_decode(end($baris) ?: 'null', true) ?? ['status' => 'GALAT', 'mentah' => $keluar];
}

// Proses A mengunci baris proyek dan menahannya; proses B baru dijalankan SETELAH A melaporkan "KUNCI", sehingga urutannya pasti:
// B harus menunggu COMMIT A, lalu membaca data terbaru.
function bersamaan(array $arg_a, array $arg_b): array
{
    [$proses_a, $pipa_a] = proses_anak(array_merge(['--fungsi'], array_map('strval', $arg_a)));
    fclose($pipa_a[0]);
    $tanda = trim((string) fgets($pipa_a[1]));
    [$proses_b, $pipa_b] = proses_anak(array_merge(['--fungsi'], array_map('strval', $arg_b)));
    fclose($pipa_b[0]);
    $a = stream_get_contents($pipa_a[1]) . stream_get_contents($pipa_a[2]);
    $b = stream_get_contents($pipa_b[1]) . stream_get_contents($pipa_b[2]);
    proc_close($proses_a);
    proc_close($proses_b);
    return [$tanda, json_decode(trim($a), true) ?? ['status' => 'GALAT', 'mentah' => $a], json_decode(trim($b), true) ?? ['status' => 'GALAT', 'mentah' => $b]];
}

function paralel(array $arg_a, array $arg_b): array
{
    $pr = [proses_anak(array_merge(['--fungsi'], array_map('strval', $arg_a))), proses_anak(array_merge(['--fungsi'], array_map('strval', $arg_b)))];
    $hasil = [];
    foreach ($pr as [$proses, $pipa]) {
        fclose($pipa[0]);
        $keluar = stream_get_contents($pipa[1]) . stream_get_contents($pipa[2]);
        $hasil[] = json_decode(trim($keluar), true) ?? ['status' => 'GALAT', 'mentah' => $keluar];
        proc_close($proses);
    }
    return $hasil;
}

function bersih(array $h): bool
{
    $teks = $h['html'] . $h['mentah'];
    return !preg_match('/(Warning|Notice|Deprecated|Fatal error|Uncaught|Parse error)\b|Layanan database PhotoOps sedang tidak tersedia/', $teks);
}

const SA = 1, PI = 2, RIZKY = 3, SARI = 4, BAGAS = 5, DIMAS = 6, NINA = 7;
$L = 'pages/proyek.php';
$D = 'pages/proyek-detail.php';

function buat_proyek_uji(string $nama, string $mulai, string $selesai, int $pic, string $status = 'Dijadwalkan'): int
{
    global $L;
    minta('admin', SA, $L, [], ['aksi' => 'simpan_proyek', 'id' => '', 'nama' => $nama, 'klien' => 'Klien Uji', 'lokasi' => 'Malang',
        'mulai' => $mulai, 'selesai' => $selesai, 'deadline_persiapan' => '', 'pic_id' => (string) $pic, 'status' => $status, 'catatan' => '']);
    return (int) satu('SELECT id FROM proyek WHERE nama = :n', ['n' => $nama]);
}

// Ganti PIC lewat form Ubah proyek (Super Admin), data lain dikirim apa adanya dari baris proyek.
function ganti_pic(int $pid, int $pic_baru): array
{
    global $D;
    $p = semua("SELECT nama, klien, lokasi, TO_CHAR(mulai, 'YYYY-MM-DD\"T\"HH24:MI') AS mulai, TO_CHAR(selesai, 'YYYY-MM-DD\"T\"HH24:MI') AS selesai,
                       status, catatan FROM proyek WHERE id = :id", ['id' => $pid])[0];
    return minta('admin', SA, $D, ['id' => (string) $pid], ['aksi' => 'simpan_proyek', 'id' => (string) $pid, 'nama' => $p['nama'], 'klien' => $p['klien'],
        'lokasi' => $p['lokasi'], 'mulai' => $p['mulai'], 'selesai' => $p['selesai'], 'deadline_persiapan' => '', 'pic_id' => (string) $pic_baru,
        'status' => $p['status'], 'catatan' => $p['catatan']]);
}

function form_kebutuhan(int $kategori, int $jumlah, string $acuan = '', string $id = ''): array
{
    return ['aksi' => 'simpan_kebutuhan', 'id' => $id, 'acuan' => $acuan, 'kategori_id' => (string) $kategori, 'jumlah' => (string) $jumlah];
}

function kebutuhan_proyek_db(int $pid): array
{
    return semua('SELECT id, nama, acuan, kategori_id, jumlah FROM kebutuhan_proyek WHERE proyek_id = :p ORDER BY id', ['p' => $pid]);
}

function kebutuhan_id(int $id): ?array
{
    return semua('SELECT id, proyek_id, nama, acuan, kategori_id, jumlah FROM kebutuhan_proyek WHERE id = :id', ['id' => $id])[0] ?? null;
}

function maks_kebutuhan(): int
{
    return (int) satu('SELECT COALESCE(MAX(id), 0) FROM kebutuhan_proyek');
}

// Potret data yang tidak boleh berubah saat permintaan ditolak: kebutuhan, alokasi, persiapan, status proyek uji, preset.
function potret(array $pids): string
{
    $daftar = implode(',', array_map('intval', $pids));
    return md5(json_encode([
        semua("SELECT id, proyek_id, nama, acuan, kategori_id, jumlah FROM kebutuhan_proyek WHERE proyek_id IN ($daftar) ORDER BY id"),
        semua("SELECT a.id, a.kebutuhan_id, a.status, a.diperiksa, a.diterima_pada FROM alokasi_barang a JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id
               WHERE k.proyek_id IN ($daftar) ORDER BY a.id"),
        semua("SELECT proyek_id, dikonfirmasi_pada, diperbarui_pada FROM persiapan_proyek WHERE proyek_id IN ($daftar) ORDER BY proyek_id"),
        semua("SELECT id, status, pic_id FROM proyek WHERE id IN ($daftar) ORDER BY id"),
        semua('SELECT id, nama, deskripsi, diubah_pada FROM preset_perlengkapan ORDER BY id'),
        semua('SELECT id, preset_id, nama_perlengkapan, kategori_id, jumlah FROM detail_preset ORDER BY id'),
        (int) satu('SELECT COUNT(*) FROM transaksi_barang'),
        (int) satu('SELECT COUNT(*) FROM laporan_insiden'),
    ]));
}

function riwayat_sejak(int $sejak, array $user_ids = []): array
{
    $sql = 'SELECT pengguna_id, aksi, objek, keterangan, lama, baru FROM riwayat_aktivitas WHERE id > :s';
    $p = ['s' => $sejak];
    if ($user_ids) {
        $sql .= ' AND pengguna_id IN (' . implode(',', array_map('intval', $user_ids)) . ')';
    }
    return semua($sql . ' ORDER BY id', $p);
}

function riwayat_maks(): int
{
    return (int) satu('SELECT COALESCE(MAX(id), 0) FROM riwayat_aktivitas');
}

echo "Database uji: {$k['dbname']}\n\n== Persiapan data uji\n";

// Model inventaris kategori Kamera (1) yang aktif, untuk menguji pilihan model pada form kebutuhan PIC.
$model_kamera = (string) satu("SELECT nama FROM perlengkapan WHERE kategori_id = 1 AND status_aktif = 'Aktif' ORDER BY nama LIMIT 1");
$preset = semua('SELECT p.id, p.nama, COUNT(d.id) AS n FROM preset_perlengkapan p JOIN detail_preset d ON d.preset_id = p.id
                 GROUP BY p.id, p.nama HAVING COUNT(d.id) >= 2 ORDER BY p.id LIMIT 1')[0] ?? null;
if ($model_kamera === '' || !$preset) {
    echo "[BERHENTI] Database uji tidak punya model Kamera aktif atau preset ber-item (jalankan dengan --reset).\n";
    exit(1);
}
$preset_id = (int) $preset['id'];
$preset_n = (int) $preset['n'];

$pA = buat_proyek_uji('UJIPIC Alfa', '2027-06-15T08:00', '2027-06-16T17:00', RIZKY);       // PIC Rizky, kru Nina
$pB = buat_proyek_uji('UJIPIC Beta', '2027-06-15T08:00', '2027-06-16T17:00', SARI);        // PIC Sari (proyek lain)
$pC = buat_proyek_uji('UJIPIC Charlie', '2027-06-20T08:00', '2027-06-20T17:00', RIZKY);    // barang sudah keluar (data lama)
$pE = buat_proyek_uji('UJIPIC Batal', '2027-06-22T08:00', '2027-06-22T17:00', RIZKY, 'Dibatalkan');
$pR = buat_proyek_uji('UJIPIC Race', '2027-06-25T08:00', '2027-06-25T17:00', RIZKY);       // uji bersamaan
$pP = buat_proyek_uji('UJIPIC Preset', '2027-06-27T08:00', '2027-06-27T17:00', RIZKY);     // preset paralel
$pS = buat_proyek_uji('UJIPIC Selesai', '2027-06-28T08:00', '2027-06-28T17:00', RIZKY);
minta('admin', SA, $D, ['id' => (string) $pA], ['aksi' => 'tambah_anggota', 'pengguna_id' => (string) NINA]);
cek('Persiapan: tujuh proyek uji dibuat (PIC sesuai), Nina kru di Alfa',
    $pA && $pB && $pC && $pE && $pR && $pP && $pS
    && (int) satu('SELECT pic_id FROM proyek WHERE id = :p', ['p' => $pA]) === RIZKY
    && (int) satu('SELECT pic_id FROM proyek WHERE id = :p', ['p' => $pB]) === SARI
    && (int) satu('SELECT COUNT(*) FROM anggota_proyek WHERE proyek_id = :p AND pengguna_id = :u', ['p' => $pA, 'u' => NINA]) === 1);
// Proyek Selesai: diubah langsung di database uji (proyek tanpa barang keluar), agar uji tidak bergantung pada aturan jadwal.
jalankan("UPDATE proyek SET status = 'Selesai' WHERE id = :p", ['p' => $pS]);
// Kebutuhan milik proyek lain (Beta) untuk uji lintas proyek.
$h = minta('petugas', PI, $D, ['id' => (string) $pB], form_kebutuhan(2, 1));
$kB = (int) satu('SELECT MAX(id) FROM kebutuhan_proyek WHERE proyek_id = :p', ['p' => $pB]);
cek('Persiapan: Petugas menambah kebutuhan di Beta (proyek lain)', $kB > 0, $h['pesan']);

echo "\n== P01–P05 PIC menambah kebutuhan (FIX-07B)\n";
$r0 = riwayat_maks();
$sebelum = maks_kebutuhan();
$h = minta('rizky', RIZKY, $D, ['id' => (string) $pA, 'tab' => 'kebutuhan'], form_kebutuhan(1, 2));
$kA1 = maks_kebutuhan() > $sebelum ? maks_kebutuhan() : 0;
$baris = $kA1 ? kebutuhan_id($kA1) : null;
cek('P01 PIC menambah kebutuhan Model bebas: tersimpan langsung (tanpa persetujuan), nama dari kategori',
    $baris && (int) $baris['proyek_id'] === $pA && (int) $baris['kategori_id'] === 1 && (int) $baris['jumlah'] === 2 && $baris['acuan'] === ''
    && $baris['nama'] === 'Kamera' && str_contains($h['pesan'], 'ditambahkan') && bersih($h), $h['pesan']);
$log = riwayat_sejak($r0);
cek('P02 riwayat: pelaku dari session (Rizky), aksi Kebutuhan, keterangan menandai PIC proyek',
    count($log) === 1 && (int) $log[0]['pengguna_id'] === RIZKY && $log[0]['aksi'] === 'Kebutuhan'
    && $log[0]['keterangan'] === 'Kamera × 2 ditambahkan oleh PIC proyek', json_encode($log, JSON_UNESCAPED_UNICODE));
cek('P03 tambah kebutuhan oleh PIC tidak mengalokasikan barang, tidak mengubah status proyek, dan tidak mengonfirmasi persiapan',
    (int) satu('SELECT COUNT(*) FROM alokasi_barang a JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id WHERE k.proyek_id = :p', ['p' => $pA]) === 0
    && satu('SELECT status FROM proyek WHERE id = :p', ['p' => $pA]) === 'Dijadwalkan'
    && satu('SELECT dikonfirmasi_pada FROM persiapan_proyek WHERE proyek_id = :p', ['p' => $pA]) === null);
$sebelum = maks_kebutuhan();
$h = minta('rizky', RIZKY, $D, ['id' => (string) $pA], form_kebutuhan(1, 1, $model_kamera));
$kA2 = maks_kebutuhan() > $sebelum ? maks_kebutuhan() : 0;
cek('P04 PIC menambah kebutuhan dengan model dari dropdown inventaris', $kA2 && kebutuhan_id($kA2)['acuan'] === $model_kamera && kebutuhan_id($kA2)['nama'] === $model_kamera, $h['pesan']);
$r0 = riwayat_maks();
$sebelum = maks_kebutuhan();
$tolak = [];
foreach ([
    'model di luar daftar' => form_kebutuhan(1, 1, 'Model Ketik Manual'),
    'kategori tidak ada' => form_kebutuhan(999, 1),
    'jumlah 0' => form_kebutuhan(1, 0),
    'jumlah 51' => form_kebutuhan(1, 51),
    'kategori bukan angka' => ['aksi' => 'simpan_kebutuhan', 'id' => '', 'acuan' => '', 'kategori_id' => '1 OR 1=1', 'jumlah' => '1'],
] as $ket => $form) {
    $h = minta('rizky', RIZKY, $D, ['id' => (string) $pA], $form);
    if ($h['galat'] === '' || maks_kebutuhan() !== $sebelum) {
        $tolak[] = $ket;
    }
}
cek('P05 input PIC divalidasi sama dengan Petugas (model, kategori, jumlah); tidak ada yang tersimpan dan tidak ada riwayat',
    !$tolak && riwayat_sejak($r0) === [], implode(', ', $tolak));

echo "\n== P06–P12 Otorisasi dan perlindungan lintas proyek (FIX-07A/F)\n";
$semua_pid = [$pA, $pB, $pC, $pE, $pR, $pP, $pS];
$foto = potret($semua_pid);
$r0 = riwayat_maks();
$h = minta('nina', NINA, $D, ['id' => (string) $pA], form_kebutuhan(1, 1));
cek('P06a kru biasa (bukan PIC) menambah kebutuhan lewat POST langsung ditolak', str_contains($h['pesan'], 'tidak memiliki izin'), $h['pesan']);
$h = minta('nina', NINA, $D, ['id' => (string) $pA], ['aksi' => 'isi_preset', 'preset_id' => (string) $preset_id]);
cek('P06b kru biasa memakai Isi dari preset ditolak', str_contains($h['pesan'], 'tidak memiliki izin'), $h['pesan']);
$h = minta('nina', NINA, $D, ['id' => (string) $pA], ['aksi' => 'hapus_kebutuhan', 'id' => (string) $kA1]);
cek('P06c kru biasa menghapus kebutuhan ditolak', str_contains($h['pesan'], 'tidak memiliki izin'), $h['pesan']);
$h = minta('nina', NINA, $D, ['id' => (string) $pA], form_kebutuhan(1, 5, '', (string) $kA1));
cek('P06d kru biasa mengubah kebutuhan ditolak', str_contains($h['pesan'], 'tidak memiliki izin'), $h['pesan']);
$h = minta('dimas', DIMAS, $D, ['id' => (string) $pA], form_kebutuhan(1, 1));
cek('P07 User/Kru yang tidak ditugaskan di proyek ditolak (tidak bisa membuka proyek)', str_contains($h['pesan'], 'tidak ditugaskan'), $h['pesan']);
$h = minta('sari', SARI, $D, ['id' => (string) $pA], form_kebutuhan(1, 1));
cek('P08a PIC proyek lain (Sari, PIC Beta) menambah kebutuhan di Alfa ditolak', str_contains($h['pesan'], 'tidak ditugaskan'), $h['pesan']);
$h = minta('rizky', RIZKY, $D, ['id' => (string) $pB], form_kebutuhan(1, 1));
cek('P08b PIC Alfa mengirim POST ke proyek Beta (proyek_id dimanipulasi) ditolak', str_contains($h['pesan'], 'tidak ditugaskan'), $h['pesan']);
$h = minta('rizky', RIZKY, $D, ['id' => (string) $pA], form_kebutuhan(2, 3, '', (string) $kB));
cek('P09a PIC Alfa mengubah kebutuhan milik Beta lewat proyek Alfa (kebutuhan_id lintas proyek) ditolak', str_contains($h['pesan'], 'tidak ditemukan di proyek ini'), $h['pesan']);
$h = minta('rizky', RIZKY, $D, ['id' => (string) $pA], ['aksi' => 'hapus_kebutuhan', 'id' => (string) $kB]);
cek('P09b PIC Alfa menghapus kebutuhan milik Beta lewat proyek Alfa ditolak', str_contains($h['pesan'], 'tidak ditemukan di proyek ini'), $h['pesan']);
$h = minta('rizky', RIZKY, $D, ['id' => (string) $pA], form_kebutuhan(1, 3), false);
cek('P10 POST PIC tanpa token CSRF ditolak', str_contains($h['pesan'], 'kedaluwarsa'), $h['pesan']);
$sebelum = maks_kebutuhan();
$h = minta('tamu', null, $D, ['id' => (string) $pA], form_kebutuhan(1, 1));
cek('P11 tanpa login: POST kebutuhan ditolak', maks_kebutuhan() === $sebelum && str_contains($h['pesan'], 'Silakan masuk'), $h['pesan']);
$tolak = [];
foreach ([
    'tambah_alokasi' => ['aksi' => 'tambah_alokasi', 'kebutuhan_id' => (string) $kA1, 'sumber' => 'Rental', 'perlengkapan_id' => '', 'nama_barang' => 'UJIPIC Sewa',
        'vendor' => 'Vendor', 'pemilik_id' => '', 'jumlah' => '1', 'status' => 'Dikonfirmasi', 'catatan' => ''],
    'konfirmasi_alokasi' => ['aksi' => 'konfirmasi_alokasi', 'id' => '1'],
    'batalkan_alokasi' => ['aksi' => 'batalkan_alokasi', 'id' => '1'],
    'hapus_alokasi' => ['aksi' => 'hapus_alokasi', 'id' => '1'],
    'simpan_persiapan' => ['aksi' => 'simpan_persiapan', 'diperiksa' => []],
    'konfirmasi_persiapan' => ['aksi' => 'konfirmasi_persiapan', 'proyek_id' => (string) $pA, 'konfirmasi' => '1'],
    'buka_ulang_persiapan' => ['aksi' => 'buka_ulang_persiapan', 'proyek_id' => (string) $pA, 'alasan' => 'Uji PIC buka ulang'],
    'tambah_anggota' => ['aksi' => 'tambah_anggota', 'pengguna_id' => (string) DIMAS],
] as $aksi => $form) {
    $h = minta('rizky', RIZKY, $D, ['id' => (string) $pA], $form);
    if (!str_contains($h['pesan'], 'tidak memiliki izin')) {
        $tolak[] = $aksi . ': ' . $h['pesan'];
    }
}
cek('P12a PIC tetap ditolak untuk alokasi, konfirmasi/pembatalan alokasi, persiapan, dan tim', !$tolak, implode(' | ', $tolak));
$tolak = [];
foreach ([
    ['pages/preset.php', ['aksi' => 'simpan_preset', 'id' => '', 'nama' => 'UJIPIC Preset PIC', 'deskripsi' => '']],
    ['pages/preset.php', ['aksi' => 'hapus_preset', 'id' => (string) $preset_id]],
    ['pages/serah-terima.php', ['aksi' => 'checkout', 'proyek_id' => (string) $pA]],
    ['pages/serah-terima.php', ['aksi' => 'checkin', 'proyek_id' => (string) $pA]],
    ['pages/serah-terima.php', ['aksi' => 'catat_kehilangan', 'id' => '1']],
    ['pages/perlengkapan.php', ['aksi' => 'terima_rental', 'id' => '1', 'proyek_id' => (string) $pA]],
    ['pages/perlengkapan.php', ['aksi' => 'selesaikan_kehilangan', 'id' => '1']],
    ['pages/perlengkapan.php', ['aksi' => 'pulihkan_kehilangan', 'id' => '1']],
    ['pages/perlengkapan.php', ['aksi' => 'simpan_unit', 'id' => '']],
] as [$hal, $form]) {
    $h = minta('rizky', RIZKY, $hal, [], $form);
    if (!str_contains($h['pesan'], 'tidak termasuk hak akses')) {
        $tolak[] = $hal . ' ' . $form['aksi'] . ': ' . $h['pesan'];
    }
}
cek('P12b PIC ditolak di halaman kelola preset, serah terima (checkout/pengembalian/kehilangan), rental, dan inventaris', !$tolak, implode(' | ', $tolak));
cek('P12c semua permintaan yang ditolak tidak mengubah data (kebutuhan, alokasi, persiapan, proyek, preset, transaksi, insiden)', potret($semua_pid) === $foto);
cek('P12d permintaan yang ditolak tidak menulis riwayat apa pun', riwayat_sejak($r0) === [], json_encode(riwayat_sejak($r0), JSON_UNESCAPED_UNICODE));
$r0 = riwayat_maks();
$h = minta('petugas', PI, $D, ['id' => (string) $pA], form_kebutuhan(3, 1));
$log = riwayat_sejak($r0);
cek('P12e Petugas Inventaris tetap bisa menambah kebutuhan; riwayatnya tanpa penanda PIC', str_contains($h['pesan'], 'ditambahkan') && count($log) === 1
    && (int) $log[0]['pengguna_id'] === PI && !str_contains($log[0]['keterangan'], 'PIC'), $h['pesan']);
$kA3 = (int) satu('SELECT MAX(id) FROM kebutuhan_proyek WHERE proyek_id = :p', ['p' => $pA]);

echo "\n== P13–P15 Isi dari preset oleh PIC (FIX-07C)\n";
$preset_awal = md5(json_encode([semua('SELECT * FROM preset_perlengkapan ORDER BY id'), semua('SELECT * FROM detail_preset ORDER BY id')]));
$r0 = riwayat_maks();
$n_awal = count(kebutuhan_proyek_db($pP));
$h = minta('rizky', RIZKY, $D, ['id' => (string) $pP], ['aksi' => 'isi_preset', 'preset_id' => (string) $preset_id]);
$n_baru = count(kebutuhan_proyek_db($pP)) - $n_awal;
$log = riwayat_sejak($r0);
cek('P13a PIC mengisi kebutuhan dari preset: semua item preset disalin dalam satu transaksi', $n_baru === $preset_n && str_contains($h['pesan'], $preset_n . ' kebutuhan dari preset'), $h['pesan']);
cek('P13b riwayat preset: pelaku Rizky, satu baris, menandai PIC proyek', count($log) === 1 && (int) $log[0]['pengguna_id'] === RIZKY
    && $log[0]['keterangan'] === $preset_n . ' kebutuhan ditambahkan dari preset ' . $preset['nama'] . ' oleh PIC proyek', json_encode($log, JSON_UNESCAPED_UNICODE));
$h = minta('rizky', RIZKY, $D, ['id' => (string) $pP], ['aksi' => 'isi_preset', 'preset_id' => (string) $preset_id]);
cek('P13c preset yang sama diisi lagi: semua item dilewati (aturan duplikat tetap berlaku)', count(kebutuhan_proyek_db($pP)) - $n_awal === $preset_n
    && str_contains($h['pesan'], '0 kebutuhan') && str_contains($h['pesan'], $preset_n . ' dilewati'), $h['pesan']);
cek('P14 preset hanya dibaca: master preset dan item preset tidak berubah; tidak ada alokasi otomatis',
    md5(json_encode([semua('SELECT * FROM preset_perlengkapan ORDER BY id'), semua('SELECT * FROM detail_preset ORDER BY id')])) === $preset_awal
    && (int) satu('SELECT COUNT(*) FROM alokasi_barang a JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id WHERE k.proyek_id = :p', ['p' => $pP]) === 0);
$tolak = [];
foreach (['999999', 'abc', '', '1 OR 1=1'] as $nilai) {
    $sebelum = maks_kebutuhan();
    $h = minta('rizky', RIZKY, $D, ['id' => (string) $pP], ['aksi' => 'isi_preset', 'preset_id' => $nilai]);
    if (maks_kebutuhan() !== $sebelum || !str_contains($h['galat'], 'Pilih preset')) {
        $tolak[] = $nilai;
    }
}
cek('P15 preset_id tidak sah dari PIC ditolak tanpa perubahan', !$tolak, implode(', ', $tolak));

echo "\n== P16–P21 Ubah/hapus kebutuhan oleh PIC (FIX-07D)\n";
$r0 = riwayat_maks();
$h = minta('rizky', RIZKY, $D, ['id' => (string) $pA], form_kebutuhan(2, 4, '', (string) $kA1));
$b = kebutuhan_id($kA1);
$log = riwayat_sejak($r0);
cek('P16 PIC mengubah kategori dan jumlah kebutuhan yang belum dialokasikan', (int) $b['kategori_id'] === 2 && (int) $b['jumlah'] === 4 && str_contains($h['pesan'], 'diperbarui')
    && count($log) === 1 && (int) $log[0]['pengguna_id'] === RIZKY && str_ends_with($log[0]['keterangan'], 'diperbarui oleh PIC proyek')
    && $log[0]['lama'] === '2' && $log[0]['baru'] === '4', $h['pesan']);
// Petugas mengalokasikan Rental ke kebutuhan kA3 (alokasi aktif).
$h = minta('petugas', PI, $D, ['id' => (string) $pA], ['aksi' => 'tambah_alokasi', 'kebutuhan_id' => (string) $kA3, 'sumber' => 'Rental', 'perlengkapan_id' => '',
    'nama_barang' => 'UJIPIC Sewa', 'vendor' => 'Vendor Uji', 'pemilik_id' => '', 'jumlah' => '1', 'status' => 'Direncanakan', 'catatan' => '']);
$aA3 = (int) satu('SELECT id FROM alokasi_barang WHERE kebutuhan_id = :k ORDER BY id DESC LIMIT 1', ['k' => $kA3]);
cek('P17 persiapan uji: Petugas mengalokasikan Rental (Direncanakan) ke kebutuhan', $aA3 > 0, $h['pesan']);
$foto = potret($semua_pid);
$r0 = riwayat_maks();
$h = minta('rizky', RIZKY, $D, ['id' => (string) $pA], form_kebutuhan(3, 5, '', (string) $kA3));
cek('P18a PIC mengubah kebutuhan yang sudah punya alokasi aktif ditolak dengan arahan koordinasi Petugas Inventaris',
    str_contains($h['pesan'], 'Koordinasikan perubahan dengan Petugas Inventaris') && (int) kebutuhan_id($kA3)['jumlah'] === 1, $h['pesan']);
$h = minta('rizky', RIZKY, $D, ['id' => (string) $pA], form_kebutuhan(3, 1, '', (string) $kA3));
cek('P18b ...termasuk perubahan yang tidak mengurangi jumlah (PIC tidak boleh mengubah sama sekali)', str_contains($h['pesan'], 'Koordinasikan'), $h['pesan']);
$h = minta('rizky', RIZKY, $D, ['id' => (string) $pA], ['aksi' => 'hapus_kebutuhan', 'id' => (string) $kA3]);
cek('P18c PIC menghapus kebutuhan yang sudah punya alokasi aktif ditolak', kebutuhan_id($kA3) !== null && str_contains($h['pesan'], 'Koordinasikan'), $h['pesan']);
$h = minta('rizky', RIZKY, $D, ['id' => (string) $pA], ['aksi' => 'batalkan_alokasi', 'id' => (string) $aA3]);
cek('P18d PIC membatalkan alokasi ditolak', str_contains($h['pesan'], 'tidak memiliki izin'), $h['pesan']);
cek('P18e penolakan tidak mengubah data dan tidak menulis riwayat', potret($semua_pid) === $foto && riwayat_sejak($r0) === []);
$r = fungsi(['simpan', RIZKY, $pA, $kA3, 3, 9, RIZKY]);
$r2 = fungsi(['hapus', RIZKY, $pA, $kA3, RIZKY]);
cek('P18f lapis transaksi: simpan_kebutuhan/hapus_kebutuhan sebagai PIC menolak kebutuhan beralokasi (terkunci_pic / masih_alokasi)',
    $r['status'] === 'terkunci_pic' && $r2['status'] === 'masih_alokasi' && potret($semua_pid) === $foto, json_encode([$r, $r2]));
$h = minta('petugas', PI, $D, ['id' => (string) $pA], form_kebutuhan(3, 2, '', (string) $kA3));
cek('P19 Petugas Inventaris tetap bisa mengubah kebutuhan beralokasi sesuai aturan lama (jumlah tidak kurang dari terisi)',
    (int) kebutuhan_id($kA3)['jumlah'] === 2 && str_contains($h['pesan'], 'diperbarui'), $h['pesan']);
minta('petugas', PI, $D, ['id' => (string) $pA], ['aksi' => 'batalkan_alokasi', 'id' => (string) $aA3]);
$h = minta('rizky', RIZKY, $D, ['id' => (string) $pA], form_kebutuhan(3, 3, '', (string) $kA3));
cek('P20 setelah alokasinya dibatalkan (tidak ada alokasi aktif) PIC boleh mengubah kebutuhan itu lagi',
    satu('SELECT status FROM alokasi_barang WHERE id = :a', ['a' => $aA3]) === 'Dibatalkan' && (int) kebutuhan_id($kA3)['jumlah'] === 3, $h['pesan']);
$r0 = riwayat_maks();
$h = minta('rizky', RIZKY, $D, ['id' => (string) $pA], ['aksi' => 'hapus_kebutuhan', 'id' => (string) $kA2]);
$log = riwayat_sejak($r0);
cek('P21 PIC menghapus kebutuhan tanpa alokasi; riwayat pelaku Rizky', kebutuhan_id($kA2) === null && str_contains($h['pesan'], 'dihapus')
    && count($log) === 1 && (int) $log[0]['pengguna_id'] === RIZKY && $log[0]['keterangan'] === $model_kamera . ' dihapus oleh PIC proyek', $h['pesan']);

echo "\n== P22–P26 Tahapan proyek dan persiapan (FIX-07D lifecycle)\n";
$np = fungsi(['penilaian', SA, $pA]);
cek('P22 kebutuhan baru dari PIC membuat persiapan belum lengkap (tidak tampil "siap"); konfirmasi tidak dibolehkan',
    $np['status'] !== 'GALAT' && !$np['hasil']['boleh_konfirmasi'] && $np['hasil']['kurang'] > 0 && $np['hasil']['status'] !== 'Siap untuk Dikonfirmasi', json_encode($np));
// Persiapan dikonfirmasi (diset langsung di DB uji): kebutuhan dikunci, termasuk untuk PIC.
jalankan('UPDATE persiapan_proyek SET dikonfirmasi_pada = NOW(), dikonfirmasi_oleh = :pi WHERE proyek_id = :p', ['pi' => PI, 'p' => $pA]);
$foto = potret($semua_pid);
$r0 = riwayat_maks();
$h1 = minta('rizky', RIZKY, $D, ['id' => (string) $pA], form_kebutuhan(1, 1));
$h2 = minta('rizky', RIZKY, $D, ['id' => (string) $pA], ['aksi' => 'isi_preset', 'preset_id' => (string) $preset_id]);
$h3 = minta('rizky', RIZKY, $D, ['id' => (string) $pA], ['aksi' => 'hapus_kebutuhan', 'id' => (string) $kA1]);
$r = fungsi(['simpan', RIZKY, $pA, 0, 1, 1, RIZKY]);
$g = minta('rizky', RIZKY, $D, ['id' => (string) $pA, 'tab' => 'kebutuhan']);
cek('P23 persiapan sudah dikonfirmasi: tambah/preset/hapus oleh PIC ditolak (halaman dan transaksi), tanpa perubahan dan riwayat',
    str_contains($h1['pesan'], 'sudah dikonfirmasi selesai') && str_contains($h2['pesan'], 'sudah dikonfirmasi selesai') && str_contains($h3['pesan'], 'sudah dikonfirmasi selesai')
    && $r['status'] === 'persiapan_terkunci' && potret($semua_pid) === $foto && riwayat_sejak($r0) === []
    && str_contains($h1['pesan'], 'Hubungi Petugas Inventaris') && !str_contains($h1['pesan'], 'Buka ulang persiapan'), $h1['pesan'] . ' / ' . $r['status']);
cek('P23b tampilan PIC saat persiapan dikonfirmasi: tombol kelola kebutuhan disembunyikan, arahan menghubungi Petugas Inventaris',
    bersih($g) && !str_contains($g['html'], 'Tambah kebutuhan') && !str_contains($g['html'], 'id="dialog-kebutuhan"') && str_contains($g['html'], 'Hubungi Petugas Inventaris'));
jalankan('UPDATE persiapan_proyek SET dikonfirmasi_pada = NULL, dikonfirmasi_oleh = NULL WHERE proyek_id = :p', ['p' => $pA]);
$foto = potret($semua_pid);
$r0 = riwayat_maks();
$tolak = [];
foreach ([$pE => 'Dibatalkan', $pS => 'Selesai'] as $pid => $status) {
    $h = minta('rizky', RIZKY, $D, ['id' => (string) $pid], form_kebutuhan(1, 1));
    $h2 = minta('rizky', RIZKY, $D, ['id' => (string) $pid], ['aksi' => 'isi_preset', 'preset_id' => (string) $preset_id]);
    $r = fungsi(['simpan', RIZKY, $pid, 0, 1, 1, RIZKY]);
    $g = minta('rizky', RIZKY, $D, ['id' => (string) $pid, 'tab' => 'kebutuhan']);
    if (!str_contains($h['pesan'], 'berstatus ' . $status) || !str_contains($h2['pesan'], 'berstatus ' . $status) || $r['status'] !== 'proyek_tutup'
        || str_contains($g['html'], 'Tambah kebutuhan') || !bersih($g)) {
        $tolak[] = $status . ': ' . $h['pesan'] . ' / ' . $r['status'];
    }
}
cek('P24 proyek Dibatalkan dan Selesai: PIC tidak bisa menambah kebutuhan/preset (halaman dan transaksi), tombol tidak tampil',
    !$tolak && potret($semua_pid) === $foto && riwayat_sejak($r0) === [], implode(' | ', $tolak));
// Data lama: barang proyek Charlie sudah tercatat keluar tanpa konfirmasi persiapan. Transaksi ditulis langsung di DB uji
// (proyek diarsipkan otomatis di akhir uji, sama seperti suite serah terima).
minta('petugas', PI, $D, ['id' => (string) $pC], form_kebutuhan(1, 2));
$kC = (int) satu('SELECT MAX(id) FROM kebutuhan_proyek WHERE proyek_id = :p', ['p' => $pC]);
minta('petugas', PI, $D, ['id' => (string) $pC], ['aksi' => 'tambah_alokasi', 'kebutuhan_id' => (string) $kC, 'sumber' => 'Rental', 'perlengkapan_id' => '',
    'nama_barang' => 'UJIPIC Sewa Charlie', 'vendor' => 'Vendor Uji', 'pemilik_id' => '', 'jumlah' => '1', 'status' => 'Dikonfirmasi', 'catatan' => '']);
$aC = (int) satu('SELECT id FROM alokasi_barang WHERE kebutuhan_id = :k ORDER BY id DESC LIMIT 1', ['k' => $kC]);
$trx = satu("INSERT INTO transaksi_barang (kode, proyek_id, jenis, waktu, petugas_id, penerima, catatan, dicatat_pada)
             VALUES ('TRX-' || LPAD(nextval('seq_kode_transaksi')::text, 3, '0'), :p, 'Keluar', NOW(), :pi, 'Rizky Pratama', 'UJIPIC data lama', NOW()) RETURNING id",
    ['p' => $pC, 'pi' => PI]);
jalankan("INSERT INTO detail_transaksi (transaksi_id, alokasi_id, kondisi, jumlah) VALUES (:t, :a, 'Baik', 1)", ['t' => $trx, 'a' => $aC]);
$foto = potret($semua_pid);
$r0 = riwayat_maks();
$h = minta('rizky', RIZKY, $D, ['id' => (string) $pC], form_kebutuhan(2, 1));
$h2 = minta('rizky', RIZKY, $D, ['id' => (string) $pC], ['aksi' => 'isi_preset', 'preset_id' => (string) $preset_id]);
$r = fungsi(['simpan', RIZKY, $pC, 0, 2, 1, RIZKY]);
$r2 = fungsi(['preset', RIZKY, $pC, $preset_id, RIZKY]);
$g = minta('rizky', RIZKY, $D, ['id' => (string) $pC, 'tab' => 'kebutuhan']);
cek('P25 barang proyek sudah tercatat keluar (checkout): PIC ditolak di halaman dan transaksi (sudah_keluar), tanpa perubahan/riwayat',
    str_contains($h['pesan'], 'sudah mulai tercatat keluar') && str_contains($h2['pesan'], 'sudah mulai tercatat keluar')
    && $r['status'] === 'sudah_keluar' && $r2['status'] === 'sudah_keluar' && potret($semua_pid) === $foto && riwayat_sejak($r0) === [], $h['pesan'] . ' / ' . $r['status']);
cek('P25b tampilan PIC setelah checkout: tanpa tombol kelola kebutuhan, ada pemberitahuan koordinasi', bersih($g) && !str_contains($g['html'], 'Tambah kebutuhan')
    && str_contains($g['html'], 'data-kunci-pic') && !str_contains($g['html'], 'id="dialog-kebutuhan"'));
$h = minta('petugas', PI, $D, ['id' => (string) $pC], form_kebutuhan(2, 1));
cek('P26 aturan Petugas Inventaris tidak berubah di proyek yang sama', str_contains($h['pesan'], 'ditambahkan'), $h['pesan']);

echo "\n== P27–P31 Penggantian PIC (FIX-07A)\n";
$n_kebutuhan = count(kebutuhan_proyek_db($pA));
$n_riwayat_rizky = (int) satu("SELECT COUNT(*) FROM riwayat_aktivitas WHERE pengguna_id = :u AND keterangan LIKE '%oleh PIC proyek'", ['u' => RIZKY]);
$h = ganti_pic($pA, BAGAS);
cek('P27 Super Admin mengganti PIC Alfa: Rizky -> Bagas (Rizky menjadi kru)', (int) satu('SELECT pic_id FROM proyek WHERE id = :p', ['p' => $pA]) === BAGAS
    && (int) satu('SELECT COUNT(*) FROM anggota_proyek WHERE proyek_id = :p AND pengguna_id = :u', ['p' => $pA, 'u' => RIZKY]) === 1, $h['pesan']);
cek('P28 penggantian PIC tidak menghapus kebutuhan maupun riwayat PIC lama', count(kebutuhan_proyek_db($pA)) === $n_kebutuhan
    && (int) satu("SELECT COUNT(*) FROM riwayat_aktivitas WHERE pengguna_id = :u AND keterangan LIKE '%oleh PIC proyek'", ['u' => RIZKY]) === $n_riwayat_rizky);
$foto = potret($semua_pid);
$r0 = riwayat_maks();
$h1 = minta('rizky', RIZKY, $D, ['id' => (string) $pA], form_kebutuhan(1, 1));
$h2 = minta('rizky', RIZKY, $D, ['id' => (string) $pA], ['aksi' => 'hapus_kebutuhan', 'id' => (string) $kA1]);
$h3 = minta('rizky', RIZKY, $D, ['id' => (string) $pA], ['aksi' => 'isi_preset', 'preset_id' => (string) $preset_id]);
$g = minta('rizky', RIZKY, $D, ['id' => (string) $pA, 'tab' => 'kebutuhan']);
cek('P29 PIC lama (sekarang kru) langsung kehilangan hak: tambah/hapus/preset ditolak, tombol dan penanda PIC hilang',
    str_contains($h1['pesan'], 'tidak memiliki izin') && str_contains($h2['pesan'], 'tidak memiliki izin') && str_contains($h3['pesan'], 'tidak memiliki izin')
    && potret($semua_pid) === $foto && riwayat_sejak($r0) === [] && bersih($g) && !str_contains($g['html'], 'Tambah kebutuhan')
    && !str_contains($g['html'], 'data-penanda-pic') && !str_contains($g['html'], 'id="dialog-kebutuhan"'), $h1['pesan']);
$sebelum = maks_kebutuhan();
$h = minta('bagas', BAGAS, $D, ['id' => (string) $pA], form_kebutuhan(4, 1));
$log = riwayat_sejak($r0);
cek('P30 PIC baru (Bagas) langsung mendapat hak mengelola kebutuhan Alfa; riwayat pelaku Bagas',
    maks_kebutuhan() > $sebelum && str_contains($h['pesan'], 'ditambahkan') && count($log) === 1 && (int) $log[0]['pengguna_id'] === BAGAS, $h['pesan']);
$r = fungsi(['simpan', RIZKY, $pA, 0, 1, 1, RIZKY]);
$r2 = fungsi(['hapus', RIZKY, $pA, $kA1, RIZKY]);
$r3 = fungsi(['preset', RIZKY, $pA, $preset_id, RIZKY]);
cek('P31 PIC basi di lapis transaksi: simpan/hapus/preset dengan pic_id lama -> bukan_pic, tanpa perubahan',
    $r['status'] === 'bukan_pic' && $r2['status'] === 'bukan_pic' && $r3['status'] === 'bukan_pic' && kebutuhan_id($kA1) !== null, json_encode([$r['status'], $r2['status'], $r3['status']]));
// Akun PIC dinonaktifkan: hak PIC ikut hilang.
jalankan("UPDATE pengguna SET status = 'Nonaktif' WHERE id = :u", ['u' => BAGAS]);
$r = fungsi(['simpan', SA, $pA, 0, 1, 1, BAGAS]);
jalankan("UPDATE pengguna SET status = 'Aktif' WHERE id = :u", ['u' => BAGAS]);
cek('P31b PIC yang akunnya nonaktif ditolak di lapis transaksi (bukan_pic)', $r['status'] === 'bukan_pic', json_encode($r));

echo "\n== P32–P34 Bersamaan (penguncian baris proyek)\n";
$h = minta('rizky', RIZKY, $D, ['id' => (string) $pR], form_kebutuhan(1, 1));
$kR = (int) satu('SELECT MAX(id) FROM kebutuhan_proyek WHERE proyek_id = :p', ['p' => $pR]);
cek('P32 persiapan uji: PIC Rizky menambah kebutuhan di proyek Race', $kR > 0, $h['pesan']);
$r0 = riwayat_maks();
[$tanda, $a, $b] = bersamaan(['tahan_alokasi', PI, $pR, $kR, 2], ['simpan', RIZKY, $pR, $kR, 1, 5, RIZKY]);
cek('P33 alokasi oleh Petugas bersamaan dengan edit PIC: edit PIC menunggu kunci proyek lalu ditolak (terkunci_pic); jumlah tetap 1',
    $tanda === 'KUNCI' && $a['status'] === 'ok' && $b['status'] === 'terkunci_pic' && $b['detik'] >= 1.0 && (int) kebutuhan_id($kR)['jumlah'] === 1
    && riwayat_sejak($r0, [RIZKY]) === [], json_encode([$tanda, $a['status'], $b]));
$sebelum = count(kebutuhan_proyek_db($pR));
[$tanda, $a, $b] = bersamaan(['tahan_ganti_pic', SA, $pR, SARI, 2], ['simpan', RIZKY, $pR, 0, 2, 1, RIZKY]);
cek('P34 penggantian PIC bersamaan dengan tambah kebutuhan oleh PIC lama: tambah menunggu lalu ditolak (bukan_pic), tanpa baris baru',
    $tanda === 'KUNCI' && $a['status'] === 'ok' && $b['status'] === 'bukan_pic' && $b['detik'] >= 1.0 && count(kebutuhan_proyek_db($pR)) === $sebelum
    && riwayat_sejak($r0, [RIZKY]) === [], json_encode([$tanda, $a['status'], $b]));
$sebelum = count(kebutuhan_proyek_db($pP));
jalankan('DELETE FROM kebutuhan_proyek WHERE proyek_id = :p', ['p' => $pP]);
[$a, $b] = paralel(['preset', RIZKY, $pP, $preset_id, RIZKY], ['preset', RIZKY, $pP, $preset_id, RIZKY]);
cek('P35 dua "Isi dari preset" PIC dikirim bersamaan: item tidak tergandakan (satu menambah, satu melewati)',
    $a['status'] === 'ok' && $b['status'] === 'ok' && count(kebutuhan_proyek_db($pP)) === $preset_n
    && $a['hasil']['tambah'] + $b['hasil']['tambah'] === $preset_n && $a['hasil']['lewat'] + $b['hasil']['lewat'] === $preset_n, json_encode([$a['hasil'], $b['hasil']]));

echo "\n== P36–P39 Tampilan (FIX-07E)\n";
// Alfa sekarang ber-PIC Bagas; Rizky kru. Tambah satu alokasi agar tombol alokasi dan catatan PIC bisa diperiksa.
minta('petugas', PI, $D, ['id' => (string) $pA], ['aksi' => 'tambah_alokasi', 'kebutuhan_id' => (string) $kA1, 'sumber' => 'Rental', 'perlengkapan_id' => '',
    'nama_barang' => 'UJIPIC Sewa UI', 'vendor' => 'Vendor Uji', 'pemilik_id' => '', 'jumlah' => '1', 'status' => 'Direncanakan', 'catatan' => '']);
$kA_bebas = (int) satu('SELECT MAX(id) FROM kebutuhan_proyek WHERE proyek_id = :p', ['p' => $pA]);
$g = minta('bagas', BAGAS, $D, ['id' => (string) $pA, 'tab' => 'kebutuhan']);
$html = $g['html'];
$hilang = [];
foreach ([
    'penanda PIC Proyek' => 'data-penanda-pic>PIC Proyek<',
    'keterangan tab PIC' => 'Tentukan kebutuhan perlengkapan proyek. Pemenuhan dan alokasi barang dikelola oleh Petugas Inventaris.',
    'tombol Tambah kebutuhan' => '<span>Tambah kebutuhan</span>',
    'tombol Isi dari preset' => '<span>Isi dari preset</span>',
    'dialog kebutuhan' => 'id="dialog-kebutuhan"',
    'dialog preset' => 'id="dialog-isi-preset"',
    'dropdown model bergantung kategori' => 'data-model-kategori="kategori_id"',
    'catatan koordinasi pada kebutuhan beralokasi' => 'data-catatan-pic',
] as $ket => $teks) {
    if (!str_contains($html, $teks)) {
        $hilang[] = $ket;
    }
}
$ada = [];
foreach ([
    'tombol Alokasikan' => 'data-buka="dialog-alokasi-',
    'konfirmasi alokasi' => 'konfirmasi_alokasi',
    'batalkan alokasi' => 'batalkan_alokasi',
    'hapus alokasi' => 'hapus_alokasi',
    'input nama kebutuhan manual' => 'name="nama"',
] as $ket => $teks) {
    if (str_contains($html, $teks)) {
        $ada[] = $ket;
    }
}
// Kebutuhan beralokasi (kA1) tanpa tombol ubah/hapus; kebutuhan tanpa alokasi (kA_bebas) punya keduanya.
$ubah_k = fn (int $kid) => preg_match('/data-buka="dialog-kebutuhan" data-isi="\{&quot;id&quot;:' . $kid . ',/', $html) === 1;
$hapus_k = fn (int $kid) => preg_match('/&quot;aksi&quot;:&quot;hapus_kebutuhan&quot;,&quot;id&quot;:' . $kid . ',/', $html) === 1;
cek('P36 tampilan PIC: penanda, keterangan, Tambah kebutuhan, Isi dari preset, dialog FIX-03 (dropdown bergantung), catatan koordinasi',
    bersih($g) && !$hilang, implode(', ', $hilang));
cek('P37 tampilan PIC: tanpa tombol alokasi/konfirmasi/pembatalan; tanpa input nama manual', !$ada, implode(', ', $ada));
cek('P38 tampilan PIC: ubah/hapus hanya pada kebutuhan tanpa alokasi', !$ubah_k($kA1) && !$hapus_k($kA1) && $ubah_k($kA_bebas) && $hapus_k($kA_bebas));
$tidak = [];
foreach (['persiapan' => ['Simpan progres', 'Konfirmasi Persiapan Selesai', 'dialog-buka-persiapan', 'data-centang-semua'], 'serah' => ['Buka serah terima', 'data-tautan-keluar'],
    'ringkasan' => ['Ubah proyek', 'dialog-anggota', 'lepas_anggota']] as $tab => $teks_daftar) {
    $gt = minta('bagas', BAGAS, $D, ['id' => (string) $pA, 'tab' => $tab]);
    foreach ($teks_daftar as $teks) {
        if (str_contains($gt['html'], $teks) || !bersih($gt)) {
            $tidak[] = $tab . ': ' . $teks;
        }
    }
}
cek('P38b tab lain untuk PIC: tanpa checklist/konfirmasi persiapan, checkout/serah terima, ubah proyek, kelola tim', !$tidak, implode(', ', $tidak));
$gk = minta('nina', NINA, $D, ['id' => (string) $pA, 'tab' => 'kebutuhan']);
$gp = minta('petugas', PI, $D, ['id' => (string) $pA, 'tab' => 'kebutuhan']);
cek('P39a tampilan kru biasa: tanpa tombol kelola, tanpa dialog, tanpa penanda PIC', bersih($gk) && !str_contains($gk['html'], 'Tambah kebutuhan')
    && !str_contains($gk['html'], 'Isi dari preset') && !str_contains($gk['html'], 'id="dialog-kebutuhan"') && !str_contains($gk['html'], 'data-penanda-pic')
    && !str_contains($gk['html'], 'hapus_kebutuhan') && !str_contains($gk['html'], 'data-keterangan-pic'));
cek('P39b tampilan Petugas Inventaris tidak berubah: tombol kebutuhan + alokasi, keterangan lama, tanpa penanda PIC', bersih($gp)
    && str_contains($gp['html'], '<span>Tambah kebutuhan</span>') && str_contains($gp['html'], 'data-buka="dialog-alokasi-') && str_contains($gp['html'], 'batalkan_alokasi')
    && str_contains($gp['html'], 'Admin atau Petugas Inventaris menentukan kebutuhan') && !str_contains($gp['html'], 'data-penanda-pic')
    && !str_contains($gp['html'], 'data-catatan-pic'));
$gl = minta('bagas', BAGAS, $L);
cek('P39c daftar Proyek Saya untuk PIC tampil tanpa galat dan menandai peran PIC', bersih($gl) && str_contains($gl['html'], 'UJIPIC Alfa') && str_contains($gl['html'], '>PIC<'));

echo PHP_EOL . ($gagal ? "GAGAL: $gagal" : 'OK') . " ($lulus lulus, $gagal gagal)" . PHP_EOL;
exit($gagal ? 1 : 0);
