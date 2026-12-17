<?php
defined('ROOT') || exit;

function daftar_status_proyek(): array
{
    return ['Draf', 'Dijadwalkan', 'Berlangsung', 'Selesai', 'Dibatalkan'];
}

function daftar_sumber(): array
{
    return ['Studio', 'Rental', 'Milik Kru'];
}

function proyek_aktif(array $proyek): bool
{
    return !in_array($proyek['status'], ['Selesai', 'Dibatalkan'], true);
}

// ---------------------------------------------------------------------------------------------
// Proyek dan anggota proyek di PostgreSQL (tabel proyek, anggota_proyek, persiapan_proyek).
//   - PIC disimpan di proyek.pic_id; anggota_proyek hanya berisi kru (PIC tidak dicatat di sana).
//   - Modul lain membaca proyek lewat semua_proyek() / cari_proyek(); kebutuhan dan alokasi ada di data/logic_alokasi.php.
//   - Waktu dibaca dengan TO_CHAR berformat 'YYYY-MM-DD HH24:MI' (dipakai tgl(), waktu_input(), substr(..., 0, 10),
//     dan perbandingan dengan sekarang()).
// ---------------------------------------------------------------------------------------------

const KOLOM_PROYEK = "id, kode, nama, klien, lokasi,
    TO_CHAR(mulai, 'YYYY-MM-DD HH24:MI') AS mulai,
    TO_CHAR(selesai, 'YYYY-MM-DD HH24:MI') AS selesai,
    TO_CHAR(deadline_persiapan, 'YYYY-MM-DD HH24:MI') AS deadline_persiapan,
    status, pic_id, catatan, dibuat_oleh";

function proyek_dari_baris(array $baris): array
{
    foreach (['id', 'pic_id', 'dibuat_oleh'] as $kolom) {
        $baris[$kolom] = (int) $baris[$kolom];
    }
    return $baris;
}

// Semua proyek, ber-key id. Dibaca sekali per request; $muat_ulang = true sesudah proyek diubah.
function semua_proyek(bool $muat_ulang = false): array
{
    static $daftar = null;
    if ($daftar === null || $muat_ulang) {
        $daftar = [];
        versi_data_unit(true);
        foreach (sql_semua('SELECT ' . KOLOM_PROYEK . ' FROM proyek ORDER BY id') as $baris) {
            $baris = proyek_dari_baris($baris);
            $daftar[$baris['id']] = $baris;
        }
    }
    return $daftar;
}

function cari_proyek($id): ?array
{
    return $id ? (semua_proyek()[(int) $id] ?? null) : null;
}

// Semua baris kru (anggota_proyek), ber-key id.
function semua_anggota(bool $muat_ulang = false): array
{
    static $daftar = null;
    if ($daftar === null || $muat_ulang) {
        $daftar = [];
        foreach (sql_semua('SELECT id, proyek_id, pengguna_id FROM anggota_proyek ORDER BY id') as $baris) {
            $baris = array_map('intval', $baris);
            $daftar[$baris['id']] = $baris;
        }
    }
    return $daftar;
}

// Penanda bahwa proyek/tim berubah di PostgreSQL pada request ini. Bootstrap memakainya untuk menjalankan
// sinkron_konfirmasi_persiapan() sesudah POST (konfirmasi persiapan yang syaratnya tidak lagi terpenuhi dicabut).
function proyek_berubah(?bool $atur = null): bool
{
    static $berubah = false;
    if ($atur !== null) {
        $berubah = $atur;
    }
    return $berubah;
}

function muat_ulang_proyek(): void
{
    semua_proyek(true);
    semua_anggota(true);
    proyek_berubah(true);
}

// Proyek yang diikuti pengguna, sebagai PIC (proyek.pic_id) atau kru (anggota_proyek).
function id_proyek_pengguna(int $pengguna_id): array
{
    $hasil = [];
    foreach (semua_proyek() as $proyek) {
        if ($proyek['pic_id'] === $pengguna_id) {
            $hasil[] = $proyek['id'];
        }
    }
    foreach (semua_anggota() as $anggota) {
        if ($anggota['pengguna_id'] === $pengguna_id) {
            $hasil[] = $anggota['proyek_id'];
        }
    }
    return array_values(array_unique($hasil));
}

function boleh_lihat_proyek(array $proyek, array $pengguna): bool
{
    return boleh('proyek.semua') || in_array((int) $proyek['id'], id_proyek_pengguna($pengguna['id']), true);
}

// Nama proyek (HTML) sebagai tautan ke Detail Proyek. Teks biasa bila proyeknya tidak ada atau tidak boleh dilihat pengguna;
// hak aksesnya tetap diperiksa lagi oleh halaman tujuan. $tab = kunci tab yang dibuka (kosong: tab bawaan Detail Proyek).
function nama_proyek_tertaut(int $proyek_id, array $pengguna, string $tab = ''): string
{
    $proyek = cari_proyek($proyek_id);
    if (!$proyek) {
        return 'proyek tidak ditemukan';
    }
    if (!boleh('proyek.lihat') || !boleh_lihat_proyek($proyek, $pengguna)) {
        return e($proyek['nama']);
    }
    return '<a class="tautan-kecil" href="' . e(url('pages/proyek-detail.php?id=' . $proyek['id'] . ($tab !== '' ? '&tab=' . $tab : ''))) . '">' . e($proyek['nama']) . '</a>';
}

function urutkan_proyek(array $daftar): array
{
    usort($daftar, function ($a, $b) {
        $aktif_a = proyek_aktif($a);
        $aktif_b = proyek_aktif($b);
        if ($aktif_a !== $aktif_b) {
            return $aktif_a ? -1 : 1;
        }
        return $aktif_a ? strcmp($a['mulai'], $b['mulai']) : strcmp($b['mulai'], $a['mulai']);
    });
    return $daftar;
}

function proyek_terlihat(array $pengguna): array
{
    $daftar = array_values(semua_proyek());
    if (!boleh('proyek.semua')) {
        $milik = id_proyek_pengguna($pengguna['id']);
        $daftar = array_values(array_filter($daftar, fn ($p) => in_array((int) $p['id'], $milik, true)));
    }
    return urutkan_proyek($daftar);
}

// 'PIC' bila pengguna = proyek.pic_id, 'Kru' bila tercatat di anggota_proyek, '' bila bukan anggota.
function peran_di_proyek(int $proyek_id, int $pengguna_id): string
{
    $proyek = cari_proyek($proyek_id);
    if ($proyek && $proyek['pic_id'] === $pengguna_id) {
        return 'PIC';
    }
    foreach (semua_anggota() as $anggota) {
        if ($anggota['proyek_id'] === $proyek_id && $anggota['pengguna_id'] === $pengguna_id) {
            return 'Kru';
        }
    }
    return '';
}

// ---------------------------------------------------------------------------------------------
// FIX-07 PIC Project Access: hak kelola kebutuhan yang KONTEKSTUAL per proyek (bukan peran login keempat).
//   'petugas' = Super Admin / Petugas Inventaris (hak global kebutuhan.kelola, aturannya tidak berubah);
//   'pic'     = User/Kru aktif yang tercatat sebagai proyek.pic_id PROYEK INI. Hanya kebutuhan proyek ini: tambah, isi dari
//               preset, serta ubah/hapus kebutuhan yang belum punya alokasi aktif maupun riwayat serah terima;
//   ''        = tidak boleh (kru biasa, PIC proyek lain, akun nonaktif, tamu).
// Dibaca dari data database request ini (akun lewat pengguna_masuk(), proyek lewat cari_proyek()), bukan dari form/frontend,
// sehingga begitu PIC diganti hak PIC lama hilang dan PIC baru mendapatkannya. Fungsi tulis kebutuhan memeriksa ulang di dalam
// transaksi setelah baris proyek dikunci (tolak_pic_db di data/logic_alokasi.php) agar tidak bisa didahului penggantian PIC.
// ---------------------------------------------------------------------------------------------
function pengelola_kebutuhan(array $proyek): string
{
    if (boleh('kebutuhan.kelola')) {
        return 'petugas';
    }
    $pengguna = pengguna_masuk();
    if ($pengguna && $pengguna['status'] === 'Aktif' && $pengguna['peran'] === 'us' && (int) $proyek['pic_id'] === (int) $pengguna['id']) {
        return 'pic';
    }
    return '';
}

// Handler POST: tolak bila bukan pengelola kebutuhan proyek ini (pesan sama dengan wajib_boleh()). Hasil: 'petugas' | 'pic'.
function wajib_kelola_kebutuhan(array $proyek): string
{
    $pengelola = pengelola_kebutuhan($proyek);
    if ($pengelola === '') {
        flash('error', 'Anda tidak memiliki izin untuk tindakan itu.');
        muat_ulang();
    }
    return $pengelola;
}

