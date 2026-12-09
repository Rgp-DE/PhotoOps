<?php
require __DIR__ . '/includes/bootstrap.php';

// Logout hanya lewat tombol Keluar (POST + CSRF), sehingga tidak bisa dipicu tautan dari situs lain.
if (!is_post()) {
    arahkan('index.php');
}

cek_csrf();

// Identitas login dihapus. Data bisnis tidak ada di session (seluruhnya di PostgreSQL).
unset($_SESSION['user_id'], $_SESSION['_sidik'], $_SESSION['csrf'], $_SESSION['_form'], $_SESSION['_sandi_sementara']);
session_regenerate_id(true);
flash('info', 'Anda telah keluar.');
arahkan('index.php');
