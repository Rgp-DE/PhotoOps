<?php
// Uji FIX-08 Recheck Lapangan: pemeriksaan perlengkapan oleh PIC proyek sebelum meninggalkan lokasi (sumber data, hak akses,
// validasi isian, penyimpanan kepala-rincian, integrasi Serah Terima/kehilangan, uji bersamaan, dan tampilan).
// HANYA untuk database uji (nama berakhiran _test), karena uji ini menambah dan mengubah data:
//   PHOTOOPS_DB_NAME=photoops_si3_test php tests/uji_recheck_lapangan.php
//
// - Proyek uji berawalan "UJIRC" (jadwal Mei 2028) dibuat sendiri; yang bertransaksi diarsipkan oleh tests/bantu_bersihkan.php.
//   Hasil recheck tidak bisa dihapus aplikasi (hak SELECT, INSERT) dan tetap ada di database _test sampai --reset berikutnya.
// - Setiap request = proses PHP terpisah dengan session tertentu (= browser), lewat halaman sungguhan (CSRF, redirect, flash).
// - Uji bersamaan memakai proses anak dengan koneksi PostgreSQL sendiri: proses A mengunci baris proyek (atau akun) di dalam
//   transaksi dan menahannya; proses B baru dijalankan setelah A melaporkan "KUNCI", jadi B pasti menunggu COMMIT A.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('AKAR_UJI', dirname(__DIR__));
define('FOLDER_SESI', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'photoops_ujirc_sesi');
require __DIR__ . '/tanggal_uji.php';
require __DIR__ . '/bantu_sidik_uji.php'; // FIX-10 F-05: sidik kata sandi untuk session uji

// ---------------------------------------------------------------------------------------------
// Mode anak: satu request halaman, hasilnya dicetak sebagai JSON.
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

