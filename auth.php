<?php
require __DIR__ . '/includes/bootstrap.php';

// Hash pembanding untuk username yang tidak ada, agar waktu proses dan pesannya sama dengan password salah.
// FIX-10 F-02: algoritma dan cost WAJIB sama dengan hash akun asli (password_hash(PASSWORD_DEFAULT) = bcrypt cost 12 di
// PHP 8.4). Hash cost 10 sebelumnya diverifikasi ~4x lebih cepat sehingga keberadaan username terbaca dari waktu respons.
// Konstanta tetap (bukan dibuat ulang tiap request); kata sandi asalnya acak dan tidak disimpan. tests/uji_keamanan.php
// memeriksa kesetaraannya dengan PASSWORD_DEFAULT, sehingga perubahan cost bawaan PHP ikut terdeteksi.
const HASH_PEMBANDING = '$2y$12$clS7M35H6/u7T36RJj9xPuXFECHrehuLsLJGAg2fyItNvgSr86386';

if (!is_post()) {
    arahkan('index.php');
}

cek_csrf();

$username = input('username');
$sandi = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
$galat = [];

if ($username === '') {
    $galat['username'] = 'Nama pengguna wajib diisi.';
}
if ($sandi === '') {
    $galat['password'] = 'Kata sandi wajib diisi.';
}

$pengguna = null;
if (!$galat) {
    try {
        $akun = cari_akun_login($username);
        $cocok = password_verify($sandi, $akun['password_hash'] ?? HASH_PEMBANDING);
        if (!$akun || !$cocok) {
            $galat['umum'] = 'Nama pengguna atau kata sandi salah.';
        } elseif ($akun['status'] !== 'Aktif') {
            $galat['umum'] = 'Akun ini dinonaktifkan. Hubungi Admin.';
        } else {
            $pengguna = $akun;
        }
    } catch (Throwable $e) {
        if (!galat_db($e)) {
            throw $e;
        }
        $galat['umum'] = 'Layanan login sedang tidak tersedia. Coba beberapa saat lagi.';
    }
}

if ($galat) {
    simpan_form('', ['username' => $username], $galat);
    arahkan('index.php');
}

// Login berhasil: ganti ID session, simpan user_id dan sidik kata sandi (tanpa password/hash/peran), lihat ikat_sesi_login().
session_regenerate_id(true);
unset($_SESSION['csrf'], $_SESSION['_form'], $_SESSION['_sandi_sementara']);
ikat_sesi_login($pengguna);
arahkan(beranda($pengguna['peran']));
