<?php
require __DIR__ . '/../includes/bootstrap.php';
$pengguna = wajib_akses('perlengkapan.lihat');

if (is_post()) {
    cek_csrf();
    $aksi = input('aksi');

    if ($aksi === 'simpan_unit') {
        wajib_boleh('perlengkapan.kelola');
        $id = (int) input('id');
        $lama_u = $id ? cari_perlengkapan($id) : null;
        if ($id && !$lama_u) {
            flash('error', 'Unit tidak ditemukan.');
            muat_ulang();
        }
        $data = [
            'id' => $id ?: '',
            'kategori_id' => $lama_u ? (string) $lama_u['kategori_id'] : input('kategori_id'),
            'nama' => input('nama'),
            'merek' => input('merek'),
            'kondisi' => input('kondisi'),
            'status_aktif' => input('status_aktif') === 'Nonaktif' ? 'Nonaktif' : 'Aktif',
            'catatan' => input('catatan'),
        ];
        $galat = validasi_unit($data, $lama_u);
        if ($galat) {
            simpan_form('dialog-unit', $data, $galat);
            muat_ulang();
        }
        $isi = ['nama' => $data['nama'], 'merek' => $data['merek'], 'kondisi' => $data['kondisi'], 'status_aktif' => $data['status_aktif'], 'catatan' => $data['catatan']];
        try {
            // Perubahan unit dan catatan riwayatnya disimpan dalam satu transaksi (lihat logic_perlengkapan.php).
            if ($lama_u) {
                $hasil = ubah_unit($id, $isi);
                if ($hasil['status'] === 'ok') {
                    flash('sukses', $lama_u['kode_unit'] . ' diperbarui.');
                } elseif ($hasil['status'] === 'insiden_terbuka') {
                    // Hanya kondisi yang ditolak: form dibuka lagi dengan isian lain tetap, sehingga bisa disimpan dengan kondisi lain.
                    simpan_form('dialog-unit', $data, ['kondisi' => 'Kondisi tidak bisa diubah menjadi Baik: ' . $lama_u['kode_unit'] . ' masih punya insiden terbuka ('
                        . implode(', ', $hasil['insiden']) . '). Selesaikan insidennya di tab Insiden dengan kondisi akhir Baik, atau simpan perubahan lain dengan kondisi '
                        . $lama_u['kondisi'] . '.']);
                } elseif ($hasil['status'] === 'hilang') {
                    // Kondisi tersimpan berubah dari/ke Hilang sejak formulir dibuka (dicek ulang di dalam kunci baris unit).
                    simpan_form('dialog-unit', ['kondisi' => $hasil['kondisi_lama']] + $data, ['kondisi' => pesan_kondisi_hilang($hasil['kondisi_lama'] === 'Hilang')]);
                } else {
                    flash('error', 'Unit tidak ditemukan.');
                }
            } else {
                $kode = tambah_unit((int) $data['kategori_id'], $isi);
                if ($kode === null) {
                    simpan_form('dialog-unit', $data, ['kategori_id' => 'Pilih kategori.']);
                } else {
                    flash('sukses', 'Unit ' . $kode . ' · ' . $isi['nama'] . ' ditambahkan.');
                }
            }
        } catch (PDOException $e) {
            error_log('PhotoOps: simpan unit gagal: ' . $e->getMessage());
            flash('error', 'Data unit gagal disimpan. Coba lagi.');
        }
        muat_ulang();
    }

    // Kebijakan: unit inventaris tidak dihapus permanen lewat aplikasi; unit yang tidak dipakai lagi dinonaktifkan sehingga
    // riwayat alokasi, serah terima, dan insidennya tetap utuh. Sejak 4C semua pemakaian unit ada di PostgreSQL (FOREIGN KEY),
    // jadi hapus unit yang belum pernah dipakai bisa diaktifkan bila tim memutuskan.
    if ($aksi === 'hapus_unit') {
        wajib_boleh('perlengkapan.kelola');
        $unit = cari_perlengkapan((int) input('id'));
        if ($unit) {
            flash('error', $unit['kode_unit'] . ' tidak dihapus: unit inventaris dipertahankan agar riwayat pemakaiannya tetap utuh. Ubah statusnya menjadi Nonaktif.');
        }
        muat_ulang();
    }

    if ($aksi === 'lapor_insiden') {
        wajib_boleh('insiden.kelola');
        $data = ['perlengkapan_id' => input('perlengkapan_id'), 'jenis' => input('jenis'), 'kondisi' => input('kondisi'), 'proyek_id' => input('proyek_id'), 'deskripsi' => input('deskripsi')];
        $galat = [];
        $unit_lapor = preg_match('/^\d{1,9}$/', $data['perlengkapan_id']) ? cari_perlengkapan((int) $data['perlengkapan_id']) : null;
        if (!$unit_lapor) {
            $galat['perlengkapan_id'] = 'Pilih unit.';
        } elseif ($unit_lapor['kondisi'] === 'Hilang') {
            $galat['perlengkapan_id'] = $unit_lapor['kode_unit'] . ' tercatat hilang; kerusakan baru bisa dilaporkan setelah barangnya ditemukan dan diterima kembali.';
        }
        if (!in_array($data['jenis'], ['Rusak', 'Masalah Teknis'], true)) {
            $galat['jenis'] = 'Pilih jenis.';
        }
        if (!in_array($data['kondisi'], ['Maintenance', 'Rusak'], true)) {
            $galat['kondisi'] = 'Pilih kondisi.';
        }
        // Proyek opsional; bila diisi harus proyek yang ada (id yang tidak dikenal ditolak).
        if ($data['proyek_id'] !== '' && (!preg_match('/^\d{1,9}$/', $data['proyek_id']) || !cari_proyek((int) $data['proyek_id']))) {
            $galat['proyek_id'] = 'Pilih proyek dari daftar, atau kosongkan.';
        }
        if (mb_strlen($data['deskripsi']) < 5) {
            $galat['deskripsi'] = 'Jelaskan masalahnya minimal 5 karakter.';
        } elseif (mb_strlen($data['deskripsi']) > 300) {
            $galat['deskripsi'] = 'Deskripsi maksimal 300 karakter.';
        }
        if ($galat) {
            simpan_form('dialog-insiden', $data, $galat);
            muat_ulang();
        }
        $proyek_insiden = $data['proyek_id'] !== '' ? (int) $data['proyek_id'] : null;
        try {
            // Laporan, kondisi unit, dan riwayat tersimpan di PostgreSQL dalam satu transaksi; kode dari seq_kode_insiden.
            $hasil = catat_insiden_manual((int) $data['perlengkapan_id'], $proyek_insiden, $data['jenis'], $data['deskripsi'], $data['kondisi']);
        } catch (Throwable $e) {
            if (!galat_db($e)) {
                throw $e;
            }
            error_log('PhotoOps: lapor insiden gagal: ' . $e->getMessage());
            flash('error', 'Insiden belum dicatat karena database sedang bermasalah. Tidak ada data yang berubah; coba lagi.');
            muat_ulang();
        }
        if ($hasil['status'] === 'hilang') {
            simpan_form('dialog-insiden', $data, ['perlengkapan_id' => $unit_lapor['kode_unit'] . ' tercatat hilang; kerusakan baru bisa dilaporkan setelah barangnya ditemukan dan diterima kembali.']);
            muat_ulang();
        }
        if ($hasil['status'] !== 'ok') {
            flash('error', 'Insiden tidak dicatat: unit tidak ditemukan.');
            muat_ulang();
        }
        flash('sukses', 'Insiden ' . $hasil['kode'] . ' dicatat. Unit tidak bisa dialokasikan sampai kondisinya kembali Baik.');
        arahkan('pages/perlengkapan.php?tab=insiden');
    }

    if (in_array($aksi, ['tangani_insiden', 'selesaikan_insiden'], true)) {
        wajib_boleh('insiden.kelola');
        // Status, kondisi unit, dan riwayat diubah di PostgreSQL dalam satu transaksi berkunci; transisi dicek ulang di sana
        // (insiden bisa sudah diubah dari browser lain sejak halaman dibuka).
        $hasil = ubah_status_insiden(preg_match('/^\d{1,9}$/', input('id')) ? (int) input('id') : 0, $aksi === 'tangani_insiden' ? 'tangani' : 'selesaikan', input('kondisi_akhir'));
        if ($hasil['status'] === 'kondisi_tidak_sah') {
            flash('error', 'Pilih kondisi akhir unit (Baik, Maintenance, atau Rusak) sebelum menyelesaikan insiden.');
        } elseif ($hasil['status'] === 'tidak_ada') {
            flash('error', 'Laporan insiden tidak ditemukan.');
        } elseif ($hasil['status'] === 'jalur_kehilangan') {
            flash('error', $hasil['insiden']['kode'] . ' adalah laporan kehilangan. Tutup lewat "Barang ditemukan" bila barang sudah diterima kembali, atau "Selesaikan kehilangan" (Admin) bila barang tidak ditemukan.');
        } elseif ($hasil['status'] === 'transisi_tidak_sah') {
            flash('error', $hasil['insiden']['kode'] . ' sudah berstatus ' . $hasil['insiden']['status'] . ', jadi tidak bisa ' . ($aksi === 'tangani_insiden' ? 'ditandai ditangani' : 'diselesaikan') . ' lagi.');
        } elseif ($aksi === 'tangani_insiden') {
            flash('sukses', $hasil['insiden']['kode'] . ' ditandai sedang ditangani.');
        } else {
            $kode_unit = $hasil['unit']['kode_unit'];
            if ($hasil['masih_terbuka']) {
                $ket = ' ' . $kode_unit . ' masih punya ' . $hasil['masih_terbuka'] . ' insiden terbuka, jadi kondisinya tidak diubah (tetap '
                    . $hasil['unit']['kondisi'] . '; baru bisa menjadi Baik setelah semua insidennya selesai).';
            } elseif ($hasil['kondisi_baru'] === 'Baik') {
                $ket = ' ' . $kode_unit . ' berkondisi Baik dan bisa dialokasikan lagi.';
            } else {
                $ket = ' ' . $kode_unit . ' tetap tercatat ' . $hasil['kondisi_baru'] . ' dan belum bisa dialokasikan.';
            }
            flash('sukses', $hasil['insiden']['kode'] . ' selesai.' . $ket);
        }
        muat_ulang();
    }

    if ($aksi === 'selesaikan_kehilangan') {
        // FIX-06E: keputusan administratif Super Admin bila barang tidak ditemukan. Tidak membuat transaksi Kembali dan tidak
        // mengubah kondisi Hilang; hanya menutup laporan (siapa, kapan, catatan) sehingga kewajiban unit di proyek selesai.
        wajib_boleh('kehilangan.selesaikan');
        $id_ins = preg_match('/^\d{1,9}$/', input('id')) ? (int) input('id') : 0;
        $catatan = input('catatan');
        $galat = [];
        if (mb_strlen($catatan) < 10) {
            $galat['catatan'] = 'Tulis dasar keputusan minimal 10 karakter, misalnya upaya pencarian yang sudah dilakukan dan tindak lanjutnya.';
        } elseif (mb_strlen($catatan) > 300) {
            $galat['catatan'] = 'Catatan maksimal 300 karakter.';
        }
        if (input('konfirmasi') !== '1') {
            $galat['konfirmasi'] = 'Centang pernyataan keputusan penyelesaian tanpa barang ditemukan.';
        }
        if ($galat) {
            simpan_form('dialog-selesaikan-kehilangan', ['id' => (string) $id_ins, 'catatan' => $catatan], $galat);
            arahkan('pages/perlengkapan.php?tab=insiden');
        }
        $hasil = selesaikan_kehilangan($id_ins, $catatan);
        if ($hasil['status'] === 'ok') {
            flash('sukses', $hasil['insiden']['kode'] . ' diselesaikan tanpa barang ditemukan. ' . $hasil['unit']['kode_unit'] . ' tetap berkondisi Hilang dan tidak dapat dialokasikan; '
                . 'tanggungan unit ini di ' . $hasil['proyek']['kode'] . ' selesai. Bila barangnya kelak ditemukan, catat lewat "Barang ditemukan".');
        } elseif ($hasil['status'] === 'transisi_tidak_sah') {
            flash('error', $hasil['insiden']['kode'] . ' sudah selesai, jadi tidak diselesaikan lagi.');
        } else {
            flash('error', 'Laporan kehilangan tidak ditemukan.');
        }
        arahkan('pages/perlengkapan.php?tab=insiden');
    }

    if ($aksi === 'pulihkan_kehilangan') {
        // FIX-06F: barang yang dilaporkan hilang ditemukan dan diterima kembali secara fisik, sebelum atau sesudah kasusnya
        // diselesaikan. Dicatat sebagai transaksi Kembali yang sah dengan kondisi hasil pemeriksaan; status proyek tidak berubah.
        wajib_boleh('kehilangan.pulihkan');
        $id_ins = preg_match('/^\d{1,9}$/', input('id')) ? (int) input('id') : 0;
        $data = ['id' => (string) $id_ins, 'kondisi' => input('kondisi'), 'waktu' => input('waktu'), 'catatan' => input('catatan')];
        $galat = [];
        if (!in_array($data['kondisi'], daftar_kondisi(), true)) {
            $galat['kondisi'] = 'Pilih kondisi hasil pemeriksaan: Baik, Maintenance, atau Rusak.';
        }
        $kini = date('Y-m-d H:i', strtotime(sekarang()));
        $waktu = waktu_tegas($data['waktu']);
        if (!$waktu) {
            $galat['waktu'] = 'Isi waktu barang diterima kembali dengan tanggal dan jam yang valid.';
        } elseif ($waktu > $kini) {
            $galat['waktu'] = 'Waktu diterima tidak boleh melewati saat ini (' . tgl($kini, 'lengkap') . ').';
        }
        if (mb_strlen($data['catatan']) > 300) {
            $galat['catatan'] = 'Catatan maksimal 300 karakter.';
        } elseif ($data['kondisi'] !== 'Baik' && $data['kondisi'] !== '' && mb_strlen($data['catatan']) < 5) {
            $galat['catatan'] = 'Jelaskan masalah barang yang ditemukan dalam kondisi Maintenance atau Rusak.';
        }
        if (input('konfirmasi') !== '1') {
            $galat['konfirmasi'] = 'Centang pernyataan bahwa barang sudah diterima kembali dan kondisinya sudah diperiksa.';
        }
        if ($galat) {
            simpan_form('dialog-pulihkan-kehilangan', $data, $galat);
            arahkan('pages/perlengkapan.php?tab=insiden');
        }
        try {
            $hasil = pulihkan_kehilangan($id_ins, $data['kondisi'], $waktu, $data['catatan']);
        } catch (Throwable $e) {
            if (!galat_db($e)) {
                throw $e;
            }
            error_log('PhotoOps: pemulihan kehilangan gagal: ' . $e->getMessage());
            flash('error', 'Barang ditemukan belum dicatat karena database sedang bermasalah. Tidak ada data yang berubah; coba lagi.');
            arahkan('pages/perlengkapan.php?tab=insiden');
        }
        $kode_ins = $hasil['insiden']['kode'] ?? '';
        switch ($hasil['status']) {
            case 'ok':
                $pesan = $hasil['kode'] . ': ' . $hasil['unit']['kode_unit'] . ' ditemukan dan diterima kembali dari ' . $hasil['proyek']['kode'] . ' dengan kondisi ' . $hasil['kondisi'] . '. ';
                $pesan .= $hasil['setelah_selesai'] ? $kode_ins . ' sudah diselesaikan sebelumnya; hasil penyelesaian itu tetap tercatat.' : $kode_ins . ' ditutup dengan hasil Ditemukan.';
                $pesan .= $hasil['insiden_baru'] ? ' Insiden ' . $hasil['insiden_baru'] . ' dicatat karena kondisinya ' . $hasil['kondisi'] . '.' : ' Unit kembali bisa dialokasikan.';
                flash($hasil['insiden_baru'] ? 'info' : 'sukses', $pesan);
                break;
            case 'sudah_ditemukan':
            case 'sudah_kembali':
                flash('error', $kode_ins . ': barangnya sudah tercatat ditemukan dan diterima kembali. Tidak dicatat dua kali.');
                break;
            case 'kondisi_berubah':
                flash('error', $kode_ins . ': kondisi ' . $hasil['unit']['kode_unit'] . ' sudah ' . $hasil['unit']['kondisi'] . ', bukan Hilang. Muat ulang lalu periksa kembali.');
                break;
            case 'waktu_tidak_sah':
                simpan_form('dialog-pulihkan-kehilangan', $data, ['waktu' => 'Waktu diterima tidak boleh sebelum barang keluar, pengembalian sebelumnya, atau laporan kehilangan (' . tgl($hasil['batas'], 'lengkap') . ').']);
                break;
            case 'insiden_terbuka':
                simpan_form('dialog-pulihkan-kehilangan', $data, ['kondisi' => 'Kondisi tidak bisa Baik: unit masih punya insiden terbuka (' . implode(', ', $hasil['lain']) . '). Pilih Maintenance atau Rusak, lalu selesaikan insidennya setelah diperiksa.']);
                break;
            case 'kondisi_tidak_sah':
                simpan_form('dialog-pulihkan-kehilangan', $data, ['kondisi' => 'Pilih kondisi hasil pemeriksaan: Baik, Maintenance, atau Rusak.']);
                break;
            default:
                flash('error', 'Laporan kehilangan tidak ditemukan.');
        }
        arahkan('pages/perlengkapan.php?tab=insiden');
    }

    $modal_rental = ['terima_rental' => 'dialog-terima-rental', 'atur_jatuh_tempo' => 'dialog-atur-tempo', 'perpanjang_rental' => 'dialog-perpanjang-rental', 'kembalikan_vendor' => 'dialog-kembali-vendor'];
    if (isset($modal_rental[$aksi])) {
        wajib_boleh('rental.kelola');
        $a = cari_alokasi((int) input('id'));
        $pr = $a ? cari_proyek((int) $a['proyek_id']) : null;
        if (!$a || !$pr || input('proyek_id') !== (string) $a['proyek_id']) {
            flash('error', 'Alokasi rental tidak ditemukan pada proyek tersebut.');
            muat_ulang();
        }
        // Sesudah alokasi diketahui, redirect kembali ke kelompok proyeknya di Barang eksternal (bukan proyek terakhir dibuka).
        $kembali = function () use ($a): void {
            header('Location: ' . url_kelompok_eksternal($_GET, (int) $a['proyek_id'], (int) $a['id']));
            exit;
        };
        if ($a['sumber'] !== 'Rental') {
            flash('error', 'Aksi ini hanya untuk barang Rental. ' . nama_barang_alokasi($a) . ' bersumber ' . $a['sumber'] . '.');
            $kembali();
        }
        $hasil = proses_aksi_rental($aksi, $a, $pengguna);
        if (!empty($hasil['galat'])) {
            $lama = ['id' => $a['id'], 'proyek_id' => $a['proyek_id'], '_barang' => $a['nama_barang'] . ' · ' . jumlah_alokasi($a) . ' unit · ' . $pr['kode'], '_vendor' => $a['vendor'], '_jumlah' => jumlah_alokasi($a) . ' unit', '_tempo_lama' => !empty($a['jatuh_tempo_vendor']) ? tgl($a['jatuh_tempo_vendor'], 'panjang') : ''];
            foreach (['jumlah', 'waktu', 'kondisi', 'catatan', 'jatuh_tempo', 'sewa_mulai', 'kontak_vendor', 'alasan'] as $kunci) {
                $lama[$kunci] = input($kunci);
            }
            simpan_form($modal_rental[$aksi], $lama, $hasil['galat']);
        } elseif (!empty($hasil['umum'])) {
            flash('error', $hasil['umum']);
        } else {
            flash('sukses', $hasil['sukses']);
        }
        $kembali();
    }

    muat_ulang();
}