// Mode anak: memanggil logika langsung (uji bersamaan). Argumen: jenis, user_id session, angka sesuai jenis, waktu mulai (unix).
if (($argv[1] ?? '') === '--fungsi') {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
    ini_set('session.save_path', FOLDER_SESI);
    session_name('photoops');
    session_id('fungsi' . getmypid() . mt_rand());
    session_start();
    require AKAR_UJI . '/includes/bootstrap.php';
    restore_exception_handler();
    $jenis = $argv[2];
    $_SESSION['user_id'] = (int) $argv[3];
    $_SESSION['_sidik'] = sidik_uji($_SESSION['user_id']);
    $a = array_map('intval', array_slice($argv, 4, -1));
    $mulai_pada = (float) end($argv);
    sql_satu('SELECT 1 AS siap');
    while (microtime(true) < $mulai_pada) {
        usleep(2000);
    }
    $mulai = microtime(true);
    try {
        if ($jenis === 'konfirmasi') {
            // Snapshot daftar barang dibaca SEBELUM konfirmasi (seperti formulir yang sudah terbuka), semua barang ditemukan.
            $item = [];
            foreach (barang_recheck($a[0]) as $b) {
                $item[(int) $b['alokasi']['id']] = ['diperiksa' => $b['jumlah'], 'ditemukan' => $b['jumlah'], 'catatan' => ''];
            }
            $h = konfirmasi_recheck($a[0], (int) $argv[3], $item, '');
        } elseif ($jenis === 'konfirmasi_asing' || $jenis === 'konfirmasi_tukar') {
            // Langsung ke logika backend (melewati validasi halaman): snapshot proyek sendiri + alokasi proyek lain ($a[1]),
            // atau satu alokasi sendiri ditukar dengan alokasi proyek lain berjumlah sama. Harus ditolak di dalam transaksi.
            $item = [];
            foreach (barang_recheck($a[0]) as $b) {
                $item[(int) $b['alokasi']['id']] = ['diperiksa' => $b['jumlah'], 'ditemukan' => $b['jumlah'], 'catatan' => ''];
            }
            if ($jenis === 'konfirmasi_tukar') {
                foreach ($item as $aid => $i) {
                    if ($i['diperiksa'] === 1) {
                        unset($item[$aid]);
                        break;
                    }
                }
            }
            $item[$a[1]] = ['diperiksa' => 1, 'ditemukan' => 1, 'catatan' => ''];
            $h = konfirmasi_recheck($a[0], (int) $argv[3], $item, '');
        } elseif (in_array($jenis, ['tahan_ganti_pic', 'tahan_kembali', 'tahan_tutup'], true)) {
            // Kunci baris proyek seperti ubah_proyek()/proses_pengembalian(), tulis perubahan, beri tahu induk, tahan kunci.
            $h = sql_transaksi(function () use ($jenis, $a) {
                $p = kunci_proyek($a[0]);
                if ($jenis === 'tahan_ganti_pic') {
                    sql_jalankan('UPDATE proyek SET pic_id = :pic WHERE id = :id', ['pic' => $a[1], 'id' => $a[0]]);
                } elseif ($jenis === 'tahan_kembali') {
                    $al = cari_alokasi($a[1]);
                    $hk = proses_pengembalian($p, [['alokasi' => $al, 'per_kondisi' => ['Baik' => 1, 'Maintenance' => 0, 'Rusak' => 0],
                        'trx_asal' => 0]], null, sekarang(), 'UJIRC kembali bersamaan');
                    if ($hk['status'] !== 'ok') {
                        return $hk;
                    }
                } else {
                    // Simulasi penutupan proyek (aturan penutupan biasa menolak bila barang masih di luar; di sini status
                    // ditulis langsung agar pemeriksaan "proyek ditutup" di dalam konfirmasi_recheck() teruji).
                    sql_jalankan("UPDATE proyek SET status = 'Selesai' WHERE id = :id", ['id' => $a[0]]);
                }
                echo "KUNCI\n";
                flush();
                sql_satu('SELECT pg_sleep(:d)', ['d' => end($a)]);
                return ['status' => 'ok'];
            });
        } elseif ($jenis === 'tahan_nonaktif') {
            // Nonaktifkan akun (UPDATE mengunci baris pengguna) lalu tahan; FOR SHARE di konfirmasi_recheck() harus menunggu.
            $h = sql_transaksi(function () use ($a) {
                sql_jalankan("UPDATE pengguna SET status = 'Nonaktif' WHERE id = :id", ['id' => $a[0]]);
                echo "KUNCI\n";
                flush();
                sql_satu('SELECT pg_sleep(:d)', ['d' => $a[1]]);
                return ['status' => 'ok'];
            });
        } else {
            $h = ['status' => 'jenis_tidak_dikenal'];
        }
    } catch (PDOException $e) {
        $h = ['status' => 'GAGAL_PDO:' . $e->getCode()];
    } catch (Throwable $e) {
        $h = ['status' => 'GALAT:' . get_class($e) . ':' . $e->getMessage()];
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
if ($pdo->query("SELECT to_regclass('recheck_lapangan') IS NULL")->fetchColumn()) {
    echo "[BERHENTI] Tabel recheck_lapangan belum ada di database uji (migrasi 007). Jalankan dengan --reset.\n";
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
    jalankan("UPDATE pengguna SET status = 'Aktif' WHERE id IN (5, 6)");
    arsipkan_proyek_uji('UJIRC');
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

// Proses A mengunci lalu menahan; proses B baru dijalankan SETELAH A melaporkan "KUNCI".
function bersamaan(array $arg_a, array $arg_b): array
{
    [$proses_a, $pipa_a] = proses_anak(array_merge(['--fungsi'], array_map('strval', $arg_a), ['0']));
    fclose($pipa_a[0]);
    $tanda = trim((string) fgets($pipa_a[1]));
    [$proses_b, $pipa_b] = proses_anak(array_merge(['--fungsi'], array_map('strval', $arg_b), ['0']));
    fclose($pipa_b[0]);
    $a = stream_get_contents($pipa_a[1]) . stream_get_contents($pipa_a[2]);
    $b = stream_get_contents($pipa_b[1]) . stream_get_contents($pipa_b[2]);
    proc_close($proses_a);
    proc_close($proses_b);
    return [$tanda, json_decode(trim($a), true) ?? ['status' => 'GALAT', 'mentah' => $a], json_decode(trim($b), true) ?? ['status' => 'GALAT', 'mentah' => $b]];
}

// Dua proses yang mulai pada saat yang sama (masing-masing koneksi sendiri).
function paralel(array $arg_a, array $arg_b): array
{
    $mulai = (string) (microtime(true) + 1.5);
    $pr = [proses_anak(array_merge(['--fungsi'], array_map('strval', $arg_a), [$mulai])), proses_anak(array_merge(['--fungsi'], array_map('strval', $arg_b), [$mulai]))];
    $hasil = [];
    foreach ($pr as [$proses, $pipa]) {
        fclose($pipa[0]);
        $keluar = stream_get_contents($pipa[1]) . stream_get_contents($pipa[2]);
        $hasil[] = json_decode(trim($keluar), true) ?? ['status' => 'GALAT', 'mentah' => $keluar];
        proc_close($proses);
    }
    return $hasil;
}

// Satu proses anak --fungsi tanpa lawan (pemanggilan logika backend langsung).
function fungsi_tunggal(array $arg): array
{
    [$proses, $pipa] = proses_anak(array_merge(['--fungsi'], array_map('strval', $arg), ['0']));
    fclose($pipa[0]);
    $keluar = stream_get_contents($pipa[1]) . stream_get_contents($pipa[2]);
    proc_close($proses);
    return json_decode(trim($keluar), true) ?? ['status' => 'GALAT', 'mentah' => $keluar];
}

function bersih(array $h): bool
{
    return !preg_match('/(Warning|Notice|Deprecated|Fatal error|Uncaught|Parse error)\b|Layanan database PhotoOps sedang tidak tersedia/', $h['html'] . $h['mentah']);
}

const SA = 1, PI = 2, RIZKY = 3, SARI = 4, BAGAS = 5, DIMAS = 6, NINA = 7;
$L = 'pages/proyek.php';
$D = 'pages/proyek-detail.php';
$S = 'pages/serah-terima.php';
$P = 'pages/perlengkapan.php';

function buat_proyek_uji(string $nama, string $tanggal, int $pic = BAGAS): int
{
    global $L, $D;
    $sebelum = date('Y-m-d', strtotime($tanggal . ' -1 day'));
    minta('admin', SA, $L, [], ['aksi' => 'simpan_proyek', 'id' => '', 'nama' => $nama, 'klien' => 'Klien Uji', 'lokasi' => 'Malang',
        'mulai' => $tanggal . 'T08:00', 'selesai' => $tanggal . 'T17:00', 'deadline_persiapan' => $sebelum . 'T20:00', 'pic_id' => (string) $pic,
        'status' => 'Dijadwalkan', 'catatan' => '']);
    $pid = (int) satu('SELECT id FROM proyek WHERE nama = :n', ['n' => $nama]);
    minta('admin', SA, $D, ['id' => (string) $pid], ['aksi' => 'tambah_anggota', 'pengguna_id' => (string) NINA]);
    return $pid;
}

function ganti_pic(int $pid, int $pic_baru): array
{
    global $D;
    $p = semua("SELECT nama, klien, lokasi, TO_CHAR(mulai, 'YYYY-MM-DD\"T\"HH24:MI') AS mulai, TO_CHAR(selesai, 'YYYY-MM-DD\"T\"HH24:MI') AS selesai,
                       TO_CHAR(deadline_persiapan, 'YYYY-MM-DD\"T\"HH24:MI') AS deadline, status, catatan FROM proyek WHERE id = :id", ['id' => $pid])[0];
    return minta('admin', SA, $D, ['id' => (string) $pid], ['aksi' => 'simpan_proyek', 'id' => (string) $pid, 'nama' => $p['nama'], 'klien' => $p['klien'],
        'lokasi' => $p['lokasi'], 'mulai' => $p['mulai'], 'selesai' => $p['selesai'], 'deadline_persiapan' => $p['deadline'], 'pic_id' => (string) $pic_baru,
        'status' => $p['status'], 'catatan' => $p['catatan']]);
}

// Kebutuhan + alokasi lewat halaman (Super Admin). $isi: sumber dan field alokasinya. Hasil: id alokasi.
function alokasi_uji(int $pid, string $nama, int $kategori, array $isi): int
{
    global $D;
    $jumlah = $isi['sumber'] === 'Studio' ? 1 : (int) $isi['jumlah'];
    minta('admin', SA, $D, ['id' => (string) $pid], ['aksi' => 'simpan_kebutuhan', 'id' => '', 'acuan' => '', 'kategori_id' => (string) $kategori, 'jumlah' => (string) $jumlah]);
    $kid = (int) satu('SELECT id FROM kebutuhan_proyek WHERE proyek_id = :p ORDER BY id DESC LIMIT 1', ['p' => $pid]);
    jalankan('UPDATE kebutuhan_proyek SET nama = :n WHERE id = :k', ['n' => $nama, 'k' => $kid]);
    minta('admin', SA, $D, ['id' => (string) $pid], $isi + ['aksi' => 'tambah_alokasi', 'kebutuhan_id' => (string) $kid, 'perlengkapan_id' => '', 'nama_barang' => '',
        'vendor' => '', 'pemilik_id' => '', 'jumlah' => '1', 'status' => 'Dikonfirmasi', 'catatan' => '']);
    return (int) satu("SELECT id FROM alokasi_barang WHERE kebutuhan_id = :k AND status <> 'Dibatalkan' ORDER BY id DESC LIMIT 1", ['k' => $kid]);
}

function studio_uji(int $pid, string $nama, int $unit): int
{
    return alokasi_uji($pid, $nama, 1, ['sumber' => 'Studio', 'perlengkapan_id' => (string) $unit]);
}

function terima_rental(int $pid, int $aid, int $jumlah): void
{
    global $P;
    minta('admin', SA, $P, ['tab' => 'eksternal'], ['aksi' => 'terima_rental', 'id' => (string) $aid, 'proyek_id' => (string) $pid,
        'jumlah' => (string) $jumlah, 'waktu' => TANGGAL_UJI . 'T00:01', 'kondisi' => 'Baik', 'catatan' => '', 'konfirmasi' => '1']);
}

function siapkan_proyek(int $pid): array
{
    global $D;
    $aids = array_column(semua("SELECT a.id FROM alokasi_barang a JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id
                                WHERE k.proyek_id = :p AND a.status <> 'Dibatalkan'", ['p' => $pid]), 'id');
    minta('admin', SA, $D, ['id' => (string) $pid], ['aksi' => 'simpan_persiapan', 'diperiksa' => array_map('strval', $aids)]);
    return minta('admin', SA, $D, ['id' => (string) $pid], ['aksi' => 'konfirmasi_persiapan', 'proyek_id' => (string) $pid, 'konfirmasi' => '1']);
}

function waktu_kini(): string
{
    return TANGGAL_UJI . 'T' . date('H:i');
}

// $jumlah: [alokasi_id => jumlah keluar]
function keluarkan(int $pid, array $jumlah): array
{
    global $S;
    return minta('admin', SA, $S, [], ['aksi' => 'checkout', 'proyek_id' => (string) $pid, 'alokasi' => array_map('strval', array_keys($jumlah)),
        'jumlah' => array_map('strval', $jumlah), 'penerima_id' => (string) NINA, 'waktu' => waktu_kini(), 'catatan' => '', 'konfirmasi' => '1']);
}

// $baris: [alokasi_id => ['saldo' => n, 'kondisi' => 'Baik'] (Studio) | ['saldo' => n, 'jumlah' => ['Baik' => n]]]
function kembalikan(int $pid, array $baris): array
{
    global $S;
    $form = ['aksi' => 'checkin', 'proyek_id' => (string) $pid, 'alokasi' => [], 'saldo' => [], 'kondisi' => [], 'jumlah' => [],
        'penyerah_id' => (string) NINA, 'waktu' => waktu_kini(), 'catatan' => '', 'konfirmasi' => '1'];
    foreach ($baris as $aid => $b) {
        $form['alokasi'][] = (string) $aid;
        $form['saldo'][$aid] = (string) $b['saldo'];
        if (isset($b['kondisi'])) {
            $form['kondisi'][$aid] = $b['kondisi'];
        } else {
            $form['jumlah'][$aid] = array_map('strval', $b['jumlah']);
        }
    }
    return minta('admin', SA, $S, [], $form);
}

function catat_hilang(int $pid, int $aid): array
{
    global $S;
    return minta('petugas', PI, $S, [], ['aksi' => 'catat_kehilangan', 'proyek_id' => (string) $pid, 'alokasi_id' => (string) $aid,
        'kronologi' => 'UJIRC: kamera tidak terlihat setelah sesi foto keluarga', 'konfirmasi' => '1']);
}

function insiden_hilang(int $aid): ?array
{
    return semua("SELECT i.id, i.kode, i.status FROM laporan_insiden i JOIN detail_transaksi d ON d.id = i.detail_id
                  WHERE i.jenis = 'Hilang' AND d.alokasi_id = :a ORDER BY i.id DESC LIMIT 1", ['a' => $aid])[0] ?? null;
}

// Daftar barang recheck menurut database (sama dengan barang_recheck_db()): [alokasi_id => jumlah].
function snapshot_db(int $pid): array
{
    $hasil = [];
    foreach (semua("SELECT v.alokasi_id, v.sisa FROM v_saldo_alokasi v JOIN alokasi_barang a ON a.id = v.alokasi_id
                    WHERE v.proyek_id = :p AND a.status <> 'Dibatalkan' AND v.sisa_kewajiban > 0 AND v.sisa > 0 ORDER BY v.alokasi_id", ['p' => $pid]) as $b) {
        $hasil[(int) $b['alokasi_id']] = (int) $b['sisa'];
    }
    return $hasil;
}

// Formulir recheck. $hasil: [aid => 'ada'|'tidak' (Studio) atau angka/teks (Rental/Milik Kru)]. $diperiksa null = snapshot database.
function form_recheck(int $pid, array $hasil, array $catatan = [], ?array $diperiksa = null, string $umum = '', array $tambahan = []): array
{
    global $pdo;
    $form = ['aksi' => 'konfirmasi_recheck', 'proyek_id' => (string) $pid, 'diperiksa' => [], 'hasil' => [], 'ditemukan' => [], 'catatan_item' => [], 'catatan' => $umum];
    foreach ($diperiksa ?? snapshot_db($pid) as $aid => $j) {
        $form['diperiksa'][$aid] = (string) $j;
    }
    foreach ($hasil as $aid => $nilai) {
        $sumber = satu('SELECT sumber FROM alokasi_barang WHERE id = :a', ['a' => $aid]);
        if ($sumber === 'Studio') {
            $form['hasil'][$aid] = (string) $nilai;
        } else {
            $form['ditemukan'][$aid] = (string) $nilai;
        }
    }
    foreach ($catatan as $aid => $c) {
        $form['catatan_item'][$aid] = $c;
    }
    return $tambahan + $form;
}

function recheck_db(int $pid): ?array
{
    return semua("SELECT id, diperiksa_oleh, TO_CHAR(waktu_konfirmasi, 'YYYY-MM-DD HH24:MI') AS waktu, catatan FROM recheck_lapangan WHERE proyek_id = :p", ['p' => $pid])[0] ?? null;
}

function detail_recheck_db(int $pid): array
{
    $hasil = [];
    foreach (semua('SELECT d.alokasi_id, d.jumlah_diperiksa, d.jumlah_ditemukan, d.catatan FROM detail_recheck_lapangan d
                    JOIN recheck_lapangan r ON r.id = d.recheck_id WHERE r.proyek_id = :p ORDER BY d.alokasi_id', ['p' => $pid]) as $d) {
        $hasil[(int) $d['alokasi_id']] = [(int) $d['jumlah_diperiksa'], (int) $d['jumlah_ditemukan'], $d['catatan']];
    }
    return $hasil;
}

function jumlah_recheck(int $pid): int
{
    return (int) satu('SELECT COUNT(*) FROM recheck_lapangan WHERE proyek_id = :p', ['p' => $pid]);
}

// Potret data yang TIDAK boleh diubah recheck: transaksi, saldo, kondisi unit, insiden, status/PIC proyek, alokasi, persiapan.
function potret_operasional(array $pids): string
{
    $daftar = implode(',', array_map('intval', $pids));
    return md5(json_encode([
        semua("SELECT id, jenis, proyek_id FROM transaksi_barang WHERE proyek_id IN ($daftar) ORDER BY id"),
        semua("SELECT * FROM v_saldo_alokasi WHERE proyek_id IN ($daftar) ORDER BY alokasi_id"),
        semua("SELECT u.id, u.kondisi, u.status_aktif FROM perlengkapan u ORDER BY u.id"),
        semua('SELECT id, status, hasil, perlengkapan_id FROM laporan_insiden ORDER BY id'),
        semua("SELECT id, status, pic_id FROM proyek WHERE id IN ($daftar) ORDER BY id"),
        semua("SELECT a.id, a.status, a.diperiksa FROM alokasi_barang a JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id WHERE k.proyek_id IN ($daftar) ORDER BY a.id"),
        semua("SELECT proyek_id, dikonfirmasi_pada FROM persiapan_proyek WHERE proyek_id IN ($daftar) ORDER BY proyek_id"),
    ]));
}

function riwayat_recheck(int $sejak): array
{
    return semua("SELECT pengguna_id, objek, keterangan FROM riwayat_aktivitas WHERE aksi = 'Recheck Lapangan' AND id > :s ORDER BY id", ['s' => $sejak]);
}

function riwayat_maks(): int
{
    return (int) satu('SELECT COALESCE(MAX(id), 0) FROM riwayat_aktivitas');
}

// Isi tab recheck (section data-recheck) dari halaman detail proyek.
function bagian_recheck(string $html): string
{
    return preg_match('/<section class="kartu recheck".*?<\/section>/s', $html, $m) ? $m[0] : '';
}

// [alokasi_id => jumlah] dari input tersembunyi diperiksa[] pada formulir PIC.
function snapshot_html(string $html): array
{
    preg_match_all('/name="diperiksa\[(\d+)\]" value="(\d+)"/', $html, $m, PREG_SET_ORDER);
    $hasil = [];
    foreach ($m as $x) {
        $hasil[(int) $x[1]] = (int) $x[2];
    }
    ksort($hasil);
    return $hasil;
}

echo "Database uji: {$k['dbname']}\n\n== Persiapan data uji\n";
$kamera = unit_bebas_uji(1, 7);
if (count($kamera) < 7) {
    echo "[BERHENTI] Database uji tidak punya 7 unit Kamera yang bebas.\n";
    exit(1);
}
$U = array_map(fn ($u) => (int) $u['id'], $kamera);
$KD = array_column($kamera, 'kode_unit');
$RIWAYAT_AWAL = riwayat_maks();

// Proyek Alfa (PIC Bagas, kru Nina): Studio U1-U4, Rental 3 unit, Milik Kru (Nina) 2 unit. U4 tidak dikeluarkan.
$pA = buat_proyek_uji('UJIRC Alfa', '2028-05-10');
$aA = [];
for ($i = 0; $i < 4; $i++) {
    $aA[$i] = studio_uji($pA, 'UJIRC Kamera A' . ($i + 1), $U[$i]);
}
$aR = alokasi_uji($pA, 'UJIRC Lighting', 3, ['sumber' => 'Rental', 'nama_barang' => 'UJIRC Lampu Sewa', 'vendor' => 'Vendor UJIRC', 'jumlah' => '3']);
$aK = alokasi_uji($pA, 'UJIRC Memori', 5, ['sumber' => 'Milik Kru', 'nama_barang' => 'UJIRC SD Card Nina', 'pemilik_id' => (string) NINA, 'jumlah' => '2']);
terima_rental($pA, $aR, 3);
$hs = siapkan_proyek($pA);
$hk = keluarkan($pA, [$aA[0] => 1, $aA[1] => 1, $aA[2] => 1, $aR => 3, $aK => 2]);
// Sebelum recheck: U3 sudah kembali penuh, Rental kembali 1 dari 3, U2 dilaporkan hilang (masih ditangani).
$hb1 = kembalikan($pA, [$aA[2] => ['saldo' => 1, 'kondisi' => 'Baik'], $aR => ['saldo' => 3, 'jumlah' => ['Baik' => '1']]]);
$hh = catat_hilang($pA, $aA[1]);
cek('R00a data uji Alfa: 5 alokasi keluar, U3 kembali, Rental sisa 2, U2 dilaporkan hilang, U4 belum keluar',
    snapshot_db($pA) === [$aA[0] => 1, $aA[1] => 1, $aR => 2, $aK => 2] && insiden_hilang($aA[1]) !== null && $aA[3] > 0,
    json_encode(snapshot_db($pA)) . ' ' . $hs['pesan'] . ' ' . $hk['pesan'] . $hk['galat'] . ' ' . $hb1['pesan'] . ' ' . $hh['pesan']);

// Proyek Beta: U5 dan U6 keluar; U5 dilaporkan hilang lalu diselesaikan Super Admin tanpa barang ditemukan.
$pB = buat_proyek_uji('UJIRC Beta', '2028-05-17');
$aB5 = studio_uji($pB, 'UJIRC Kamera B5', $U[4]);
$aB6 = studio_uji($pB, 'UJIRC Kamera B6', $U[5]);
siapkan_proyek($pB);
keluarkan($pB, [$aB5 => 1, $aB6 => 1]);
catat_hilang($pB, $aB5);
$insB5 = insiden_hilang($aB5);
minta('admin', SA, $P, ['tab' => 'insiden'], ['aksi' => 'selesaikan_kehilangan', 'id' => (string) ($insB5['id'] ?? 0),
    'catatan' => 'UJIRC: pencarian tidak berhasil, diganti klien', 'konfirmasi' => '1']);
cek('R00b data uji Beta: U5 kehilangan diselesaikan (kewajiban 0), U6 masih di proyek',
    snapshot_db($pB) === [$aB6 => 1] && (insiden_hilang($aB5)['status'] ?? '') === 'Selesai', json_encode(snapshot_db($pB)));

// Proyek Gamma: alokasi tanpa barang keluar. Proyek Delta: untuk uji bersamaan (U7 + Milik Kru 2).
$pC = buat_proyek_uji('UJIRC Gamma', '2028-05-24');
alokasi_uji($pC, 'UJIRC Memori C', 5, ['sumber' => 'Milik Kru', 'nama_barang' => 'UJIRC SD Card C', 'pemilik_id' => (string) NINA, 'jumlah' => '1']);
$pDl = buat_proyek_uji('UJIRC Delta', '2028-05-31');
$aD7 = studio_uji($pDl, 'UJIRC Kamera D7', $U[6]);
$aDK = alokasi_uji($pDl, 'UJIRC Memori D', 5, ['sumber' => 'Milik Kru', 'nama_barang' => 'UJIRC SD Card D', 'pemilik_id' => (string) NINA, 'jumlah' => '2']);
siapkan_proyek($pDl);
keluarkan($pDl, [$aD7 => 1, $aDK => 2]);
cek('R00c data uji Gamma (belum keluar) dan Delta (U7 + Milik Kru 2 keluar)', snapshot_db($pC) === [] && snapshot_db($pDl) === [$aD7 => 1, $aDK => 2],
    json_encode(snapshot_db($pDl)));

echo "\n== A. Sumber data dan kelayakan (08A)\n";
$gP = minta('bagas', BAGAS, $D, ['id' => (string) $pA, 'tab' => 'recheck']);
$rc = bagian_recheck($gP['html']);
cek('A01 daftar PIC = barang yang benar-benar keluar dan masih tanggungan: U1, U2, Rental 2, Milik Kru 2 (jumlah dari saldo transaksi)',
    bersih($gP) && snapshot_html($rc) === [$aA[0] => 1, $aA[1] => 1, $aR => 2, $aK => 2], json_encode(snapshot_html($rc)));
cek('A02 tidak ikut: unit yang sudah kembali fisik (U3) dan alokasi yang belum keluar (U4)',
    !str_contains($rc, 'name="diperiksa[' . $aA[2] . ']"') && !str_contains($rc, 'name="diperiksa[' . $aA[3] . ']"')
    && !str_contains($rc, $KD[2]) && !str_contains($rc, $KD[3]));
cek('A03 Studio per unit fisik: kode unit U1 dan U2 tampil sebagai dua baris terpisah dengan pilihan Ada/Tidak ditemukan',
    str_contains($rc, $KD[0]) && str_contains($rc, $KD[1]) && substr_count($rc, 'name="hasil[') === 4
    && str_contains($rc, 'name="hasil[' . $aA[0] . ']" value="ada"') && str_contains($rc, 'name="hasil[' . $aA[1] . ']" value="tidak"'));
cek('A04 Rental/Milik Kru per jumlah tanpa kode unit palsu: vendor, pemilik, jumlah seharusnya, isian ditemukan',
    str_contains($rc, 'Vendor UJIRC') && str_contains($rc, 'Milik Nina') && str_contains($rc, 'name="ditemukan[' . $aR . ']"') && str_contains($rc, 'max="2"')
    && !preg_match('/RNT-|KRU-/', $rc));
cek('A05 unit yang kehilangannya masih ditangani tetap ikut dengan konteks laporannya (tanpa laporan baru)',
    str_contains($rc, 'data-recheck-konteks-hilang') && str_contains($rc, insiden_hilang($aA[1])['kode']));
$gB = minta('bagas', BAGAS, $D, ['id' => (string) $pB, 'tab' => 'recheck']);
cek('A06 kehilangan yang sudah diselesaikan tidak ikut: daftar Beta hanya U6', snapshot_html(bagian_recheck($gB['html'])) === [$aB6 => 1]);
$gC = minta('bagas', BAGAS, $D, ['id' => (string) $pC, 'tab' => 'recheck']);
cek('A07 proyek tanpa barang keluar: Belum dapat diperiksa, tanpa formulir', bersih($gC) && str_contains($gC['html'], 'Belum dapat diperiksa')
    && str_contains($gC['html'], 'Belum ada barang proyek yang tercatat keluar') && !str_contains($gC['html'], 'id="form-recheck"'));
$hist = (int) satu("SELECT id FROM proyek WHERE status = 'Selesai' AND nama NOT LIKE 'ARSIP-UJI%' ORDER BY id LIMIT 1");
$gH = minta('admin', SA, $D, ['id' => (string) $hist, 'tab' => 'recheck']);
cek('A08 proyek historis (Selesai) tanpa recheck tetap tampil normal: Belum dapat diperiksa, tidak diwajibkan', $hist > 0 && bersih($gH)
    && str_contains($gH['html'], 'Belum dapat diperiksa') && !str_contains($gH['html'], 'id="form-recheck"'));
$gR = minta('bagas', BAGAS, $D, ['id' => (string) $pA]);
cek('A09 status dihitung di ringkasan proyek: Belum diperiksa', str_contains($gR['html'], 'data-ringkas-recheck') && str_contains($gR['html'], 'data-status-recheck="belum"'));

echo "\n== B. Hak akses (08B)\n";
$sebelum = potret_operasional([$pA]);
$form_benar = form_recheck($pA, [$aA[0] => 'ada', $aA[1] => 'ada', $aR => '2', $aK => '2']);
cek('B01 PIC melihat formulir, tombol konfirmasi, dan dialog konfirmasi', str_contains($rc, 'id="form-recheck"') && str_contains($rc, 'data-tombol-recheck')
    && str_contains($rc, 'id="dialog-recheck"'));
foreach (['B02' => ['admin', SA, 'Super Admin'], 'B03' => ['petugas', PI, 'Petugas Inventaris'], 'B04' => ['nina', NINA, 'kru proyek']] as $kode => [$sid, $uid, $nama]) {
    $g = minta($sid, $uid, $D, ['id' => (string) $pA, 'tab' => 'recheck']);
    $h = minta($sid, $uid, $D, ['id' => (string) $pA, 'tab' => 'recheck'], $form_benar);
    cek($kode . ' ' . $nama . ': melihat status/daftar tanpa formulir; POST langsung ditolak, tidak ada data tersimpan', bersih($g)
        && !str_contains($g['html'], 'id="form-recheck"') && str_contains($g['html'], 'data-recheck-menunggu') && str_contains($g['html'], $KD[0])
        && str_contains($h['pesan'], 'hanya dikonfirmasi oleh PIC') && jumlah_recheck($pA) === 0, $h['pesan']);
}
$g = minta('sari', SARI, $D, ['id' => (string) $pA, 'tab' => 'recheck']);
$h = minta('sari', SARI, $D, ['id' => (string) $pA, 'tab' => 'recheck'], $form_benar);
cek('B05 pengguna yang tidak terkait proyek: halaman dan POST ditolak', str_contains($g['pesan'], 'tidak ditugaskan') && !str_contains($g['html'], 'UJIRC Alfa')
    && str_contains($h['pesan'], 'tidak ditugaskan') && jumlah_recheck($pA) === 0, $h['pesan']);
$h = minta('bagas', BAGAS, $D, ['id' => (string) $pA, 'tab' => 'recheck'], $form_benar, 'token-salah');
cek('B06 token CSRF salah ditolak', str_contains($h['pesan'], 'kedaluwarsa') && jumlah_recheck($pA) === 0, $h['pesan']);
$h = minta('anon', null, $D, ['id' => (string) $pA, 'tab' => 'recheck'], $form_benar);
cek('B07 tanpa login ditolak', str_contains($h['pesan'], 'Silakan masuk') && jumlah_recheck($pA) === 0, $h['pesan']);
jalankan("UPDATE pengguna SET status = 'Nonaktif' WHERE id = :u", ['u' => BAGAS]);
$h = minta('bagas', BAGAS, $D, ['id' => (string) $pA, 'tab' => 'recheck'], $form_benar);
jalankan("UPDATE pengguna SET status = 'Aktif' WHERE id = :u", ['u' => BAGAS]);
cek('B08 PIC yang akunnya dinonaktifkan ditolak', jumlah_recheck($pA) === 0, $h['pesan']);
ganti_pic($pA, DIMAS);
$h = minta('bagas', BAGAS, $D, ['id' => (string) $pA, 'tab' => 'recheck'], $form_benar);
$gDm = minta('dimas', DIMAS, $D, ['id' => (string) $pA, 'tab' => 'recheck']);
$gBg = minta('bagas', BAGAS, $D, ['id' => (string) $pA, 'tab' => 'recheck']);
cek('B09 PIC diganti sebelum recheck: PIC lama kehilangan hak (POST ditolak, halaman tidak terlihat), PIC baru melihat formulir',
    jumlah_recheck($pA) === 0 && (int) satu('SELECT pic_id FROM proyek WHERE id = :p', ['p' => $pA]) === DIMAS
    && str_contains($gDm['html'], 'id="form-recheck"') && !str_contains($gBg['html'], 'id="form-recheck"'), $h['pesan']);
ganti_pic($pA, BAGAS);
cek('B10 permintaan yang ditolak tidak mengubah data operasional apa pun', potret_operasional([$pA]) === $sebelum
    && riwayat_recheck($RIWAYAT_AWAL) === []);

echo "\n== C. Validasi isian (08C)\n";
$tolak = function (string $kode, string $judul, array $form, string $harap) use ($pA, $D) {
    $h = minta('bagas', BAGAS, $D, ['id' => (string) $pA, 'tab' => 'recheck'], $form);
    cek($kode . ' ' . $judul, jumlah_recheck($pA) === 0 && str_contains($h['pesan'] . ' ' . $h['galat'], $harap), $h['pesan'] . ' / ' . $h['galat']);
    return $h;
};
$h = $tolak('C01', 'unit Studio yang belum dipilih ditolak per barang; isian lain dipertahankan',
    form_recheck($pA, [$aA[1] => 'ada', $aR => '2', $aK => '2']), 'Pilih Ada atau Tidak ditemukan');
cek('C01b formulir dibuka kembali dengan isian lama (ditemukan Rental 2) dan galat di barang yang benar',
    ($h['form']['modal'] ?? '') === 'form-recheck' && ($h['form']['lama']['ditemukan_' . $aR] ?? '') === '2' && isset($h['form']['galat']['item_' . $aA[0]]));
$tolak('C02', 'jumlah ditemukan melebihi jumlah seharusnya ditolak', form_recheck($pA, [$aA[0] => 'ada', $aA[1] => 'ada', $aR => '3', $aK => '2']), 'tidak boleh melebihi 2');
$tolak('C03', 'jumlah ditemukan negatif ditolak', form_recheck($pA, [$aA[0] => 'ada', $aA[1] => 'ada', $aR => '-1', $aK => '2']), 'bilangan bulat 0');
$tolak('C04', 'jumlah ditemukan bukan angka ditolak', form_recheck($pA, [$aA[0] => 'ada', $aA[1] => 'ada', $aR => '1.5', $aK => '2']), 'bilangan bulat 0');
$tolak('C05', 'jumlah ditemukan kosong ditolak', form_recheck($pA, [$aA[0] => 'ada', $aA[1] => 'ada', $aR => '', $aK => '2']), 'Isi jumlah ditemukan');
$tolak('C06', 'kekurangan Rental tanpa catatan ditolak', form_recheck($pA, [$aA[0] => 'ada', $aA[1] => 'ada', $aR => '1', $aK => '2']), 'Tulis catatan minimal 5');
$tolak('C07', 'Studio Tidak ditemukan dengan catatan hanya spasi ditolak',
    form_recheck($pA, [$aA[0] => 'tidak', $aA[1] => 'ada', $aR => '2', $aK => '2'], [$aA[0] => '     ']), 'Tulis catatan minimal 5');
$tolak('C08', 'pilihan Studio di luar Ada/Tidak ditemukan ditolak', form_recheck($pA, [$aA[0] => 'mungkin', $aA[1] => 'ada', $aR => '2', $aK => '2']), 'Pilih Ada atau Tidak');
$tolak('C09', 'catatan barang lebih dari 300 karakter ditolak',
    form_recheck($pA, [$aA[0] => 'tidak', $aA[1] => 'ada', $aR => '2', $aK => '2'], [$aA[0] => str_repeat('x', 301)]), 'maksimal 300');
$tolak('C10', 'catatan umum lebih dari 300 karakter ditolak',
    form_recheck($pA, [$aA[0] => 'ada', $aA[1] => 'ada', $aR => '2', $aK => '2'], [], null, str_repeat('y', 301)), 'Catatan umum maksimal 300');
$snap = snapshot_db($pA);
$tolak('C11', 'jumlah seharusnya yang diubah di formulir (Rental 3, bukan 2) ditolak sebagai data berubah',
    form_recheck($pA, [$aA[0] => 'ada', $aA[1] => 'ada', $aR => '3', $aK => '2'], [], [$aR => 3] + $snap), 'berubah sejak formulir dibuka');
$tolak('C12', 'alokasi proyek lain disisipkan ke formulir ditolak', form_recheck($pA, [$aA[0] => 'ada', $aA[1] => 'ada', $aR => '2', $aK => '2'], [], $snap + [$aB6 => 1]),
    'berubah sejak formulir dibuka');
$tolak('C13', 'alokasi yang belum keluar (U4) disisipkan ditolak', form_recheck($pA, [$aA[0] => 'ada', $aA[1] => 'ada', $aR => '2', $aK => '2'], [], $snap + [$aA[3] => 1]),
    'berubah sejak formulir dibuka');
$kurang = $snap;
unset($kurang[$aK]);
$tolak('C14', 'barang yang dihilangkan dari formulir ditolak (semua barang wajib diperiksa)', form_recheck($pA, [$aA[0] => 'ada', $aA[1] => 'ada', $aR => '2'], [], $kurang),
    'berubah sejak formulir dibuka');
$f = form_recheck($pA, [$aA[0] => 'ada', $aA[1] => 'ada', $aR => '2', $aK => '2']);
$f['diperiksa'] = 'rusak';
$tolak('C15', 'struktur data tidak valid (bukan array) ditolak', $f, 'Data recheck tidak valid');
cek('C16 seluruh penolakan validasi tidak mengubah data dan tidak mencatat riwayat', potret_operasional([$pA]) === $sebelum && riwayat_recheck($RIWAYAT_AWAL) === []);

echo "\n== D. Penyimpanan dan histori (08D)\n";
$jam_sebelum = date('H:i');
$h = minta('bagas', BAGAS, $D, ['id' => (string) $pA, 'tab' => 'recheck'],
    form_recheck($pA, [$aA[0] => 'tidak', $aA[1] => 'ada', $aR => '1', $aK => '2'],
        [$aA[0] => 'UJIRC terakhir dipakai di area taman, dicari 30 menit', $aR => 'UJIRC satu lampu dibawa tim dekorasi'], null, 'UJIRC barang dikemas di mobil tim 2',
        ['diperiksa_oleh' => (string) SA, 'waktu_konfirmasi' => '2020-01-01 00:00', 'waktu' => '2020-01-01T00:00']));
$rk = recheck_db($pA);
$dt = detail_recheck_db($pA);
cek('D01 konfirmasi PIC tersimpan (kepala): pemeriksa dari sesi (Bagas), waktu server hari ini, catatan umum; field formulir palsu diabaikan',
    $rk !== null && (int) $rk['diperiksa_oleh'] === BAGAS && substr($rk['waktu'], 0, 10) === TANGGAL_UJI && substr($rk['waktu'], 11) >= $jam_sebelum
    && $rk['catatan'] === 'UJIRC barang dikemas di mobil tim 2', $h['pesan'] . ' ' . json_encode($rk));
cek('D02 rincian per alokasi: jumlah_diperiksa = saldo saat konfirmasi, jumlah_ditemukan, catatan kekurangan',
    $dt === [$aA[0] => [1, 0, 'UJIRC terakhir dipakai di area taman, dicari 30 menit'], $aA[1] => [1, 1, ''], $aR => [2, 1, 'UJIRC satu lampu dibawa tim dekorasi'], $aK => [2, 2, '']]
    || $dt == [$aA[0] => [1, 0, 'UJIRC terakhir dipakai di area taman, dicari 30 menit'], $aA[1] => [1, 1, ''], $aR => [2, 1, 'UJIRC satu lampu dibawa tim dekorasi'], $aK => [2, 2, '']],
    json_encode($dt));
cek('D03 pesan sukses menyebut hasil dan bahwa ini catatan pemeriksaan, bukan pengembalian',
    str_contains($h['pesan'], 'ditemukan 4 dari 6 unit, tidak ditemukan 2 unit') && str_contains($h['pesan'], 'catatan pemeriksaan, bukan pengembalian'), $h['pesan']);
$rw = riwayat_recheck($RIWAYAT_AWAL);
cek('D04 riwayat_aktivitas: satu log Recheck Lapangan, pelaku Bagas dari sesi, keterangan hasil', count($rw) === 1 && (int) $rw[0]['pengguna_id'] === BAGAS
    && str_contains($rw[0]['keterangan'], 'Ditemukan 4 dari 6 unit') && str_contains($rw[0]['keterangan'], $KD[0]) && str_contains($rw[0]['keterangan'], 'UJIRC Lampu Sewa 1 unit'),
    json_encode($rw));
cek('D05 recheck tidak membuat transaksi Kembali, tidak mengubah saldo, kondisi unit (U1 tetap Baik), insiden, status/PIC proyek, alokasi, maupun persiapan',
    potret_operasional([$pA]) === $sebelum && satu('SELECT kondisi FROM perlengkapan WHERE id = :u', ['u' => $U[0]]) === 'Baik' && insiden_hilang($aA[0]) === null);
$h2 = minta('bagas', BAGAS, $D, ['id' => (string) $pA, 'tab' => 'recheck'], form_recheck($pA, [$aA[0] => 'ada', $aA[1] => 'ada', $aR => '2', $aK => '2']));
cek('D06 konfirmasi kedua (klik ganda / formulir lama) ditolak; hasil pertama tetap', jumlah_recheck($pA) === 1 && detail_recheck_db($pA) == $dt
    && str_contains($h2['pesan'], 'sudah dikonfirmasi') && count(riwayat_recheck($RIWAYAT_AWAL)) === 1, $h2['pesan']);
$ubah = $hapus = '';
try {
    jalankan('UPDATE detail_recheck_lapangan SET jumlah_ditemukan = jumlah_diperiksa');
} catch (PDOException $e) {
    $ubah = $e->getCode();
}
try {
    jalankan('DELETE FROM recheck_lapangan WHERE proyek_id = :p', ['p' => $pA]);
} catch (PDOException $e) {
    $hapus = $e->getCode();
}
cek('D07 hasil final tidak bisa diubah/dihapus role aplikasi (permission denied 42501)', $ubah === '42501' && $hapus === '42501' && detail_recheck_db($pA) == $dt,
    $ubah . '/' . $hapus);
$gR = minta('petugas', PI, $D, ['id' => (string) $pA]);
cek('D08 status dihitung: ringkasan menampilkan "Recheck selesai (cakupan sebagian) — 2 unit tidak ditemukan" beserta pemeriksa, waktu, dan cakupan',
    str_contains($gR['html'], 'Recheck selesai (cakupan sebagian) — 2 unit tidak ditemukan') && str_contains($gR['html'], 'Recheck oleh Bagas')
    && str_contains($gR['html'], '2 unit sudah kembali/diselesaikan sebelum recheck dan tidak ikut diperiksa'));
$gT = minta('petugas', PI, $D, ['id' => (string) $pA, 'tab' => 'recheck']);
$rt = bagian_recheck($gT['html']);
cek('D09 tab recheck setelah konfirmasi (Petugas): pemeriksa, waktu, angka 6/4/2/0, badge per barang, catatan, tanpa formulir', bersih($gT)
    && str_contains($rt, 'data-recheck-oleh') && str_contains($rt, 'WIB') && str_contains($rt, 'data-recheck-angka="total">6<')
    && str_contains($rt, 'data-recheck-angka="ditemukan">4<') && str_contains($rt, 'data-recheck-angka="tidak">2<') && str_contains($rt, 'data-recheck-angka="belum">0<')
    && str_contains($rt, 'Recheck lapangan: Tidak ditemukan') && str_contains($rt, 'Recheck lapangan: Ada') && str_contains($rt, 'ditemukan 1 dari 2')
    && str_contains($rt, 'UJIRC terakhir dipakai di area taman') && !str_contains($rt, 'id="form-recheck"'));
cek('D09b pengembalian sebagian sebelum recheck: hasil tidak ditampilkan sebagai bukti seluruh barang diperiksa (U3 dan 1 lampu sewa sudah kembali '
    . 'sebelum recheck → cakupan 6 dari 8 unit, peringatan cakupan, keterangan per barang)',
    str_contains($rt, 'data-recheck-cakupan') && str_contains($rt, 'Cakupan recheck sebagian: 2 dari 8 unit')
    && str_contains($rt, 'bukan bukti bahwa seluruh barang proyek diperiksa sebelum meninggalkan lokasi')
    && preg_match('/data-recheck-hasil="' . $aR . '".*?data-recheck-sebelum>1 unit lain dari barang ini sudah kembali/s', $rt) === 1
    && str_contains($h['pesan'], 'Cakupan sebagian: 2 unit') && !str_contains($rt, 'seluruh barang ditemukan'), $h['pesan']);
$gN = minta('nina', NINA, $D, ['id' => (string) $pA, 'tab' => 'recheck']);
cek('D10 kru proyek melihat ringkasan hasil tanpa formulir', bersih($gN) && str_contains($gN['html'], 'Recheck selesai') && !str_contains($gN['html'], 'id="form-recheck"'));

echo "\n== E. Integrasi Serah Terima dan kehilangan (08E/08F)\n";
$gS = minta('petugas', PI, $S);
$blokA = preg_match('/<li class="daftar-baris daftar-baris-atas" data-kembali-proyek="' . $pA . '">.*?<\/ul>/s', $gS['html'], $m) ? $m[0] : '';
cek('E01 Serah Terima › Pengembalian: ringkasan recheck proyek (oleh, waktu WIB, ditemukan 4 dari 6, tidak ditemukan 2)', bersih($gS)
    && preg_match('/Recheck oleh Bagas[^<]*WIB · Ditemukan 4 dari 6 unit · Tidak ditemukan 2 unit/', $blokA) === 1, substr(strip_tags($blokA), 0, 300));
cek('E02 badge per barang di Pengembalian: U1 "Recheck lapangan: Tidak ditemukan", U2 "Recheck lapangan: Ada"',
    preg_match('/data-saldo-alokasi="' . $aA[0] . '".*?Recheck lapangan: Tidak ditemukan/s', $blokA) === 1
    && preg_match('/data-saldo-alokasi="' . $aA[1] . '".*?Recheck lapangan: Ada/s', $blokA) === 1);
$dlg = preg_match('/<dialog[^>]*id="dialog-kembali-' . $pA . '".*?<\/dialog>/s', $gS['html'], $m) ? $m[0] : '';
cek('E03 dialog Terima kembali: ringkasan recheck + badge per barang (informasi, bukan isian otomatis)', str_contains($dlg, 'data-recheck-dialog')
    && str_contains($dlg, 'Ditemukan 4 dari 6 unit') && str_contains($dlg, 'Recheck lapangan: Tidak ditemukan') && str_contains($dlg, 'value="Baik" selected'));
$tombol = preg_match('/data-buka="dialog-kehilangan" data-isi="([^"]*&quot;alokasi_id&quot;:&quot;' . $aA[0] . '&quot;[^"]*)"/', $gS['html'], $m)
    ? json_decode(html_entity_decode($m[1]), true) : [];
cek('E04 Catat kehilangan U1 menampilkan konteks: "Pada recheck lapangan tanggal … unit ini dilaporkan tidak ditemukan oleh PIC"',
    str_contains($tombol['_recheck'] ?? '', 'Pada recheck lapangan tanggal') && str_contains($tombol['_recheck'] ?? '', 'dilaporkan tidak ditemukan oleh PIC (Bagas'),
    $tombol['_recheck'] ?? '(tombol tidak ditemukan)');
cek('E05 recheck tidak membuat laporan kehilangan otomatis untuk U1 dan tidak menduplikasi laporan U2',
    insiden_hilang($aA[0]) === null && (int) satu("SELECT COUNT(*) FROM laporan_insiden i JOIN detail_transaksi d ON d.id = i.detail_id WHERE d.alokasi_id = :a", ['a' => $aA[1]]) === 1);
$gI = minta('admin', SA, $P, ['tab' => 'insiden']);
$isiI = preg_match('/data-isi="([^"]*&quot;id&quot;:' . (insiden_hilang($aA[1])['id'] ?? 0) . ',[^"]*_recheck[^"]*)"/', $gI['html'], $m) ? html_entity_decode($m[1]) : '';
cek('E06 tindak lanjut kehilangan U2 (Perlengkapan › Insiden) menampilkan hasil recheck "dilaporkan ada"', bersih($gI) && str_contains($isiI, 'dilaporkan ada oleh PIC'), substr($isiI, 0, 200));
$gSd = minta('petugas', PI, $D, ['id' => (string) $pA, 'tab' => 'serah']);
cek('E07 tab Serah Terima proyek: ringkasan recheck dan badge per barang', str_contains($gSd['html'], 'data-recheck-serah') && str_contains($gSd['html'], 'Ditemukan 4 dari 6 unit')
    && str_contains($gSd['html'], 'data-recheck-alokasi="' . $aA[0] . '"'));
// Skenario barang "tidak ditemukan" saat recheck yang kemudian diterima kembali di Studio.
$h = kembalikan($pA, [$aA[0] => ['saldo' => 1, 'kondisi' => 'Baik']]);
$gT = minta('petugas', PI, $D, ['id' => (string) $pA, 'tab' => 'recheck']);
$rt = bagian_recheck($gT['html']);
cek('E08 barang tidak ditemukan saat recheck lalu diterima kembali: pengembalian biasa diterima, hasil recheck tetap "Tidak ditemukan", penerimaan fisik tampil terpisah',
    (int) satu('SELECT sisa FROM v_saldo_alokasi WHERE alokasi_id = :a', ['a' => $aA[0]]) === 0 && detail_recheck_db($pA)[$aA[0]] === [1, 0, 'UJIRC terakhir dipakai di area taman, dicari 30 menit']
    && preg_match('/data-recheck-hasil="' . $aA[0] . '".*?Recheck lapangan: Tidak ditemukan.*?sudah diterima kembali di Studio.*?hasil recheck tetap tercatat/s', $rt) === 1,
    $h['pesan'] . $h['galat']);
$gS = minta('petugas', PI, $S);
$blokB = preg_match('/data-kembali-proyek="' . $pB . '">.*?<\/ul>/s', $gS['html'], $m) ? $m[0] : '';
cek('E09 proyek tanpa recheck diberi penanda di Pengembalian ("Belum ada recheck lapangan dari PIC")', str_contains($blokB, 'Belum ada recheck lapangan dari PIC'));
$h = kembalikan($pB, [$aB6 => ['saldo' => 1, 'kondisi' => 'Baik']]);
cek('E10 pengembalian tanpa recheck tetap diizinkan dan tidak memalsukan recheck', (int) satu('SELECT sisa FROM v_saldo_alokasi WHERE alokasi_id = :a', ['a' => $aB6]) === 0
    && jumlah_recheck($pB) === 0, $h['pesan'] . $h['galat']);
$gB = minta('admin', SA, $D, ['id' => (string) $pB, 'tab' => 'recheck']);
cek('E11 setelah semua barang kembali tanpa recheck: Belum dapat diperiksa (tidak ada recheck palsu)', str_contains($gB['html'], 'Seluruh barang yang keluar sudah kembali')
    && !str_contains($gB['html'], 'id="form-recheck"'));
$gRw = minta('admin', SA, 'pages/riwayat.php', ['aksi' => 'Recheck Lapangan']);
cek('E12 halaman Riwayat: jenis aktivitas Recheck Lapangan bisa disaring dan tampil', bersih($gRw) && str_contains($gRw['html'], '<option value="Recheck Lapangan"')
    && str_contains($gRw['html'], 'Recheck lapangan'));
// PIC diganti SETELAH recheck: identitas pemeriksa historis tetap; PIC baru tidak bisa membuat recheck kedua.
ganti_pic($pA, DIMAS);
$gT = minta('dimas', DIMAS, $D, ['id' => (string) $pA, 'tab' => 'recheck']);
$h = minta('dimas', DIMAS, $D, ['id' => (string) $pA, 'tab' => 'recheck'], form_recheck($pA, [$aA[1] => 'ada', $aR => '2', $aK => '2']));
cek('E13 PIC diganti setelah recheck: pemeriksa tetap Bagas ("PIC saat itu"), PIC baru tidak bisa mengonfirmasi ulang', (int) recheck_db($pA)['diperiksa_oleh'] === BAGAS
    && str_contains($gT['html'], 'PIC saat itu; PIC sekarang Dimas') && !str_contains($gT['html'], 'id="form-recheck"') && jumlah_recheck($pA) === 1
    && str_contains($h['pesan'], 'sudah dikonfirmasi'), $h['pesan']);
ganti_pic($pA, BAGAS);
$hT = minta('admin', SA, $D, ['id' => (string) $pA], ['aksi' => 'simpan_proyek', 'id' => (string) $pA, 'nama' => 'UJIRC Alfa', 'klien' => 'Klien Uji', 'lokasi' => 'Malang',
    'mulai' => '2028-05-10T08:00', 'selesai' => '2028-05-10T17:00', 'deadline_persiapan' => '2028-05-09T20:00', 'pic_id' => (string) BAGAS, 'status' => 'Selesai', 'catatan' => '']);
cek('E14 aturan penutupan proyek tetap: recheck tidak menyelesaikan kewajiban (Alfa tidak bisa Selesai selama barang belum kembali)',
    satu('SELECT status FROM proyek WHERE id = :p', ['p' => $pA]) === 'Dijadwalkan' && str_contains($hT['pesan'] . $hT['galat'], 'belum bisa ditandai Selesai'), $hT['pesan'] . $hT['galat']);

echo "\n== F. Uji bersamaan (proses terpisah)\n";
$r0 = riwayat_maks();
[$tanda, $a, $b] = bersamaan(['tahan_ganti_pic', SA, $pDl, DIMAS, 2], ['konfirmasi', BAGAS, $pDl]);
cek('F01 PIC diganti saat konfirmasi: konfirmasi PIC lama menunggu kunci proyek lalu ditolak (bukan_pic)', $tanda === 'KUNCI' && $a['status'] === 'ok'
    && $b['status'] === 'bukan_pic' && $b['detik'] >= 1.5 && jumlah_recheck($pDl) === 0, json_encode([$tanda, $a, $b]));
[$tanda, $a, $b] = bersamaan(['tahan_nonaktif', SA, DIMAS, 2], ['konfirmasi', DIMAS, $pDl]);
jalankan("UPDATE pengguna SET status = 'Aktif' WHERE id = :u", ['u' => DIMAS]);
cek('F02 akun PIC dinonaktifkan saat konfirmasi: FOR SHARE menunggu UPDATE akun, lalu ditolak', $tanda === 'KUNCI' && $b['status'] === 'bukan_pic' && $b['detik'] >= 1.5
    && jumlah_recheck($pDl) === 0, json_encode([$tanda, $a, $b]));
[$tanda, $a, $b] = bersamaan(['tahan_kembali', SA, $pDl, $aDK, 2], ['konfirmasi', DIMAS, $pDl]);
cek('F03 pengembalian saat konfirmasi: daftar dari formulir (Milik Kru 2) berbeda dengan saldo setelah COMMIT (1), ditolak "berubah" tanpa mengubah jumlah diam-diam',
    $tanda === 'KUNCI' && $a['status'] === 'ok' && $b['status'] === 'berubah' && $b['detik'] >= 1.5 && jumlah_recheck($pDl) === 0
    && snapshot_db($pDl) === [$aD7 => 1, $aDK => 1], json_encode([$tanda, $a, $b]));
[$a, $b] = paralel(['konfirmasi', DIMAS, $pDl], ['konfirmasi', DIMAS, $pDl]);
$st = [$a['status'], $b['status']];
sort($st);
cek('F04 dua konfirmasi bersamaan dari PIC yang sama: tepat satu tersimpan, yang lain "sudah"; satu kepala dan satu log', $st === ['ok', 'sudah']
    && jumlah_recheck($pDl) === 1 && count(riwayat_recheck($r0)) === 1 && count(detail_recheck_db($pDl)) === 2, json_encode([$a, $b]));
// Proyek ditutup saat konfirmasi (simulasi status ditulis langsung di dalam kunci).
$pE = buat_proyek_uji('UJIRC Epsilon', '2028-06-07');
$aEK = alokasi_uji($pE, 'UJIRC Memori E', 5, ['sumber' => 'Milik Kru', 'nama_barang' => 'UJIRC SD Card E', 'pemilik_id' => (string) NINA, 'jumlah' => '1']);
siapkan_proyek($pE);
keluarkan($pE, [$aEK => 1]);
[$tanda, $a, $b] = bersamaan(['tahan_tutup', SA, $pE, 2], ['konfirmasi', BAGAS, $pE]);
cek('F05 proyek ditutup saat konfirmasi: konfirmasi menunggu lalu ditolak (ditutup)', $tanda === 'KUNCI' && $b['status'] === 'ditutup' && $b['detik'] >= 1.5
    && jumlah_recheck($pE) === 0, json_encode([$tanda, $a, $b]));

echo "\n== G. Tampilan (08C)\n";
$pF = buat_proyek_uji('UJIRC Zeta', '2028-06-14');
$aFK = alokasi_uji($pF, 'UJIRC Memori F', 5, ['sumber' => 'Milik Kru', 'nama_barang' => 'UJIRC SD Card F', 'pemilik_id' => (string) NINA, 'jumlah' => '3']);
$aF = studio_uji($pF, 'UJIRC Kamera F', $U[2]);
siapkan_proyek($pF);
keluarkan($pF, [$aFK => 3, $aF => 1]);
$gF = minta('bagas', BAGAS, $D, ['id' => (string) $pF, 'tab' => 'recheck']);
$html = $gF['html'];
$rc = bagian_recheck($html);
cek('G01 urutan tab: Ringkasan & Tim, Kebutuhan & Alokasi, Persiapan, Recheck Lapangan, Serah Terima', bersih($gF)
    && preg_match('/Ringkasan &amp; Tim<\/a>.*Kebutuhan &amp; Alokasi<\/a>.*Persiapan<\/a>.*Recheck Lapangan<\/a>.*Serah Terima<\/a>/s', $html) === 1);
cek('G02 kepala: nama proyek, status, PIC, belum dikonfirmasi, dan teks "Periksa seluruh perlengkapan sebelum meninggalkan lokasi proyek."',
    str_contains($rc, 'Periksa seluruh perlengkapan sebelum meninggalkan lokasi proyek.') && str_contains($rc, 'UJIRC Zeta') && str_contains($rc, 'Dijadwalkan')
    && str_contains($rc, 'Belum dikonfirmasi') && str_contains($rc, '(Anda)'));
cek('G03 ringkasan kuantitas fisik: harus diperiksa 4, ditemukan 0, tidak ditemukan 0, belum diperiksa 4', str_contains($rc, 'data-recheck-angka="total">4<')
    && str_contains($rc, 'data-recheck-angka="belum">4<') && str_contains($rc, 'Harus diperiksa') && str_contains($rc, 'Belum diperiksa'));
cek('G04 pilihan Studio tidak terpilih otomatis dan tombol konfirmasi mulai nonaktif', !preg_match('/name="hasil\[\d+\]" value="(ada|tidak)" checked/', $rc)
    && preg_match('/data-tombol-recheck disabled/', $rc) === 1 && !preg_match('/name="ditemukan\[\d+\]"[^>]*value="\d/', $rc));
cek('G05 dialog konfirmasi: hasil disimpan sebagai catatan pemeriksaan; pernyataan draf tidak tersimpan di server; tanpa GPS/foto/tanda tangan',
    str_contains($rc, 'Hasil disimpan sebagai catatan pemeriksaan') && str_contains($rc, 'Pilihan belum tersimpan di server sampai dikonfirmasi')
    && !preg_match('/type="file"|geolocation|tanda tangan/i', $rc));
cek('G06 catatan wajib tersembunyi sampai ada kekurangan; jumlah input numerik dengan batas', substr_count($rc, 'data-recheck-catatan hidden') === 2
    && str_contains($rc, 'inputmode="numeric"') && str_contains($rc, 'max="3"'));
cek('G07 aset JavaScript/CSS recheck tersedia (hitung ulang ringkasan, aktifkan tombol, tata letak mobile)',
    str_contains(file_get_contents(AKAR_UJI . '/assets/js/app.js'), 'function hitungRecheck(form)')
    && str_contains(file_get_contents(AKAR_UJI . '/assets/css/app.css'), '.recheck-pilih'));
$bersih_semua = true;
foreach ([[SA, 'admin'], [PI, 'petugas'], [NINA, 'nina'], [BAGAS, 'bagas']] as [$uid, $sid]) {
    foreach (['ringkasan', 'recheck', 'serah'] as $tab) {
        $g = minta($sid, $uid, $D, ['id' => (string) $pF, 'tab' => $tab]);
        $bersih_semua = $bersih_semua && bersih($g) && str_contains($g['html'], 'UJIRC Zeta');
    }
}
cek('G08 semua peran (SA, PI, kru, PIC) membuka Ringkasan/Recheck/Serah Terima tanpa galat PHP', $bersih_semua);

echo "\n== H. Validasi ulang di backend dan cakupan penuh\n";
$x = fungsi_tunggal(['konfirmasi_asing', BAGAS, $pF, $aD7]);
cek('H01 backend (tanpa validasi halaman): alokasi proyek lain ditambahkan ke isian → ditolak di dalam transaksi (berubah), tidak tersimpan',
    $x['status'] === 'berubah' && jumlah_recheck($pF) === 0, json_encode($x));
$x = fungsi_tunggal(['konfirmasi_tukar', BAGAS, $pF, $aD7]);
cek('H02 backend: unit Studio sendiri ditukar dengan unit Studio proyek lain (jumlah sama) → ditolak (berubah), tidak tersimpan',
    $x['status'] === 'berubah' && jumlah_recheck($pF) === 0, json_encode($x));
$h = minta('bagas', BAGAS, $D, ['id' => (string) $pF, 'tab' => 'recheck'], form_recheck($pF, [$aF => 'ada', $aFK => '3']));
$gT = minta('petugas', PI, $D, ['id' => (string) $pF, 'tab' => 'recheck']);
$rt = bagian_recheck($gT['html']);
cek('H03 cakupan penuh (tidak ada pengembalian sebelum recheck): "Recheck selesai — seluruh barang ditemukan", tanpa peringatan cakupan',
    jumlah_recheck($pF) === 1 && str_contains($rt, 'Recheck selesai — seluruh barang ditemukan') && !str_contains($rt, 'data-recheck-cakupan')
    && !str_contains($h['pesan'], 'Cakupan sebagian'), $h['pesan']);
kembalikan($pF, [$aFK => ['saldo' => 3, 'jumlah' => ['Baik' => '1']]]);
$gT = minta('petugas', PI, $D, ['id' => (string) $pF, 'tab' => 'recheck']);
$rt = bagian_recheck($gT['html']);
cek('H04 pengembalian SESUDAH recheck tidak mengubah cakupan: tetap penuh, penerimaan fisik tampil terpisah',
    str_contains($rt, 'Recheck selesai — seluruh barang ditemukan') && !str_contains($rt, 'data-recheck-cakupan')
    && preg_match('/data-recheck-hasil="' . $aFK . '".*?kembali 1 dari 3 unit, sisa 2 di proyek/s', $rt) === 1);

echo PHP_EOL . ($gagal ? "GAGAL: $gagal" : 'OK') . " ($lulus lulus, $gagal gagal)" . PHP_EOL;
exit($gagal ? 1 : 0);
