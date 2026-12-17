<?php
require __DIR__ . '/../includes/bootstrap.php';
$pengguna = wajib_akses('proyek.lihat');

$proyek = cari_proyek((int) query('id'));
if (!$proyek || !boleh_lihat_proyek($proyek, $pengguna)) {
    flash('error', 'Proyek tidak ditemukan atau Anda tidak ditugaskan di proyek itu.');
    arahkan('pages/proyek.php');
}
$pid = (int) $proyek['id'];
$bisa_ubah = proyek_aktif($proyek);

if (is_post()) {
    cek_csrf();
    $aksi = input('aksi');

    if ($aksi === 'simpan_proyek') {
        simpan_proyek_dari_form($pengguna);
    }

    if ($aksi === 'hapus_proyek') {
        wajib_boleh('proyek.kelola');
        if (!HAPUS_PROYEK_TERSEDIA) {
            flash('error', 'Proyek ' . $proyek['kode'] . ' tidak dihapus: proyek dipertahankan agar riwayat, alokasi, dan serah terimanya tetap utuh. Ubah statusnya menjadi Dibatalkan.');
        }
        muat_ulang();
    }

    if ($aksi === 'tambah_anggota') {
        wajib_boleh('anggota.kelola');
        // Modal multi-select mengirim pengguna_id[]; satu nilai pengguna_id tetap diterima. Semua ID divalidasi dulu,
        // lalu ditambahkan dalam satu transaksi (tambah_kru_banyak): gagal satu = tidak ada yang tersimpan.
        $kiriman = $_POST['pengguna_id'] ?? [];
        $kiriman = is_array($kiriman) ? array_values($kiriman) : [$kiriman];
        $ids = [];
        $sah = count($kiriman) <= 100;
        foreach ($kiriman as $nilai) {
            if (!is_string($nilai) || !preg_match('/^\d{1,9}$/', $nilai) || !cari_pengguna((int) $nilai)) {
                $sah = false;
                break;
            }
            $ids[] = (int) $nilai;
        }
        $galat_awal = '';
        if (!$sah) {
            $galat_awal = 'Pilihan anggota tidak valid. Muat ulang halaman lalu pilih lagi dari daftar User/Kru yang aktif.';
        } elseif (!$ids) {
            $galat_awal = 'Pilih minimal satu anggota.';
        } elseif (count(array_unique($ids)) !== count($ids)) {
            $galat_awal = 'Anggota yang sama terkirim lebih dari sekali. Pilih ulang anggota.';
        }
        $pilihan_lama = ['pengguna_id' => array_map('strval', array_values(array_unique($ids)))];
        if ($galat_awal !== '') {
            simpan_form('dialog-anggota', $pilihan_lama, ['pengguna_id' => $galat_awal]);
            muat_ulang();
        }
        $hasil = tambah_kru_banyak($pid, $ids);
        $nama_galat = nama_pengguna($hasil['pengguna_id']);
        $galat = [
            'calon_tidak_sah' => $nama_galat . ' bukan User/Kru yang aktif. Tidak ada anggota yang ditambahkan.',
            'pic' => $nama_galat . ' adalah PIC proyek ini. Tidak ada anggota yang ditambahkan.',
            'sudah_ada' => $nama_galat . ' sudah ada di tim. Tidak ada anggota yang ditambahkan.',
        ];
        if (isset($galat[$hasil['status']])) {
            simpan_form('dialog-anggota', $pilihan_lama, ['pengguna_id' => $galat[$hasil['status']]]);
        } elseif ($hasil['status'] === 'proyek_tutup') {
            flash('error', 'Proyek ' . $proyek['kode'] . ' sudah ditutup. Tim tidak bisa diubah lagi.');
        } elseif ($hasil['status'] === 'ok') {
            $n = count($hasil['nama']);
            flash('sukses', $n === 1 ? $hasil['nama'][0] . ' ditambahkan ke tim.' : $n . ' anggota ditambahkan ke tim: ' . implode(', ', $hasil['nama']) . '.');
        }
        muat_ulang();
    }

    if ($aksi === 'lepas_anggota') {
        wajib_boleh('anggota.kelola');
        // Baris PIC di daftar tim ber-id 0 (bukan baris anggota_proyek), jadi tidak ditemukan di sini.
        $baris = semua_anggota()[(int) input('id')] ?? null;
        if (!$baris || $baris['proyek_id'] !== $pid) {
            flash('error', 'Anggota tidak ditemukan di tim proyek ini. PIC diganti lewat Ubah proyek.');
            muat_ulang();
        }
        // Alokasi Milik Kru ada di PostgreSQL; lepas_kru() memeriksanya ulang di dalam transaksi.
        foreach (alokasi_proyek($pid, true) as $a) {
            if ($a['sumber'] === 'Milik Kru' && $a['pemilik_id'] === $baris['pengguna_id']) {
                flash('error', nama_pengguna($baris['pengguna_id']) . ' masih tercatat membawa ' . $a['nama_barang'] . '. Hapus atau batalkan alokasinya dulu.');
                muat_ulang();
            }
        }
        $hasil = lepas_kru($pid, $baris['id']);
        if ($hasil === 'ok') {
            flash('sukses', nama_pengguna($baris['pengguna_id']) . ' dilepas dari tim.');
        } elseif ($hasil === 'bawa_barang') {
            flash('error', nama_pengguna($baris['pengguna_id']) . ' masih tercatat membawa barang Milik Kru di proyek ini. Hapus atau batalkan alokasinya dulu.');
        } elseif ($hasil === 'proyek_tutup') {
            flash('error', 'Proyek ' . $proyek['kode'] . ' sudah ditutup. Tim tidak bisa diubah lagi.');
        } else {
            flash('error', 'Anggota sudah tidak ada di tim proyek ini.');
        }
        muat_ulang();
    }

    if ($aksi === 'simpan_kebutuhan') {
        // FIX-07: Super Admin/Petugas Inventaris (hak global) atau PIC proyek ini (hak kontekstual, dicek ulang di dalam transaksi).
        $pic_id = wajib_kelola_kebutuhan($proyek) === 'pic' ? (int) $pengguna['id'] : null;
        wajib_proyek_aktif($proyek);
        wajib_persiapan_terbuka($proyek);
        $id = preg_match('/^\d{1,9}$/', input('id')) ? (int) input('id') : 0;
        $lama_k = null;
        if ($id) {
            $lama_k = cari_kebutuhan($id);
            if (!$lama_k || $lama_k['proyek_id'] !== $pid) {
                flash('error', 'Kebutuhan tidak ditemukan di proyek ini.');
                muat_ulang();
            }
            if ($pic_id !== null && kebutuhan_terkunci_pic($lama_k)) {
                flash('error', pesan_kebutuhan_terkunci_pic(judul_kebutuhan($lama_k)));
                muat_ulang();
            }
        }
        // Nama kebutuhan tidak dikirim form; server mengisinya dari model atau kategori (simpan_kebutuhan).
        $data = ['id' => $id ?: '', 'kategori_id' => input('kategori_id'), 'jumlah' => input('jumlah'), 'acuan' => input('acuan')];
        $galat = validasi_kebutuhan($data, $lama_k);
        if ($galat) {
            simpan_form('dialog-kebutuhan', $data, $galat);
            muat_ulang();
        }
        $isi = ['acuan' => $data['acuan'], 'kategori_id' => (int) $data['kategori_id'], 'jumlah' => (int) $data['jumlah']];
        // Disimpan di PostgreSQL; aturan alokasi aktif dicek ulang di dalam kunci proyek (bisa berubah dari browser lain).
        $hasil = simpan_kebutuhan($pid, $id, $isi, $pic_id);
        tolak_bila_bukan_pic($hasil, $proyek, $lama_k ? judul_kebutuhan($lama_k) : '');
        tolak_bila_persiapan_terkunci($hasil, $proyek);
        if ($hasil['status'] === 'kategori_tidak_ada') {
            simpan_form('dialog-kebutuhan', $data, ['kategori_id' => 'Pilih kategori.']);
        } elseif ($hasil['status'] === 'kategori_terkunci') {
            simpan_form('dialog-kebutuhan', $data, ['kategori_id' => 'Kategori tidak bisa diubah karena kebutuhan ini sudah punya alokasi aktif atau riwayat serah terima. Batalkan atau hapus alokasi terkait terlebih dahulu.']);
        } elseif ($hasil['status'] === 'kurang_dari_terisi') {
            simpan_form('dialog-kebutuhan', $data, ['jumlah' => 'Tidak bisa kurang dari ' . $hasil['terisi'] . ' unit yang sudah ada di alokasi aktif. Batalkan atau hapus alokasinya dulu.']);
        } elseif ($hasil['status'] === 'tidak_ada') {
            flash('error', 'Kebutuhan tidak ditemukan di proyek ini. Mungkin sudah dihapus pengguna lain.');
        } elseif ($hasil['status'] === 'proyek_tutup') {
            flash('error', 'Proyek ' . $proyek['kode'] . ' sudah ditutup. Kebutuhan dan alokasinya tidak bisa diubah lagi.');
        } else {
            flash('sukses', 'Kebutuhan ' . judul_kebutuhan($isi) . ($lama_k ? ' diperbarui.' : ' ditambahkan.'));
        }
        muat_ulang();
    }

    if ($aksi === 'hapus_kebutuhan') {
        $pic_id = wajib_kelola_kebutuhan($proyek) === 'pic' ? (int) $pengguna['id'] : null;
        wajib_proyek_aktif($proyek);
        wajib_persiapan_terbuka($proyek);
        $k = cari_kebutuhan(input('id'));
        if (!$k || $k['proyek_id'] !== $pid) {
            flash('error', 'Kebutuhan tidak ditemukan di proyek ini.');
            muat_ulang();
        }
        if ($pic_id !== null && kebutuhan_terkunci_pic($k)) {
            flash('error', pesan_kebutuhan_terkunci_pic(judul_kebutuhan($k)));
            muat_ulang();
        }
        if (pemenuhan_kebutuhan($k)['terisi'] > 0) {
            flash('error', 'Kebutuhan ' . judul_kebutuhan($k) . ' masih punya alokasi aktif. Batalkan atau hapus alokasinya dulu.');
            muat_ulang();
        }
        // Serah terima ada di PostgreSQL; hapus_kebutuhan() memeriksanya ulang di dalam kunci proyek.
        if (kebutuhan_punya_serah($k['id'])) {
            flash('error', 'Kebutuhan ' . judul_kebutuhan($k) . ' punya riwayat serah terima, jadi tidak bisa dihapus.');
            muat_ulang();
        }
        $hasil = hapus_kebutuhan($pid, $k['id'], $pic_id);
        tolak_bila_bukan_pic($hasil, $proyek);
        tolak_bila_persiapan_terkunci($hasil, $proyek);
        if ($pic_id !== null && in_array($hasil['status'], ['masih_alokasi', 'punya_serah'], true)) {
            flash('error', pesan_kebutuhan_terkunci_pic(judul_kebutuhan($k)));
            muat_ulang();
        }
        if ($hasil['status'] === 'ok') {
            flash('sukses', 'Kebutuhan ' . judul_kebutuhan($k) . ' dihapus.');
        } elseif ($hasil['status'] === 'masih_alokasi') {
            flash('error', 'Kebutuhan ' . judul_kebutuhan($k) . ' masih punya alokasi aktif. Batalkan atau hapus alokasinya dulu.');
        } elseif ($hasil['status'] === 'punya_serah') {
            flash('error', 'Kebutuhan ' . judul_kebutuhan($k) . ' punya riwayat serah terima, jadi tidak bisa dihapus.');
        } elseif ($hasil['status'] === 'proyek_tutup') {
            flash('error', 'Proyek ' . $proyek['kode'] . ' sudah ditutup. Kebutuhan dan alokasinya tidak bisa diubah lagi.');
        } else {
            flash('error', 'Kebutuhan ' . judul_kebutuhan($k) . ' sudah tidak ada. Mungkin sudah dihapus pengguna lain.');
        }
        muat_ulang();
    }

    if ($aksi === 'isi_preset') {
        $pic_id = wajib_kelola_kebutuhan($proyek) === 'pic' ? (int) $pengguna['id'] : null;
        wajib_proyek_aktif($proyek);
        wajib_persiapan_terbuka($proyek);
        // Item preset DISALIN menjadi kebutuhan proyek dalam satu transaksi PostgreSQL (preset dan kebutuhan tidak saling merujuk).
        // PIC hanya memakai preset (membaca); kelola master preset tetap lewat halaman Preset (preset.kelola, Super Admin/Petugas).
        $preset = preg_match('/^\d{1,9}$/', input('preset_id')) ? cari_preset(input('preset_id')) : null;
        $hasil = $preset ? isi_kebutuhan_dari_preset($pid, $preset['id'], $pic_id) : ['status' => 'preset_tidak_ada'];
        tolak_bila_bukan_pic($hasil, $proyek);
        tolak_bila_persiapan_terkunci($hasil, $proyek);
        if ($hasil['status'] === 'preset_tidak_ada') {
            simpan_form('dialog-isi-preset', [], ['preset_id' => 'Pilih preset.']);
        } elseif ($hasil['status'] === 'proyek_tutup') {
            flash('error', 'Proyek ' . $proyek['kode'] . ' sudah ditutup. Kebutuhan dan alokasinya tidak bisa diubah lagi.');
        } else {
            flash('sukses', $hasil['tambah'] . ' kebutuhan dari preset ' . $hasil['preset'] . ' ditambahkan' . ($hasil['lewat'] ? ', ' . $hasil['lewat'] . ' dilewati karena sudah ada.' : '.'));
        }
        muat_ulang();
    }

    if ($aksi === 'tambah_alokasi') {
        wajib_boleh('alokasi.kelola');
        wajib_proyek_aktif($proyek);
        wajib_persiapan_terbuka($proyek);
        $k = cari_kebutuhan(input('kebutuhan_id'));
        if (!$k || $k['proyek_id'] !== $pid) {
            flash('error', 'Kebutuhan tidak ditemukan di proyek ini.');
            muat_ulang();
        }
        $modal = 'dialog-alokasi-' . $k['id'];
        $data = [
            'sumber' => input('sumber'),
            'perlengkapan_id' => input('perlengkapan_id'),
            'nama_barang' => input('nama_barang'),
            'vendor' => input('vendor'),
            'pemilik_id' => input('pemilik_id'),
            'jumlah' => input('jumlah', '1'),
            'status' => input('status', 'Dikonfirmasi'),
            'catatan' => input('catatan'),
        ];
        $galat = [];
        $sisa = pemenuhan_kebutuhan($k)['sisa'];
        if ($sisa < 1) {
            flash('error', 'Kebutuhan ' . judul_kebutuhan($k) . ' sudah teralokasi penuh. Batalkan alokasi lain dulu jika ingin mengganti barang.');
            muat_ulang();
        }
        if (!in_array($data['status'], ['Dikonfirmasi', 'Direncanakan'], true)) {
            $galat['status'] = 'Status alokasi baru hanya Dikonfirmasi atau Direncanakan.';
        }
        if ($data['sumber'] === 'Studio') {
            $data['jumlah'] = '1';
        } elseif (!preg_match('/^\d{1,3}$/', $data['jumlah']) || (int) $data['jumlah'] < 1) {
            $galat['jumlah'] = 'Jumlah harus bilangan bulat minimal 1.';
        } elseif ((int) $data['jumlah'] > $sisa) {
            $galat['jumlah'] = 'Melebihi sisa kebutuhan. Hanya ' . $sisa . ' unit lagi yang bisa dialokasikan.';
        }
        if (!in_array($data['sumber'], daftar_sumber(), true)) {
            $galat['sumber'] = 'Pilih sumber barang.';
        } elseif ($data['sumber'] === 'Studio') {
            $unit = preg_match('/^\d{1,9}$/', $data['perlengkapan_id']) ? cari_perlengkapan((int) $data['perlengkapan_id']) : null;
            if (!$unit) {
                $galat['perlengkapan_id'] = 'Pilih unit.';
            } elseif ((int) $unit['kategori_id'] !== (int) $k['kategori_id']) {
                $galat['perlengkapan_id'] = $unit['kode_unit'] . ' berkategori ' . nama_kategori($unit['kategori_id']) . ', sedangkan kebutuhan ini berkategori ' . nama_kategori($k['kategori_id']) . '. Pilih unit dengan kategori yang sama.';
            } else {
                $cek = cek_unit_untuk_proyek($unit, $proyek);
                if ($cek['blokir'] !== '') {
                    $galat['perlengkapan_id'] = $unit['kode_unit'] . ': ' . $cek['blokir'] . '.';
                }
            }
        } else {
            if ($data['nama_barang'] === '') {
                $galat['nama_barang'] = 'Nama barang wajib diisi.';
            } elseif (mb_strlen($data['nama_barang']) > 60) {
                $galat['nama_barang'] = 'Nama barang maksimal 60 karakter.';
            }
            if ($data['sumber'] === 'Rental' && $data['vendor'] === '') {
                $galat['vendor'] = 'Nama vendor wajib diisi.';
            } elseif ($data['sumber'] === 'Rental' && mb_strlen($data['vendor']) > 60) {
                $galat['vendor'] = 'Nama vendor maksimal 60 karakter.';
            }
            if ($data['sumber'] === 'Milik Kru' && (!preg_match('/^\d{1,9}$/', $data['pemilik_id']) || peran_di_proyek($pid, (int) $data['pemilik_id']) === '')) {
                $galat['pemilik_id'] = 'Pilih pemilik dari anggota tim proyek.';
            }
        }
        if (mb_strlen($data['catatan']) > 120) {
            $galat['catatan'] = 'Catatan maksimal 120 karakter.';
        }
        if ($galat) {
            simpan_form($modal, $data, $galat);
            muat_ulang();
        }
        // Disimpan di PostgreSQL. Sisa kebutuhan, kelayakan unit, reservasi eksklusif (FIX-05), bentrok jadwal, dan keanggotaan pemilik dicek ulang
        // di dalam transaksi setelah proyek, kebutuhan, dan unit dikunci (aman bila dua browser mengirim bersamaan).
        $hasil = tambah_alokasi($pid, $k['id'], [
            'sumber' => $data['sumber'],
            'perlengkapan_id' => $data['sumber'] === 'Studio' ? (int) $data['perlengkapan_id'] : null,
            'nama_barang' => $data['nama_barang'],
            'vendor' => $data['vendor'],
            'pemilik_id' => $data['sumber'] === 'Milik Kru' ? (int) $data['pemilik_id'] : null,
            'jumlah' => (int) $data['jumlah'],
            'status' => $data['status'],
            'catatan' => $data['catatan'],
        ]);
        tolak_bila_persiapan_terkunci($hasil, $proyek);
        $kode_unit = $hasil['kode_unit'] ?? '';
        $galat_db = [
            'melebihi' => ['jumlah', ($hasil['sisa'] ?? 0) > 0 ? 'Melebihi sisa kebutuhan. Hanya ' . ($hasil['sisa'] ?? 0) . ' unit lagi yang bisa dialokasikan.' : 'Kebutuhan ini sudah teralokasi penuh.'],
            'unit_tidak_ada' => ['perlengkapan_id', 'Pilih unit.'],
            'unit_tidak_layak' => ['perlengkapan_id', $kode_unit . ': ' . ($hasil['alasan'] ?? '') . '.'],
            'kategori_beda' => ['perlengkapan_id', $kode_unit . ' berkategori lain dari kebutuhan ini. Pilih unit dengan kategori yang sama.'],
            'sudah_di_proyek' => ['perlengkapan_id', $kode_unit . ': Sudah dipakai di proyek ini.'],
            'dipinjam' => ['perlengkapan_id', $kode_unit . ': Sedang dipinjam di ' . ($hasil['nama'] ?? 'proyek lain') . '. Pilih unit lain, atau penuhi dengan Rental/Milik Kru.'],
            'dialokasikan' => ['perlengkapan_id', $kode_unit . ': Sudah dialokasikan untuk ' . ($hasil['nama'] ?? 'proyek lain') . '. Pilih unit lain, atau penuhi dengan Rental/Milik Kru.'],
            'bentrok' => ['perlengkapan_id', $kode_unit . ': Bentrok dengan ' . (cari_proyek($hasil['proyek_id'] ?? 0)['kode'] ?? '?') . ' (' . rentang_tgl($hasil['tgl_mulai'] ?? HARI_INI, $hasil['tgl_selesai'] ?? HARI_INI) . ').'],
            'pemilik_bukan_anggota' => ['pemilik_id', 'Pilih pemilik dari anggota tim proyek.'],
        ];
        if (isset($galat_db[$hasil['status']])) {
            simpan_form($modal, $data, [$galat_db[$hasil['status']][0] => $galat_db[$hasil['status']][1]]);
        } elseif ($hasil['status'] === 'kebutuhan_tidak_ada') {
            flash('error', 'Kebutuhan tidak ditemukan di proyek ini. Mungkin sudah dihapus pengguna lain.');
        } elseif ($hasil['status'] === 'proyek_tutup') {
            flash('error', 'Proyek ' . $proyek['kode'] . ' sudah ditutup. Kebutuhan dan alokasinya tidak bisa diubah lagi.');
        } else {
            flash('sukses', $hasil['nama'] . ' dialokasikan untuk ' . judul_kebutuhan($k) . '.');
        }
        muat_ulang();
    }

    if (in_array($aksi, ['konfirmasi_alokasi', 'batalkan_alokasi', 'hapus_alokasi'], true)) {
        wajib_boleh('alokasi.kelola');
        wajib_proyek_aktif($proyek);
        wajib_persiapan_terbuka($proyek);
        $a = cari_alokasi(input('id'));
        if (!$a || $a['proyek_id'] !== $pid) {
            flash('error', 'Alokasi tidak ditemukan di proyek ini.');
            muat_ulang();
        }
        // Serah terima ada di PostgreSQL. Pemeriksaan di sini hanya untuk pesan yang jelas; serah terima,
        // status alokasi, kondisi unit, dan catatan vendor dicek ulang oleh ubah_status_alokasi() di dalam transaksi.
        $serah = serah_alokasi($a['id']);
        $nama = nama_barang_alokasi($a);
        $hasil = $serah ? ['status' => 'serah_sesi'] : ubah_status_alokasi($pid, $a['id'], ['konfirmasi_alokasi' => 'konfirmasi', 'batalkan_alokasi' => 'batalkan', 'hapus_alokasi' => 'hapus'][$aksi]);
        tolak_bila_persiapan_terkunci($hasil, $proyek);
        $lama = $hasil['lama'] ?? $a;
        $unit = $hasil['unit'] ?? null;
        if ($hasil['status'] === 'serah_sesi') {
            flash('error', $nama . ' sudah tercatat di serah terima' . (isset($serah['kembali']) ? ' (keluar dan sudah dikembalikan)' : ' dan masih di luar') . '. Alokasinya dikunci agar riwayat transaksi tetap sah.');
        } elseif ($hasil['status'] === 'punya_serah') {
            flash('error', $nama . ' sudah tercatat di serah terima. Alokasinya dikunci agar riwayat transaksi tetap sah.');
        } elseif ($hasil['status'] === 'bukan_rencana') {
            flash('error', 'Hanya alokasi berstatus Direncanakan yang bisa dikonfirmasi. ' . $nama . ' berstatus ' . $lama['status'] . '.');
        } elseif ($hasil['status'] === 'unit_tidak_layak') {
            flash('error', ($unit ? $unit['kode_unit'] . ' sedang ' . ($unit['status_aktif'] !== 'Aktif' ? 'nonaktif' : 'berkondisi ' . $unit['kondisi']) : 'Unit sudah dihapus') . ', jadi alokasinya belum bisa dikonfirmasi.');
        } elseif ($hasil['status'] === 'sudah_batal') {
            flash('error', 'Alokasi ' . $nama . ' sudah dibatalkan sebelumnya.');
        } elseif ($hasil['status'] === 'rental_diterima') {
            flash('error', $nama . ' sudah tercatat diterima dari vendor. Alokasinya dikunci; selesaikan lewat Perlengkapan › Barang eksternal.');
        } elseif ($hasil['status'] === 'proyek_tutup') {
            flash('error', 'Proyek ' . $proyek['kode'] . ' sudah ditutup. Kebutuhan dan alokasinya tidak bisa diubah lagi.');
        } elseif ($hasil['status'] === 'tidak_ada') {
            flash('error', 'Alokasi tidak ditemukan di proyek ini. Mungkin sudah dihapus pengguna lain.');
        } elseif ($aksi === 'konfirmasi_alokasi') {
            flash('sukses', $nama . ' dikonfirmasi. Centang di Persiapan setelah barang diperiksa.');
        } elseif ($aksi === 'batalkan_alokasi') {
            flash('sukses', 'Alokasi ' . $nama . ' dibatalkan.');
        } else {
            flash('sukses', 'Alokasi ' . $nama . ' dihapus.');
        }
        muat_ulang();
    }

    if ($aksi === 'simpan_persiapan') {
        wajib_boleh('persiapan.kelola');
        wajib_proyek_aktif($proyek);
        wajib_persiapan_terbuka($proyek);
        $mentah = $_POST['diperiksa'] ?? [];
        if (!is_array($mentah) || array_filter($mentah, fn ($v) => !is_string($v))) {
            flash('error', 'Data checklist tidak valid. Muat ulang halaman lalu centang kembali.');
            muat_ulang();
        }
        $kiriman = array_values(array_unique(array_map(fn ($v) => preg_match('/^\d{1,9}$/', $v) ? (int) $v : 0, input_daftar('diperiksa'))));
        // Disimpan di PostgreSQL (alokasi_barang.diperiksa) dalam satu transaksi berkunci; ditolak bila persiapan sudah
        // dikonfirmasi (misalnya dari browser lain setelah halaman ini dibuka).
        $simpan = simpan_checklist_persiapan($pid, $kiriman, (int) $pengguna['id']);
        if ($simpan['status'] === 'terkunci') {
            flash('error', pesan_persiapan_terkunci($proyek, $simpan['rekam']));
            muat_ulang();
        }
        if ($simpan['status'] !== 'ok') {
            flash('error', 'Proyek ' . $proyek['kode'] . ' sudah ditutup. Checklist tidak bisa diubah lagi.');
            muat_ulang();
        }
        $diabaikan = $simpan['diabaikan'];
        $hasil = persiapan_proyek($proyek);
        $abaikan_teks = $diabaikan ? ' ' . $diabaikan . ' centang diabaikan karena alokasinya tidak ada di proyek ini atau belum bisa diperiksa.' : '';
        $nilai_p = penilaian_persiapan($proyek);
        if ($nilai_p['boleh_konfirmasi']) {
            flash('sukses', 'Persiapan disimpan: semua ' . $hasil['total'] . ' barang diperiksa dan seluruh syarat terpenuhi. Persiapan belum dikonfirmasi; lanjutkan dengan Konfirmasi Persiapan Selesai.' . $abaikan_teks);
        } elseif ($hasil['status'] === 'Siap') {
            flash('sukses', 'Persiapan disimpan: checklist lengkap, tetapi belum bisa dikonfirmasi. ' . implode(' ', $nilai_p['masalah']) . $abaikan_teks);
        } else {
            $catatan = [];
            if ($hasil['menunggu'] > 0) {
                $catatan[] = $hasil['menunggu'] . ' alokasi masih Direncanakan dan belum bisa diperiksa';
            }
            if ($hasil['menunggu_vendor'] > 0) {
                $catatan[] = $hasil['menunggu_vendor'] . ' rental menunggu serah terima dari vendor';
            }
            if ($hasil['kurang'] > 0) {
                $catatan[] = $hasil['kurang'] . ' unit kebutuhan belum dialokasikan';
            }
            flash('sukses', 'Persiapan disimpan: ' . $hasil['selesai'] . ' dari ' . $hasil['total'] . ' barang diperiksa' . ($catatan ? '. Belum siap: ' . implode(', ', $catatan) . '.' : '.') . $abaikan_teks);
        }
        muat_ulang();
    }

    if ($aksi === 'konfirmasi_persiapan' || $aksi === 'buka_ulang_persiapan') {
        wajib_boleh('persiapan.kelola');
        if (!proyek_aktif($proyek)) {
            flash('error', 'Proyek ' . $proyek['kode'] . ' berstatus ' . $proyek['status'] . '. Konfirmasi persiapan tidak bisa dibuat atau dibuka ulang.');
            muat_ulang();
        }
        if (input('proyek_id') !== (string) $pid) {
            flash('error', 'Formulir tidak cocok dengan proyek ini. Muat ulang halaman lalu coba lagi.');
            muat_ulang();
        }
        $nilai_p = penilaian_persiapan($proyek);
        if ($aksi === 'konfirmasi_persiapan') {
            if ($nilai_p['dikonfirmasi_pada']) {
                flash('error', 'Persiapan ' . $proyek['kode'] . ' sudah dikonfirmasi selesai oleh ' . nama_pengguna($nilai_p['dikonfirmasi_oleh']) . ' pada ' . tgl($nilai_p['dikonfirmasi_pada'], 'lengkap') . '. Konfirmasi tidak dicatat dua kali.');
                muat_ulang();
            }
            if (!$nilai_p['boleh_konfirmasi']) {
                flash('error', 'Persiapan belum bisa dikonfirmasi. ' . implode(' ', $nilai_p['masalah']));
                muat_ulang();
            }
            if (input('konfirmasi') !== '1') {
                simpan_form('dialog-konfirmasi-persiapan', [], ['konfirmasi' => 'Centang pernyataan bahwa seluruh perlengkapan sudah diperiksa dan siap.']);
                muat_ulang();
            }
            // Syarat dinilai ulang di dalam transaksi setelah proyek, persiapan, alokasi, dan unit dikunci.
            $hasil = konfirmasi_persiapan($pid, (int) $pengguna['id']);
            if ($hasil['status'] === 'sudah') {
                flash('error', 'Persiapan ' . $proyek['kode'] . ' sudah dikonfirmasi selesai oleh ' . nama_pengguna($hasil['rekam']['dikonfirmasi_oleh']) . ' pada ' . tgl($hasil['rekam']['dikonfirmasi_pada'], 'lengkap') . '. Konfirmasi tidak dicatat dua kali.');
                muat_ulang();
            }
            if ($hasil['status'] === 'belum_siap') {
                flash('error', 'Persiapan belum bisa dikonfirmasi. ' . implode(' ', $hasil['masalah']));
                muat_ulang();
            }
            if ($hasil['status'] !== 'ok') {
                flash('error', 'Proyek ' . $proyek['kode'] . ' sudah ditutup. Konfirmasi persiapan tidak bisa dibuat.');
                muat_ulang();
            }
            flash('sukses', 'Persiapan ' . $proyek['kode'] . ' dikonfirmasi selesai. Barang belum tercatat keluar; catat penyerahan barang di Serah Terima saat barang dibawa.');
            muat_ulang();
        }
        if (!$nilai_p['dikonfirmasi_pada']) {
            flash('error', 'Persiapan ' . $proyek['kode'] . ' belum dikonfirmasi, jadi tidak ada yang perlu dibuka ulang.');
            muat_ulang();
        }
        if ($nilai_p['beku']) {
            flash('error', $nilai_p['syarat']['sudah_keluar'] . ' alokasi barang proyek ini sudah tercatat keluar di serah terima. Konfirmasi persiapan tidak bisa dibuka ulang agar riwayat transaksi tetap konsisten.');
            muat_ulang();
        }
        $alasan = input('alasan');
        if (mb_strlen($alasan) < 5 || mb_strlen($alasan) > 120) {
            simpan_form('dialog-buka-persiapan', ['alasan' => $alasan], ['alasan' => 'Tulis alasan 5 sampai 120 karakter.']);
            muat_ulang();
        }
        $hasil = cabut_konfirmasi_persiapan($pid, $alasan, (int) $pengguna['id']);
        if ($hasil['status'] === 'beku') {
            flash('error', $hasil['sudah_keluar'] . ' alokasi barang proyek ini sudah tercatat keluar di serah terima. Konfirmasi persiapan tidak bisa dibuka ulang agar riwayat transaksi tetap konsisten.');
            muat_ulang();
        }
        if ($hasil['status'] !== 'ok') {
            flash('error', 'Persiapan ' . $proyek['kode'] . ' belum dikonfirmasi (atau sudah dibuka ulang dari browser lain), jadi tidak ada yang perlu dibuka ulang.');
            muat_ulang();
        }
        flash('sukses', 'Persiapan ' . $proyek['kode'] . ' dibuka ulang. Progres checklist tetap tersimpan; konfirmasi ulang diperlukan setelah perubahan selesai.');
        muat_ulang();
    }

    if ($aksi === 'konfirmasi_recheck') {
        // FIX-08: recheck lapangan hanya diisi dan dikonfirmasi PIC proyek (akun User/Kru Aktif = proyek.pic_id). Super Admin dan
        // Petugas hanya melihat hasilnya. Pemeriksa dan waktu diambil dari sesi dan jam server, bukan dari formulir.
        if (!pic_recheck($proyek)) {
            flash('error', 'Anda tidak memiliki izin untuk tindakan itu. Recheck lapangan hanya dikonfirmasi oleh PIC proyek.');
            muat_ulang();
        }
        if (input('proyek_id') !== (string) $pid) {
            flash('error', 'Formulir tidak cocok dengan proyek ini. Muat ulang halaman lalu coba lagi.');
            muat_ulang();
        }
        $daftar_r = barang_recheck($pid);
        $status_r = status_recheck($proyek, $daftar_r);
        if ($status_r['kode'] === 'selesai') {
            flash('error', 'Recheck lapangan ' . $proyek['kode'] . ' sudah dikonfirmasi. ' . $status_r['ket'] . '. Hasil recheck tidak dicatat dua kali.');
            muat_ulang();
        }
        if ($status_r['kode'] !== 'belum') {
            flash('error', 'Recheck lapangan belum dapat dilakukan. ' . $status_r['ket']);
            muat_ulang();
        }
        $v_r = validasi_recheck($daftar_r, $_POST['diperiksa'] ?? null, $_POST['hasil'] ?? [], $_POST['ditemukan'] ?? [], $_POST['catatan_item'] ?? []);
        if ($v_r['berubah']) {
            flash('error', 'Daftar barang atau jumlahnya berubah sejak formulir dibuka (ada barang keluar, kembali, atau dicatat hilang). Recheck tidak disimpan; periksa kembali daftar terbaru di bawah.');
            muat_ulang();
        }
        $catatan_r = input('catatan');
        $galat_r = $v_r['galat'];
        if (mb_strlen($catatan_r) > 300) {
            $galat_r['catatan'] = 'Catatan umum maksimal 300 karakter.';
        }
        if ($galat_r) {
            $lama_r = ['catatan' => $catatan_r];
            foreach (['hasil', 'ditemukan', 'catatan_item'] as $kolom_r) {
                foreach (is_array($_POST[$kolom_r] ?? null) ? $_POST[$kolom_r] : [] as $aid_r => $nilai_r) {
                    if (is_string($nilai_r) && preg_match('/^\d{1,9}$/', (string) $aid_r)) {
                        $lama_r[$kolom_r . '_' . $aid_r] = $nilai_r;
                    }
                }
            }
            simpan_form('form-recheck', $lama_r, $galat_r);
            flash('error', 'Recheck belum disimpan. ' . ($galat_r['recheck'] ?? 'Lengkapi isian yang ditandai.'));
            muat_ulang();
        }
        try {
            $hasil_r = konfirmasi_recheck($pid, (int) $pengguna['id'], $v_r['item'], $catatan_r);
        } catch (Throwable $e) {
            if (!galat_db($e)) {
                throw $e;
            }
            // Pengaman terakhir UNIQUE (proyek_id) bila dua konfirmasi lolos bersamaan, atau database bermasalah.
            error_log('PhotoOps: konfirmasi recheck gagal: ' . $e->getMessage());
            flash('error', 'Recheck belum disimpan: data berubah bersamaan atau database sedang bermasalah. Tidak ada data yang berubah; muat ulang lalu periksa kembali.');
            muat_ulang();
        }
        $pesan_r = [
            'tidak_ada' => 'Proyek tidak ditemukan.',
            'bukan_pic' => 'Anda tidak lagi tercatat sebagai PIC proyek ' . $proyek['kode'] . ' (atau akun Anda tidak aktif). Recheck tidak disimpan.',
            'sudah' => 'Recheck lapangan ' . $proyek['kode'] . ' sudah dikonfirmasi oleh ' . nama_pengguna($hasil_r['oleh'] ?? null) . ' pada ' . waktu_recheck($hasil_r['waktu'] ?? '') . '. Hasil recheck tidak dicatat dua kali.',
            'ditutup' => 'Proyek ' . $proyek['kode'] . ' sudah ditutup, jadi recheck lapangan tidak bisa dikonfirmasi lagi.',
            'kosong' => 'Tidak ada lagi barang proyek yang perlu diperiksa (sudah kembali atau sudah diselesaikan). Recheck tidak disimpan.',
            'berubah' => 'Daftar barang atau jumlahnya berubah sejak formulir dibuka. Recheck tidak disimpan; periksa kembali daftar terbaru di bawah.',
            'tidak_sah' => 'Isian recheck tidak sesuai data barang terbaru. Recheck tidak disimpan; periksa kembali.',
        ];
        if ($hasil_r['status'] !== 'ok') {
            flash('error', $pesan_r[$hasil_r['status']] ?? 'Recheck tidak disimpan.');
            muat_ulang();
        }
        $kurang_r = $hasil_r['diperiksa'] - $hasil_r['ditemukan'];
        $luar_r = recheck_proyek($pid)['tidak_tercakup'] ?? 0;
        flash($kurang_r ? 'info' : 'sukses','Recheck lapangan ' . $proyek['kode'] . ' dikonfirmasi: ditemukan ' . $hasil_r['ditemukan'] . ' dari ' . $hasil_r['diperiksa'] . ' unit'
            . ($kurang_r ? ', tidak ditemukan ' . $kurang_r . ' unit' : '') . '. Hasil tersimpan sebagai catatan pemeriksaan, bukan pengembalian: barang tetap tercatat di proyek sampai diterima di Serah Terima.'
            . ($kurang_r ? ' Petugas Inventaris akan menindaklanjuti barang yang tidak ditemukan.' : '')
            . ($luar_r ? ' Cakupan sebagian: ' . $luar_r . ' unit sudah kembali/diselesaikan sebelum recheck dan tidak ikut diperiksa.' : ''));
        muat_ulang();
    }

    muat_ulang();
}