$tab = in_array(query('tab'), ['eksternal', 'insiden'], true) ? query('tab') : 'unit';
$kelola = boleh('perlengkapan.kelola');
$ringkas = ringkasan_pemakaian();
$terbuka = insiden_terbuka();
$eksternal = daftar_barang_eksternal();
$ringkas_eks = ringkasan_eksternal($eksternal);
$hilang_ringkas = ringkasan_kehilangan();

$halaman = ['menu' => 'perlengkapan', 'bagian' => 'Inventaris', 'judul' => 'Perlengkapan'];
require ROOT . '/includes/layout_head.php';

$aksi_kepala = '';
if (boleh('insiden.kelola')) {
    $aksi_kepala .= tombol_modal('dialog-insiden', 'Laporkan insiden', [], 'triangle-alert', 'btn btn-sekunder');
}
if ($kelola && $tab !== 'eksternal') {
    $aksi_kepala .= tombol_modal('dialog-unit', 'Tambah unit', ['_judul' => 'Tambah unit'], 'plus');
}
judul_halaman('Perlengkapan', $tab === 'eksternal' ? 'Barang Rental dan Milik Kru yang dialokasikan ke proyek. Barang ini sementara, bukan aset tetap studio.' : 'Inventaris unit studio. Status pemakaian dihitung otomatis dari alokasi, serah terima, dan kondisi unit.', $aksi_kepala);
?>
<?php if ($tab !== 'eksternal'): ?>
    <div class="grid-kpi grid-kpi-5">
        <div class="kartu kpi">
            <p class="kpi-label">Total unit</p>
            <p class="kpi-angka"><?= count(semua_perlengkapan()) ?></p>
            <p class="kpi-ket"><?= count(semua_kategori()) ?> kategori</p>
        </div>
        <div class="kartu kpi">
            <p class="kpi-label">Tersedia</p>
            <p class="kpi-angka teks-hijau"><?= $ringkas['Tersedia'] ?></p>
            <p class="kpi-ket">Siap dialokasikan</p>
        </div>
        <div class="kartu kpi" data-kpi-dialokasikan>
            <p class="kpi-label">Dialokasikan</p>
            <p class="kpi-angka teks-kuning"><?= $ringkas['Dialokasikan'] ?></p>
            <p class="kpi-ket">Dipesan proyek, belum diserahkan</p>
        </div>
        <div class="kartu kpi">
            <p class="kpi-label">Dipinjam</p>
            <p class="kpi-angka teks-biru"><?= $ringkas['Dipinjam'] ?></p>
            <p class="kpi-ket">Sedang di luar studio</p>
        </div>
        <div class="kartu kpi">
            <p class="kpi-label">Tidak tersedia</p>
            <p class="kpi-angka teks-merah"><?= $ringkas['Tidak Tersedia'] ?></p>
            <p class="kpi-ket">Maintenance, rusak, hilang, atau nonaktif<?= $hilang_ringkas['unit_hilang'] ? ' · <span class="teks-merah" data-kpi-unit-hilang>' . $hilang_ringkas['unit_hilang'] . ' hilang</span>' : '' ?></p>
        </div>
    </div>
