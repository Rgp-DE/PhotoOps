<?php
// FIX-10 F-05: harness uji yang mengisi $_SESSION['user_id'] langsung (tanpa form login) juga harus mengisi sidik kata sandi
// ($_SESSION['_sidik']) seperti ikat_sesi_login() di aplikasi; tanpa itu session dianggap dibuat sebelum FIX-10 dan
// dikeluarkan. Sidik dihitung dengan rumus SQL yang sama dengan SQL_SIDIK_SANDI (includes/akses.php) lewat koneksi role
// aplikasi ke database uji. Bila rumusnya berbeda, seluruh suite gagal login, jadi kesetaraannya teruji dengan sendirinya;
// tests/uji_keamanan.php juga membandingkannya dengan login HTTP sungguhan.
if (PHP_SAPI !== 'cli') {
    exit;
}

function sidik_uji($id): ?string
{
    static $pdo = null;
    static $simpan = [];
    if (!is_int($id)) {
        return null;
    }
    if (!array_key_exists($id, $simpan)) {
        if ($pdo === null) {
            $k = require dirname(__DIR__) . '/config/database.local.php';
            $db = (string) getenv('PHOTOOPS_DB_NAME');
            if (!str_ends_with($db, '_test')) {
                echo "[BERHENTI] sidik_uji hanya untuk database uji (_test).\n";
                exit(1);
            }
            $pdo = new PDO("pgsql:host={$k['host']};port={$k['port']};dbname=$db", $k['user'], $k['password'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        }
        $s = $pdo->prepare("SELECT encode(sha256(convert_to(password_hash, 'UTF8')), 'hex') FROM pengguna WHERE id = :id");
        $s->execute(['id' => $id]);
        $hasil = $s->fetchColumn();
        $simpan[$id] = $hasil === false ? null : $hasil;
    }
    return $simpan[$id];
}