$tab_daftar = [
    'ringkasan' => 'Ringkasan &amp; Tim',
    'kebutuhan' => 'Kebutuhan &amp; Alokasi',
    'persiapan' => 'Persiapan',
    'recheck' => 'Recheck Lapangan',
    'serah' => 'Serah Terima',
];
$tab = query('tab', 'ringkasan');
if (!isset($tab_daftar[$tab])) {
    $tab = 'ringkasan';
}

$anggota = anggota_proyek($pid);
$kebutuhan = kebutuhan_proyek($pid);
$persiapan = persiapan_proyek($proyek);
$nilai_persiapan = penilaian_persiapan($proyek);
$ubah_kebutuhan = $bisa_ubah && !$nilai_persiapan['terkunci'];
// FIX-07: pengelola kebutuhan proyek ini ('petugas' | 'pic' | ''). PIC hanya mengelola kebutuhan sebelum ada barang proyek yang
// tercatat keluar; alokasi, persiapan, serah terima, dan kehilangan tetap memakai hak global masing-masing.
$pengelola_k = pengelola_kebutuhan($proyek);
$pic_proyek = $pengelola_k === 'pic';
$kelola_k = $pengelola_k !== '' && $ubah_kebutuhan && !($pic_proyek && $nilai_persiapan['syarat']['sudah_keluar'] > 0);
$pemenuhan_total = ['terisi' => 0, 'jumlah' => 0, 'dikonfirmasi' => 0, 'diperiksa' => 0];
foreach ($kebutuhan as $k) {
    $p = pemenuhan_kebutuhan($k);
    $pemenuhan_total['terisi'] += min($p['terisi'], $p['jumlah']);
    $pemenuhan_total['jumlah'] += $p['jumlah'];
    $pemenuhan_total['dikonfirmasi'] += min($p['dikonfirmasi'], $p['jumlah']);
    $pemenuhan_total['diperiksa'] += min($p['diperiksa'], $p['jumlah']);
}
$di_proyek_p = ringkasan_barang_proyek($pid);
$id_diperiksa = id_diperiksa($pid);
$dasar = 'pages/proyek-detail.php?id=' . $pid;