<?php endif; ?>

<?= tab_bar(['unit' => 'Unit inventaris', 'eksternal' => 'Barang eksternal <span class="chip-angka">' . $ringkas_eks['alokasi_aktif'] . '</span>', 'insiden' => 'Insiden <span class="chip-angka">' . count($terbuka) . '</span>'], $tab, 'pages/perlengkapan.php') ?>

<?php if ($tab === 'eksternal'): ?>
    <?php
    $f_sumber = in_array(query('sumber'), ['Rental', 'Milik Kru'], true) ? query('sumber') : '';
    $f_status_eks = in_array(query('status'), ['Direncanakan', 'Dikonfirmasi', 'Dibatalkan'], true) ? query('status') : '';
    $kata_eks = query('q');
    $eks_tampil = array_values(array_filter($eksternal, function ($b) use ($f_sumber, $f_status_eks, $kata_eks) {
        $a = $b['alokasi'];
        return ($f_sumber === '' || $a['sumber'] === $f_sumber)
            && ($f_status_eks === '' || $a['status'] === $f_status_eks)
            && cocok($kata_eks, $a['nama_barang'], $b['kebutuhan']['nama'] ?? '', $b['kebutuhan']['acuan'] ?? '', $b['proyek']['kode'] ?? '', $b['proyek']['nama'] ?? '', $b['asal'], $a['kontak_vendor'] ?? '');
    }));
