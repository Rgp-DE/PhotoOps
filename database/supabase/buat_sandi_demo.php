<?php
// PhotoOps — kata sandi baru yang acak untuk akun demo (Seed Demo V2: 9 akun). Seed tidak pernah menyimpan kata sandi:
// akun baru dari seed bertanda '!seed-demo:belum-diatur' (password_verify selalu gagal) sampai skrip ini dijalankan.
//   Supabase (langkah 4):  php database/supabase/buat_sandi_demo.php | psql "<koneksi admin>" -v ON_ERROR_STOP=1
//   Lokal:                 php database/supabase/buat_sandi_demo.php --schema=public | psql -d <database lokal> -v ON_ERROR_STOP=1
//   Sebagian akun saja:    php database/supabase/buat_sandi_demo.php [--schema=...] wulan.p yoga.p | psql ...
// STDOUT: SQL berisi HASH bcrypt saja (dialirkan ke psql). STDERR (layar): daftar username dan kata sandi, ditampilkan SEKALI.
// Simpan daftar itu di password manager tim. Jangan mengalihkan STDERR ke file di repository, dan jangan menempelkannya ke chat
// atau laporan. Bila daftar hilang, jalankan ulang skrip ini (hash lama ditimpa).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Akun di database/demo/isi_seed_demo.sql beserta perannya.
const AKUN_DEMO = [
    'fiki.cantik' => 'Super Admin',
    'bams.nyo' => 'Petugas Inventaris',
    'wulan.p' => 'Petugas Inventaris',
    'rizky.p' => 'User/Kru',
    'sari.dewi' => 'User/Kru',
    'bagas.s' => 'User/Kru',
    'dimas.a' => 'User/Kru',
    'nina.k' => 'User/Kru',
    'yoga.p' => 'User/Kru',
];
// Hash kata sandi demo lama yang diketahui umum (seed sebelum V2, kini hanya di fixture uji); setelah langkah ini tidak boleh
// ada akun yang masih memakainya.
const HASH_SEED_LAMA = '$2y$10$WtzkXqUtHElDQBjEbMZC.u1Hk1Y8XZi40sGANzN/8R83h9YMFnN9S';
const SKEMA_DIIZINKAN = ['photoops', 'public'];

$skema = 'photoops';
$pilihan = [];
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--schema=')) {
        $skema = substr($arg, 9);
    } else {
        $pilihan[] = $arg;
    }
}
if (!in_array($skema, SKEMA_DIIZINKAN, true)) {
    fwrite(STDERR, 'BERHENTI: --schema hanya boleh photoops (Supabase) atau public (lokal).' . PHP_EOL);
    exit(1);
}
$asing = array_diff($pilihan, array_keys(AKUN_DEMO));
if ($asing) {
    fwrite(STDERR, 'BERHENTI: bukan akun demo: ' . implode(', ', $asing) . PHP_EOL);
    exit(1);
}
$akun = $pilihan ? array_intersect_key(AKUN_DEMO, array_flip($pilihan)) : AKUN_DEMO;

// 16 karakter acak (random_int) tanpa huruf/angka yang mudah tertukar; minimal satu huruf besar, huruf kecil, dan angka.
function sandi_acak(): string
{
    $karakter = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
    do {
        $sandi = '';
        for ($i = 0; $i < 16; $i++) {
            $sandi .= $karakter[random_int(0, strlen($karakter) - 1)];
        }
    } while (!preg_match('/[A-Z]/', $sandi) || !preg_match('/[a-z]/', $sandi) || !preg_match('/[2-9]/', $sandi));
    return $sandi;
}

$sql = ["\\set ON_ERROR_STOP on", 'BEGIN;'];
$daftar = [];
foreach ($akun as $username => $peran) {
    $sandi = sandi_acak();
    $hash = password_hash($sandi, PASSWORD_DEFAULT);
    // Username dan hash bcrypt hanya berisi [a-z0-9._$/] dan [A-Za-z0-9./$], jadi aman di dalam literal SQL berpetik tunggal.
    $sql[] = "UPDATE $skema.pengguna SET password_hash = '$hash' WHERE username = '$username';";
    $daftar[] = sprintf('  %-14s %-19s %s', $username, $peran, $sandi);
}
$jumlah = count($akun);
$username_sql = "'" . implode("', '", array_keys($akun)) . "'";
// Tanpa daftar username: semua akun demo diatur, jadi tidak boleh tersisa penanda kata sandi seed ('!...') di akun mana pun.
$cek_penanda = $pilihan ? '' : <<<SQL
    IF EXISTS (SELECT 1 FROM $skema.pengguna WHERE password_hash LIKE '!%') THEN
        RAISE EXCEPTION 'BERHENTI: masih ada akun tanpa kata sandi (penanda seed); tidak ada kata sandi yang diubah.';
    END IF;
SQL;
$hash_lama = HASH_SEED_LAMA;
$sql[] = <<<SQL
DO \$\$
BEGIN
    IF (SELECT COUNT(*) FROM $skema.pengguna WHERE username IN ($username_sql)) <> $jumlah THEN
        RAISE EXCEPTION 'BERHENTI: akun demo di database tidak lengkap; tidak ada kata sandi yang diubah.';
    END IF;
    IF EXISTS (SELECT 1 FROM $skema.pengguna WHERE password_hash = '$hash_lama') THEN
        RAISE EXCEPTION 'BERHENTI: masih ada akun dengan kata sandi seed lama; tidak ada kata sandi yang diubah.';
    END IF;
$cek_penanda
END \$\$;
SQL;
$sql[] = 'COMMIT;';
$sql[] = "\\echo 'Selesai: kata sandi $jumlah akun demo diganti (skema $skema).'";

echo implode(PHP_EOL, $sql) . PHP_EOL;
fwrite(STDERR, PHP_EOL . 'Kata sandi demo baru (tampil sekali; simpan di password manager tim, jangan di repository/chat):' . PHP_EOL
    . implode(PHP_EOL, $daftar) . PHP_EOL . PHP_EOL);