$halaman = ['menu' => 'proyek', 'bagian' => $pengguna['peran'] === 'us' ? 'Proyek Saya' : 'Proyek & Acara', 'judul' => $proyek['kode']];
require ROOT . '/includes/layout_head.php';
?>
<div class="kepala-detail">
    <a href="<?= e(url('pages/proyek.php')) ?>" class="tautan-kembali"><?= ikon('chevron-left', 16) ?><span>Semua proyek</span></a>
    <div class="kepala-halaman">
        <div>
            <p class="label-kecil"><?= e($proyek['kode']) ?></p>
            <h1><?= e($proyek['nama']) ?></h1>
            <div class="meta">
                <span><?= ikon('user', 16) ?><?= e($proyek['klien']) ?></span>
                <span><?= ikon('map-pin', 16) ?><?= e($proyek['lokasi']) ?></span>
                <span><?= ikon('calendar-days', 16) ?><?= e(rentang_tgl($proyek['mulai'], $proyek['selesai'])) ?></span>
                <?= badge($proyek['status']) ?>
                <?= $pic_proyek ? '<span class="badge badge-tinta" data-penanda-pic>PIC Proyek</span>' : '' ?>
            </div>
        </div>
        <?php if (boleh('proyek.kelola')): ?>
            <div class="kepala-aksi">
                <?= tombol_modal('dialog-proyek', 'Ubah proyek', data_form_proyek($proyek), 'pencil', 'btn btn-sekunder') ?>
                <?= tombol_konfirmasi(['label' => 'Hapus', 'ikon' => 'trash-2', 'aksi' => 'hapus_proyek', 'id' => $pid, 'judul' => 'Hapus proyek ' . $proyek['kode'] . '?', 'pesan' => 'Proyek tidak dihapus permanen agar riwayat, alokasi, dan serah terimanya tetap utuh. Proyek yang tidak jadi dilaksanakan sebaiknya diubah statusnya menjadi Dibatalkan.', 'tombol' => 'Hapus proyek', 'kelas' => 'btn btn-sekunder']) ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php if (!$bisa_ubah): ?>
    <div class="pemberitahuan pemberitahuan-info" role="status"><?= ikon('info') ?><span>Proyek berstatus <?= e($proyek['status']) ?>. Data proyek, tim, kebutuhan, dan alokasi hanya bisa dilihat.<?= boleh('proyek.kelola') ? ' Untuk membuka kembali, ubah statusnya lewat Ubah proyek; reservasi unit Studio akan dicek ulang.' : '' ?></span></div>