// Tampilan per proyek (FIX-04): kelompok dibentuk di PHP dari daftar yang sudah dibaca (kelompok_eksternal), tanpa query tambahan.
// Kelompok tujuan ?proyek=<id> (shortcut dari Persiapan/Dashboard, atau redirect sesudah aksi Rental) dibuka dan dituju.
    $f_proyek_mentah = query('proyek');
    $f_proyek = preg_match('/^\d{1,9}$/', $f_proyek_mentah) ? (int) $f_proyek_mentah : 0;
    $grup_eks = kelompok_eksternal($eks_tampil, $eksternal);
    $ada_tujuan = $f_proyek > 0 && in_array($f_proyek, array_column($grup_eks, 'proyek_id'), true);
    $saring_aktif = $f_sumber !== '' || $f_status_eks !== '' || $kata_eks !== '';
// Tanpa tujuan: semua kelompok terbuka bila saringan/pencarian aktif atau hanya ada satu kelompok; selain itu tertutup
// sehingga halaman menjadi ringkasan per proyek.
    $buka_semua = !$ada_tujuan && ($saring_aktif || count($grup_eks) === 1);
    $pesan_tujuan = '';
    if ($f_proyek_mentah !== '' && !$ada_tujuan) {
        $proyek_eks = $f_proyek > 0 ? array_values(array_filter($eksternal, fn ($b) => (int) $b['alokasi']['proyek_id'] === $f_proyek)) : [];
        $pesan_tujuan = $proyek_eks
            ? 'Barang eksternal ' . e($proyek_eks[0]['proyek']['kode'] ?? 'proyek ini') . ' tidak cocok dengan saringan yang dipakai. <a class="tautan-kecil" href="'
                . e(url('pages/perlengkapan.php?tab=eksternal&proyek=' . $f_proyek . '#eks-proyek-' . $f_proyek)) . '">Tampilkan semua barang proyek ini</a>'
            : 'Proyek yang dituju tidak ditemukan atau tidak memiliki barang Rental maupun Milik Kru.';
    }
    ?>
    <div class="grid-kpi">
        <?php $eks_di_proyek = count(array_filter($eksternal, fn ($bx) => isset($bx['serah']['keluar']) && !isset($bx['serah']['kembali']))); ?>
        <div class="kartu kpi">
            <p class="kpi-label">Alokasi eksternal</p>
            <p class="kpi-angka"><?= $ringkas_eks['alokasi_aktif'] ?></p>
            <p class="kpi-ket">baris tidak dibatalkan · <span data-kpi-eks-di-proyek><?= $eks_di_proyek ?></span> masih di proyek</p>
        </div>
        <div class="kartu kpi">
            <p class="kpi-label">Unit Rental</p>
            <p class="kpi-angka"><?= $ringkas_eks['unit_rental'] ?></p>
            <p class="kpi-ket">kuantitas barang dari vendor</p>
        </div>
        <div class="kartu kpi">
            <p class="kpi-label">Unit Milik Kru</p>
            <p class="kpi-angka"><?= $ringkas_eks['unit_kru'] ?></p>
            <p class="kpi-ket">kuantitas barang dibawa anggota tim</p>
        </div>
        <div class="kartu kpi">
            <p class="kpi-label">Masih direncanakan</p>
            <p class="kpi-angka<?= $ringkas_eks['direncanakan'] ? ' teks-kuning' : '' ?>"><?= $ringkas_eks['direncanakan'] ?></p>
            <p class="kpi-ket">baris alokasi · <?= $ringkas_eks['unit_direncanakan'] ?> unit belum dikonfirmasi</p>
        </div>
    </div>

    <form method="get" class="kartu saring" role="search">
        <input type="hidden" name="tab" value="eksternal">
        <?php if ($ada_tujuan): ?>
            <input type="hidden" name="proyek" value="<?= $f_proyek ?>">
        <?php endif; ?>
        <div class="bidang">
            <label for="saring-sumber">Sumber</label>
            <select id="saring-sumber" name="sumber" data-kirim-otomatis>
                <?= opsi(['Rental' => 'Rental', 'Milik Kru' => 'Milik Kru'], $f_sumber, 'Semua sumber') ?>
            </select>
        </div>
        <div class="bidang">
            <label for="saring-status-eks">Status alokasi</label>
            <select id="saring-status-eks" name="status" data-kirim-otomatis>
                <?= opsi(['Direncanakan' => 'Direncanakan', 'Dikonfirmasi' => 'Dikonfirmasi', 'Dibatalkan' => 'Dibatalkan'], $f_status_eks, 'Semua status') ?>
            </select>
        </div>
        <div class="bidang bidang-lebar">
            <label for="saring-cari-eks">Cari</label>
            <div class="cari cari-isi">
                <?= ikon('search', 16) ?>
                <input id="saring-cari-eks" type="search" name="q" value="<?= e($kata_eks) ?>" placeholder="Barang, proyek, vendor, atau pemilik">
            </div>
        </div>
        <?php if ($f_sumber !== '' || $f_status_eks !== '' || $kata_eks !== ''): ?>
            <a href="<?= e(url('pages/perlengkapan.php?tab=eksternal' . ($ada_tujuan ? '&proyek=' . $f_proyek : ''))) ?>" class="btn btn-sekunder btn-kecil saring-reset"><?= ikon('x', 16) ?><span>Reset</span></a>
        <?php endif; ?>
    </form>

    <section class="kartu">
        <div class="kartu-kepala">
            <div>
                <h2>Barang eksternal per proyek</h2>
                <p data-jumlah-eksternal><?= count($eks_tampil) ?> dari <?= count($eksternal) ?> alokasi ditampilkan dalam <?= count($grup_eks) ?> proyek. Dikonfirmasi berarti alokasi disepakati, belum berarti barang sudah diterima. Penerimaan, jatuh tempo, dan pengembalian Rental dicatat di kolom Sewa vendor.</p>
            </div>
        </div>
        <?php
        $sewa_hitung = ['Terlambat' => 0, 'Mendekati Jatuh Tempo' => 0, 'Tempo Vendor Lewat' => 0];
        foreach ($eksternal as $bx) {
            if ($bx['alokasi']['sumber'] === 'Rental') {
                $sx = info_rental($bx['alokasi'])['status_sewa'];
                if (isset($sewa_hitung[$sx])) {
                    $sewa_hitung[$sx]++;
                }
            }
        }
        $sewa_pesan = array_filter([
            $sewa_hitung['Terlambat'] ? $sewa_hitung['Terlambat'] . ' rental terlambat dikembalikan ke vendor' : '',
            $sewa_hitung['Mendekati Jatuh Tempo'] ? $sewa_hitung['Mendekati Jatuh Tempo'] . ' rental mendekati jatuh tempo (H-2)' : '',
            $sewa_hitung['Tempo Vendor Lewat'] ? $sewa_hitung['Tempo Vendor Lewat'] . ' rental lewat tempo vendor tetapi penerimaannya belum dicatat' : '',
        ]);
        ?>
        <?php if ($sewa_pesan): ?>
            <div class="pemberitahuan <?= $sewa_hitung['Terlambat'] ? 'pemberitahuan-error' : 'pemberitahuan-info' ?> pemberitahuan-kartu" role="status" data-peringatan-sewa><?= ikon('triangle-alert') ?><span><?= e(implode(' · ', $sewa_pesan)) ?>. Periksa penerimaan, perpanjang, atau kembalikan ke vendor.</span></div>
        <?php endif; ?>
        <?php if ($pesan_tujuan !== ''): ?>
            <div class="pemberitahuan pemberitahuan-info pemberitahuan-kartu" role="status" data-tujuan-tidak-ada><?= ikon('info') ?><span><?= $pesan_tujuan ?></span></div>
        <?php endif; ?>
        <?php if (!$eksternal): ?>
            <?= kosong('Belum ada barang eksternal', 'Barang Rental dan Milik Kru muncul otomatis setelah dialokasikan di proyek.') ?>
        <?php elseif (!$eks_tampil): ?>
            <?= kosong('Tidak ada barang eksternal yang cocok', 'Ubah saringan atau kata kunci pencarian.') ?>
        <?php endif; ?>
    </section>

    <?php if ($grup_eks): ?>
        <div class="eks-daftar" data-eks-daftar>
            <?php foreach ($grup_eks as $g): ?>
                <?php
                $pr = $g['proyek'];
                $gid = (int) $g['proyek_id'];
                $terbuka_g = $buka_semua || $gid === $f_proyek;
