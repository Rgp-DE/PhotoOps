<?php
// Uji FIX-10 Security & Database Hardening (HANYA database uji, nama berakhiran _test):
//   K1 open redirect (F-01): tujuan muat_ulang()/url() selalu path internal, juga untuk URI dan SCRIPT_NAME abnormal.
//   K2 login (F-02): hash pembanding setara PASSWORD_DEFAULT, pesan gagal seragam, login tiga peran, akun nonaktif.
//   K3 session (F-05): reset kata sandi oleh Admin mengeluarkan semua session lama akun itu (dua session), session akun lain
//      tetap, kata sandi lama ditolak, kata sandi baru diterima, session lama tanpa sidik dikeluarkan, penonaktifan dan
//      perubahan peran tetap langsung berlaku, session fixation dan CSRF tetap ditolak.
//   K4 hak akses database efektif role aplikasi (F-04): SELECT/INSERT/UPDATE sah, DELETE pada pengguna/proyek/perlengkapan
//      ditolak 42501, histori tetap append-only, matriks seluruh tabel sesuai 003 + migrasi 008.
//   K5 CSP (F-06): kebijakan di docker/apache-photoops.conf ketat; halaman tiga peran tanpa script/style/event handler inline.
//   PHOTOOPS_DB_NAME=photoops_si3_test php tests/uji_keamanan.php
// Request HTTP nyata ke server php -S lokal (127.0.0.1, session file di folder sementara sendiri). Kata sandi rizky.p direset
// lalu hash aslinya dikembalikan di akhir (juga bila uji berhenti di tengah). Riwayat aktivitas uji tetap (hanya ditambah).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('AKAR_UJI', dirname(__DIR__));
require __DIR__ . '/tanggal_uji.php';
const NAMA_COOKIE = 'photoops';
const SANDI_DEMO = 'nicio123';
// Path aman: diawali satu "/" (bukan "//" atau "/\"), hanya karakter URL biasa, tanpa spasi/kontrol/backslash.
const POLA_LOKASI_AMAN = '#^/(?![/\\\\])[A-Za-z0-9._~!$&\'()*+,;=:@%/?-]*$#D';

// ---------------------------------------------------------------------------------------------
// Mode anak --url: url_halaman_ini() dan url() dengan $_SERVER/$_GET tertentu (base_url() di-cache per proses).
// ---------------------------------------------------------------------------------------------
if (($argv[1] ?? '') === '--url') {
    $r = json_decode(stream_get_contents(STDIN), true);
    $folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'photoops_ujikm_cli';
    is_dir($folder) || mkdir($folder);
    ini_set('session.save_path', $folder);
    session_name('photoops');
    session_id('ujikmurl' . getmypid());
    session_start();
    $_SERVER['SCRIPT_FILENAME'] = $r['berkas'];
    $_SERVER['SCRIPT_NAME'] = $r['skrip'];
    $_SERVER['REQUEST_URI'] = $r['uri'];
    $_GET = $r['get'];
    require AKAR_UJI . '/includes/bootstrap.php';
    echo json_encode(['halaman' => url_halaman_ini(), 'awal' => url('index.php'), 'base' => base_url()]);
    session_abort();
    exit;
}