<?php endif; ?>

<?= tab_bar($tab_daftar, $tab, $dasar) ?>

<?php if ($tab === 'ringkasan'): ?>
    <div class="grid-kpi">
        <div class="kartu kpi">
            <p class="kpi-label">Kebutuhan teralokasi</p>
            <p class="kpi-angka"><?= $pemenuhan_total['terisi'] ?><span class="kpi-dari">/<?= $pemenuhan_total['jumlah'] ?></span></p>
            <?= bilah(persen($pemenuhan_total['terisi'], $pemenuhan_total['jumlah']), $pemenuhan_total['terisi'] < $pemenuhan_total['jumlah'] ? 'kuning' : 'hijau') ?>
            <p class="kpi-ket"><?= $pemenuhan_total['dikonfirmasi'] ?> dikonfirmasi · <?= $pemenuhan_total['diperiksa'] ?> diperiksa di persiapan</p>
        </div>
        <div class="kartu kpi">
            <p class="kpi-label">Barang diperiksa</p>
            <p class="kpi-angka"><?= $persiapan['selesai'] ?><span class="kpi-dari">/<?= $persiapan['total'] ?></span></p>
            <?= bilah($persiapan['persen'], $persiapan['lewat'] ? 'merah' : ($persiapan['status'] === 'Siap' ? 'hijau' : 'tinta')) ?>
        </div>
        <div class="kartu kpi">
            <p class="kpi-label">Barang di proyek</p>
            <p class="kpi-angka" data-kpi-di-proyek><?= $di_proyek_p['unit'] ?></p>
            <p class="kpi-ket"><?= $di_proyek_p['unit'] ? e(teks_per_sumber($di_proyek_p['per_sumber'])) . ' unit · ' . $di_proyek_p['alokasi'] . ' alokasi belum kembali' : ($di_proyek_p['pernah_keluar'] ? 'semua sudah kembali' : 'belum ada yang keluar') ?></p>
        </div>
    </div>
    <div class="grid-2">
        <section class="kartu">
            <div class="kartu-kepala">
                <h2>Detail proyek</h2>
            </div>
            <dl class="info-grid">
                <div>
                    <dt>Klien</dt>
                    <dd><?= e($proyek['klien']) ?></dd>
                </div>
                <div>
                    <dt>Lokasi</dt>
                    <dd><?= e($proyek['lokasi']) ?></dd>
                </div>
                <div>
                    <dt>Mulai</dt>
                    <dd><?= e(tgl($proyek['mulai'], 'lengkap')) ?></dd>
                </div>
                <div>
                    <dt>Selesai</dt>
                    <dd><?= e(tgl($proyek['selesai'], 'lengkap')) ?></dd>
                </div>
                <div>
                    <dt>Batas persiapan</dt>
                    <dd><?= e(tgl($proyek['deadline_persiapan'], 'lengkap')) ?><?= $persiapan['lewat'] ? ' ' . badge('Lewat deadline') : '' ?></dd>
                </div>
                <div>
                    <dt>PIC</dt>
                    <dd><?= e(nama_pengguna($proyek['pic_id'])) ?></dd>
                </div>
                <?php $status_recheck_p = status_recheck($proyek); ?>
                <div>
                    <dt>Recheck lapangan</dt>
                    <dd data-ringkas-recheck><a class="tautan-kecil" href="<?= e(url($dasar . '&tab=recheck')) ?>"><?= badge_recheck($status_recheck_p) ?></a><?= $status_recheck_p['kode'] === 'selesai' ? '<div class="kecil redup">' . e($status_recheck_p['ket']) . '</div>' : '' ?></dd>
                </div>
                <div class="info-penuh">
                    <dt>Catatan</dt>
                    <dd><?= $proyek['catatan'] !== '' ? e($proyek['catatan']) : '<span class="redup">Tidak ada catatan.</span>' ?></dd>
                </div>
            </dl>
        </section>
        <section class="kartu">
            <div class="kartu-kepala">
                <div>
                    <h2>Tim proyek</h2>
                    <p><?= count($anggota) ?> orang</p>
                </div>
                <?php if (boleh('anggota.kelola') && $bisa_ubah): ?>
                    <?= tombol_modal('dialog-anggota', 'Tambah', [], 'user-plus', 'btn btn-sekunder btn-kecil') ?>
                <?php endif; ?>
            </div>
            <?php if (!$anggota): ?>
                <?= kosong('Belum ada tim', 'Admin menambahkan PIC dan kru ke proyek ini.') ?>
            <?php else: ?>
                <ul class="daftar">
                    <?php foreach ($anggota as $a): ?>
                        <li class="daftar-baris">
                            <span class="avatar avatar-kecil" aria-hidden="true"><?= e(inisial($a['pengguna']['nama'])) ?></span>
                            <div class="daftar-utama">
                                <p class="daftar-judul"><?= e($a['pengguna']['nama']) ?><?= (int) $a['pengguna']['id'] === (int) $pengguna['id'] ? ' <span class="redup">(Anda)</span>' : '' ?></p>
                                <p class="daftar-sub"><?= e($a['pengguna']['jenis_anggota']) ?> · <?= e($a['pengguna']['telepon']) ?></p>
                            </div>
                            <?= badge($a['peran']) ?>
                            <?php if (boleh('anggota.kelola') && $bisa_ubah && $a['peran'] !== 'PIC'): ?>
                                <?= tombol_konfirmasi(['label' => 'Lepas ' . $a['pengguna']['nama'], 'ikon' => 'user-minus', 'hanya_ikon' => true, 'aksi' => 'lepas_anggota', 'id' => $a['id'], 'judul' => 'Lepas dari tim?', 'pesan' => $a['pengguna']['nama'] . ' tidak lagi melihat proyek ini.', 'tombol' => 'Lepas']) ?>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    </div>