// Sesuai pola jadwal alokasi (batas persiapan s.d. selesai acara); periode baris hanya ditampilkan bila berbeda.
                $periode_g = $pr ? [substr($pr['deadline_persiapan'], 0, 10), substr($pr['selesai'], 0, 10)] : ['', ''];
                $unit_g = array_filter([
                    $g['unit_rental'] ? $g['unit_rental'] . ' unit Rental' : '',
                    $g['unit_kru'] ? $g['unit_kru'] . ' unit Milik Kru' : '',
                ]);
                ?>
                <section class="kartu eks-proyek" id="eks-proyek-<?= $gid ?>" data-eks-proyek="<?= $gid ?>"<?= $gid === $f_proyek ? ' data-eks-tujuan' : '' ?>>
                    <div class="eks-kepala">
                        <button type="button" class="eks-toggle" aria-expanded="<?= $terbuka_g ? 'true' : 'false' ?>" aria-controls="eks-isi-<?= $gid ?>" data-eks-toggle>
                            <span class="eks-panah" aria-hidden="true"><?= ikon('chevron-right', 18) ?></span>
                            <span class="eks-info">
                                <span class="eks-kode"><?= e($pr['kode'] ?? 'Proyek #' . $gid) ?><?= $pr ? ' · ' . badge($pr['status']) : '' ?><?= $g['sewa'] !== '' ? ' ' . badge($g['sewa']) : '' ?></span>
                                <span class="eks-nama"><?= e($pr['nama'] ?? 'Proyek tidak ditemukan') ?></span>
                                <?php if ($pr): ?>
                                    <span class="eks-ket">Acara <?= e(rentang_tgl(substr($pr['mulai'], 0, 10), substr($pr['selesai'], 0, 10))) ?> · barang dipakai <?= e(rentang_tgl($periode_g[0], $periode_g[1])) ?></span>
                                <?php endif; ?>
                                <span class="eks-ket" data-eks-ringkas><?= e($unit_g ? implode(' · ', $unit_g) : 'Tidak ada unit aktif') ?><?= $g['batal'] ? ' · ' . $g['batal'] . ' alokasi dibatalkan' : '' ?><?= count($g['item']) < $g['total'] ? ' · menampilkan ' . count($g['item']) . ' dari ' . $g['total'] . ' barang (saringan aktif)' : '' ?></span>
                            </span>
                        </button>
                        <?php if ($pr && boleh_lihat_proyek($pr, $pengguna)): ?>
                            <div class="eks-kepala-aksi">
                                <a href="<?= e(url('pages/proyek-detail.php?id=' . $gid . '&tab=persiapan')) ?>" class="btn btn-sekunder btn-kecil" data-buka-persiapan><?= ikon('list-checks', 16) ?><span>Buka persiapan</span></a>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="eks-isi" id="eks-isi-<?= $gid ?>"<?= $terbuka_g ? '' : ' hidden' ?>>
                        <div class="tabel-wrap">
                            <table class="tabel tabel-kartu tabel-eksternal">
                                <caption class="sr">Barang eksternal <?= e($pr['kode'] ?? '') ?></caption>
                                <thead>
                                    <tr>
                                        <th>Barang</th>
                                        <th class="angka">Jumlah</th>
                                        <th>Sumber</th>
                                        <th>Status</th>
                                        <th>Sewa vendor</th>
                                        <th><span class="sr">Aksi</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($g['item'] as $b): ?>
                                        <?php $a = $b['alokasi']; ?>
                                        <tr id="alokasi-<?= (int) $a['id'] ?>">
                                            <td data-label="Barang">
                                                <strong class="teks-pecah"><?= e($a['nama_barang'] !== '' ? $a['nama_barang'] : 'Belum dicatat') ?></strong>
                                                <div class="kecil redup">Untuk <?= e($b['kebutuhan'] ? judul_kebutuhan($b['kebutuhan']) : 'kebutuhan dihapus') ?></div>
                                                <?= [$a['tgl_mulai'], $a['tgl_selesai']] !== $periode_g ? '<div class="kecil">Pakai ' . e(rentang_tgl($a['tgl_mulai'], $a['tgl_selesai'])) . '</div>' : '' ?><?= $a['catatan'] !== '' ? '<div class="kecil redup teks-pecah" data-catatan>Catatan (teks bebas): ' . e($a['catatan']) . '</div>' : '' ?>
                                            </td>
                                            <td data-label="Jumlah" class="angka"><?= (int) $b['jumlah'] ?> unit</td>
                                            <td data-label="Sumber">
                                                <span class="sumber sumber-<?= e(strtolower(str_replace(' ', '-', $a['sumber']))) ?>"><?= ikon($a['sumber'] === 'Rental' ? 'truck' : 'user', 14) ?><?= e($a['sumber']) ?></span>
                                                <div class="kecil redup teks-pecah"><?= $a['sumber'] === 'Rental' ? 'Vendor' : 'Pemilik' ?>: <?= e($b['asal'] !== '' ? $b['asal'] : 'Belum dicatat') ?></div>
                                                <?= $a['sumber'] === 'Rental' && ($a['kontak_vendor'] ?? '') !== '' ? '<div class="kecil redup teks-pecah">Kontak: ' . e($a['kontak_vendor']) . '</div>' : '' ?>
                                            </td>
                                            <td data-label="Status"><?= badge_status_alokasi($a) ?>
                                                <div class="kecil" data-pemeriksaan>
                                                    <?php if ($a['status'] === 'Dibatalkan'): ?>
                                                        <span class="redup">—</span>
                                                    <?php elseif (isset($b['serah']['keluar'])): ?>
                                                        <?php $sr = $b['serah']; $trx_k = cari_transaksi($sr['trx_keluar'] ?? 0); $penuh = isset($sr['kembali']); $sebagian = !$penuh && ($sr['jumlah_kembali'] ?? 0) > 0; ?>
                                                        <div class="status-proyek" <?= $penuh ? 'data-kembali-proyek' : 'data-dipakai-proyek' ?>>
                                                            <?= $penuh ? badge('Sudah Kembali', 'Kembali dari proyek') : ($sebagian ? badge('Kembali Sebagian', 'Kembali sebagian') : badge('Sedang Keluar', 'Dipakai proyek')) ?>
                                                            <div class="saldo-proyek" data-saldo-proyek>Keluar <?= (int) ($sr['jumlah_keluar'] ?? $b['jumlah']) ?> · Kembali <?= (int) ($sr['jumlah_kembali'] ?? 0) ?> · Sisa <?= (int) ($sr['sisa'] ?? 0) ?></div>
                                                            <div class="redup">Keluar <?= e(tgl($sr['keluar'], 'singkat_jam')) ?> · <?= e($trx_k['kode'] ?? '?') ?><?= !empty($trx_k['penerima']) ? ' · diterima ' . e($trx_k['penerima']) : '' ?></div>
                                                            <?php if (($sr['jumlah_kembali'] ?? 0) > 0): ?>
                                                                <div class="redup">Kondisi kembali: <?= e(teks_kondisi($sr['kondisi_rincian'] ?? [])) ?><?= $penuh ? ' · ' . e(tgl($sr['kembali'], 'singkat_jam')) : '' ?></div>
                                                            <?php endif; ?>
                                                            <?php if ($penuh && $a['sumber'] === 'Milik Kru'): ?>
                                                                <div class="redup">Sudah kembali dari proyek.</div>
                                                            <?php endif; ?>
                                                        </div>
                                                    <?php elseif (!alokasi_bisa_diperiksa($a) && $a['sumber'] === 'Rental'): ?>
                                                        <?= $b['centang_tersimpan'] ? '<span class="redup">Centang lama belum berlaku</span>' : '' ?>
                                                    <?php elseif ($a['status'] !== 'Dikonfirmasi'): ?>
                                                        <span class="redup">Menunggu konfirmasi</span>
                                                    <?php elseif ($b['diperiksa_aktif']): ?>
                                                        <?= badge('Diperiksa Petugas') ?>
                                                    <?php elseif ($b['diperiksa']): ?>
                                                        <span class="redup">Pernah diperiksa (<?= $b['proyek_aktif'] ? 'sudah dikembalikan ke vendor' : 'proyek ditutup' ?>)</span>
                                                    <?php else: ?>
                                                        <span class="redup">Belum diperiksa</span>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                            <td data-label="Sewa vendor" data-sewa>
                                                <?php if ($a['sumber'] !== 'Rental'): ?>
                                                    <span class="kecil redup">Tidak berlaku (barang milik kru)</span>
                                                <?php elseif ($a['status'] === 'Dibatalkan'): ?>
                                                    <span class="kecil redup">—</span>
                                                <?php else: ?>
                                                    <?php $r = info_rental($a); $kirim = ['id' => $a['id'], 'proyek_id' => $a['proyek_id'], '_barang' => $a['nama_barang'] . ' · ' . $b['jumlah'] . ' unit · ' . ($pr['kode'] ?? '?'), '_vendor' => $a['vendor'], 'jumlah' => $b['jumlah'], '_jumlah' => $b['jumlah'] . ' unit']; ?>
                                                    <?= badge($r['status_sewa']) ?>
                                                    <div class="kecil">Jatuh tempo: <?= $r['jatuh_tempo'] ? e(tgl($r['jatuh_tempo'])) : 'Belum dicatat' ?><?= $r['jatuh_tempo'] && !$r['dikembalikan'] ? ' · ' . e($r['keterangan']) : '' ?></div>
                                                    <div class="kecil redup">Penerimaan: <?= $r['diterima'] ? 'diterima ' . e(tgl($a['diterima_pada'], 'singkat_jam')) . ' · ' . e($a['kondisi_terima'] ?? '') : 'belum diterima' ?></div>
                                                    <div class="kecil redup">Ke vendor: <?= $r['dikembalikan'] ? 'dikembalikan ' . e(tgl($a['dikembalikan_vendor_pada'], 'singkat_jam')) . ' · ' . e($a['kondisi_kembali_vendor'] ?? '') : 'belum dikembalikan' ?></div>
                                                    <?php if ($r['dipakai_proyek']): ?>
                                                        <div class="kecil teks-kuning" data-kunci-vendor>Masih dipakai proyek: <?= (int) ($b['serah']['sisa'] ?? 0) ?> dari <?= (int) ($b['serah']['jumlah_keluar'] ?? 0) ?> unit belum kembali. Kembalikan ke vendor baru bisa setelah seluruh unit kembali dari proyek.</div>
                                                    <?php elseif (isset($b['serah']['kembali']) && !$r['dikembalikan']): ?>
                                                        <div class="kecil" data-kewajiban-vendor>Sudah kembali dari proyek. Belum dikembalikan ke vendor; kewajiban vendor masih berjalan.</div>
                                                        <?php if (($b['serah']['kondisi_ringkas'] ?? 'Baik') !== 'Baik'): ?>
                                                            <div class="kecil teks-kuning" data-kondisi-proyek>Kembali dari proyek: <?= e(teks_kondisi($b['serah']['kondisi_rincian'] ?? [])) ?>. Periksa sebelum diserahkan ke vendor; status perbaikannya tidak tercatat di sini.</div>
                                                        <?php endif; ?>
                                                    <?php endif; ?>
                                                    <?php if (boleh('rental.kelola') && ($r['bisa_terima'] || $r['bisa_tempo'] || $r['bisa_kembali'])): ?>
                                                        <div class="aksi-rental">
                                                            <?php if ($r['bisa_terima']): ?>
                                                                <?= tombol_modal('dialog-terima-rental', 'Catat barang sewa', $kirim + ['waktu' => waktu_input(sekarang()), 'kondisi' => 'Baik'], 'package', 'btn btn-kecil') ?>
                                                            <?php endif; ?>
                                                            <?php if ($r['bisa_kembali']): ?>
                                                                <?php
                                                                $info_proyek = isset($b['serah']['kembali'])
                                                                    ? 'Sudah kembali seluruhnya dari proyek ' . ($pr['kode'] ?? '?') . ' pada ' . tgl($b['serah']['kembali'], 'singkat_jam') . ': ' . teks_kondisi($b['serah']['kondisi_rincian'] ?? []) . '.' . (($b['serah']['kondisi_ringkas'] ?? 'Baik') !== 'Baik' ? ' Kondisi itu belum tentu sudah diperbaiki; periksa sebelum diserahkan ke vendor.' : '')
                                                                    : 'Rental ini tidak tercatat keluar ke proyek melalui Serah Terima.';
                                                                ?>
                                                                <?= tombol_modal('dialog-kembali-vendor', 'Kembalikan ke vendor', $kirim + ['waktu' => waktu_input(sekarang()), 'kondisi' => isset($b['serah']['kembali']) ? ($b['serah']['kondisi_ringkas'] ?: 'Baik') : 'Baik', '_proyek' => $info_proyek], 'truck', 'btn btn-kecil') ?>
                                                            <?php endif; ?>
                                                            <?php if ($r['bisa_tempo'] && $r['jatuh_tempo']): ?>
                                                                <?= tombol_modal('dialog-perpanjang-rental', 'Perpanjang', $kirim + ['_tempo_lama' => tgl($r['jatuh_tempo'], 'panjang'), 'jatuh_tempo' => date('Y-m-d', strtotime($r['jatuh_tempo'] . ' +1 day'))], 'calendar-days', 'btn btn-sekunder btn-kecil') ?>
                                                            <?php elseif ($r['bisa_tempo']): ?>
                                                                <?= tombol_modal('dialog-atur-tempo', 'Atur jatuh tempo', $kirim + ['sewa_mulai' => $a['tgl_mulai'], 'kontak_vendor' => $a['kontak_vendor'] ?? ''], 'calendar-days', 'btn btn-sekunder btn-kecil') ?>
                                                            <?php endif; ?>
                                                        </div>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                            </td>
                                            <td class="kolom-aksi"><?php if ($pr): ?><a href="<?= e(url('pages/proyek-detail.php?id=' . $gid . '&tab=kebutuhan#alokasi-' . (int) $a['id'])) ?>" class="tombol-ikon tombol-ikon-kecil" aria-label="Lihat alokasi <?= e(nama_barang_alokasi($a)) ?> di Kebutuhan &amp; Alokasi <?= e($pr['kode']) ?>" title="Lihat di Kebutuhan &amp; Alokasi"><?= ikon('chevron-right', 16) ?></a><?php endif; ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
