<?php
defined('ROOT') || exit;

// FIX-10 F-05: session terikat ke kata sandi akun saat login. Sidik = SHA-256 heksadesimal dari password_hash (hash bcrypt
// bergaram), tidak bisa dibalik menjadi hash maupun kata sandi. Saat login dihitung di PHP dari hash yang baru diverifikasi;
// pada request berikutnya dihitung di PostgreSQL (SQL_SIDIK_SANDI), sehingga password_hash tetap hanya dibaca PHP saat login.
// Kata sandi diganti (reset oleh Admin atau cara lain apa pun) -> hash berubah -> sidik berbeda -> semua session lama akun
// itu dikeluarkan pada request berikutnya. Session akun lain tidak terpengaruh. Sidik tidak pernah ditampilkan atau dicatat.
const SQL_SIDIK_SANDI = "SELECT encode(sha256(convert_to(password_hash, 'UTF8')), 'hex') AS sidik FROM pengguna WHERE id = :id";

function sidik_sandi(string $password_hash): string
{
    return hash('sha256', $password_hash);
}

// Dipanggil sesudah login berhasil (dan sesudah session_regenerate_id). Bila kelak ada fitur "ganti kata sandi sendiri",
// panggil lagi dengan hash baru agar session yang sedang dipakai tetap masuk sementara session lain akun itu keluar.
function ikat_sesi_login(array $akun): void
{
    $_SESSION['user_id'] = (int) $akun['id'];
    $_SESSION['_sidik'] = sidik_sandi((string) $akun['password_hash']);
}

// true bila sidik session cocok dengan kata sandi akun saat ini. Akun yang tidak ada dibiarkan (cari_pengguna() memberi null).
// Session tanpa sidik (dibuat sebelum FIX-10) tidak dianggap sah: tidak bisa dibuktikan dibuat dengan kata sandi yang berlaku,
// jadi pengguna diminta login ulang satu kali (bukan "diadopsi" ke sidik baru).
function sesi_sandi_sah(int $id): bool
{
    $baris = sql_satu(SQL_SIDIK_SANDI, ['id' => $id]);
    if ($baris === null) {
        return true;
    }
    $sidik = $_SESSION['_sidik'] ?? null;
    return is_string($sidik) && hash_equals((string) $baris['sidik'], $sidik);
}

function akhiri_sesi_login(): void
{
    unset($_SESSION['user_id'], $_SESSION['_sidik'], $_SESSION['csrf'], $_SESSION['_form'], $_SESSION['_sandi_sementara']);
    // ID session diganti agar ID lama (mungkin dipegang pihak lain) tidak bisa dipakai lagi.
    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        session_regenerate_id(true);
    }
    flash('info', 'Sesi Anda telah berakhir. Silakan masuk kembali.');
}

// Akun yang sedang login dibaca ulang dari PostgreSQL setiap request,
// sehingga perubahan peran, penonaktifan, dan perubahan kata sandi langsung berlaku. Session hanya menyimpan user_id dan sidik.
function pengguna_masuk(): ?array
{
    static $sah = [];
    $id = $_SESSION['user_id'] ?? null;
    if (!is_int($id)) {
        return null;
    }
    try {
        $sah[$id] ??= sesi_sandi_sah($id);
        if (!$sah[$id]) {
            unset($sah[$id]);
            akhiri_sesi_login();
            return null;
        }
        return cari_pengguna($id);
    } catch (Throwable $e) {
        if (!galat_db($e)) {
            throw $e;
        }
        // Database tidak bisa diakses: keluarkan sesi, tanpa memakai data akun lain.
        unset($_SESSION['user_id']);
        flash('error', 'Layanan database sedang tidak tersedia. Silakan masuk kembali beberapa saat lagi.');
        return null;
    }
}

function beranda(string $peran): string
{
    $peta = [
        'sa' => 'pages/dashboard-admin.php',
        'pi' => 'pages/dashboard-petugas.php',
        'us' => 'pages/dashboard-user.php',
    ];
    return $peta[$peran] ?? 'index.php';
}