<?php endif; ?>

<?php if ($tab === 'kebutuhan'): ?>
    <section class="kartu">
        <div class="kartu-kepala">
            <div>
                <h2>Kebutuhan &amp; alokasi</h2>
                <?php if ($pic_proyek): ?>
                    <p data-keterangan-pic>Tentukan kebutuhan perlengkapan proyek. Pemenuhan dan alokasi barang dikelola oleh Petugas Inventaris.</p>
                <?php else: ?>
                    <p>Admin atau Petugas Inventaris menentukan kebutuhan, lalu memenuhinya dari studio, rental, atau barang milik kru.</p>
                <?php endif; ?>
            </div>
            <?php if ($kelola_k): ?>
                <div class="kepala-aksi">
                    <?= tombol_modal('dialog-isi-preset', 'Isi dari preset', [], 'layers', 'btn btn-sekunder btn-kecil') ?>
                    <?= tombol_modal('dialog-kebutuhan', 'Tambah kebutuhan', ['_judul' => 'Tambah kebutuhan'], 'plus', 'btn btn-kecil') ?>
                </div>
            <?php endif; ?>
        </div>
        <?php if ($nilai_persiapan['terkunci']): ?>
            <div class="pemberitahuan pemberitahuan-info pemberitahuan-kartu" role="status" data-kunci-persiapan><?= ikon('info') ?><span>Persiapan sudah dikonfirmasi selesai oleh <?= e(nama_pengguna($nilai_persiapan['dikonfirmasi_oleh'])) ?>, jadi kebutuhan dan alokasi dikunci. <?= !$nilai_persiapan['boleh_buka'] ? 'Barang sudah mulai keluar, sehingga konfirmasi tidak bisa dibuka ulang.' : ($pic_proyek ? 'Hubungi Petugas Inventaris jika kebutuhan perlu diubah.' : 'Buka ulang persiapan di tab Persiapan jika memang perlu diubah.') ?></span></div>
        <?php elseif ($pic_proyek && $bisa_ubah && !$kelola_k): ?>
            <div class="pemberitahuan pemberitahuan-info pemberitahuan-kartu" role="status" data-kunci-pic><?= ikon('info') ?><span>Barang proyek ini sudah mulai tercatat keluar, jadi kebutuhan tidak bisa diubah oleh PIC. Koordinasikan perubahan dengan Petugas Inventaris.</span></div>
        <?php endif; ?>
        <?php if (!$kebutuhan): ?>
            <?= kosong('Belum ada kebutuhan', $pengelola_k !== '' ? 'Tambahkan kebutuhan satu per satu atau isi cepat dari preset.' : 'Kebutuhan barang akan diisi oleh Admin atau Petugas Inventaris.') ?>
        <?php else: ?>
            <div class="kebutuhan-daftar">
                <?php foreach ($kebutuhan as $k): ?>
                    <?php $p = pemenuhan_kebutuhan($k); $alokasi_k = alokasi_kebutuhan($k['id']); ?>
                    <article class="kebutuhan" id="kebutuhan-<?= (int) $k['id'] ?>">
                        <div class="kebutuhan-kepala">
                            <div class="daftar-utama">
                                <h3><?= e(judul_kebutuhan($k)) ?></h3>
                                <p class="daftar-sub"><?= e(keterangan_kebutuhan($k)) ?></p>
                                <p class="daftar-sub" data-pemenuhan><?= e(rincian_pemenuhan($p)) ?></p>
                                <?php if ($kelola_k && $pic_proyek && kebutuhan_terkunci_pic($k)): ?>
                                    <p class="daftar-sub teks-kuning" data-catatan-pic>Sudah dialokasikan. Koordinasikan perubahan dengan Petugas Inventaris.</p>
                                <?php endif; ?>
                            </div>
                            <?= badge($p['status'], $p['terisi'] . '/' . $p['jumlah'] . ' · ' . $p['status']) ?>
                            <?= $p['pergerakan'] !== '' ? badge($p['pergerakan']) : '' ?>
                            <?= $p['kembali_bermasalah'] > 0 ? badge('Rusak', $p['kembali_bermasalah'] . ' kembali bermasalah') : '' ?>
                            <div class="aksi-baris">
                                <?php if (boleh('alokasi.kelola') && $ubah_kebutuhan && $p['terisi'] < $p['jumlah']): ?>
                                    <?= tombol_modal('dialog-alokasi-' . $k['id'], 'Alokasikan', [], 'plus', 'btn btn-kecil') ?>
                                <?php endif; ?>
                                <?php if ($kelola_k && (!$pic_proyek || !kebutuhan_terkunci_pic($k))): ?>
                                    <?= tombol_ikon_modal('dialog-kebutuhan', 'Ubah ' . judul_kebutuhan($k), ['id' => $k['id'], 'kategori_id' => $k['kategori_id'], 'jumlah' => $k['jumlah'], 'acuan' => $k['acuan'], '_judul' => 'Ubah kebutuhan'], 'pencil') ?>
                                    <?= tombol_konfirmasi(['label' => 'Hapus ' . judul_kebutuhan($k), 'ikon' => 'trash-2', 'hanya_ikon' => true, 'aksi' => 'hapus_kebutuhan', 'id' => $k['id'], 'judul' => 'Hapus kebutuhan?', 'pesan' => judul_kebutuhan($k) . ' (' . keterangan_kebutuhan($k) . ', ' . $k['jumlah'] . ' unit) akan dihapus dari proyek ini.', 'tombol' => 'Hapus']) ?>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php if (!$alokasi_k): ?>
                            <p class="kebutuhan-kosong">Belum ada barang dialokasikan.</p>
                        <?php else: ?>
                            <ul class="alokasi-daftar">
                                <?php foreach ($alokasi_k as $a): ?>
                                    <?php $serah = serah_alokasi($a['id']); $batal = $a['status'] === 'Dibatalkan'; ?>
                                    <li class="alokasi<?= $batal ? ' alokasi-batal' : '' ?>" id="alokasi-<?= (int) $a['id'] ?>">
                                        <span class="sumber sumber-<?= e(strtolower(str_replace(' ', '-', $a['sumber']))) ?>"><?= ikon($a['sumber'] === 'Studio' ? 'camera' : ($a['sumber'] === 'Rental' ? 'truck' : 'user'), 14) ?><?= e($a['sumber']) ?></span>
                                        <div class="daftar-utama">
                                            <p class="daftar-judul"><?= e(nama_barang_alokasi($a)) ?><?= jumlah_alokasi($a) > 1 ? ' <span class="redup">× ' . jumlah_alokasi($a) . '</span>' : '' ?></p>
                                            <p class="daftar-sub"><?= e(keterangan_sumber($a)) ?><?= $a['catatan'] !== '' ? ' · ' . ($a['sumber'] === 'Rental' ? 'catatan (teks bebas): ' : '') . e($a['catatan']) : '' ?></p>
                                            <?php if ($a['sumber'] === 'Rental' && !$batal): ?>
                                                <p class="daftar-sub" data-rental>Vendor: <?= e(ringkasan_rental_teks($a)) ?></p>
                                            <?php endif; ?>
                                            <?php if ($a['sumber'] === 'Rental' && !$batal && $bisa_ubah && !empty($a['dikembalikan_vendor_pada'])): ?>
                                                <p class="daftar-sub teks-kuning" data-rental-tidak-tersedia>Sudah dikembalikan ke vendor, jadi alokasi ini tidak bisa dipakai untuk persiapan proyek.</p>
                                            <?php endif; ?>
                                        </div>
                                        <div class="alokasi-status">
                                            <?= badge_status_alokasi($a) ?>
                                            <?php if (alokasi_siap($a, $id_diperiksa)): ?>
                                                <?= $a['sumber'] === 'Studio' ? badge('Siap', 'Siap · diperiksa') : badge('Diperiksa Petugas') ?>
                                            <?php endif; ?>
                                            <?php if (isset($serah['kembali'])): ?>
                                                <?= ($serah['kondisi_kembali'] ?? 'Baik') === 'Baik' ? badge('Kembali') : badge($serah['kondisi_kembali'], 'Kembali · ' . $serah['kondisi_kembali']) ?>
                                            <?php elseif (($serah['status_kembali'] ?? '') === 'Kembali Sebagian'): ?>
                                                <?= badge('Kembali Sebagian', 'Kembali sebagian · ' . (int) $serah['jumlah_kembali'] . '/' . (int) $serah['jumlah_keluar']) ?>
                                            <?php elseif (isset($serah['keluar'])): ?>
                                                <?= badge('Sedang Keluar', 'Masih di proyek') ?>
                                            <?php endif; ?>
                                        </div>
                                        <?php if (boleh('alokasi.kelola') && $ubah_kebutuhan && !$batal && !$serah && !rental_punya_catatan_vendor($a)): ?>
                                            <div class="aksi-baris">
                                                <?php if ($a['status'] === 'Direncanakan'): ?>
                                                    <?= tombol_konfirmasi(['label' => 'Konfirmasi', 'ikon' => 'check', 'aksi' => 'konfirmasi_alokasi', 'id' => $a['id'], 'judul' => 'Konfirmasi alokasi?', 'pesan' => nama_barang_alokasi($a) . ' (' . keterangan_sumber($a) . ') dipastikan tersedia untuk proyek ini.', 'tombol' => 'Konfirmasi', 'aman' => true]) ?>
                                                <?php endif; ?>
                                                <?= tombol_konfirmasi(['label' => 'Batalkan alokasi', 'ikon' => 'ban', 'hanya_ikon' => true, 'aksi' => 'batalkan_alokasi', 'id' => $a['id'], 'judul' => 'Batalkan alokasi?', 'pesan' => nama_barang_alokasi($a) . ' tetap tercatat tapi tidak dihitung lagi untuk kebutuhan ini.', 'tombol' => 'Batalkan alokasi']) ?>
                                                <?= tombol_konfirmasi(['label' => 'Hapus alokasi', 'ikon' => 'trash-2', 'hanya_ikon' => true, 'aksi' => 'hapus_alokasi', 'id' => $a['id'], 'judul' => 'Hapus alokasi?', 'pesan' => nama_barang_alokasi($a) . ' dihapus dari proyek ini.', 'tombol' => 'Hapus']) ?>
                                            </div>
                                        <?php endif; ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php if ($tab === 'persiapan'): ?>
    <?php
    $np = $nilai_persiapan;
    $sy = $np['syarat'];
    $kelola_p = boleh('persiapan.kelola') && $bisa_ubah;
    $bisa_centang = $kelola_p && !$np['terkunci'];
    $batal_p = $np['konfirmasi_batal'];
    $tautan_syarat = [];
    $id_belum_terima = $sy['id_masalah']['rental_belum_terima'][0] ?? 0;
    $id_dikembalikan = $sy['id_masalah']['rental_dikembalikan'][0] ?? 0;
    if ($bisa_ubah && $id_belum_terima && boleh('rental.kelola')) {
        $tautan_syarat['rental_belum_terima'] = ' <a class="tautan-kecil" data-tautan-rental href="' . e(url('pages/perlengkapan.php?tab=eksternal&proyek=' . $pid . '#alokasi-' . $id_belum_terima)) . '">Kelola penerimaan rental</a>';
    }
    if ($bisa_ubah && $id_dikembalikan) {
        $tautan_syarat['rental_dikembalikan'] = ' Alokasi tersebut tidak bisa dipakai untuk persiapan proyek dan tidak bisa diterima ulang. <a class="tautan-kecil" data-tautan-tinjau href="' . e(url('pages/proyek-detail.php?id=' . $pid . '&tab=kebutuhan#alokasi-' . $id_dikembalikan)) . '">Tinjau di Kebutuhan &amp; Alokasi</a>';
    }
    ?>
    <section class="kartu">
        <div class="kartu-kepala">
            <div>
                <h2>Persiapan barang</h2>
                <p>Batas <?= e(tgl($proyek['deadline_persiapan'], 'lengkap')) ?><?= $persiapan['diperbarui_pada'] ? ' · progres disimpan ' . e(tgl($persiapan['diperbarui_pada'], 'singkat_jam')) . ' oleh ' . e(nama_pengguna($persiapan['diperbarui_oleh'])) : '' ?></p>
            </div>
            <div class="aksi-baris">
                <?= badge($np['status']) ?>
                <?= $persiapan['lewat'] ? badge('Lewat deadline') : '' ?>
            </div>
        </div>
        <div class="persiapan-status" data-status-persiapan>
            <?php if ($np['dikonfirmasi_pada']): ?>
                <div class="pemberitahuan pemberitahuan-sukses" role="status">
                    <?= ikon('circle-check') ?>
                    <div>
                        <p><strong>Persiapan Dikonfirmasi Selesai</strong></p>
                        <p data-konfirmasi-oleh>Dikonfirmasi oleh <?= e(nama_pengguna($np['dikonfirmasi_oleh'])) ?> · <?= e(tgl($np['dikonfirmasi_pada'], 'lengkap')) ?><?= $np['dikonfirmasi_pada'] > $proyek['deadline_persiapan'] ? ' (setelah batas persiapan)' : '' ?></p>
                        <p class="kecil"><?= e('Konfirmasi ini bukan pencatatan barang keluar. ' . (!$bisa_ubah ? 'Proyek berstatus ' . $proyek['status'] . '; konfirmasi disimpan sebagai riwayat.' : ($np['beku'] ? $sy['sudah_keluar'] . ' alokasi barang sudah tercatat keluar, jadi konfirmasi tidak bisa dibuka ulang.' : 'Kebutuhan, alokasi, dan checklist dikunci selama konfirmasi berlaku.'))) ?></p>
                    </div>
                </div>
                <?php if ($np['beku'] && $sy['masalah']): ?>
                    <div class="pemberitahuan pemberitahuan-peringatan" role="status">
                        <?= ikon('triangle-alert') ?>
                        <div>
                            <p><strong>Kondisi berubah setelah barang mulai keluar</strong></p>
                            <ul class="daftar-syarat">
                                <?php foreach ($sy['masalah'] as $m): ?>
                                    <li><?= e($m) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>
                <?php endif; ?>
                <?php $belum_keluar_p = $bisa_ubah ? count(alokasi_siap_keluar($pid)) : 0; ?>
                <?php if (($kelola_p && $np['boleh_buka']) || ($belum_keluar_p && boleh('serah_terima.kelola'))): ?>
                    <div class="persiapan-tombol">
                        <?php if ($belum_keluar_p && boleh('serah_terima.kelola')): ?>
                            <a class="btn btn-kecil" data-tautan-keluar href="<?= e(url('pages/serah-terima.php#barang-keluar')) ?>"><?= ikon('arrow-up-right', 16) ?><span>Catat barang keluar (<?= $belum_keluar_p ?> alokasi)</span></a>
                        <?php endif; ?>
                        <?php if ($kelola_p && $np['boleh_buka']): ?>
                            <?= tombol_modal('dialog-buka-persiapan', 'Buka ulang persiapan', [], 'rotate-ccw', 'btn btn-sekunder btn-kecil') ?>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            <?php elseif ($np['status'] === 'Siap untuk Dikonfirmasi'): ?>
                <div class="pemberitahuan pemberitahuan-info" role="status">
                    <?= ikon('info') ?>
                    <div>
                        <p><strong>Siap untuk Dikonfirmasi</strong></p>
                        <p>Semua syarat terpenuhi menurut perhitungan sistem: <?= $sy['kebutuhan'] ?> kebutuhan, <?= $sy['memenuhi'] ?> alokasi diperiksa. Konfirmasi akhir belum diberikan.</p>
                    </div>
                </div>
                <?php if ($kelola_p): ?>
                    <div class="persiapan-tombol"><?= tombol_modal('dialog-konfirmasi-persiapan', 'Konfirmasi Persiapan Selesai', [], 'circle-check', 'btn') ?></div>
                <?php endif; ?>
            <?php else: ?>
                <div class="pemberitahuan pemberitahuan-peringatan" role="status">
                    <?= ikon('triangle-alert') ?>
                    <div>
                        <p><strong><?= e($np['status']) ?></strong><?= $bisa_ubah ? ' · selesaikan dulu sebelum konfirmasi:' : '' ?></p>
                        <ul class="daftar-syarat" data-syarat-persiapan>
                            <?php foreach ($np['masalah_kunci'] as $kunci_m => $m): ?>
                                <li><?= e($m) ?><?= $tautan_syarat[$kunci_m] ?? '' ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>
            <?php endif; ?>
            <?php if (!$np['dikonfirmasi_pada'] && $batal_p): ?>
                <?php $teks_batal = 'Konfirmasi sebelumnya oleh ' . nama_pengguna($batal_p['dikonfirmasi_oleh']) . ' (' . tgl($batal_p['dikonfirmasi_pada'], 'singkat_jam') . ') ' . ($batal_p['otomatis'] ? 'tidak berlaku lagi' : 'dibuka ulang oleh ' . nama_pengguna($batal_p['oleh'])) . ' pada ' . tgl($batal_p['pada'], 'singkat_jam') . ': ' . $batal_p['alasan']; ?>
                <?php if ($kelola_p): ?>
                    <div class="pemberitahuan pemberitahuan-info" role="status" data-tinjau-ulang>
                        <?= ikon('rotate-ccw') ?>
                        <div>
                            <p data-konfirmasi-batal><?= e($teks_batal) ?></p>
                            <p class="kecil">Checklist sebelumnya masih tersimpan (<?= $persiapan['selesai'] ?> dari <?= $persiapan['total'] ?> diperiksa), tetapi belum berarti persiapan selesai. Tinjau ulang setiap barang terhadap kondisi terbaru, simpan progres bila ada perubahan, lalu konfirmasi kembali. Sistem tidak mengonfirmasi ulang secara otomatis meskipun checklist 100%.</p>
                        </div>
                    </div>
                <?php else: ?>
                    <p class="kecil redup" data-konfirmasi-batal><?= e($teks_batal) ?></p>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php if (!$persiapan['item']): ?>
            <?= kosong('Belum ada barang untuk disiapkan', 'Daftar periksa muncul setelah kebutuhan dialokasikan.') ?>
        <?php else: ?>
            <form method="post" class="persiapan" data-persiapan>
                <?= csrf_field() ?>
                <input type="hidden" name="aksi" value="simpan_persiapan">
                <div class="persiapan-progres">
                    <div class="progres progres-besar">
                        <?= bilah($persiapan['persen'], $persiapan['lewat'] ? 'merah' : 'tinta') ?>
                        <span><strong data-progres-angka><?= $persiapan['selesai'] ?></strong> dari <?= $persiapan['total'] ?> diperiksa · <span data-progres-persen><?= $persiapan['persen'] ?></span>%</span>
                    </div>
                    <dl class="info-ringkas info-persiapan" data-ringkas-syarat>
                        <div>
                            <dt>Pemeriksaan</dt>
                            <dd><span data-status-periksa><?= $persiapan['selesai'] === 0 ? 'Belum ada barang yang diperiksa' : ($persiapan['selesai'] < $persiapan['total'] ? 'Sebagian barang sudah diperiksa' : 'Semua barang sudah diperiksa') ?></span><?= $bisa_centang ? '<span class="teks-kuning" data-belum-disimpan hidden> · centang berubah dan belum disimpan; kesiapan dihitung ulang setelah Simpan progres</span>' : '' ?></dd>
                        </div>
                        <div>
                            <dt>Kesiapan</dt>
                            <dd><?= $sy['memenuhi'] ?> dari <?= $sy['alokasi'] ?> alokasi memenuhi syarat · belum memenuhi syarat: <?= $sy['kebutuhan_bermasalah'] ?> kebutuhan, <?= $sy['alokasi_bermasalah'] ?> alokasi</dd>
                        </div>
                        <div>
                            <dt>Konfirmasi</dt>
                            <dd><?= $np['dikonfirmasi_pada'] ? 'Dikonfirmasi selesai oleh ' . e(nama_pengguna($np['dikonfirmasi_oleh'])) . ' · ' . e(tgl($np['dikonfirmasi_pada'], 'singkat_jam')) : ($bisa_ubah ? 'Belum dikonfirmasi' : 'Tidak dikonfirmasi · proyek ' . e($proyek['status'])) ?></dd>
                        </div>
                    </dl>
                    <?php $catatan_p = array_filter([$persiapan['menunggu'] > 0 ? $persiapan['menunggu'] . ' alokasi masih Direncanakan' : '', $persiapan['menunggu_vendor'] > 0 ? $persiapan['menunggu_vendor'] . ' rental menunggu serah terima dari vendor' : '', $persiapan['kurang'] > 0 ? $persiapan['kurang'] . ' unit kebutuhan belum dialokasikan' : '', $persiapan['unit_hilang'] > 0 ? $persiapan['unit_hilang'] . ' alokasi memakai unit yang tercatat hilang (ganti atau batalkan alokasinya)' : '']); ?>
                    <?php if ($catatan_p): ?>
                        <p class="kecil teks-kuning"><?= e(implode(' · ', $catatan_p)) ?></p>
                    <?php endif; ?>
                    <?php if ($bisa_centang): ?>
                        <button type="button" class="btn btn-sekunder btn-kecil" data-centang-semua>Centang semua</button>
                    <?php endif; ?>
                </div>
                <ul class="ceklist">
                    <?php foreach ($persiapan['item'] as $a): ?>
                        <?php $k = cari_kebutuhan($a['kebutuhan_id']); $tercentang = in_array((int) $a['id'], $persiapan['diperiksa'], true); $menunggu = !alokasi_bisa_diperiksa($a); ?>
                        <li>
                            <label class="ceklist-item<?= $menunggu ? ' ceklist-mati' : '' ?>">
                                <input type="checkbox" name="diperiksa[]" value="<?= (int) $a['id'] ?>"<?= $tercentang ? ' checked' : '' ?><?= $bisa_centang && !$menunggu ? '' : ' disabled' ?>>
                                <span class="ceklist-kotak" aria-hidden="true"><?= ikon('check', 14) ?></span>
                                <span class="daftar-utama">
                                    <span class="daftar-judul"><?= e(nama_barang_alokasi($a)) ?><?= jumlah_alokasi($a) > 1 ? ' × ' . jumlah_alokasi($a) : '' ?></span>
                                    <span class="daftar-sub"><?= e(keterangan_sumber($a)) ?> · untuk <?= e($k['nama'] ?? '—') ?><?= $menunggu && alokasi_unit_hilang($a) ? ' · <span class="teks-merah" data-alokasi-unit-hilang>Unit tercatat hilang, tidak bisa diperiksa atau dikeluarkan · ganti atau batalkan alokasinya</span>' : '' ?><?= $menunggu && !alokasi_unit_hilang($a) ? ' · <span class="teks-kuning">' . e(label_status_alokasi($a)) . ', belum bisa diperiksa' . (in_array((int) $a['id'], $persiapan['centang_tertahan'], true) ? ' (centang lama tersimpan, belum berlaku)' : '') . '</span>' : '' ?><?= $a['sumber'] === 'Rental' && !empty($a['dikembalikan_vendor_pada']) ? ' · <span class="teks-kuning">sudah dikembalikan ke vendor' . ($bisa_ubah ? ', tidak bisa dipakai untuk persiapan proyek ini' : '') . '</span>' : '' ?></span>
                                </span>
                                <span class="sumber sumber-<?= e(strtolower(str_replace(' ', '-', $a['sumber']))) ?>"><?= e($a['sumber']) ?></span>
                            </label>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($bisa_centang): ?>
                    <div class="kartu-kaki">
                        <p class="kecil redup">Centang barang yang sudah dicek fisik, lalu simpan progres kapan saja. Untuk Rental dan Kru, centang ini dicatat sebagai pemeriksaan petugas, bukan bukti penerimaan vendor atau serah terima. Checklist lengkap belum berarti persiapan dikonfirmasi.</p>
                        <button type="submit" class="btn">Simpan progres</button>
                    </div>
                <?php elseif ($kelola_p && $np['terkunci']): ?>
                    <div class="kartu-kaki">
                        <p class="kecil redup">Checklist dikunci karena persiapan sudah dikonfirmasi selesai.</p>
                    </div>
                <?php endif; ?>
            </form>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php if ($tab === 'recheck'): ?>
    <?php require ROOT . '/partials/tab_recheck.php'; ?>