<?php endif; ?>

<?php if ($tab === 'unit'): ?>
    <?php
    $f_kategori = query('kategori');
    $f_status = query('status');
    $f_kondisi = in_array(query('kondisi'), daftar_kondisi_unit(), true) ? query('kondisi') : '';
    $kata = query('q');
    $unit_tampil = array_filter(semua_perlengkapan(), function ($u) use ($f_kategori, $f_status, $f_kondisi, $kata) {
        return ($f_kategori === '' || (string) $u['kategori_id'] === $f_kategori)
            && ($f_status === '' || status_pemakaian($u) === $f_status)
            && ($f_kondisi === '' || $u['kondisi'] === $f_kondisi)
            && cocok($kata, $u['kode_unit'], $u['nama'], $u['merek']);
    });
    ?>
    <form method="get" class="kartu saring" role="search">
        <input type="hidden" name="tab" value="unit">
        <div class="bidang">
            <label for="saring-kategori">Kategori</label>
            <select id="saring-kategori" name="kategori" data-kirim-otomatis>
                <?= opsi(opsi_kategori(), $f_kategori, 'Semua kategori') ?>
            </select>
        </div>
        <div class="bidang">
            <label for="saring-status">Pemakaian</label>
            <select id="saring-status" name="status" data-kirim-otomatis>
                <?= opsi(['Tersedia' => 'Tersedia', 'Dialokasikan' => 'Dialokasikan', 'Dipinjam' => 'Dipinjam', 'Tidak Tersedia' => 'Tidak tersedia'], $f_status, 'Semua status') ?>
            </select>
        </div>
        <div class="bidang">
            <label for="saring-kondisi">Kondisi</label>
            <select id="saring-kondisi" name="kondisi" data-kirim-otomatis>
                <?= opsi(array_combine(daftar_kondisi_unit(), daftar_kondisi_unit()), $f_kondisi, 'Semua kondisi') ?>
            </select>
        </div>
        <div class="bidang bidang-lebar">
            <label for="saring-cari">Cari</label>
            <div class="cari cari-isi">
                <?= ikon('search', 16) ?>
                <input id="saring-cari" type="search" name="q" value="<?= e($kata) ?>" placeholder="Kode, model, atau merek">
            </div>
        </div>
        <?php if ($f_kategori !== '' || $f_status !== '' || $f_kondisi !== '' || $kata !== ''): ?>
            <a href="<?= e(url('pages/perlengkapan.php')) ?>" class="btn btn-sekunder btn-kecil saring-reset"><?= ikon('x', 16) ?><span>Reset</span></a>
        <?php endif; ?>
    </form>

    <?php if (!$unit_tampil): ?>
        <section class="kartu"><?= kosong('Tidak ada unit yang cocok', 'Ubah saringan atau kata kunci pencarian.') ?></section>
    <?php else: ?>
        <?php
        // Semua kategori: satu accordion per kategori (pola yang sama dengan Barang eksternal), tertutup kecuali sedang mencari.
        // Satu kategori dipilih: tabelnya langsung tampil tanpa kepala, karena nama kategorinya sudah terlihat di saringan.
        $per_kategori = $f_kategori === '';
        $terbuka_kat = $kata !== '';
        $isi_ket = fn (array $k) => e($k['awal']) . ($k['proyek_id'] !== null ? nama_proyek_tertaut($k['proyek_id'], $pengguna, 'kebutuhan') : '') . e($k['akhir']);
        ?>
        <div class="eks-daftar">
            <?php foreach (semua_kategori() as $kat): ?>
                <?php $unit_kat = array_filter($unit_tampil, fn ($u) => (int) $u['kategori_id'] === (int) $kat['id']); ?>
                <?php if (!$unit_kat) { continue; } ?>
                <?php usort($unit_kat, fn ($a, $b) => strcmp($a['kode_unit'], $b['kode_unit'])); ?>
                <section class="kartu" data-unit-kategori="<?= (int) $kat['id'] ?>">
                    <?php if ($per_kategori): ?>
                        <h2 class="eks-kepala">
                            <button type="button" class="eks-toggle" aria-expanded="<?= $terbuka_kat ? 'true' : 'false' ?>" aria-controls="unit-isi-<?= (int) $kat['id'] ?>" data-eks-toggle>
                                <span class="eks-panah" aria-hidden="true"><?= ikon('chevron-right', 18) ?></span>
                                <span class="eks-info">
                                    <span class="eks-nama"><?= e($kat['nama']) ?></span>
                                    <span class="eks-ket"><?= e($kat['kode_awalan']) ?> · <?= count($unit_kat) ?> unit · <?= e($kat['deskripsi']) ?></span>
                                </span>
                            </button>
                        </h2>
                    <?php endif; ?>
                    <div class="<?= $per_kategori ? 'eks-isi' : 'isi-tanpa-kepala' ?>" id="unit-isi-<?= (int) $kat['id'] ?>"<?= $per_kategori && !$terbuka_kat ? ' hidden' : '' ?>>
                        <div class="tabel-wrap">
                            <table class="tabel tabel-kartu">
                                <caption class="sr">Unit <?= e($kat['nama']) ?></caption>
                                <thead>
                                    <tr>
                                        <th>Unit</th>
                                        <th>Kondisi</th>
                                        <th>Pemakaian</th>
                                        <?= $kelola ? '<th><span class="sr">Aksi</span></th>' : '' ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($unit_kat as $u): ?>
                                        <?php
                                        $status = status_pemakaian($u);
                                        $ket = keterangan_status_unit((int) $u['id']);
                                        ?>
                                        <tr>
                                            <td data-label="Unit">
                                                <strong><?= e($u['kode_unit']) ?></strong> <?= $u['status_aktif'] !== 'Aktif' ? badge('Nonaktif') : '' ?>
                                                <div class="kecil redup"><?= e($u['nama']) ?> · <?= e($u['merek']) ?><?= $u['catatan'] !== '' ? ' · ' . e($u['catatan']) : '' ?></div>
                                            </td>
                                            <td data-label="Kondisi"><?= badge($u['kondisi']) ?></td>
                                            <td data-label="Pemakaian">
                                                <?= badge($status) ?>
                                                <?php if ($ket['utama']): ?>
                                                    <div class="kecil <?= $ket['hilang'] ? 'teks-merah' : 'redup' ?> teks-pecah" data-unit-di-proyek><?= $isi_ket($ket['utama']) ?><?php if ($ket['hilang']): ?> · <a class="tautan-kecil" href="<?= e(url('pages/perlengkapan.php?tab=insiden#insiden-' . (int) $ket['hilang']['id'])) ?>">Lihat laporan</a><?php endif; ?></div>
                                                <?php endif; ?>
                                                <?php foreach ($ket['lain'] as $baris_lain): ?>
                                                    <div class="kecil teks-kuning teks-pecah" data-unit-konflik><?= $isi_ket($baris_lain) ?></div>
                                                <?php endforeach; ?>
                                                <?php if ($ket['konflik']): ?>
                                                    <div class="kecil teks-kuning" data-unit-konflik-catatan>Data lama: unit terikat lebih dari satu proyek. Batalkan atau ganti alokasi yang tidak dipakai.</div>
                                                <?php endif; ?>
                                            </td>
                                            <?php if ($kelola): ?>
                                                <td class="kolom-aksi">
                                                    <div class="aksi-baris">
                                                        <?= tombol_ikon_modal('dialog-unit', 'Ubah ' . $u['kode_unit'], ['id' => $u['id'], 'kategori_id' => $u['kategori_id'], 'nama' => $u['nama'], 'merek' => $u['merek'], 'kondisi' => $u['kondisi'], 'status_aktif' => $u['status_aktif'], 'catatan' => $u['catatan'], '_judul' => 'Ubah ' . $u['kode_unit']], 'pencil') ?>
                                                        <?= tombol_konfirmasi(['label' => 'Hapus ' . $u['kode_unit'], 'ikon' => 'trash-2', 'hanya_ikon' => true, 'aksi' => 'hapus_unit', 'id' => $u['id'], 'judul' => 'Hapus ' . $u['kode_unit'] . '?', 'pesan' => 'Unit inventaris tidak dihapus permanen agar riwayat alokasi, serah terima, dan insidennya tetap utuh. Unit yang tidak dipakai lagi sebaiknya dinonaktifkan.', 'tombol' => 'Hapus unit']) ?>
                                                    </div>
                                                </td>
                                            <?php endif; ?>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