function hak_akses(): array
{
    return [
        'proyek.lihat' => ['sa', 'pi', 'us'],
        'proyek.semua' => ['sa', 'pi'],
        'proyek.kelola' => ['sa'],
        'kebutuhan.kelola' => ['sa', 'pi'],
        'anggota.kelola' => ['sa'],
        'preset.lihat' => ['sa', 'pi'],
        'preset.kelola' => ['sa', 'pi'],
        'perlengkapan.lihat' => ['sa', 'pi'],
        'perlengkapan.kelola' => ['sa', 'pi'],
        'rental.kelola' => ['sa', 'pi'],
        'alokasi.kelola' => ['sa', 'pi'],
        'persiapan.kelola' => ['sa', 'pi'],
        'serah_terima.lihat' => ['sa', 'pi'],
        'serah_terima.kelola' => ['sa', 'pi'],
        'insiden.kelola' => ['sa', 'pi'],
        // FIX-06 kehilangan unit Studio: mencatat dan memulihkan (barang ditemukan) oleh Super Admin/Petugas Inventaris;
        // menyelesaikan kasus tanpa barang ditemukan (keputusan administratif) hanya Super Admin.
        'kehilangan.catat' => ['sa', 'pi'],
        'kehilangan.pulihkan' => ['sa', 'pi'],
        'kehilangan.selesaikan' => ['sa'],
        'pengguna.kelola' => ['sa'],
        'dashboard.admin' => ['sa'],
        'riwayat.lihat' => ['sa', 'pi'],
    ];
}

function boleh(string $kunci): bool
{
    $pengguna = pengguna_masuk();
    if (!$pengguna || $pengguna['status'] !== 'Aktif') {
        return false;
    }
    return in_array($pengguna['peran'], hak_akses()[$kunci] ?? [], true);
}

function wajib_login(): array
{
    $pengguna = pengguna_masuk();
    if (!$pengguna || $pengguna['status'] !== 'Aktif') {
        unset($_SESSION['user_id']);
        if (empty($_SESSION['flash'])) {
            flash('info', 'Silakan masuk terlebih dahulu.');
        }
        arahkan('index.php');
    }
    return $pengguna;
}

function wajib_akses(string $kunci): array
{
    $pengguna = wajib_login();
    if (!boleh($kunci)) {
        flash('error', 'Halaman itu tidak termasuk hak akses ' . nama_peran($pengguna['peran']) . '.');
        arahkan(beranda($pengguna['peran']));
    }
    return $pengguna;
}

function wajib_boleh(string $kunci): void
{
    if (!boleh($kunci)) {
        flash('error', 'Anda tidak memiliki izin untuk tindakan itu.');
        muat_ulang();
    }
}

function menu_peran(string $peran): array
{
    $dashboard = ['kunci' => 'dashboard', 'label' => 'Dashboard', 'ikon' => 'layout-dashboard', 'href' => 'dashboard.php'];
    $menu = [
        'sa' => [
            $dashboard,
            ['kunci' => 'proyek', 'label' => 'Proyek & Acara', 'ikon' => 'calendar-days', 'href' => 'pages/proyek.php'],
            ['kunci' => 'preset', 'label' => 'Preset Perlengkapan', 'ikon' => 'layers', 'href' => 'pages/preset.php'],
            ['kunci' => 'perlengkapan', 'label' => 'Perlengkapan', 'ikon' => 'camera', 'href' => 'pages/perlengkapan.php'],
            ['kunci' => 'serah_terima', 'label' => 'Serah Terima Barang', 'ikon' => 'arrow-left-right', 'href' => 'pages/serah-terima.php'],
            ['kunci' => 'riwayat', 'label' => 'Riwayat Aktivitas', 'ikon' => 'file-clock', 'href' => 'pages/riwayat.php'],
            ['kunci' => 'pengguna', 'label' => 'Manajemen Pengguna', 'ikon' => 'users', 'href' => 'pages/pengguna.php'],
        ],
        'pi' => [
            $dashboard,
            ['kunci' => 'proyek', 'label' => 'Proyek & Acara', 'ikon' => 'calendar-days', 'href' => 'pages/proyek.php'],
            ['kunci' => 'preset', 'label' => 'Preset Perlengkapan', 'ikon' => 'layers', 'href' => 'pages/preset.php'],
            ['kunci' => 'perlengkapan', 'label' => 'Perlengkapan', 'ikon' => 'camera', 'href' => 'pages/perlengkapan.php'],
            ['kunci' => 'serah_terima', 'label' => 'Serah Terima Barang', 'ikon' => 'arrow-left-right', 'href' => 'pages/serah-terima.php'],
            ['kunci' => 'riwayat', 'label' => 'Riwayat Aktivitas', 'ikon' => 'file-clock', 'href' => 'pages/riwayat.php'],
        ],
        'us' => [
            $dashboard,
            ['kunci' => 'proyek', 'label' => 'Proyek Saya', 'ikon' => 'folder-kanban', 'href' => 'pages/proyek.php'],
        ],
    ];
    return $menu[$peran] ?? [];
}