<?php endif; ?>

<?php if ($tab === 'serah'): ?>
    <?php
    $barang_p = alokasi_proyek($pid, true);
    $gerbang_p = gerbang_keluar($proyek);
    $jml_keluar_p = 0;
    $unit_keluar_p = 0;
    $unit_sisa_p = 0;
// FIX-06D: saldo fisik (keluar, kembali fisik, belum kembali) dipisah dari kehilangan (ditangani / diselesaikan tanpa barang).
    $unit_kembali_p = 0;
    $hilang_tangani_p = 0;
    $hilang_selesai_p = 0;
    foreach ($barang_p as $bp) {
        $sp = serah_alokasi($bp['id']);
        if (isset($sp['keluar'])) {
            $jml_keluar_p++;
            $unit_keluar_p += $sp['jumlah_keluar'] ?? jumlah_alokasi($bp);
            $unit_kembali_p += $sp['jumlah_kembali'] ?? 0;
            $sisa_sp = $sp['sisa'] ?? 0;
            $hilang_sp = $sisa_sp > 0 ? (!empty($sp['hilang']) ? 'tangani' : (!empty($sp['hilang_selesai']) ? 'selesai' : '')) : '';
            $hilang_tangani_p += $hilang_sp === 'tangani' ? 1 : 0;
            $hilang_selesai_p += $hilang_sp === 'selesai' ? 1 : 0;
            $unit_sisa_p += $hilang_sp === '' ? $sisa_sp : max(0, $sisa_sp - 1);
        }
    }
    $lihat_insiden = boleh('perlengkapan.lihat');
    ?>
    <section class="kartu">
        <div class="kartu-kepala">
            <div>
                <h2>Barang di proyek ini</h2>
                <p data-ringkas-keluar><?= $jml_keluar_p ?> dari <?= count($barang_p) ?> alokasi sudah tercatat keluar (<?= $unit_keluar_p ?> unit) · <?= $unit_sisa_p ?> unit masih di proyek. Barang keluar dicatat di Serah Terima setelah persiapan dikonfirmasi; pengembalian dari proyek dicatat per jumlah dan kondisi.</p>
                <?php if ($jml_keluar_p): ?>
                    <?php $status_recheck_s = status_recheck($proyek); ?>
                    <p class="kecil" data-recheck-serah><?= $status_recheck_s['kode'] === 'selesai' ? e($status_recheck_s['ket']) : '<span class="teks-kuning">' . e($status_recheck_s['kode'] === 'belum' ? 'Belum ada recheck lapangan dari PIC.' : 'Tanpa recheck lapangan.') . '</span>' ?> <a class="tautan-kecil" href="<?= e(url($dasar . '&tab=recheck')) ?>">Lihat recheck</a></p>
                    <p class="kecil" data-saldo-proyek>Keluar <strong><?= $unit_keluar_p ?></strong> · kembali fisik <strong><?= $unit_kembali_p ?></strong> · belum kembali <strong><?= $unit_sisa_p ?></strong> · hilang ditangani <strong class="<?= $hilang_tangani_p ? 'teks-merah' : '' ?>"><?= $hilang_tangani_p ?></strong> · hilang diselesaikan <strong><?= $hilang_selesai_p ?></strong> unit</p>
                <?php endif; ?>
            </div>
            <?php if (boleh('serah_terima.kelola')): ?>
                <a href="<?= e(url('pages/serah-terima.php')) ?>" class="btn btn-sekunder btn-kecil"><?= ikon('arrow-left-right', 16) ?><span>Buka serah terima</span></a>
            <?php endif; ?>
        </div>
        <?php if ($bisa_ubah && !$gerbang_p['boleh'] && $jml_keluar_p < count($barang_p)): ?>
            <div class="pemberitahuan pemberitahuan-peringatan pemberitahuan-kartu" role="status" data-gerbang-proyek><?= ikon('triangle-alert') ?><span>Barang keluar belum bisa dicatat. <?= e($gerbang_p['alasan']) ?> <a class="tautan-kecil" href="<?= e(url('pages/proyek-detail.php?id=' . $pid . '&tab=persiapan')) ?>">Buka Persiapan</a></span></div>
        <?php endif; ?>
        <?php if (!$barang_p): ?>
            <?= kosong('Belum ada barang', 'Barang akan muncul setelah kebutuhan dialokasikan.') ?>
        <?php else: ?>
            <div class="tabel-wrap">
                <table class="tabel tabel-kartu">
                    <thead>
                        <tr>
                            <th>Barang</th>
                            <th class="angka">Jumlah</th>
                            <th>Keluar</th>
                            <th>Jadwal selesai</th>
                            <th>Kembali dari proyek</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($barang_p as $a): ?>
                            <?php $serah = serah_alokasi($a['id']); ?>
                            <tr id="serah-<?= (int) $a['id'] ?>">
                                <td data-label="Barang">
                                    <strong class="teks-pecah"><?= e($a['sumber'] === 'Studio' ? keterangan_sumber($a) : nama_barang_alokasi($a)) ?></strong>
                                    <div class="kecil redup teks-pecah"><span class="sumber sumber-<?= e(strtolower(str_replace(' ', '-', $a['sumber']))) ?>"><?= e($a['sumber']) ?></span> <?= e($a['sumber'] === 'Studio' ? nama_barang_alokasi($a) : keterangan_sumber($a)) ?></div>
                                </td>
                                <td data-label="Jumlah" class="angka"><?= (int) ($serah['jumlah_keluar'] ?? jumlah_alokasi($a)) ?> unit</td>
                                <td data-label="Keluar">
                                    <?php if (isset($serah['keluar'])): ?><?php $trx_s = cari_transaksi($serah['trx_keluar'] ?? 0); ?><?= e(tgl($serah['keluar'], 'singkat_jam')) ?>
                                        <div class="kecil redup"><?= e(($trx_s['kode'] ?? '?') . (!empty($trx_s['penerima']) ? ' · ' . $trx_s['penerima'] : '')) ?></div>
                                    <?php else: ?><span class="redup">—</span><?php endif; ?>
                                </td>
                                <td data-label="Jadwal selesai"><?= e(tgl($a['tgl_selesai'])) ?></td>
                                <td data-label="Kembali dari proyek">
                                    <?php if (!empty($serah['jumlah_kembali'])): ?><?= (int) $serah['jumlah_kembali'] ?> dari <?= (int) $serah['jumlah_keluar'] ?> unit · sisa <?= (int) $serah['sisa'] ?>
                                        <div class="kecil redup"><?= e(teks_kondisi($serah['kondisi_rincian'] ?? []) . ' · terakhir ' . tgl($serah['kembali_terakhir'], 'singkat_jam')) ?></div>
                                    <?php elseif (isset($serah['keluar'])): ?>0 dari <?= (int) $serah['jumlah_keluar'] ?> unit · sisa <?= (int) $serah['sisa'] ?><?php else: ?><span class="redup">—</span><?php endif; ?>
                                </td>
                                <td data-label="Status">
                                    <?php $ins_tampil = !empty($serah['hilang']) ? $serah['hilang'] : (!empty($serah['hilang_selesai']) && ($serah['sisa'] ?? 0) > 0 ? $serah['hilang_selesai'] : null); ?>
                                    <?php if ($ins_tampil): ?>
                                        <?= badge('Hilang') ?>
                                        <div class="kecil teks-merah"><?php if ($lihat_insiden): ?><a class="tautan-kecil" href="<?= e(url('pages/perlengkapan.php?tab=insiden#insiden-' . (int) $ins_tampil['id'])) ?>"><?= e(teks_status_kehilangan($ins_tampil)) ?></a><?php else: ?><?= e(teks_status_kehilangan($ins_tampil)) ?><?php endif; ?></div>
                                    <?php elseif (isset($serah['kembali'])): ?>
                                        <?= badge('Sudah Kembali') ?>
                                        <?php if (!empty($serah['laporan_hilang'])): ?>
                                            <div class="kecil redup">Ditemukan setelah dilaporkan hilang (<?= e(implode(', ', array_column($serah['laporan_hilang'], 'kode'))) ?>)</div>
                                        <?php endif; ?>
                                    <?php elseif (($serah['status_kembali'] ?? '') === 'Kembali Sebagian'): ?>
                                        <?= badge('Kembali Sebagian') ?>
                                    <?php elseif (isset($serah['keluar'])): ?>
                                        <?= badge('Sedang Keluar', 'Masih di proyek') ?>
                                    <?php else: ?>
                                        <?= badge($a['status'] === 'Dikonfirmasi' ? 'Menunggu' : $a['status'], $a['status'] === 'Dikonfirmasi' ? 'Belum keluar' : $a['status']) ?>
                                    <?php endif; ?>
                                    <?php $badge_r = badge_recheck_alokasi($a); ?><?= $badge_r !== '' ? '<div class="kecil">' . $badge_r . '</div>' : '' ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
    <?php $trx_proyek = daftar_transaksi($pid); ?>
    <?php if ($trx_proyek): ?>
        <section class="kartu">
            <div class="kartu-kepala">
                <h2>Transaksi</h2>
            </div>
            <ul class="daftar">
                <?php foreach ($trx_proyek as $trx): ?>
                    <li class="daftar-baris">
                        <span class="ikon-bulat ikon-<?= $trx['jenis'] === 'Keluar' ? 'biru' : 'hijau' ?>"><?= ikon($trx['jenis'] === 'Keluar' ? 'arrow-up-right' : 'arrow-down-left', 16) ?></span>
                        <div class="daftar-utama">
                            <p class="daftar-judul"><?= e($trx['kode']) ?> · <?= e($trx['jenis'] === 'Keluar' ? 'Barang keluar' : 'Pengembalian') ?></p>
                            <p class="daftar-sub"><?= e(tgl($trx['waktu'], 'lengkap')) ?> · <?= array_sum(array_map('jumlah_detail', $trx['detail'])) ?> unit · <?= e($trx['jenis'] === 'Keluar' ? 'diterima ' . $trx['penerima'] : 'dicek ' . nama_pengguna($trx['petugas_id'])) ?></p>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>
<?php endif; ?>

<?php
if (boleh('proyek.kelola')) {
    require ROOT . '/partials/modal_proyek.php';
}
if (boleh('anggota.kelola') && $bisa_ubah) {
    require ROOT . '/partials/modal_anggota.php';
}
if ($kelola_k) {
    require ROOT . '/partials/modal_kebutuhan.php';
}
if (boleh('persiapan.kelola') && $bisa_ubah && $tab === 'persiapan') {
    require ROOT . '/partials/modal_persiapan.php';
}
if (boleh('alokasi.kelola') && $ubah_kebutuhan && $tab === 'kebutuhan') {
    foreach ($kebutuhan as $kd) {
        if (pemenuhan_kebutuhan($kd)['terisi'] < $kd['jumlah']) {
            require ROOT . '/partials/modal_alokasi.php';
        }
    }
}
?>
<?php require ROOT . '/includes/layout_foot.php'; ?>