<?php endif; ?>

<?php if ($tab === 'insiden'): ?>
    <?php $insiden = daftar_insiden(); ?>
    <section class="kartu">
        <div class="kartu-kepala">
            <div>
                <h2>Laporan insiden</h2>
                <p><?= count($terbuka) ?> terbuka dari <?= count($insiden) ?> laporan<?= $hilang_ringkas['ditangani'] + $hilang_ringkas['diselesaikan'] ? ' · kehilangan: ' . $hilang_ringkas['ditangani'] . ' ditangani, ' . $hilang_ringkas['diselesaikan'] . ' diselesaikan tanpa barang' : '' ?>. Insiden untuk unit inventaris Studio, termasuk yang tercatat otomatis saat pengembalian dan kehilangan yang dicatat di Serah Terima. Kondisi barang Rental dan Milik Kru tidak dikelola sebagai insiden; lihat Barang eksternal atau Serah Terima.</p>
            </div>
        </div>
        <?php if (!$insiden): ?>
            <?= kosong('Belum ada insiden', 'Laporan kerusakan atau masalah teknis akan muncul di sini.') ?>
        <?php else: ?>
            <div class="tabel-wrap">
                <table class="tabel tabel-kartu">
                    <thead>
                        <tr>
                            <th>Insiden</th>
                            <th>Unit</th>
                            <th>Deskripsi</th>
                            <th>Status</th>
                            <?= boleh('insiden.kelola') ? '<th><span class="sr">Aksi</span></th>' : '' ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($insiden as $i): ?>
                            <?php $u = cari_perlengkapan((int) $i['perlengkapan_id']); $p = $i['proyek_id'] ? cari_proyek((int) $i['proyek_id']) : null; $hilang_i = $i['jenis'] === 'Hilang'; ?>
                            <tr id="insiden-<?= (int) $i['id'] ?>"<?= $hilang_i ? ' data-insiden-hilang' : '' ?>>
                                <td data-label="Insiden">
                                    <strong><?= e($i['kode']) ?></strong>
                                    <div class="kecil redup"><?= e($i['jenis']) ?> · <?= e(tgl($i['waktu'], 'singkat_jam')) ?></div>
                                </td>
                                <td data-label="Unit">
                                    <?= e(label_unit($u)) ?>
                                    <div class="kecil redup"><?= $p ? e($p['kode']) . ' · ' : '' ?>dilapor <?= e(nama_pengguna($i['pelapor_id'])) ?></div>
                                </td>
                                <td data-label="Deskripsi" class="sel-teks"><?= e($i['deskripsi']) ?></td>
                                <td data-label="Status"><?= badge($i['status']) ?><?php if ($hilang_i && $i['hasil'] !== null): ?><?= badge($i['hasil'] === 'Ditemukan' ? 'Ditemukan' : 'Hilang', $i['hasil'] === 'Ditemukan' ? 'Ditemukan' : 'Tidak ditemukan') ?><?php endif; ?>
                                    <?php if ($i['diselesaikan_pada']): ?>
                                        <div class="kecil redup">Diselesaikan <?= e(nama_pengguna($i['diselesaikan_oleh'])) ?> · <?= e(tgl($i['diselesaikan_pada'], 'singkat_jam')) ?></div>
                                    <?php endif; ?>
                                    <?php if ($i['catatan_selesai'] !== ''): ?>
                                        <div class="kecil redup sel-teks"><?= e($i['catatan_selesai']) ?></div>
                                    <?php endif; ?>
                                    <?php if ($hilang_i && $i['hasil'] === 'Tidak Ditemukan' && $i['alokasi_id'] && (serah_alokasi((int) $i['alokasi_id'])['sisa'] ?? 1) === 0): ?>
                                        <div class="kecil teks-hijau">Barang kemudian ditemukan · unit kini <?= e($u['kondisi']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <?php if (boleh('insiden.kelola')): ?>
                                    <td class="kolom-aksi">
                                        <div class="aksi-baris">
                                            <?php if ($i['status'] === 'Dilaporkan'): ?>
                                                <?= tombol_konfirmasi(['label' => 'Tangani', 'ikon' => 'wrench', 'aksi' => 'tangani_insiden', 'id' => $i['id'], 'judul' => 'Tangani ' . $i['kode'] . '?', 'pesan' => label_unit($u) . ' sedang diperbaiki atau diservis.', 'tombol' => 'Tandai ditangani', 'aman' => true]) ?>
                                            <?php endif; ?>
                                            <?php if ($hilang_i): ?>
                                                <?php $isi_k = ['id' => $i['id'], 'catatan' => ''] + teks_dialog_kehilangan($i); ?>
                                                <?php if (bisa_pulihkan_kehilangan($i) && boleh('kehilangan.pulihkan')): ?>
                                                    <?= tombol_modal('dialog-pulihkan-kehilangan', 'Barang ditemukan', $isi_k + ['kondisi' => '', 'waktu' => waktu_input(sekarang())], 'package', 'btn btn-sekunder btn-kecil') ?>
                                                <?php endif; ?>
                                                <?php if ($i['status'] !== 'Selesai' && boleh('kehilangan.selesaikan')): ?>
                                                    <?= tombol_modal('dialog-selesaikan-kehilangan', 'Selesaikan kehilangan', $isi_k, 'ban', 'btn btn-sekunder btn-kecil') ?>
                                                <?php endif; ?>
                                            <?php elseif ($i['status'] !== 'Selesai'): ?>
                                                <?= tombol_modal('dialog-selesai-insiden', 'Selesai', ['id' => $i['id'], '_judul' => 'Selesaikan ' . $i['kode'], '_sub' => label_unit($u) . ' · kondisi sekarang ' . ($u['kondisi'] ?? '—')], 'check', 'btn btn-sekunder btn-kecil') ?>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php
if ($kelola) {
    require ROOT . '/partials/modal_perlengkapan.php';
}
if (boleh('insiden.kelola')) {
    require ROOT . '/partials/modal_insiden.php';
}
if (boleh('rental.kelola') && $tab === 'eksternal') {
    require ROOT . '/partials/modal_rental.php';
}
?>
<?php require ROOT . '/includes/layout_foot.php'; ?>
