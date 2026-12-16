<?php
// Tanggal "hari ini" suite uji: tanggal fixture uji (database/pendukung/002_fixture_uji.sql), diaktifkan secara eksplisit lewat
// PHOTOOPS_TANGGAL_DEMO agar hasil uji deterministik dan tidak bergantung pada tanggal nyata. Aplikasi biasa (development
// lokal maupun produksi) memakai tanggal nyata Asia/Jakarta (includes/konfigurasi.php, tanggal_aplikasi()).
// Proses anak (request simulasi, --fungsi) mewarisi variabel ini karena dijalankan dengan getenv().
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const TANGGAL_UJI = '2026-11-07';
putenv('PHOTOOPS_TANGGAL_DEMO=' . TANGGAL_UJI);

// Form proyek (FIX-01C) mengirim jadwal sebagai tanggal (date picker) + jam 24 jam: mulai_tanggal/mulai_jam,
// selesai_tanggal/selesai_jam. Uji lama menulis 'mulai'/'selesai' bergaya datetime-local ('Y-m-dTH:i'); minta() mengubahnya
// ke bentuk yang dikirim browser. Isian *_tanggal/*_jam yang sudah ditulis uji tidak ditimpa; nilai yang bukan 'Y-m-dTH:i'
// dibiarkan sebagai 'mulai'/'selesai' (diabaikan server, sehingga jadwal dianggap kosong).
function form_jadwal(?array $post): ?array
{
    if ($post === null || ($post['aksi'] ?? '') !== 'simpan_proyek') {
        return $post;
    }
    foreach (['mulai', 'selesai'] as $k) {
        if (isset($post[$k]) && preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})$/', $post[$k], $m)) {
            $post += [$k . '_tanggal' => $m[1], $k . '_jam' => $m[2]];
            unset($post[$k]);
        }
    }
    return $post;
}