// Kebutuhan yang sudah punya alokasi aktif (selain Dibatalkan) atau riwayat serah terima tidak bisa diubah/dihapus oleh PIC;
// pemenuhannya dikelola Petugas Inventaris. Dipakai untuk tampilan dan pesan; simpan/hapus memeriksa ulang di dalam transaksi.
function kebutuhan_terkunci_pic(array $kebutuhan): bool
{
    return pemenuhan_kebutuhan($kebutuhan)['terisi'] > 0 || kebutuhan_punya_serah((int) $kebutuhan['id']);
}

function pesan_kebutuhan_terkunci_pic(string $judul): string
{
    return 'Kebutuhan ' . $judul . ' sudah memiliki alokasi barang, jadi tidak bisa diubah atau dihapus oleh PIC. Koordinasikan perubahan dengan Petugas Inventaris.';
}

// Hasil fungsi kebutuhan yang ditolak pemeriksaan PIC di dalam transaksi (data berubah setelah halaman dibuka): tampilkan
// pesan dan hentikan aksi. Tidak ada yang disimpan dan tidak ada riwayat yang dicatat.
function tolak_bila_bukan_pic(array $hasil, array $proyek, string $judul = ''): void
{
    $pesan = [
        'bukan_pic' => 'Anda tidak lagi tercatat sebagai PIC proyek ' . $proyek['kode'] . ' (atau akun Anda tidak aktif). Perubahan tidak disimpan.',
        'sudah_keluar' => 'Barang proyek ' . $proyek['kode'] . ' sudah mulai tercatat keluar, jadi kebutuhan tidak bisa diubah oleh PIC. Koordinasikan perubahan dengan Petugas Inventaris.',
        'terkunci_pic' => pesan_kebutuhan_terkunci_pic($judul !== '' ? $judul : 'ini'),
    ];
    if (isset($pesan[$hasil['status'] ?? ''])) {
        flash('error', $pesan[$hasil['status']]);
        muat_ulang();
    }
}

// Daftar tim untuk tampilan: PIC (dari proyek.pic_id, baris dengan id 0 karena tidak ada di anggota_proyek) lalu kru.
// Bentuk baris sama dengan data session lama: id, proyek_id, pengguna_id, peran, pengguna.
function anggota_proyek(int $proyek_id): array
{
    $proyek = cari_proyek($proyek_id);
    if (!$proyek) {
        return [];
    }
    $baris = [['id' => 0, 'proyek_id' => $proyek_id, 'pengguna_id' => $proyek['pic_id'], 'peran' => 'PIC']];
    foreach (semua_anggota() as $anggota) {
        if ($anggota['proyek_id'] === $proyek_id && $anggota['pengguna_id'] !== $proyek['pic_id']) {
            $baris[] = $anggota + ['peran' => 'Kru'];
        }
    }
    $hasil = [];
    foreach ($baris as $anggota) {
        $anggota['pengguna'] = cari_pengguna($anggota['pengguna_id']);
        if ($anggota['pengguna']) {
            $hasil[] = $anggota;
        }
    }
    usort($hasil, fn ($a, $b) => ($a['peran'] === 'PIC' ? 0 : 1) <=> ($b['peran'] === 'PIC' ? 0 : 1) ?: strcmp($a['pengguna']['nama'], $b['pengguna']['nama']));
    return $hasil;
}

// PIC dan kru baru harus User/Kru (peran us) yang Aktif. Dipanggil di dalam transaksi: FOR SHARE menahan baris akun
// sampai COMMIT, sehingga akun tidak bisa dinonaktifkan/diubah perannya di tengah penugasan. Hasil: nama, atau null.
function kunci_pengguna_kru(int $pengguna_id): ?string
{
    $baris = sql_satu("SELECT nama FROM pengguna WHERE id = :id AND peran = 'us' AND status = 'Aktif' FOR SHARE", ['id' => $pengguna_id]);
    return $baris['nama'] ?? null;
}

