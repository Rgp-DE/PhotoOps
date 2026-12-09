<?php
// FIX-10 F-04: koneksi ADMIN database uji, HANYA untuk setup/teardown data uji yang membutuhkan hak yang sengaja tidak dimiliki
// role aplikasi (sejak migrasi 008: DELETE pada pengguna, proyek, perlengkapan). Perilaku bisnis dan otorisasi tetap diuji
// lewat role aplikasi asli (config/database.local.php); jangan memakai jalankan_admin_uji() untuk itu.
//
// Pengaman (semua harus terpenuhi, bila tidak skrip uji berhenti):
//   - CLI saja; tidak ada PHOTOOPS_DB_HOST (koneksi cloud) dan PHOTOOPS_ENV bukan production;
//   - host dari config/database.local.php adalah loopback (localhost, 127.0.0.1, ::1);
//   - nama database dari PHOTOOPS_DB_NAME berakhiran _test dan bukan photoops_si3_dev; current_database() sama persis;
//   - server bukan Supabase (role supabase_admin tidak ada).
// Kredensial: user admin dari PHOTOOPS_PG_SUPERUSER (bawaan postgres), password TIDAK pernah ditulis di repository atau
// argumen; libpq membacanya dari pgpass (sama dengan tests/jalankan_uji.php --reset).
if (PHP_SAPI !== 'cli') {
    exit;
}

function pdo_admin_uji(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }
    $berhenti = function (string $alasan): never {
        echo "[BERHENTI] Koneksi admin uji ditolak: $alasan\n";
        exit(1);
    };
    if (getenv('PHOTOOPS_DB_HOST') !== false || getenv('PHOTOOPS_ENV') === 'production') {
        $berhenti('environment cloud/produksi terdeteksi.');
    }
    $k = require dirname(__DIR__) . '/config/database.local.php';
    $db = (string) getenv('PHOTOOPS_DB_NAME');
    if (!in_array($k['host'] ?? '', ['localhost', '127.0.0.1', '::1'], true)) {
        $berhenti('host bukan PostgreSQL lokal.');
    }
    if (!preg_match('/^[a-z0-9_]+_test$/D', $db) || $db === 'photoops_si3_dev') {
        $berhenti("database \"$db\" bukan database uji (_test).");
    }
    $super = getenv('PHOTOOPS_PG_SUPERUSER') ?: 'postgres';
    $pdo = new PDO("pgsql:host={$k['host']};port={$k['port']};dbname=$db", $super, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    if ($pdo->query('SELECT current_database()')->fetchColumn() !== $db
        || $pdo->query("SELECT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'supabase_admin')")->fetchColumn()) {
        $pdo = null;
        $berhenti('koneksi tidak mengarah ke database uji lokal yang diminta.');
    }
    return $pdo;
}

function jalankan_admin_uji(string $sql, array $p = []): int
{
    $s = pdo_admin_uji()->prepare($sql);
    $s->execute($p);
    return $s->rowCount();
}