$k = require AKAR_UJI . '/config/database.local.php';
$k['dbname'] = getenv('PHOTOOPS_DB_NAME') ?: $k['dbname'];
if (!preg_match('/_test$/', $k['dbname'])) {
    echo "[BERHENTI] Jalankan dengan PHOTOOPS_DB_NAME=<database uji berakhiran _test> (sekarang: {$k['dbname']}).\n";
    exit(1);
}
$pdo = new PDO("pgsql:host={$k['host']};port={$k['port']};dbname={$k['dbname']}", $k['user'], $k['password'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
if ($pdo->query('SELECT current_database()')->fetchColumn() !== $k['dbname']
    || $pdo->query("SELECT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'supabase_admin')")->fetchColumn()) {
    echo "[BERHENTI] Database uji harus lokal dan bernama {$k['dbname']}.\n";
    exit(1);
}

$lulus = 0;
$gagal = 0;
function cek(string $nama, bool $ok, string $info = ''): void
{
    global $lulus, $gagal;
    echo ($ok ? '[LULUS] ' : '[GAGAL] ') . $nama . ($ok || $info === '' ? '' : " -- $info") . PHP_EOL;
    $ok ? $lulus++ : $gagal++;
}

function satu(string $sql, array $p = [])
{
    global $pdo;
    $s = $pdo->prepare($sql);
    $s->execute($p);
    return $s->fetchColumn();
}

// SQLSTATE dari satu perintah (null bila berhasil). Selalu di dalam transaksi yang di-ROLLBACK: tidak ada data yang berubah.
function sqlstate(string $sql): ?string
{
    global $pdo;
    $pdo->beginTransaction();
    try {
        $pdo->exec($sql);
        return null;
    } catch (PDOException $e) {
        return (string) $e->getCode();
    } finally {
        $pdo->rollBack();
    }
}

// Akun uji K3: hash asli disimpan lalu dikembalikan (juga saat uji berhenti di tengah).
$id_x = (int) satu("SELECT id FROM pengguna WHERE username = 'rizky.p'");
$id_y = (int) satu("SELECT id FROM pengguna WHERE username = 'budi.santoso'");
$hash_asli_x = (string) satu('SELECT password_hash FROM pengguna WHERE id = :i', ['i' => $id_x]);
if (!$id_x || !$id_y || satu("SELECT string_agg(username || ':' || peran || ':' || status, ',' ORDER BY id) FROM pengguna WHERE id IN (1, 2, 3)")
    !== 'fiki.cantik:sa:Aktif,budi.santoso:pi:Aktif,rizky.p:us:Aktif') {
    echo "[BERHENTI] Akun contoh 1-3 tidak sesuai seed. Jalankan ulang dengan --reset.\n";
    exit(1);
}
$folder_sesi = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'photoops_ujikm_sesi';
is_dir($folder_sesi) || mkdir($folder_sesi);
foreach (glob($folder_sesi . '/sess_*') as $lama) {
    unlink($lama);
}

$server = [];
function nyalakan_server(int $port): void
{
    global $server, $k, $folder_sesi;
    $env = getenv();
    foreach (['PHOTOOPS_ENV', 'PHOTOOPS_SESSION', 'PHOTOOPS_DB_HOST', 'PHOTOOPS_DB_PORT', 'PHOTOOPS_DB_USER', 'PHOTOOPS_DB_PASSWORD',
        'PHOTOOPS_DB_SSLMODE', 'PHOTOOPS_DB_SSLROOTCERT'] as $v) {
        unset($env[$v]);
    }
    $env['PHOTOOPS_DB_NAME'] = $k['dbname'];
    $log = tempnam(sys_get_temp_dir(), 'photoops_km');
    $p = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $folder_sesi, '-S', "127.0.0.1:$port", '-t', AKAR_UJI],
        [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipa, AKAR_UJI, $env);
    $server[] = [$p, $log];
    for ($i = 0; $i < 100; $i++) {
        $s = @fsockopen('127.0.0.1', $port, $no, $teks, 0.2);
        if ($s) {
            fclose($s);
            return;
        }
        usleep(100000);
    }
    echo "[BERHENTI] Server uji di port $port tidak menyala.\n";
    exit(1);
}

register_shutdown_function(function () {
    global $server, $pdo, $id_x, $id_y, $hash_asli_x;
    // Pulihkan akun uji (role aplikasi punya UPDATE pada pengguna).
    $pdo->prepare("UPDATE pengguna SET password_hash = :h, status = 'Aktif' WHERE id = :i")->execute(['h' => $hash_asli_x, 'i' => $id_x]);
    $pdo->prepare("UPDATE pengguna SET peran = 'pi', status = 'Aktif' WHERE id = :i")->execute(['i' => $id_y]);
    foreach ($server as [$p, $log]) {
        proc_terminate($p);
        proc_close($p);
        @unlink($log);
    }
});

// Satu request HTTP mentah (URI dikirim apa adanya, termasuk bentuk abnormal).
function http(int $port, string $metode, string $jalur, ?string $sid, ?array $post = null): array
{
    $isi = $post === null ? '' : http_build_query($post);
    $h = "$metode $jalur HTTP/1.1\r\nHost: 127.0.0.1:$port\r\nConnection: close\r\n";
    if ($sid !== null) {
        $h .= 'Cookie: ' . NAMA_COOKIE . "=$sid\r\n";
    }
    if ($post !== null) {
        $h .= "Content-Type: application/x-www-form-urlencoded\r\nContent-Length: " . strlen($isi) . "\r\n";
    }
    $s = stream_socket_client("tcp://127.0.0.1:$port", $no, $teks, 10);
    fwrite($s, $h . "\r\n" . $isi);
    stream_set_timeout($s, 60);
    $mentah = stream_get_contents($s);
    fclose($s);
    [$kepala, $badan] = array_pad(explode("\r\n\r\n", $mentah, 2), 2, '');
    $baris = explode("\r\n", $kepala);
    preg_match('/^HTTP\/\S+ (\d+)/', $baris[0], $m);
    $hasil = ['status' => (int) ($m[1] ?? 0), 'lokasi' => null, 'sid' => null, 'html' => $badan];
    foreach ($baris as $b) {
        if (stripos($b, 'Location:') === 0) {
            $hasil['lokasi'] = trim(substr($b, 9));
        }
        if (stripos($b, 'Set-Cookie:') === 0 && preg_match('/' . NAMA_COOKIE . '=([^;]+)/', $b, $c)) {
            $hasil['sid'] = $c[1];
        }
    }
    return $hasil;
}

function token(array $h): string
{
    return preg_match('/name="csrf" value="([0-9a-f]+)"/', $h['html'], $m) ? $m[1] : '';
}

function masuk(int $port, string $username, string $sandi = SANDI_DEMO): array
{
    $awal = http($port, 'GET', '/index.php', null);
    $kirim = http($port, 'POST', '/auth.php', $awal['sid'], ['csrf' => token($awal), 'username' => $username, 'password' => $sandi]);
    return ['kirim' => $kirim, 'sid' => $kirim['sid'] ?? $awal['sid'], 'sid_awal' => $awal['sid']];
}

function bersih(array $h): bool
{
    return !preg_match('/(Warning|Notice|Deprecated|Fatal error|Uncaught|Parse error)\b/', $h['html']);
}

function lokasi_aman(?string $lokasi): bool
{
    return $lokasi !== null && preg_match(POLA_LOKASI_AMAN, $lokasi) === 1;
}

function anak_url(array $r): array
{
    $p = proc_open([PHP_BINARY, __FILE__, '--url'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipa, AKAR_UJI, getenv());
    fwrite($pipa[0], json_encode($r + ['get' => [], 'uri' => '/']));
    fclose($pipa[0]);
    $o = stream_get_contents($pipa[1]) . stream_get_contents($pipa[2]);
    proc_close($p);
    $j = json_decode(trim($o), true);
    return is_array($j) ? $j : ['mentah' => $o];
}

$P = 19000 + random_int(100, 899);
nyalakan_server($P);
echo "Server uji: 127.0.0.1:$P, database {$k['dbname']}\n";

// =============================================================================================
echo "\n== K1 Open redirect (F-01)\n";
$R = AKAR_UJI;
$kasus = [
    'K1a aplikasi di root' => [['berkas' => "$R/pages/proyek.php", 'skrip' => '/pages/proyek.php'], '/pages/proyek.php', '/index.php'],
    'K1b aplikasi di subfolder' => [['berkas' => "$R/pages/proyek.php", 'skrip' => '/photoops/pages/proyek.php'], '/photoops/pages/proyek.php', '/photoops/index.php'],
    'K1c SCRIPT_NAME "//evil.example/..." (protocol-relative)' => [['berkas' => "$R/pages/proyek.php", 'skrip' => '//evil.example/pages/proyek.php'], '/pages/proyek.php', '/index.php'],
    'K1d SCRIPT_NAME berbackslash "/\\evil.example"' => [['berkas' => "$R/pages/proyek.php", 'skrip' => '/\\evil.example/pages/proyek.php'], '/pages/proyek.php', '/index.php'],
    'K1e SCRIPT_NAME dengan ".." (path traversal)' => [['berkas' => "$R/pages/proyek.php", 'skrip' => '/a/../pages/proyek.php'], '/pages/proyek.php', '/index.php'],
    'K1f SCRIPT_NAME persen-encoding "%2F%2Fevil"' => [['berkas' => "$R/pages/proyek.php", 'skrip' => '/%2F%2Fevil.example/pages/proyek.php'], '/pages/proyek.php', '/index.php'],
    'K1g SCRIPT_NAME karakter kontrol' => [['berkas' => "$R/pages/proyek.php", 'skrip' => "/x\t\r\n/pages/proyek.php"], '/pages/proyek.php', '/index.php'],
    'K1h berkas di luar folder aplikasi: halaman awal' => [['berkas' => sys_get_temp_dir() . '/lain.php', 'skrip' => '/lain.php'], '/', '/index.php'],
    'K1i berkas "../" keluar dari ROOT: halaman awal' => [['berkas' => "$R/../luar.php", 'skrip' => '/luar.php'], '/', '/index.php'],
    'K1j REQUEST_URI penyerang tidak dipakai' => [['berkas' => "$R/auth.php", 'skrip' => '/auth.php', 'uri' => '//evil.example/../auth.php'], '/auth.php', '/index.php'],
    'K1k query kalender sah dibawa' => [['berkas' => "$R/pages/dashboard-admin.php", 'skrip' => '/pages/dashboard-admin.php',
        'get' => ['bulan' => '2026-12', 'tanggal' => '2026-12-03']], '/pages/dashboard-admin.php?bulan=2026-12&tanggal=2026-12-03', '/index.php'],
    'K1l query di-encode ulang (spasi, &, CRLF, backslash)' => [['berkas' => "$R/pages/perlengkapan.php", 'skrip' => '/pages/perlengkapan.php',
        'get' => ['tab' => 'eksternal', 'q' => "Sony & co\r\nSet-Cookie: a=b", 'x' => '\\\\evil']],
        '/pages/perlengkapan.php?tab=eksternal&q=Sony%20%26%20co%0D%0ASet-Cookie%3A%20a%3Db&x=%5C%5Cevil', '/index.php'],
];
foreach ($kasus as $nama => [$r, $harap, $harap_awal]) {
    $h = anak_url($r);
    cek("$nama: $harap", ($h['halaman'] ?? null) === $harap && ($h['awal'] ?? null) === $harap_awal && lokasi_aman($h['halaman'] ?? null),
        json_encode($h));
}

// Lewat HTTP nyata (server development php -S): POST dengan token CSRF salah memicu muat_ulang().
$adm = masuk($P, 'fiki.cantik');
cek('K1m redirect sesudah login (Admin) ke dashboard internal', $adm['kirim']['status'] === 302 && $adm['kirim']['lokasi'] === '/pages/dashboard-admin.php',
    json_encode($adm['kirim']['lokasi']));
$uri_aneh = [
    '//evil.example/../auth.php', '//evil.example/%2e%2e/auth.php', '/%2F%2Fevil.example/../auth.php', '/./auth.php', '/pages/../auth.php',
    '/auth.php?x=%0d%0aSet-Cookie:%20a=b', '/auth.php/tambahan//evil.example', '/pages/dashboard-admin.php?bulan=2026-12&tanggal=2026-12-03',
    '//evil.example/../pages/perlengkapan.php?tab=eksternal', '/pages//proyek.php?id=1&tab=kebutuhan',
];
$masalah = [];
$jumlah_redirect = 0;
foreach ($uri_aneh as $u) {
    foreach ([null, $adm['sid']] as $sid) {
        $h = http($P, 'POST', $u, $sid, ['csrf' => 'salah', 'aksi' => 'x']);
        if ($h['lokasi'] !== null) {
            $jumlah_redirect++;
            if (!lokasi_aman($h['lokasi'])) {
                $masalah[] = "$u -> " . $h['lokasi'];
            }
        }
    }
}
cek('K1n URI abnormal (//host, %2e%2e, %2F%2F, ./, ../, CRLF, PATH_INFO): setiap Location tetap path internal origin sendiri',
    !$masalah && $jumlah_redirect >= 10, $jumlah_redirect . ' redirect; ' . implode(' | ', $masalah));
$h = http($P, 'POST', '//evil.example/../auth.php', null, ['csrf' => 'salah']);
cek('K1o temuan audit F-01 tertutup: "//evil.example/../auth.php" -> /auth.php (bukan //evil.example)', $h['lokasi'] === '/auth.php', (string) $h['lokasi']);
$h = http($P, 'POST', '/pages/dashboard-admin.php?bulan=2026-12&tanggal=2026-12-03', $adm['sid'], ['csrf' => 'salah']);
cek('K1p CSRF gagal di halaman kalender: kembali ke halaman yang sama dengan query bulan/tanggal', $h['lokasi'] === '/pages/dashboard-admin.php?bulan=2026-12&tanggal=2026-12-03',
    (string) $h['lokasi']);
$hal = http($P, 'GET', '/pages/perlengkapan.php?tab=eksternal', $adm['sid']);
$h = http($P, 'POST', '/pages/perlengkapan.php?tab=eksternal&sumber=Rental', $adm['sid'], ['csrf' => token($hal), 'aksi' => 'tidak_dikenal']);
cek('K1q POST sah (aksi tidak dikenal) -> POST-redirect-GET ke halaman yang sama', $h['status'] === 302 && $h['lokasi'] === '/pages/perlengkapan.php?tab=eksternal&sumber=Rental',
    $h['status'] . ' ' . $h['lokasi']);
$h = http($P, 'POST', '/pages/proyek-detail.php?id=1&tab=kebutuhan', $adm['sid'], ['csrf' => 'salah', 'aksi' => 'simpan_kebutuhan']);
cek('K1r CSRF gagal di detail proyek: kembali ke id dan tab yang sama', $h['lokasi'] === '/pages/proyek-detail.php?id=1&tab=kebutuhan', (string) $h['lokasi']);

// =============================================================================================
echo "\n== K2 Login (F-02)\n";
$kode_auth = (string) file_get_contents(AKAR_UJI . '/auth.php');
// Kode tanpa komentar: K2b memeriksa bahwa auth.php tidak MEMANGGIL password_hash() per request (komentar boleh menyebutnya).
$kode_auth_tanpa_komentar = implode('', array_map(fn ($t) => is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $t[1]) : $t,
    token_get_all($kode_auth)));
preg_match("/const HASH_PEMBANDING = '([^']+)'/", $kode_auth, $m);
$pembanding = $m[1] ?? '';
$info_p = password_get_info($pembanding);
$info_d = password_get_info(password_hash('x', PASSWORD_DEFAULT));
cek('K2a hash pembanding = algoritma dan cost PASSWORD_DEFAULT (bcrypt cost ' . ($info_d['options']['cost'] ?? '?') . ')',
    $info_p['algo'] === $info_d['algo'] && ($info_p['options']['cost'] ?? 0) === ($info_d['options']['cost'] ?? -1), json_encode($info_p));
cek('K2b hash pembanding tetap (konstanta), tidak cocok dengan kata sandi demo maupun kosong',
    !password_verify(SANDI_DEMO, $pembanding) && !password_verify('', $pembanding) && !preg_match('/\bpassword_hash\s*\(/', $kode_auth_tanpa_komentar));
$pesan_salah = 'Nama pengguna atau kata sandi salah.';
$hasil_login = [];
foreach (['tidak.ada.sama.sekali' => 'username tidak ada', 'budi.santoso' => 'kata sandi salah'] as $u => $ket) {
    $awal = http($P, 'GET', '/index.php', null);
    $g = http($P, 'POST', '/auth.php', $awal['sid'], ['csrf' => token($awal), 'username' => $u, 'password' => 'salah-sekali-' . $u]);
    $idx = http($P, 'GET', '/index.php', $awal['sid']);
    $hasil_login[$ket] = [$g['status'], $g['lokasi'], str_contains($idx['html'], $pesan_salah)];
}
cek('K2c username tidak ada vs kata sandi salah: status, tujuan, dan pesan identik', count(array_unique(array_map('json_encode', $hasil_login))) === 1
    && $hasil_login['kata sandi salah'][2], json_encode($hasil_login));
$pdo->prepare("UPDATE pengguna SET status = 'Nonaktif' WHERE id = :i")->execute(['i' => $id_x]);
$awal = http($P, 'GET', '/index.php', null);
http($P, 'POST', '/auth.php', $awal['sid'], ['csrf' => token($awal), 'username' => 'rizky.p', 'password' => 'salah-lagi']);
$idx = http($P, 'GET', '/index.php', $awal['sid']);
cek('K2d akun nonaktif + kata sandi salah: pesan sama dengan username tidak ada (status akun tidak bocor)', str_contains($idx['html'], $pesan_salah)
    && !str_contains($idx['html'], 'dinonaktifkan'));
$pdo->prepare("UPDATE pengguna SET status = 'Aktif' WHERE id = :i")->execute(['i' => $id_x]);
foreach (['fiki.cantik' => 'dashboard-admin.php', 'budi.santoso' => 'dashboard-petugas.php', 'rizky.p' => 'dashboard-user.php'] as $u => $tujuan) {
    $m2 = masuk($P, $u);
    $d = http($P, 'GET', "/pages/$tujuan", $m2['sid']);
    cek("K2e login $u berhasil -> /pages/$tujuan, ID session baru, halaman terbuka", $m2['kirim']['lokasi'] === "/pages/$tujuan"
        && $m2['kirim']['sid'] !== null && $m2['kirim']['sid'] !== $m2['sid_awal'] && $d['status'] === 200 && bersih($d), $m2['kirim']['lokasi'] . ' ' . $d['status']);
}

// =============================================================================================
echo "\n== K3 Session dan perubahan kata sandi (F-05)\n";
$xa = masuk($P, 'rizky.p');
$xb = masuk($P, 'rizky.p');
$yc = masuk($P, 'budi.santoso');
$dash_x = '/pages/dashboard-user.php';
cek('K3a dua session terpisah akun yang sama aktif', $xa['sid'] !== $xb['sid'] && http($P, 'GET', $dash_x, $xa['sid'])['status'] === 200
    && http($P, 'GET', $dash_x, $xb['sid'])['status'] === 200);
$isi_sesi = (string) @file_get_contents($folder_sesi . '/sess_' . $xa['sid']);
$sidik_db = (string) satu("SELECT encode(sha256(convert_to(password_hash, 'UTF8')), 'hex') FROM pengguna WHERE id = :i", ['i' => $id_x]);
cek('K3b session menyimpan user_id dan sidik (SHA-256 hash, sama dengan rumus SQL), tanpa kata sandi/hash mentah',
    str_contains($isi_sesi, '_sidik|s:64:"' . $sidik_db . '"') && !str_contains($isi_sesi, SANDI_DEMO) && !str_contains($isi_sesi, '$2y$'), $isi_sesi);
$hal = http($P, 'GET', '/pages/pengguna.php', $adm['sid']);
$r = http($P, 'POST', '/pages/pengguna.php', $adm['sid'], ['csrf' => token($hal), 'aksi' => 'reset_sandi', 'id' => (string) $id_x]);
$hal = http($P, 'GET', '/pages/pengguna.php', $adm['sid']);
$sandi_baru = preg_match('/class="sandi-sementara">([^<]+)</', $hal['html'], $m) ? html_entity_decode($m[1], ENT_QUOTES) : '';
cek('K3c Admin mereset kata sandi rizky.p (POST-redirect-GET, sandi sementara 12 karakter tampil sekali)', $r['status'] === 302
    && $r['lokasi'] === '/pages/pengguna.php' && strlen($sandi_baru) === 12, $r['status'] . ' ' . $r['lokasi']);
foreach (['A' => $xa, 'B' => $xb] as $n => $s) {
    $h = http($P, 'GET', $dash_x, $s['sid']);
    $idx = http($P, 'GET', '/index.php', $h['sid'] ?? $s['sid']);
    cek("K3d session lama $n rizky.p dikeluarkan sesudah reset: ke halaman masuk, ID session diganti, pesan sesi berakhir",
        $h['status'] === 302 && $h['lokasi'] === '/index.php' && $h['sid'] !== null && $h['sid'] !== $s['sid']
        && str_contains($idx['html'], 'Sesi Anda telah berakhir'), $h['status'] . ' ' . $h['lokasi'] . ' ' . var_export($h['sid'], true));
    $lagi = http($P, 'GET', $dash_x, $s['sid']);
    cek("K3e ID session lama $n tidak bisa dipakai lagi", $lagi['status'] === 302 && $lagi['lokasi'] === '/index.php');
}
cek('K3f session akun lain (Petugas) tidak terpengaruh', http($P, 'GET', '/pages/dashboard-petugas.php', $yc['sid'])['status'] === 200);
cek('K3g session Admin yang mereset tidak terpengaruh', http($P, 'GET', '/pages/pengguna.php', $adm['sid'])['status'] === 200);
$lama = masuk($P, 'rizky.p', SANDI_DEMO);
cek('K3h kata sandi lama ditolak', $lama['kirim']['lokasi'] === '/index.php' && http($P, 'GET', $dash_x, $lama['sid'])['status'] === 302);
$baru = masuk($P, 'rizky.p', $sandi_baru);
cek('K3i kata sandi baru diterima', $baru['kirim']['lokasi'] === $dash_x && http($P, 'GET', $dash_x, $baru['sid'])['status'] === 200);
// Session lama tanpa sidik (dibuat sebelum FIX-10): ditulis langsung ke folder session server.
$sid_lama = 'ujikmlama' . bin2hex(random_bytes(8));
file_put_contents($folder_sesi . '/sess_' . $sid_lama, 'user_id|i:' . $id_y . ';csrf|s:32:"' . bin2hex(random_bytes(16)) . '";');
$h = http($P, 'GET', '/pages/dashboard-petugas.php', $sid_lama);
cek('K3j session lama tanpa sidik (sebelum FIX-10) diminta login ulang, ID diganti', $h['status'] === 302 && $h['lokasi'] === '/index.php'
    && $h['sid'] !== null && $h['sid'] !== $sid_lama && !is_file($folder_sesi . '/sess_' . $sid_lama), $h['status'] . ' ' . $h['lokasi']);
file_put_contents($folder_sesi . '/sess_' . $sid_lama, 'user_id|i:' . $id_y . ';_sidik|s:64:"' . str_repeat('0', 64) . '";');
$h = http($P, 'GET', '/pages/dashboard-petugas.php', $sid_lama);
cek('K3k sidik palsu ditolak', $h['status'] === 302 && $h['lokasi'] === '/index.php');
cek('K3l login ulang sesudah sesi berakhir berhasil (Petugas)', masuk($P, 'budi.santoso')['kirim']['lokasi'] === '/pages/dashboard-petugas.php');
// Penonaktifan dan perubahan peran tetap langsung berlaku (sidik tidak berubah).
$hal = http($P, 'GET', '/pages/pengguna.php', $adm['sid']);
http($P, 'POST', '/pages/pengguna.php', $adm['sid'], ['csrf' => token($hal), 'aksi' => 'ubah_status', 'id' => (string) $id_x]);
cek('K3m penonaktifan oleh Admin langsung mengeluarkan session aktif akun itu', satu('SELECT status FROM pengguna WHERE id = :i', ['i' => $id_x]) === 'Nonaktif'
    && http($P, 'GET', $dash_x, $baru['sid'])['status'] === 302);
$hal = http($P, 'GET', '/pages/pengguna.php', $adm['sid']);
http($P, 'POST', '/pages/pengguna.php', $adm['sid'], ['csrf' => token($hal), 'aksi' => 'ubah_status', 'id' => (string) $id_x]);
$pdo->prepare("UPDATE pengguna SET peran = 'us' WHERE id = :i")->execute(['i' => $id_y]);
$h = http($P, 'GET', '/pages/dashboard-petugas.php', $yc['sid']);
cek('K3n perubahan peran langsung berlaku tanpa mengeluarkan session (Petugas -> User: dialihkan ke dashboard User)',
    $h['status'] === 302 && $h['lokasi'] === '/pages/dashboard-user.php' && http($P, 'GET', $dash_x, $yc['sid'])['status'] === 200, $h['status'] . ' ' . $h['lokasi']);
$pdo->prepare("UPDATE pengguna SET peran = 'pi' WHERE id = :i")->execute(['i' => $id_y]);
$palsu = bin2hex(random_bytes(16));
$h = http($P, 'GET', '/index.php', $palsu);
cek('K3o session fixation: ID buatan penyerang ditolak (strict mode), server memberi ID baru', $h['sid'] !== null && $h['sid'] !== $palsu);
$h = http($P, 'POST', '/logout.php', $yc['sid'], []);
cek('K3p logout tanpa token CSRF ditolak (tetap login)', http($P, 'GET', '/pages/dashboard-petugas.php', $yc['sid'])['status'] === 200);
$hal = http($P, 'GET', '/pages/dashboard-petugas.php', $yc['sid']);
$h = http($P, 'POST', '/logout.php', $yc['sid'], ['csrf' => token($hal)]);
cek('K3q logout dengan token sah: ke halaman masuk, session tidak berlaku lagi', $h['status'] === 302 && $h['lokasi'] === '/index.php'
    && http($P, 'GET', '/pages/dashboard-petugas.php', $yc['sid'])['status'] === 302);
cek('K3r riwayat mencatat reset kata sandi tanpa kata sandi/sidik', (int) satu("SELECT COUNT(*) FROM riwayat_aktivitas WHERE aksi = 'Pengguna'
    AND (keterangan LIKE '%direset%' OR objek LIKE '%direset%')") >= 1
    && (int) satu('SELECT COUNT(*) FROM riwayat_aktivitas WHERE keterangan LIKE :s OR keterangan LIKE :d', ['s' => '%' . $sandi_baru . '%', 'd' => '%' . $sidik_db . '%']) === 0);

// =============================================================================================
echo "\n== K4 Hak akses database efektif role aplikasi (F-04, migrasi 008)\n";
$harap = [
    'alokasi_barang' => 'SIUD', 'anggota_proyek' => 'SIUD', 'detail_preset' => 'SIUD', 'kebutuhan_proyek' => 'SIUD', 'preset_perlengkapan' => 'SIUD',
    'pengguna' => 'SIU', 'proyek' => 'SIU', 'perlengkapan' => 'SIU', 'persiapan_proyek' => 'SIU', 'laporan_insiden' => 'SIU',
    'kategori_perlengkapan' => 'SU',
    'transaksi_barang' => 'SI', 'detail_transaksi' => 'SI', 'riwayat_aktivitas' => 'SI', 'recheck_lapangan' => 'SI', 'detail_recheck_lapangan' => 'SI',
    'v_saldo_alokasi' => 'S',
];
$nyata = [];
foreach ($pdo->query("SELECT c.relname,
        CASE WHEN has_table_privilege(c.oid, 'SELECT') THEN 'S' ELSE '' END || CASE WHEN has_table_privilege(c.oid, 'INSERT') THEN 'I' ELSE '' END
     || CASE WHEN has_table_privilege(c.oid, 'UPDATE') THEN 'U' ELSE '' END || CASE WHEN has_table_privilege(c.oid, 'DELETE') THEN 'D' ELSE '' END
     || CASE WHEN has_table_privilege(c.oid, 'TRUNCATE') THEN 'T' ELSE '' END || CASE WHEN has_table_privilege(c.oid, 'REFERENCES') THEN 'R' ELSE '' END
     || CASE WHEN has_table_privilege(c.oid, 'TRIGGER') THEN 'G' ELSE '' END AS hak
    FROM pg_class c WHERE c.relnamespace = 'public'::regnamespace AND c.relkind IN ('r', 'v') ORDER BY 1") as $b) {
    $nyata[$b['relname']] = $b['hak'];
}
ksort($harap);
cek('K4a matriks hak role aplikasi = 003 + migrasi 008 (17 objek, tanpa TRUNCATE/REFERENCES/TRIGGER)', $nyata === $harap,
    json_encode(array_diff_assoc($nyata, $harap) + array_diff_assoc($harap, $nyata)));
cek('K4b role aplikasi bukan pemilik tabel dan tidak berhak istimewa', satu("SELECT COUNT(*) FROM pg_class WHERE relnamespace = 'public'::regnamespace
    AND relowner = (SELECT oid FROM pg_roles WHERE rolname = current_user)") == 0
    && satu('SELECT NOT (rolsuper OR rolcreaterole OR rolcreatedb OR rolreplication OR rolbypassrls) FROM pg_roles WHERE rolname = current_user'));
foreach (['pengguna', 'proyek', 'perlengkapan'] as $t) {
    $id_ada = (int) satu("SELECT MIN(id) FROM $t");
    cek("K4c DELETE $t ditolak role aplikasi (SQLSTATE 42501), juga untuk baris yang ada", sqlstate("DELETE FROM $t WHERE id = $id_ada") === '42501'
        && sqlstate("DELETE FROM $t") === '42501' && (int) satu("SELECT COUNT(*) FROM $t WHERE id = $id_ada") === 1);
    cek("K4d SELECT/INSERT/UPDATE $t tetap sah (transaksi di-ROLLBACK)", sqlstate("SELECT * FROM $t LIMIT 1") === null
        && sqlstate("INSERT INTO $t SELECT * FROM $t WHERE false") === null && sqlstate("UPDATE $t SET id = id WHERE id = $id_ada") === null);
}
cek('K4e INSERT nyata pengguna/proyek/perlengkapan oleh role aplikasi berhasil (di-ROLLBACK)', sqlstate("
    INSERT INTO pengguna (nama, username, email, password_hash, peran, jenis_anggota) VALUES ('UJIKM', 'ujikm.x', 'ujikm.x@nicio.id', 'x', 'us', 'Freelancer');
    INSERT INTO perlengkapan (kode_unit, nama, merek, kategori_id, kondisi, status_aktif, catatan) VALUES ('UJIKM-1', 'Uji', 'Uji', 1, 'Baik', 'Aktif', '');
    INSERT INTO proyek (kode, nama, klien, lokasi, mulai, selesai, deadline_persiapan, pic_id, dibuat_oleh)
    VALUES ('UJIKM-1', 'UJIKM', 'Uji', 'Uji', '2030-01-02', '2030-01-03', '2030-01-01', 1, 1)") === null
    && (int) satu("SELECT COUNT(*) FROM pengguna WHERE username = 'ujikm.x'") === 0);
cek('K4f DELETE yang dipakai aplikasi tetap sah (kebutuhan, alokasi, anggota, preset; di-ROLLBACK)', sqlstate('DELETE FROM alokasi_barang WHERE false') === null
    && sqlstate('DELETE FROM kebutuhan_proyek WHERE false') === null && sqlstate('DELETE FROM anggota_proyek WHERE false') === null
    && sqlstate('DELETE FROM detail_preset WHERE false') === null && sqlstate('DELETE FROM preset_perlengkapan WHERE false') === null);
$histori = [];
foreach (['transaksi_barang', 'detail_transaksi', 'riwayat_aktivitas', 'recheck_lapangan', 'detail_recheck_lapangan'] as $t) {
    foreach (["UPDATE $t SET id = id", "DELETE FROM $t", "TRUNCATE $t"] as $q) {
        $histori[] = sqlstate($q);
    }
}
cek('K4g histori (transaksi, detail, riwayat, recheck) tidak bisa diubah/dihapus/dikosongkan (42501)', count(array_unique($histori)) === 1 && $histori[0] === '42501',
    json_encode($histori));
cek('K4h sequence: USAGE hanya pada 3 sequence kode dokumen', satu("SELECT string_agg(relname, ',' ORDER BY relname) FROM pg_class
    WHERE relkind = 'S' AND relnamespace = 'public'::regnamespace AND CASE WHEN relkind = 'S' THEN has_sequence_privilege(oid, 'USAGE') ELSE false END") === 'seq_kode_insiden,seq_kode_proyek,seq_kode_transaksi');
cek('K4i RLS tetap tidak aktif di seluruh tabel (keputusan F-12)', (int) satu("SELECT COUNT(*) FROM pg_class WHERE relnamespace = 'public'::regnamespace
    AND relkind = 'r' AND relrowsecurity") === 0);

// =============================================================================================
echo "\n== K5 Content-Security-Policy (F-06)\n";
$conf = (string) file_get_contents(AKAR_UJI . '/docker/apache-photoops.conf');
preg_match('/Header always set Content-Security-Policy "([^"]+)"/', $conf, $m);
$csp = $m[1] ?? '';
$arahan = [];
foreach (array_filter(array_map('trim', explode(';', $csp))) as $bagian) {
    $p = preg_split('/\s+/', $bagian);
    $arahan[array_shift($p)] = $p;
}
cek('K5a CSP dipasang di Apache (Header always set) dengan arahan inti', $csp !== '' && isset($arahan['default-src'], $arahan['script-src'],
    $arahan['style-src'], $arahan['object-src'], $arahan['base-uri'], $arahan['form-action'], $arahan['frame-ancestors']), $csp);
cek('K5b script hanya \'self\' (tanpa unsafe-inline/unsafe-eval/data:/wildcard)', ($arahan['script-src'] ?? []) === ["'self'"]);
cek('K5c style \'self\' + Google Fonts CSS saja, tanpa unsafe-inline', ($arahan['style-src'] ?? []) === ["'self'", 'https://fonts.googleapis.com']);
cek('K5d font hanya fonts.gstatic.com, gambar dan fetch hanya origin sendiri', ($arahan['font-src'] ?? []) === ['https://fonts.gstatic.com']
    && ($arahan['img-src'] ?? []) === ["'self'"] && ($arahan['connect-src'] ?? []) === ["'self'"]);
cek('K5e object/base/frame dimatikan, form hanya ke origin sendiri, tanpa wildcard', ($arahan['object-src'] ?? []) === ["'none'"]
    && ($arahan['base-uri'] ?? []) === ["'none'"] && ($arahan['frame-ancestors'] ?? []) === ["'none'"] && ($arahan['form-action'] ?? []) === ["'self'"]
    && !preg_match('/(^|\s)\*|unsafe-|data:|blob:|http:/', $csp));
cek('K5f header keamanan lama tetap (nosniff, X-Frame-Options DENY, Referrer-Policy)', str_contains($conf, 'X-Content-Type-Options "nosniff"')
    && str_contains($conf, 'X-Frame-Options "DENY"') && str_contains($conf, 'Referrer-Policy "same-origin"'));
// Halaman nyata tiga peran: tidak ada script inline, atribut style, event handler, atau URL javascript: (semua akan diblokir CSP).
$petugas = masuk($P, 'budi.santoso');
$user = masuk($P, 'rizky.p', $sandi_baru);
$halaman = [
    [$adm['sid'], '/pages/dashboard-admin.php'], [$adm['sid'], '/pages/proyek.php'], [$adm['sid'], '/pages/proyek-detail.php?id=1&tab=ringkasan'],
    [$adm['sid'], '/pages/proyek-detail.php?id=7&tab=persiapan'], [$adm['sid'], '/pages/proyek-detail.php?id=7&tab=recheck'],
    [$adm['sid'], '/pages/proyek-detail.php?id=1&tab=kebutuhan'], [$adm['sid'], '/pages/proyek-detail.php?id=1&tab=serah'],
    [$adm['sid'], '/pages/perlengkapan.php'], [$adm['sid'], '/pages/perlengkapan.php?tab=eksternal'], [$adm['sid'], '/pages/perlengkapan.php?tab=insiden'],
    [$adm['sid'], '/pages/preset.php'], [$adm['sid'], '/pages/serah-terima.php'], [$adm['sid'], '/pages/riwayat.php'], [$adm['sid'], '/pages/pengguna.php'],
    [$adm['sid'], '/pages/kalender.php?bulan=2026-11'], [$petugas['sid'], '/pages/dashboard-petugas.php'], [$user['sid'], '/pages/dashboard-user.php'],
    [$user['sid'], '/pages/proyek.php'], [null, '/index.php'],
];
$pelanggaran = [];
$dirender = 0;
foreach ($halaman as [$sid, $u]) {
    $h = http($P, 'GET', $u, $sid);
    if ($h['status'] !== 200 || !bersih($h)) {
        $pelanggaran[] = "$u status {$h['status']}";
        continue;
    }
    $dirender++;
    if (preg_match('/<script(?![^>]*\ssrc=)[^>]*>|\sstyle\s*=|\son[a-z]+\s*=|javascript:|<style[\s>]/i', $h['html'], $mm)) {
        $pelanggaran[] = "$u: " . $mm[0];
    }
    if (preg_match_all('/<(?:script|link|img)[^>]+(?:src|href)="([^"]+)"/i', $h['html'], $sumber)) {
        foreach ($sumber[1] as $s) {
            // Sumber relatif origin sendiri ("/..." tetapi bukan "//host") atau origin Google Fonts (termasuk link preconnect).
            if (!preg_match('#^/(?!/)|^https://fonts\.(googleapis|gstatic)\.com(/|$)#', $s)) {
                $pelanggaran[] = "$u: sumber luar $s";
            }
        }
    }
}
cek("K5g $dirender halaman tiga peran tanpa script/style/event handler inline dan tanpa sumber luar selain Google Fonts", !$pelanggaran && $dirender === count($halaman),
    implode(' | ', array_slice($pelanggaran, 0, 8)));
$hal = http($P, 'GET', '/pages/proyek-detail.php?id=7&tab=persiapan', $adm['sid']);
cek('K5h bilah progres memakai data-lebar (0-100) dan aturan CSS-nya tersedia', preg_match('/class="bilah-isi[^"]*" data-lebar="(\d+)"/', $hal['html'], $mm) === 1
    && str_contains((string) file_get_contents(AKAR_UJI . '/assets/css/app.css'), '.bilah-isi[data-lebar="' . $mm[1] . '"]{width:' . $mm[1] . '%}'));

echo "\n" . ($gagal === 0 ? "OK ($lulus lulus, 0 gagal)\n" : "GAGAL ($lulus lulus, $gagal gagal)\n");
exit($gagal === 0 ? 0 : 1);