// Proyek baru: kode dari sequence seq_kode_proyek, baris persiapan_proyek (relasi 1:1), dan riwayat dalam SATU transaksi.
// Hasil: ['id' => ..., 'kode' => ...], atau null bila PIC tidak sah (tidak ada yang disimpan).
// $isi['deadline_persiapan'] = null: batas persiapan dihitung otomatis H-1 pukul 20.00 (form selalu begini).
function buat_proyek(array $isi, int $pembuat_id): ?array
{
    $isi['deadline_persiapan'] ??= deadline_otomatis($isi['mulai']);
    $hasil = sql_transaksi(function () use ($isi, $pembuat_id) {
        if (kunci_pengguna_kru($isi['pic_id']) === null) {
            return null;
        }
        $nomor = (int) sql_satu("SELECT nextval('seq_kode_proyek') AS nomor")['nomor'];
        $kode = 'PRJ-' . str_pad((string) $nomor, 3, '0', STR_PAD_LEFT);
        $id = (int) sql_satu('INSERT INTO proyek (kode, nama, klien, lokasi, mulai, selesai, deadline_persiapan, status, pic_id, catatan, dibuat_oleh)
                              VALUES (:kode, :nama, :klien, :lokasi, :mulai, :selesai, :deadline_persiapan, :status, :pic_id, :catatan, :dibuat_oleh)
                              RETURNING id', ['kode' => $kode, 'dibuat_oleh' => $pembuat_id] + $isi)['id'];
        sql_jalankan('INSERT INTO persiapan_proyek (proyek_id) VALUES (:id)', ['id' => $id]);
        catat_riwayat_proyek('Proyek', $kode . ' · ' . $isi['nama'], 'Proyek baru dibuat');
        return ['id' => $id, 'kode' => $kode];
    });
    if ($hasil) {
        muat_ulang_proyek();
    }
    return $hasil;
}

// Ubah proyek. SELECT ... FOR UPDATE mengunci baris proyek sehingga perubahan tim, PIC, kebutuhan, dan alokasi pada proyek
// yang sama berjalan bergantian. Bila PIC diganti: PIC lama menjadi kru, baris kru milik PIC baru dihapus (PIC tidak dicatat ganda).
// Bila jadwal berubah, rentang alokasi aktif ikut digeser dan dicek bentrok dalam transaksi yang sama (sinkron_jadwal_alokasi);
// bila ditolak, tidak ada yang disimpan.
// Proyek Selesai/Dibatalkan hanya bisa dibuka kembali (status -> aktif, PIC boleh diganti bila PIC lama tidak aktif lagi);
// data lain baru bisa diubah sesudah proyek aktif. Saat dibuka kembali, unit Studio-nya dicek bentrok ulang.
// Waktu mulai yang diubah harus memenuhi aturan H+1 (galat_mulai_lampau); waktu mulai tersimpan boleh dipertahankan.
// $isi['deadline_persiapan'] = null (form): batas persiapan otomatis lewat deadline_untuk_jadwal().
// Hasil: ['status' => ok | tidak_ada | pic_tidak_sah | proyek_tutup | mulai_lampau | tanggungan_terbuka | jadwal_terkunci | bentrok,
//         'lama' => data proyek sebelum diubah, 'jadwal' => ..., 'tanggungan' => tanggungan_studio_db()].
function ubah_proyek(int $id, array $isi): array
{
    $hasil = sql_transaksi(function () use ($id, $isi) {
        $lama = sql_satu('SELECT ' . KOLOM_PROYEK . ' FROM proyek WHERE id = :id FOR UPDATE', ['id' => $id]);
        if (!$lama) {
            return ['status' => 'tidak_ada', 'lama' => null];
        }
        $lama = proyek_dari_baris($lama);
        // Batas persiapan otomatis dihitung dari baris yang sudah dikunci (bukan dari nilai form).
        $isi['deadline_persiapan'] ??= deadline_untuk_jadwal($isi['mulai'], $lama);
        if (!proyek_aktif($lama)) {
            $berubah = array_filter(['nama', 'klien', 'lokasi', 'mulai', 'selesai', 'deadline_persiapan', 'catatan'], fn ($k) => (string) $lama[$k] !== (string) $isi[$k]);
            if (!proyek_aktif($isi) || $berubah) {
                return ['status' => 'proyek_tutup', 'lama' => $lama];
            }
        }
        // Aturan H+1 diperiksa ulang terhadap baris yang sudah dikunci (nilai database terbaru, bukan nilai lama dari form).
        if (galat_mulai_lampau($isi['mulai'], $lama['mulai']) !== '') {
            return ['status' => 'mulai_lampau', 'lama' => $lama];
        }
        $pic_baru = kunci_pengguna_kru($isi['pic_id']);
        if ($pic_baru === null) {
            return ['status' => 'pic_tidak_sah', 'lama' => $lama];
        }
        // FIX-06: proyek baru boleh DITUTUP (Selesai atau Dibatalkan) bila semua unit Studio yang keluar sudah selesai
        // kewajibannya (kembali fisik, atau kehilangannya diselesaikan Super Admin). Dibatalkan diperlakukan sama agar tidak
        // menjadi jalan pintas menutup proyek dengan barang yang masih di luar atau kehilangan yang belum ditangani.
        // Dibaca setelah baris proyek dikunci; pengembalian, pencatatan kehilangan, dan penyelesaiannya juga mengunci proyek
        // lebih dulu, jadi hasilnya tidak bisa berubah sampai COMMIT. Proyek yang sudah tertutup (data lama) tetap bisa
        // menyelesaikan kewajibannya lewat Serah Terima dan Insiden.
        if (proyek_aktif($lama) && !proyek_aktif($isi)) {
            $tanggungan = tanggungan_studio_db($id);
            if ($tanggungan['belum_kembali'] || $tanggungan['hilang']) {
                return ['status' => 'tanggungan_terbuka', 'lama' => $lama, 'tanggungan' => $tanggungan];
            }
        }
        $jadwal = sinkron_jadwal_alokasi($id, $lama, $isi);
        if ($jadwal['status'] !== 'ok') {
            return ['status' => $jadwal['status'], 'lama' => $lama, 'jadwal' => $jadwal];
        }
        sql_jalankan('UPDATE proyek
                      SET nama = :nama, klien = :klien, lokasi = :lokasi, mulai = :mulai, selesai = :selesai,
                          deadline_persiapan = :deadline_persiapan, status = :status, pic_id = :pic_id, catatan = :catatan
                      WHERE id = :id', $isi + ['id' => $id]);
        $label = $lama['kode'] . ' · ' . $isi['nama'];
        if ($lama['pic_id'] !== $isi['pic_id']) {
            sql_jalankan('INSERT INTO anggota_proyek (proyek_id, pengguna_id) VALUES (:proyek_id, :pengguna_id)
                          ON CONFLICT (proyek_id, pengguna_id) DO NOTHING', ['proyek_id' => $id, 'pengguna_id' => $lama['pic_id']]);
            sql_jalankan('DELETE FROM anggota_proyek WHERE proyek_id = :proyek_id AND pengguna_id = :pengguna_id',
                ['proyek_id' => $id, 'pengguna_id' => $isi['pic_id']]);
            catat_riwayat_proyek('Tim', $lama['kode'], 'PIC diganti, PIC lama menjadi kru', nama_pengguna($lama['pic_id']), $pic_baru);
        }
        $ganti = $lama['status'] !== $isi['status'];
        catat_riwayat_proyek('Proyek', $label, $ganti ? 'Status proyek diubah' : 'Detail proyek diperbarui', $ganti ? $lama['status'] : '', $ganti ? $isi['status'] : '');
        if ($lama['deadline_persiapan'] !== $isi['deadline_persiapan']) {
            // Dicatat eksplisit (lama → baru, format Y-m-d H:i): konfirmasi persiapan lama tanpa snapshot deadline
            // tetap dinilai terhadap deadline yang berlaku saat itu (lihat deadline_saat_konfirmasi()).
            catat_riwayat_proyek('Proyek', $label, 'Deadline persiapan diubah', $lama['deadline_persiapan'], $isi['deadline_persiapan']);
        }
        if ($lama['mulai'] !== $isi['mulai'] || $lama['selesai'] !== $isi['selesai']) {
            catat_riwayat_proyek('Proyek', $label, 'Jadwal acara diubah', $lama['mulai'] . ' s.d. ' . $lama['selesai'], $isi['mulai'] . ' s.d. ' . $isi['selesai']);
        }
        if ($jadwal['jumlah'] > 0) {
            catat_riwayat_proyek('Alokasi', $lama['kode'], 'Jadwal ' . $jadwal['jumlah'] . ' alokasi disesuaikan dengan jadwal proyek',
                implode(' s.d. ', $jadwal['rentang_lama']), implode(' s.d. ', $jadwal['rentang_baru']));
        }
        return ['status' => 'ok', 'lama' => $lama, 'jadwal' => $jadwal];
    });
    if ($hasil['status'] === 'ok') {
        muat_ulang_proyek();
        if ($hasil['jadwal']['jumlah'] > 0) {
            muat_ulang_alokasi();
        }
    }
    return $hasil;
}

// Tambah satu atau beberapa kru dalam SATU transaksi (semua berhasil, atau tidak ada yang tersimpan).
// Baris proyek dikunci agar tidak bertabrakan dengan penggantian PIC atau penambahan lain; setiap calon diperiksa dulu
// (User/Kru Aktif dengan FOR SHARE, bukan PIC, belum di tim) sebelum ada yang ditulis. UNIQUE (proyek_id, pengguna_id)
// + ON CONFLICT DO NOTHING tetap menjadi pengaman terakhir: bila tetap terjadi baris ganda, seluruh transaksi di-ROLLBACK.
// Riwayat dicatat per anggota dengan format yang sama seperti sebelumnya. $pengguna_ids harus unik (diperiksa pemanggil).
// Hasil: ['status' => ok | tidak_ada | proyek_tutup | calon_tidak_sah | pic | sudah_ada, 'pengguna_id' => id penyebab galat,
//         'nama' => [nama anggota yang ditambahkan]].
function tambah_kru_banyak(int $proyek_id, array $pengguna_ids): array
{
    $pengguna_ids = array_map('intval', $pengguna_ids);
    sort($pengguna_ids); // urutan kunci FOR SHARE yang tetap
    try {
        $hasil = sql_transaksi(function () use ($proyek_id, $pengguna_ids) {
            $proyek = sql_satu('SELECT kode, status, pic_id FROM proyek WHERE id = :id FOR UPDATE', ['id' => $proyek_id]);
            if (!$proyek) {
                return ['status' => 'tidak_ada'];
            }
            if (!proyek_aktif($proyek)) {
                return ['status' => 'proyek_tutup'];
            }
            $nama = [];
            foreach ($pengguna_ids as $pengguna_id) {
                $nama[$pengguna_id] = kunci_pengguna_kru($pengguna_id);
                if ($nama[$pengguna_id] === null) {
                    return ['status' => 'calon_tidak_sah', 'pengguna_id' => $pengguna_id];
                }
                if ((int) $proyek['pic_id'] === $pengguna_id) {
                    return ['status' => 'pic', 'pengguna_id' => $pengguna_id];
                }
                if (sql_satu('SELECT 1 FROM anggota_proyek WHERE proyek_id = :proyek_id AND pengguna_id = :pengguna_id',
                    ['proyek_id' => $proyek_id, 'pengguna_id' => $pengguna_id])) {
                    return ['status' => 'sudah_ada', 'pengguna_id' => $pengguna_id];
                }
            }
            foreach ($nama as $pengguna_id => $n) {
                $baru = sql_satu('INSERT INTO anggota_proyek (proyek_id, pengguna_id) VALUES (:proyek_id, :pengguna_id)
                                  ON CONFLICT (proyek_id, pengguna_id) DO NOTHING RETURNING id', ['proyek_id' => $proyek_id, 'pengguna_id' => $pengguna_id]);
                if (!$baru) {
                    throw new DomainException((string) $pengguna_id); // batalkan penambahan yang sudah ditulis
                }
                catat_riwayat_proyek('Tim', $proyek['kode'], $n . ' ditambahkan sebagai kru');
            }
            return ['status' => 'ok', 'nama' => array_values($nama)];
        });
    } catch (DomainException $e) {
        return ['status' => 'sudah_ada', 'pengguna_id' => (int) $e->getMessage()];
    }
    if ($hasil['status'] === 'ok') {
        muat_ulang_proyek();
    }
    return $hasil + ['pengguna_id' => null, 'nama' => []];
}

// Tambah satu kru (dipakai uji dan pemanggil lama). Hasil: ok | tidak_ada | proyek_tutup | calon_tidak_sah | pic | sudah_ada.
function tambah_kru(int $proyek_id, int $pengguna_id): string
{
    return tambah_kru_banyak($proyek_id, [$pengguna_id])['status'];
}

// Lepas kru (baris anggota_proyek). PIC tidak ada di tabel ini, jadi tidak bisa dilepas lewat fungsi ini.
// Kru yang masih tercatat membawa barang Milik Kru (alokasi selain Dibatalkan) di proyek ini tidak bisa dilepas; sejak
// Sprint Backend 3C alokasi ada di PostgreSQL, jadi pemeriksaan ini berlaku untuk semua browser.
// Hasil: ok | tidak_ada | proyek_tutup | bawa_barang.
function lepas_kru(int $proyek_id, int $anggota_id): string
{
    $hasil = sql_transaksi(function () use ($proyek_id, $anggota_id) {
        $proyek = sql_satu('SELECT kode, status FROM proyek WHERE id = :id FOR UPDATE', ['id' => $proyek_id]);
        if (!$proyek) {
            return 'tidak_ada';
        }
        if (!proyek_aktif($proyek)) {
            return 'proyek_tutup';
        }
        $kru = sql_satu('SELECT pengguna_id FROM anggota_proyek WHERE id = :id AND proyek_id = :proyek_id', ['id' => $anggota_id, 'proyek_id' => $proyek_id]);
        if (!$kru) {
            return 'tidak_ada';
        }
        if (sql_satu("SELECT 1 FROM alokasi_barang a JOIN kebutuhan_proyek k ON k.id = a.kebutuhan_id
                      WHERE k.proyek_id = :proyek_id AND a.sumber = 'Milik Kru' AND a.pemilik_id = :pengguna_id AND a.status <> 'Dibatalkan' LIMIT 1",
            ['proyek_id' => $proyek_id, 'pengguna_id' => $kru['pengguna_id']])) {
            return 'bawa_barang';
        }
        $hapus = sql_satu('DELETE FROM anggota_proyek WHERE id = :id AND proyek_id = :proyek_id RETURNING pengguna_id',
            ['id' => $anggota_id, 'proyek_id' => $proyek_id]);
        if (!$hapus) {
            return 'tidak_ada';
        }
        catat_riwayat_proyek('Tim', $proyek['kode'], nama_pengguna($hapus['pengguna_id']) . ' dilepas dari tim');
        return 'ok';
    });
    if ($hasil === 'ok') {
        muat_ulang_proyek();
    }
    return $hasil;
}

function kebutuhan_proyek(int $proyek_id): array
{
    $hasil = array_values(array_filter(semua_kebutuhan(), fn ($k) => $k['proyek_id'] === $proyek_id));
    usort($hasil, fn ($a, $b) => $a['kategori_id'] <=> $b['kategori_id'] ?: $a['id'] <=> $b['id']);
    return $hasil;
}

function wajib_proyek_aktif(array $proyek): void
{
    if (!proyek_aktif($proyek)) {
        flash('error', 'Proyek ' . $proyek['kode'] . ' berstatus ' . $proyek['status'] . '. Kebutuhan dan alokasinya tidak bisa diubah lagi.');
        muat_ulang();
    }
}

// Form kebutuhan: kategori, model acuan (opsional), jumlah. Nama kebutuhan tidak diisi pengguna (simpan_kebutuhan).
function validasi_kebutuhan(array $data, ?array $lama): array
{
    $galat = [];
    if (!preg_match('/^\d{1,9}$/', $data['kategori_id']) || !cari_kategori((int) $data['kategori_id'])) {
        $galat['kategori_id'] = 'Pilih kategori.';
    } elseif ($lama && (int) $data['kategori_id'] !== (int) $lama['kategori_id']) {
        $aktif = count(array_filter(alokasi_kebutuhan($lama['id']), fn ($a) => $a['status'] !== 'Dibatalkan'));
        if (kebutuhan_punya_serah($lama['id'])) {
            $galat['kategori_id'] = 'Kategori tidak bisa diubah karena barang untuk kebutuhan ini sudah tercatat keluar di serah terima. Kategori dikunci agar alokasi dan riwayat transaksinya tetap sah.';
        } elseif ($aktif > 0) {
            $galat['kategori_id'] = 'Kategori tidak bisa diubah karena masih ada ' . $aktif . ' alokasi aktif. Batalkan atau hapus alokasi terkait terlebih dahulu.';
        }
    }
    if (!preg_match('/^\d{1,3}$/', $data['jumlah']) || (int) $data['jumlah'] < 1 || (int) $data['jumlah'] > 50) {
        $galat['jumlah'] = 'Jumlah harus bilangan bulat 1 sampai 50.';
    } elseif ($lama && (int) $data['jumlah'] < pemenuhan_kebutuhan($lama)['terisi']) {
        $galat['jumlah'] = 'Tidak bisa kurang dari ' . pemenuhan_kebutuhan($lama)['terisi'] . ' unit yang sudah ada di alokasi aktif. Batalkan atau hapus alokasinya dulu.';
    }
    // Model baru harus model inventaris dari kategori yang dipilih (model_per_kategori). Model historis/di luar inventaris
    // yang sudah tersimpan tetap boleh selama model dan kategorinya tidak diganti, agar data lama tidak hilang saat diubah.
    if ($data['acuan'] !== '' && !isset($galat['kategori_id'])) {
        $historis = $lama && $data['acuan'] === $lama['acuan'] && (int) $data['kategori_id'] === (int) $lama['kategori_id'];
        if (!$historis && !in_array($data['acuan'], model_per_kategori()[(int) $data['kategori_id']] ?? [], true)) {
            $galat['acuan'] = 'Model tidak terdaftar di kategori ' . nama_kategori($data['kategori_id']) . '. Pilih model dari daftar atau Model bebas.';
        }
    }
    return $galat;
}

function kebutuhan_punya_serah(int $kebutuhan_id): bool
{
    foreach (alokasi_kebutuhan($kebutuhan_id) as $alokasi) {
        if (serah_alokasi($alokasi['id'])) {
            return true;
        }
    }
    return false;
}

function alokasi_proyek(int $proyek_id, bool $aktif_saja = false): array
{
    $hasil = [];
    foreach (semua_alokasi() as $alokasi) {
        if ($alokasi['proyek_id'] === $proyek_id && (!$aktif_saja || $alokasi['status'] !== 'Dibatalkan')) {
            $hasil[] = $alokasi;
        }
    }
    return $hasil;
}

function alokasi_kebutuhan(int $kebutuhan_id): array
{
    return array_values(array_filter(semua_alokasi(), fn ($a) => $a['kebutuhan_id'] === $kebutuhan_id));
}

function jumlah_alokasi(array $alokasi): int
{
    if ($alokasi['sumber'] === 'Studio') {
        return 1;
    }
    return max(1, (int) ($alokasi['jumlah'] ?? 1));
}

function alokasi_bisa_diperiksa(array $alokasi): bool
{
    return $alokasi['status'] === 'Dikonfirmasi' && ($alokasi['sumber'] !== 'Rental' || !empty($alokasi['diterima_pada']))
        && !alokasi_unit_hilang($alokasi);
}

// FIX-06: alokasi Studio yang BELUM keluar sementara unitnya tercatat Hilang (reservasi lama). Tidak bisa diperiksa di
// checklist persiapan maupun dikeluarkan; alokasinya tetap ada (tidak dihapus otomatis) dan bisa dibatalkan atau diganti.
// Alokasi yang hilang SETELAH keluar tidak termasuk: persiapannya sudah lewat dan kehilangannya ditangani lewat laporan.
function alokasi_unit_hilang(array $alokasi): bool
{
    return $alokasi['sumber'] === 'Studio' && !empty($alokasi['perlengkapan_id'])
        && (cari_perlengkapan((int) $alokasi['perlengkapan_id'])['kondisi'] ?? '') === 'Hilang'
        && !isset(serah_alokasi((int) $alokasi['id'])['keluar']);
}

function alokasi_diperiksa(array $alokasi, array $diperiksa): bool
{
    return alokasi_bisa_diperiksa($alokasi) && in_array((int) $alokasi['id'], $diperiksa, true);
}

function alokasi_siap(array $alokasi, array $diperiksa): bool
{
    if (!alokasi_diperiksa($alokasi, $diperiksa) || serah_alokasi($alokasi['id'])) {
        return false;
    }
    $proyek = cari_proyek((int) $alokasi['proyek_id']);
    if (!$proyek || !proyek_aktif($proyek)) {
        return false;
    }
    if ($alokasi['sumber'] !== 'Studio') {
        return empty($alokasi['dikembalikan_vendor_pada']);
    }
    $unit = cari_perlengkapan((int) $alokasi['perlengkapan_id']);
    return $unit && $unit['status_aktif'] === 'Aktif' && $unit['kondisi'] === 'Baik' && !alokasi_keluar_unit($unit['id']);
}

function pemenuhan_kebutuhan(array $kebutuhan): array
{
    $diperiksa = id_diperiksa((int) $kebutuhan['proyek_id']);
    $proyek = cari_proyek((int) $kebutuhan['proyek_id']);
    $aktif = $proyek && proyek_aktif($proyek);
    // FIX-06: 'kembali' = kembali fisik saja; 'di_luar' = kewajiban yang belum selesai (termasuk kehilangan yang masih
    // ditangani); 'hilang' = kehilangan masih ditangani; 'hilang_selesai' = kehilangan diselesaikan tanpa barang ditemukan
    // dan barangnya belum kembali.
    $hasil = ['dialokasikan' => 0, 'direncanakan' => 0, 'dikonfirmasi' => 0, 'diperiksa' => 0, 'siap' => 0, 'siap_eksternal' => 0, 'eksternal' => 0,
        'eksternal_keluar' => 0, 'keluar' => 0, 'di_luar' => 0, 'kembali' => 0, 'kembali_bermasalah' => 0, 'hilang' => 0, 'hilang_selesai' => 0];
    foreach (alokasi_kebutuhan($kebutuhan['id']) as $alokasi) {
        if ($alokasi['status'] === 'Dibatalkan') {
            continue;
        }
        $qty = jumlah_alokasi($alokasi);
        $hasil['dialokasikan'] += $qty;
        if ($alokasi['sumber'] !== 'Studio') {
            $hasil['eksternal'] += $qty;
        }
        if ($alokasi['status'] !== 'Dikonfirmasi') {
            $hasil['direncanakan'] += $qty;
            continue;
        }
        $hasil['dikonfirmasi'] += $qty;
        if (alokasi_diperiksa($alokasi, $diperiksa)) {
            $hasil['diperiksa'] += $qty;
        }
        if (alokasi_siap($alokasi, $diperiksa)) {
            $hasil['siap'] += $qty;
            if ($alokasi['sumber'] !== 'Studio') {
                $hasil['siap_eksternal'] += $qty;
            }
        }
        $serah = serah_alokasi($alokasi['id']);
        if (isset($serah['keluar'])) {
            // Sprint 3C: hitung dari jumlah transaksi (keluar, akumulasi kembali, sisa), bukan dari banyaknya baris.
            $keluar_j = $serah['jumlah_keluar'] ?? $qty;
            $kembali_j = $serah['jumlah_kembali'] ?? 0;
            $sisa_j = $serah['kewajiban'] ?? max(0, $keluar_j - $kembali_j);
            $hasil['keluar'] += $keluar_j;
            if ($alokasi['sumber'] !== 'Studio') {
                $hasil['eksternal_keluar'] += $keluar_j;
            }
            $hasil['kembali'] += $kembali_j;
            $hasil['kembali_bermasalah'] += $kembali_j - ($serah['kondisi_rincian']['Baik'] ?? 0);
            if ($sisa_j > 0) {
                $hasil['di_luar'] += $sisa_j;
            }
            if (!empty($serah['hilang'])) {
                $hasil['hilang']++;
            } elseif (!empty($serah['hilang_selesai']) && ($serah['sisa'] ?? 0) > 0) {
                $hasil['hilang_selesai']++;
            }
        }
    }
    $jumlah = (int) $kebutuhan['jumlah'];
    if ($hasil['dialokasikan'] === 0) {
        $status = 'Belum Terpenuhi';
    } elseif ($hasil['dialokasikan'] < $jumlah) {
        $status = 'Sebagian';
    } elseif ($hasil['dikonfirmasi'] < $jumlah) {
        $status = 'Menunggu Konfirmasi';
    } elseif ($hasil['keluar'] > 0 || !$aktif) {
        $status = $hasil['diperiksa'] >= $jumlah ? 'Diperiksa' : 'Belum Diperiksa';
    } elseif ($hasil['siap'] >= $jumlah) {
        $status = $hasil['siap_eksternal'] > 0 ? 'Diperiksa Petugas' : 'Siap';
    } else {
        $status = 'Belum Diperiksa';
    }
    return $hasil + [
        'terisi' => $hasil['dialokasikan'],
        'jumlah' => $jumlah,
        'sisa' => max(0, $jumlah - $hasil['dialokasikan']),
        'status' => $status,
        'pergerakan' => status_pergerakan($hasil),
        'proyek_aktif' => $aktif,
    ];
}

function rincian_pemenuhan(array $p): string
{
    $teks = 'Dialokasikan ' . $p['dialokasikan'] . '/' . $p['jumlah'] . ' · direncanakan ' . $p['direncanakan'] . ' · dikonfirmasi ' . $p['dikonfirmasi'] . ' · diperiksa ' . $p['diperiksa'];
    if (!$p['proyek_aktif']) {
        $teks .= ' · proyek ditutup, kesiapan saat ini tidak dihitung';
    } else {
        $teks .= ' · siap ' . $p['siap'];
        if ($p['siap_eksternal'] > 0) {
            $teks .= ' (' . $p['siap_eksternal'] . ' Rental/Kru berdasarkan pemeriksaan petugas)';
        }
    }
    if ($p['keluar'] > 0) {
        $teks .= ' · unit keluar ' . $p['keluar'] . ': di luar ' . $p['di_luar'] . ', kembali ' . $p['kembali'];
        if ($p['kembali_bermasalah'] > 0) {
            $teks .= ' (' . $p['kembali_bermasalah'] . ' Rusak/Maintenance)';
        }
        if ($p['hilang'] > 0) {
            $teks .= ' · hilang (ditangani) ' . $p['hilang'];
        }
        if ($p['hilang_selesai'] > 0) {
            $teks .= ' · hilang (diselesaikan) ' . $p['hilang_selesai'];
        }
        if ($p['eksternal'] > $p['eksternal_keluar']) {
            $teks .= ' · ' . ($p['eksternal'] - $p['eksternal_keluar']) . ' unit Rental/Kru belum keluar';
        }
    }
    return $teks;
}

function status_pergerakan(array $hitung): string
{
    if ($hitung['keluar'] === 0) {
        return '';
    }
    if ($hitung['di_luar'] > 0) {
        // Sprint 3E final: berdasarkan saldo transaksi saja, tidak lagi membedakan "lewat jadwal event".
        return $hitung['kembali'] > 0 ? 'Pengembalian Sebagian' : 'Belum Kembali';
    }
    // FIX-06: kewajiban selesai, tetapi ada unit yang tidak kembali (kehilangan diselesaikan) — bukan "Sudah Kembali".
    if (($hitung['hilang_selesai'] ?? 0) > 0) {
        return 'Selesai dengan Kehilangan';
    }
    return $hitung['eksternal'] > 0 ? 'Studio Sudah Kembali' : 'Sudah Kembali';
}

function nama_barang_alokasi(array $alokasi): string
{
    if ($alokasi['sumber'] === 'Studio') {
        return cari_perlengkapan((int) $alokasi['perlengkapan_id'])['nama'] ?? 'Unit dihapus';
    }
    return $alokasi['nama_barang'];
}

function keterangan_sumber(array $alokasi): string
{
    if ($alokasi['sumber'] === 'Studio') {
        return cari_perlengkapan((int) $alokasi['perlengkapan_id'])['kode_unit'] ?? '—';
    }
    if ($alokasi['sumber'] === 'Rental') {
        return $alokasi['vendor'];
    }
    return 'Milik ' . nama_pengguna($alokasi['pemilik_id']);
}

// Label antarmuka status alokasi. Nilai status di PostgreSQL tetap (Direncanakan/Dikonfirmasi/Dibatalkan).
// Rental aktif yang belum diterima secara fisik cukup satu label "Menunggu serah terima" (Direncanakan maupun
// Dikonfirmasi; tombol Konfirmasi tetap membedakan keduanya). Setelah penerimaan dicatat, label mengikuti tahap
// berikutnya: "Diterima dari vendor", lalu "Dikembalikan ke vendor". Hanya presentasi; status internal tetap.
function label_status_alokasi(array $alokasi): string
{
    if ($alokasi['sumber'] === 'Rental' && $alokasi['status'] !== 'Dibatalkan') {
        if (empty($alokasi['diterima_pada'])) {
            return 'Menunggu serah terima';
        }
        return empty($alokasi['dikembalikan_vendor_pada']) ? 'Diterima dari vendor' : 'Dikembalikan ke vendor';
    }
    return $alokasi['status'];
}

function badge_status_alokasi(array $alokasi): string
{
    $label = label_status_alokasi($alokasi);
    $warna = ['Menunggu serah terima' => 'Menunggu', 'Diterima dari vendor' => 'Diterima', 'Dikembalikan ke vendor' => 'Sudah Dikembalikan'];
    return badge($warna[$label] ?? $alokasi['status'], $label);
}

function persiapan_proyek(array $proyek): array
{
    $item = alokasi_proyek($proyek['id'], true);
    $rekam = rekam_persiapan((int) $proyek['id']);
    $tersimpan = array_map('intval', $rekam['diperiksa'] ?? []);
    $id_bisa = array_map(fn ($a) => (int) $a['id'], array_filter($item, 'alokasi_bisa_diperiksa'));
    $id_tertahan = array_map(fn ($a) => (int) $a['id'], array_filter($item, fn ($a) => $a['status'] === 'Dikonfirmasi' && !alokasi_bisa_diperiksa($a)));
    $id_tunggu_vendor = array_map(fn ($a) => (int) $a['id'], array_filter($item, fn ($a) => $a['status'] === 'Dikonfirmasi' && $a['sumber'] === 'Rental' && !alokasi_bisa_diperiksa($a)));
    $diperiksa = array_values(array_intersect($tersimpan, $id_bisa));
    $total = count($item);
    $selesai = count($diperiksa);
    $menunggu = count(array_filter($item, fn ($a) => $a['status'] !== 'Dikonfirmasi'));
    $kurang = 0;
    foreach (kebutuhan_proyek((int) $proyek['id']) as $kebutuhan) {
        $kurang += pemenuhan_kebutuhan($kebutuhan)['sisa'];
    }
    if ($total === 0 || $selesai === 0) {
        $status = 'Belum Dimulai';
    } elseif ($selesai < $total || $kurang > 0) {
        $status = 'Dalam Persiapan';
    } else {
        $status = 'Siap';
    }
    $lewat = proyek_aktif($proyek) && ($total > 0 || $kurang > 0) && $status !== 'Siap' && sekarang() > $proyek['deadline_persiapan'];
    return [
        'item' => $item,
        'diperiksa' => $diperiksa,
        'total' => $total,
        'selesai' => $selesai,
        'persen' => persen($selesai, $total),
        'status' => $status,
        'menunggu' => $menunggu,
        'menunggu_vendor' => count($id_tunggu_vendor),
        'unit_hilang' => count(array_filter($item, fn ($a) => $a['status'] !== 'Dibatalkan' && alokasi_unit_hilang($a))),
        'centang_tertahan' => array_values(array_intersect($tersimpan, $id_tertahan)),
        'kurang' => $kurang,
        'lewat' => $lewat,
        'diperbarui_pada' => $rekam['diperbarui_pada'] ?? null,
        'diperbarui_oleh' => $rekam['diperbarui_oleh'] ?? null,
    ];
}

function alokasi_sesuai_kebutuhan(array $alokasi, ?array $kebutuhan, int $proyek_id): bool
{
    if (!$kebutuhan || (int) $kebutuhan['proyek_id'] !== $proyek_id || !in_array($alokasi['sumber'], daftar_sumber(), true)) {
        return false;
    }
    if ($alokasi['sumber'] === 'Studio') {
        $unit = cari_perlengkapan((int) $alokasi['perlengkapan_id']);
        return !$unit || (int) $unit['kategori_id'] === (int) $kebutuhan['kategori_id'];
    }
    if (trim((string) $alokasi['nama_barang']) === '') {
        return false;
    }
    if ($alokasi['sumber'] === 'Rental') {
        return trim((string) $alokasi['vendor']) !== '';
    }
    return peran_di_proyek($proyek_id, (int) $alokasi['pemilik_id']) !== '';
}

function syarat_persiapan(array $proyek): array
{
    $pid = (int) $proyek['id'];
    $diperiksa = id_diperiksa($pid);
    $h = ['kebutuhan' => 0, 'unit_butuh' => 0, 'kurang' => 0, 'lebih' => 0, 'alokasi' => 0, 'memenuhi' => 0, 'sudah_keluar' => 0,
        'tidak_sesuai' => 0, 'belum_konfirmasi' => 0, 'rental_belum_terima' => 0, 'rental_dikembalikan' => 0,
        'unit_tidak_layak' => 0, 'unit_bentrok' => 0, 'belum_diperiksa' => 0,
        'unit_sumber' => ['Studio' => 0, 'Rental' => 0, 'Milik Kru' => 0]];
    $kebutuhan = [];
    $kebutuhan_masalah = [];
    foreach (kebutuhan_proyek($pid) as $k) {
        $kebutuhan[(int) $k['id']] = $k;
        $p = pemenuhan_kebutuhan($k);
        $h['kebutuhan']++;
        $h['unit_butuh'] += $p['jumlah'];
        $h['kurang'] += $p['sisa'];
        $h['lebih'] += max(0, $p['dialokasikan'] - $p['jumlah']);
        if ($p['sisa'] > 0 || $p['dialokasikan'] > $p['jumlah']) {
            $kebutuhan_masalah[(int) $k['id']] = true;
        }
    }
    $alokasi_masalah = 0;
    $id_masalah = [];
    foreach (alokasi_proyek($pid, true) as $a) {
        $h['alokasi']++;
        $k = $kebutuhan[(int) $a['kebutuhan_id']] ?? null;
        $keluar = isset(serah_alokasi($a['id'])['keluar']);
        if ($keluar) {
            $h['sudah_keluar']++;
        }
        $unit = $a['sumber'] === 'Studio' ? cari_perlengkapan((int) $a['perlengkapan_id']) : null;
        $lain = $unit && !$keluar ? alokasi_keluar_unit((int) $unit['id']) : null;
        $masalah = '';
        if (!alokasi_sesuai_kebutuhan($a, $k, $pid)) {
            $masalah = 'tidak_sesuai';
        } elseif ($a['status'] !== 'Dikonfirmasi') {
            $masalah = 'belum_konfirmasi';
        } elseif ($a['sumber'] === 'Rental' && empty($a['diterima_pada'])) {
            $masalah = 'rental_belum_terima';
        } elseif ($a['sumber'] === 'Rental' && !empty($a['dikembalikan_vendor_pada'])) {
            $masalah = 'rental_dikembalikan';
        } elseif ($a['sumber'] === 'Studio' && !$keluar && (!$unit || $unit['status_aktif'] !== 'Aktif' || $unit['kondisi'] !== 'Baik')) {
            $masalah = 'unit_tidak_layak';
        } elseif ($lain && (int) $lain['id'] !== (int) $a['id']) {
            $masalah = 'unit_bentrok';
        } elseif (!in_array((int) $a['id'], $diperiksa, true)) {
            $masalah = 'belum_diperiksa';
        }
        if ($masalah !== '') {
            $h[$masalah]++;
            $alokasi_masalah++;
            $id_masalah[$masalah][] = (int) $a['id'];
            if ($k) {
                $kebutuhan_masalah[(int) $k['id']] = true;
            }
            continue;
        }
        $h['memenuhi']++;
        $h['unit_sumber'][$a['sumber']] += jumlah_alokasi($a);
    }
    $pesan = [];
    if (!proyek_aktif($proyek)) {
        $pesan['proyek_tutup'] = 'Proyek berstatus ' . $proyek['status'] . ', jadi persiapannya tidak bisa dikonfirmasi lagi.';
    }
    if ($h['kebutuhan'] === 0) {
        $pesan['tanpa_kebutuhan'] = 'Proyek belum punya kebutuhan perlengkapan.';
    }
    $teks = [
        'kurang' => 'Masih ada %d unit perlengkapan yang belum dialokasikan.',
        'lebih' => 'Ada %d unit alokasi yang melebihi jumlah kebutuhan.',
        'tidak_sesuai' => 'Ada %d alokasi yang sumber atau kategorinya tidak sesuai dengan kebutuhan.',
        'belum_konfirmasi' => 'Masih ada %d alokasi yang belum dikonfirmasi.',
        'rental_belum_terima' => 'Ada %d barang rental yang belum tercatat diterima dari vendor.',
        'rental_dikembalikan' => 'Ada %d barang rental yang sudah dikembalikan ke vendor, jadi tidak lagi tersedia untuk proyek ini.',
        'unit_tidak_layak' => 'Ada %d unit studio yang tidak layak pakai (rusak, maintenance, hilang, nonaktif, atau dihapus).',
        'unit_bentrok' => 'Ada %d unit studio yang masih keluar di proyek lain.',
        'belum_diperiksa' => 'Masih ada %d perlengkapan yang belum diperiksa.',
    ];
    foreach ($teks as $kunci => $format) {
        if ($h[$kunci] > 0) {
            $pesan[$kunci] = sprintf($format, $h[$kunci]);
        }
    }
    return $h + [
        'kebutuhan_bermasalah' => count($kebutuhan_masalah),
        'alokasi_bermasalah' => $alokasi_masalah,
        'masalah' => array_values($pesan),
        'masalah_kunci' => $pesan,
        'id_masalah' => $id_masalah,
        'siap' => !$pesan,
    ];
}

function penilaian_persiapan(array $proyek): array
{
    $syarat = syarat_persiapan($proyek);
    $rekam = rekam_persiapan((int) $proyek['id']);
    $pada = $rekam['dikonfirmasi_pada'] ?? null;
    $aktif = proyek_aktif($proyek);
    $masalah_kunci = $syarat['masalah_kunci'];
    if (!$pada && $aktif && $syarat['sudah_keluar'] > 0) {
        $masalah_kunci['data_lama'] = $syarat['sudah_keluar'] . ' alokasi barang sudah tercatat keluar sebelum ada konfirmasi persiapan (data lama). Konfirmasi baru tidak dibuat agar urutan transaksi tetap jujur.';
    }
    $masalah = array_values($masalah_kunci);
    if ($pada) {
        $status = 'Persiapan Dikonfirmasi Selesai';
    } elseif (!$aktif) {
        $status = 'Tidak Dikonfirmasi';
    } else {
        $status = $masalah ? 'Belum Siap' : 'Siap untuk Dikonfirmasi';
    }
    $beku = $pada && $aktif && $syarat['sudah_keluar'] > 0;
    return [
        'syarat' => $syarat,
        'masalah' => $masalah,
        'masalah_kunci' => $masalah_kunci,
        'status' => $status,
        'dikonfirmasi_pada' => $pada,
        'dikonfirmasi_oleh' => $rekam['dikonfirmasi_oleh'] ?? null,
        'konfirmasi_batal' => $rekam['konfirmasi_batal'] ?? null,
        'terkunci' => $pada && $aktif,
        'beku' => $beku,
        'boleh_konfirmasi' => !$pada && $aktif && !$masalah,
        'boleh_buka' => $pada && $aktif && !$beku,
        'perlu_cabut' => $pada && $aktif && !$beku && !$syarat['siap'],
    ];
}

// Pesan form bila perubahan jadwal ditolak sinkron_jadwal_alokasi(). Rentang alokasi = tanggal batas persiapan/mulai s.d. selesai.
function pesan_jadwal_ditolak(array $jadwal): string
{
    $baru = rentang_tgl(...$jadwal['rentang_baru']);
    if ($jadwal['status'] === 'jadwal_terkunci') {
        return 'Tanggal pemakaian barang tidak bisa digeser karena ' . $jadwal['keluar'] . ' alokasi proyek ini sudah tercatat di Serah Terima. '
            . 'Jam pada tanggal yang sama tetap bisa diubah.';
    }
    $daftar = [];
    foreach ($jadwal['bentrok'] as $b) {
        $lain = cari_proyek($b['proyek_id']);
        $kode_nama = ($lain['kode'] ?? '?') . ($lain ? ' ' . $lain['nama'] : '');
        // FIX-05: ikatan eksklusif (ikatan_unit_db) menyebut apakah unit sedang dipinjam atau sudah dialokasikan proyek lain.
        $daftar[] = match ($b['jenis'] ?? '') {
            'pinjam' => $b['kode_unit'] . ' sedang dipinjam di ' . $kode_nama,
            'reservasi' => $b['kode_unit'] . ' sudah dialokasikan untuk ' . $kode_nama,
            default => $b['kode_unit'] . ' sudah dipesan ' . ($lain['kode'] ?? '?') . ' (' . rentang_tgl($b['tgl_mulai'], $b['tgl_selesai']) . ')',
        };
    }
    if ($jadwal['dibuka']) {
        return 'Proyek tidak bisa dibuka kembali karena reservasinya (pemakaian barang ' . $baru . ') bentrok: ' . implode('; ', $daftar)
            . '. Selama proyek ini ditutup, unit itu sudah dipakai atau dipesan proyek lain.';
    }
    return 'Jadwal baru (pemakaian barang ' . $baru . ') bentrok: ' . implode('; ', $daftar)
        . '. Ganti atau batalkan alokasi unit itu di tab Kebutuhan, atau pilih jadwal lain.';
}

// Batas persiapan barang otomatis: H-1 (satu hari KALENDER sebelum tanggal mulai, bukan mundur 24 jam) pukul 20.00 WIB.
// Jam 20.00 mengikuti seluruh data proyek contoh (database/002_seed_demo.sql); sebelumnya tidak ada konstanta jam di kode.
const JAM_DEADLINE_PERSIAPAN = '20:00';

function deadline_otomatis(string $mulai): string
{
    $tanggal = DateTimeImmutable::createFromFormat('!Y-m-d', substr($mulai, 0, 10), new DateTimeZone('Asia/Jakarta'));
    return $tanggal->modify('-1 day')->format('Y-m-d') . ' ' . JAM_DEADLINE_PERSIAPAN;
}

// Batas persiapan saat menyimpan proyek. $lama = baris proyek tersimpan (null untuk proyek baru).
// Deadline tersimpan dipertahankan bila TANGGAL mulai tidak berubah (termasuk proyek historis dan deadline lama yang
// bukan pukul 20.00), kecuali deadline itu jatuh setelah waktu mulai yang baru (jam mulai dimajukan): dihitung ulang agar
// tetap memenuhi CHECK deadline_persiapan <= mulai. Selain itu dihitung ulang H-1 pukul 20.00.
function deadline_untuk_jadwal(string $mulai, ?array $lama): string
{
    if ($lama && substr($lama['mulai'], 0, 10) === substr($mulai, 0, 10) && $lama['deadline_persiapan'] <= $mulai) {
        return $lama['deadline_persiapan'];
    }
    return deadline_otomatis($mulai);
}

// Jam 24 jam HH:MM, 00:00–23:59. Menolak 24:00, 13:60, 8:00 (tanpa nol), detik, dan AM/PM. \z: tanpa baris baru di akhir.
const POLA_JAM_24 = '/^([01][0-9]|2[0-3]):[0-5][0-9]\z/';

// Jadwal form proyek dikirim terpisah: tanggal dari date picker native (Y-m-d) dan jam teks 24 jam (HH:MM). Tidak memakai
// datetime-local karena tampilan jamnya (AM/PM atau 24 jam) mengikuti locale browser/perangkat. Keduanya diperiksa ketat:
// tanggal mustahil hasil manipulasi request (misalnya 2026-02-30) ditolak, tidak digeser strtotime. $label: 'mulai'/'selesai'.
// Hasil: ['Y-m-d H:i' (format kolom proyek yang sudah ada), ''] bila sah, atau [null, pesan galat].
function waktu_jadwal_form(string $tanggal, string $jam, string $label): array
{
    if ($tanggal === '' && $jam === '') {
        return [null, 'Isi tanggal dan jam ' . $label . '.'];
    }
    $t = DateTimeImmutable::createFromFormat('!Y-m-d', $tanggal);
    if ($tanggal === '') {
        return [null, 'Isi tanggal ' . $label . '.'];
    }
    if (!$t || $t->format('Y-m-d') !== $tanggal) {
        return [null, 'Tanggal ' . $label . ' tidak valid.'];
    }
    if ($jam === '') {
        return [null, 'Isi jam ' . $label . ' (format 24 jam, contoh 08:00).'];
    }
    if (!preg_match(POLA_JAM_24, $jam)) {
        return [null, 'Jam ' . $label . ' tidak valid. Gunakan format 24 jam HH:MM (00:00–23:59).'];
    }
    return [$tanggal . ' ' . $jam, ''];
}

// Tanggal mulai acara paling awal (Y-m-d): besok (H+1) dari tanggal aplikasi HARI_INI (Asia/Jakarta, lihat
// tanggal_aplikasi()). Proyek direncanakan sebelum hari pelaksanaan agar kebutuhan, alokasi, dan persiapan sempat diatur.
function tanggal_mulai_minimal(): string
{
    return date('Y-m-d', strtotime(HARI_INI . ' +1 day'));
}

// Aturan H+1 berlaku untuk waktu mulai baru atau yang diubah. $mulai_tersimpan = nilai mulai dari database (ubah proyek),
// null untuk proyek baru. Proyek historis tetap bisa disimpan selama tanggal DAN jam mulainya sama persis dengan yang
// tersimpan; bila tanggal atau jamnya diubah, waktu baru harus >= besok pukul 00.00. Hasil: pesan galat, atau '' bila sah.
// Aturan yang sama dipakai pratinjau JavaScript (assets/js/app.js, galatMulai) dan diperiksa ulang di ubah_proyek().
function galat_mulai_lampau(string $mulai, ?string $mulai_tersimpan): string
{
    $minimal = tanggal_mulai_minimal();
    if (substr($mulai, 0, 10) >= $minimal || ($mulai_tersimpan !== null && substr($mulai_tersimpan, 0, 16) === substr($mulai, 0, 16))) {
        return '';
    }
    if ($mulai_tersimpan === null) {
        return 'Mulai acara paling awal besok (' . tgl($minimal) . '). Proyek perlu direncanakan sebelum hari pelaksanaan.';
    }
    return 'Waktu mulai baru paling awal besok (' . tgl($minimal) . '). Waktu mulai yang tersimpan (' . tgl($mulai_tersimpan, 'lengkap') . ') tetap boleh dipertahankan.';
}

// Validasi sebelum menyimpan; batasnya sama dengan kolom/CHECK di tabel proyek agar galat tampil di form, bukan 503.
// $lama = proyek tersimpan (dibaca dari database, bukan dari form) saat mengubah proyek; null untuk proyek baru.
function validasi_proyek(array $data, ?array $lama = null): array
{
    $galat = [];
    foreach (['nama' => 'Nama proyek', 'klien' => 'Klien', 'lokasi' => 'Lokasi'] as $kunci => $label) {
        if ($data[$kunci] === '') {
            $galat[$kunci] = $label . ' wajib diisi.';
        } elseif (mb_strlen($data[$kunci]) > 80) {
            $galat[$kunci] = $label . ' maksimal 80 karakter.';
        }
    }
    if (mb_strlen($data['catatan']) > 300) {
        $galat['catatan'] = 'Catatan maksimal 300 karakter.';
    }
    [$mulai, $galat_mulai] = waktu_jadwal_form($data['mulai_tanggal'], $data['mulai_jam'], 'mulai');
    [$selesai, $galat_selesai] = waktu_jadwal_form($data['selesai_tanggal'], $data['selesai_jam'], 'selesai');
    // Batas persiapan tidak divalidasi di sini: nilainya dihitung server (deadline_otomatis / deadline_untuk_jadwal), bukan dari form.
    if (!$mulai) {
        $galat['mulai'] = $galat_mulai;
    } elseif (($pesan = galat_mulai_lampau($mulai, $lama['mulai'] ?? null)) !== '') {
        $galat['mulai'] = $pesan;
    }
    if (!$selesai) {
        $galat['selesai'] = $galat_selesai;
    } elseif ($mulai && $selesai < $mulai) {
        $galat['selesai'] = 'Waktu selesai harus setelah waktu mulai.';
    }
    $pic = preg_match('/^\d{1,9}$/', $data['pic_id']) ? cari_pengguna((int) $data['pic_id']) : null;
    if (!$pic || $pic['peran'] !== 'us' || $pic['status'] !== 'Aktif') {
        $galat['pic_id'] = 'Pilih PIC dari daftar User/Kru yang aktif.';
    }
    if (!in_array($data['status'], daftar_status_proyek(), true)) {
        $galat['status'] = 'Pilih status.';
    }
    return $galat;
}

function data_form_proyek(array $proyek): array
{
    return [
        'id' => $proyek['id'],
        'nama' => $proyek['nama'],
        'klien' => $proyek['klien'],
        'lokasi' => $proyek['lokasi'],
        // Jadwal tersimpan 'Y-m-d H:i' (TO_CHAR HH24) dipecah untuk date picker + jam 24 jam.
        'mulai_tanggal' => substr($proyek['mulai'], 0, 10),
        'mulai_jam' => substr($proyek['mulai'], 11, 5),
        'selesai_tanggal' => substr($proyek['selesai'], 0, 10),
        'selesai_jam' => substr($proyek['selesai'], 11, 5),
        // Hanya untuk tampilan batas persiapan (read-only) di form; tidak dikirim balik ke server.
        '_mulai_tersimpan' => $proyek['mulai'],
        '_deadline_tersimpan' => $proyek['deadline_persiapan'],
        'pic_id' => $proyek['pic_id'],
        'status' => $proyek['status'],
        'catatan' => $proyek['catatan'],
        '_judul' => 'Ubah proyek ' . $proyek['kode'],
    ];
}

function simpan_proyek_dari_form(array $pengguna): void
{
    wajib_boleh('proyek.kelola');
    $id = (int) input('id');
    $lama = $id ? cari_proyek($id) : null;
    if ($id && !$lama) {
        flash('error', 'Proyek tidak ditemukan.');
        arahkan('pages/proyek.php');
    }
    $data = [
        'nama' => input('nama'),
        'klien' => input('klien'),
        'lokasi' => input('lokasi'),
        // Jadwal: tanggal (date picker) + jam 24 jam HH:MM, digabung dan diperiksa di waktu_jadwal_form().
        'mulai_tanggal' => input('mulai_tanggal'),
        'mulai_jam' => input('mulai_jam'),
        'selesai_tanggal' => input('selesai_tanggal'),
        'selesai_jam' => input('selesai_jam'),
        // deadline_persiapan sengaja TIDAK dibaca dari request: batas persiapan dihitung server (H-1 pukul 20.00).
        'pic_id' => input('pic_id'),
        'status' => input('status'),
        'catatan' => input('catatan'),
    ];
    // Data tersimpan untuk tampilan batas persiapan bila form dibuka kembali karena galat.
    $tersimpan = ['_mulai_tersimpan' => $lama['mulai'] ?? '', '_deadline_tersimpan' => $lama['deadline_persiapan'] ?? ''];
    $galat = validasi_proyek($data, $lama);
    if ($galat) {
        simpan_form('dialog-proyek', $data + ['id' => $id ?: ''] + $tersimpan, $galat);
        muat_ulang();
    }
    $isi = [
        'nama' => $data['nama'],
        'klien' => $data['klien'],
        'lokasi' => $data['lokasi'],
        'mulai' => waktu_jadwal_form($data['mulai_tanggal'], $data['mulai_jam'], 'mulai')[0],
        'selesai' => waktu_jadwal_form($data['selesai_tanggal'], $data['selesai_jam'], 'selesai')[0],
        'deadline_persiapan' => null, // dihitung di buat_proyek() / ubah_proyek()
        'status' => $data['status'],
        'pic_id' => (int) $data['pic_id'],
        'catatan' => $data['catatan'],
    ];
    $pesan_pic = ['pic_id' => 'PIC tidak lagi aktif atau bukan User/Kru. Pilih PIC lain.'];
    if ($lama) {
        $hasil = ubah_proyek($id, $isi);
        if ($hasil['status'] === 'tidak_ada') {
            flash('error', 'Proyek tidak ditemukan.');
            arahkan('pages/proyek.php');
        }
        if ($hasil['status'] === 'pic_tidak_sah') {
            simpan_form('dialog-proyek', $data + ['id' => $id] + $tersimpan, $pesan_pic);
            muat_ulang();
        }
        if ($hasil['status'] === 'proyek_tutup') {
            simpan_form('dialog-proyek', $data + ['id' => $id] + $tersimpan, ['status' => 'Proyek ' . $hasil['lama']['kode'] . ' berstatus ' . $hasil['lama']['status']
                . '. Proyek tertutup hanya bisa dibuka kembali: ubah Status ke Draf, Dijadwalkan, atau Berlangsung tanpa mengubah data lain. Jadwal dan data lain bisa diubah setelah proyek aktif.']);
            muat_ulang();
        }
        if ($hasil['status'] === 'mulai_lampau') {
            simpan_form('dialog-proyek', $data + ['id' => $id] + $tersimpan, ['mulai' => galat_mulai_lampau($isi['mulai'], $hasil['lama']['mulai'])]);
            muat_ulang();
        }
        if ($hasil['status'] === 'tanggungan_terbuka') {
            simpan_form('dialog-proyek', $data + ['id' => $id] + $tersimpan, ['status' => pesan_tanggungan_proyek($hasil['tanggungan'], $isi['status'])]);
            muat_ulang();
        }
        if (in_array($hasil['status'], ['jadwal_terkunci', 'bentrok'], true)) {
            simpan_form('dialog-proyek', $data + ['id' => $id] + $tersimpan, [($hasil['jadwal']['dibuka'] ? 'status' : 'mulai') => pesan_jadwal_ditolak($hasil['jadwal'])]);
            muat_ulang();
        }
        $digeser = $hasil['jadwal']['jumlah'];
        flash('sukses', 'Proyek ' . $hasil['lama']['kode'] . ' diperbarui.' . ($digeser > 0 ? ' Jadwal ' . $digeser . ' alokasi barang ikut disesuaikan (' . rentang_tgl(...$hasil['jadwal']['rentang_baru']) . ').' : ''));
        muat_ulang();
    }
    $baru = buat_proyek($isi, (int) $pengguna['id']);
    if (!$baru) {
        simpan_form('dialog-proyek', $data + ['id' => ''] + $tersimpan, $pesan_pic);
        muat_ulang();
    }
    flash('sukses', 'Proyek ' . $baru['kode'] . ' dibuat. Lanjutkan dengan menambah tim dan kebutuhan.');
    arahkan('pages/proyek-detail.php?id=' . $baru['id']);
}

// Kebijakan: proyek tidak dihapus permanen lewat aplikasi; proyek yang tidak jadi dilaksanakan diberi status Dibatalkan
// sehingga riwayat, serah terima, dan kode proyek tetap utuh. Sejak Sprint 4C seluruh data turunan proyek ada di PostgreSQL,
// jadi hapus proyek tanpa transaksi bisa diaktifkan (true) bila tim memutuskan; transaksi serah terima tetap dijaga FOREIGN KEY.
// FIX-10 (migrasi 008): role database aplikasi tidak lagi memegang DELETE pada proyek; mengaktifkannya WAJIB disertai migrasi baru.
const HAPUS_PROYEK_TERSEDIA = false;

function proyek_mendatang(int $hari = 14): array
{
    $batas = date('Y-m-d', strtotime(HARI_INI . ' +' . $hari . ' days'));
    $hasil = array_filter(semua_proyek(), fn ($p) => proyek_aktif($p) && substr($p['selesai'], 0, 10) >= HARI_INI && substr($p['mulai'], 0, 10) <= $batas);
    return urutkan_proyek(array_values($hasil));
}
