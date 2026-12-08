<?php
// FIX-09: fragmen HTML kartu "Kalender proyek" untuk navigasi bulan di Dashboard tanpa memuat ulang seluruh halaman
// (dipanggil assets/js/app.js lewat fetch). Hanya GET; wajib login (akun Aktif dibaca ulang dari PostgreSQL), dan isi
// disaring hak akses yang sama dengan dashboard (data_kalender -> proyek_kalender). Parameter hanya bulan (YYYY-MM) dan
// tanggal (YYYY-MM-DD); id pengguna dan peran tidak pernah dibaca dari request. Tanpa JavaScript, dashboard memakai
// form GET biasa ke halamannya sendiri, jadi halaman ini tidak diperlukan.
require __DIR__ . '/../includes/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit;
}
$pengguna = wajib_login();
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

$kal = data_kalender($pengguna, query('bulan'), query('tanggal'));
$kal_dasar = beranda($pengguna['peran']);
require ROOT . '/partials/kalender_proyek.php';
