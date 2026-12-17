<?php
defined('ROOT') || exit;

// Calon kru (opsi_kru(): User/Kru yang Aktif, urut nama), tanpa PIC dan kru yang sudah
// tergabung. Pencarian nama dan hitungan pilihan berjalan di browser (assets/js/app.js, data-pilih-anggota) tanpa request
// ke database; daftar final tetap divalidasi server (tambah_kru_banyak).
$sudah_anggota = array_map(fn ($a) => (int) $a['pengguna_id'], $anggota);
$calon = [];
foreach (array_keys(opsi_kru()) as $id_calon) {
    $u = cari_pengguna($id_calon);
    if ($u && !in_array((int) $u['id'], $sudah_anggota, true)) {
        $calon[] = $u;
    }
}
// Pilihan dari kiriman yang ditolak dipulihkan, hanya untuk calon yang masih ada di daftar.
$terpilih = array_values(array_intersect(lama_daftar('pengguna_id'), array_map(fn ($u) => (string) $u['id'], $calon)));
?>
<?= dialog_buka('dialog-anggota', 'Tambah anggota tim', 'Pilih satu atau beberapa anggota untuk ditambahkan sebagai kru proyek. PIC diganti melalui Ubah proyek.') ?>
<input type="hidden" name="aksi" value="tambah_anggota">
<?php if (!$calon): ?>
    <?= pesan_galat('pengguna_id') ?>
    <p class="redup">Semua User/Kru aktif sudah tergabung di proyek ini.</p>
<?php else: ?>
    <div class="pilih-anggota" data-pilih-anggota>
        <div class="bidang">
            <input id="anggota-cari" type="search" placeholder="Cari berdasarkan nama..." autocomplete="off" aria-label="Cari anggota berdasarkan nama" aria-controls="anggota-daftar" data-cari-anggota>
        </div>
        <fieldset class="bidang">
            <legend class="pilih-anggota-kepala"><span>Pilih kru</span> <span class="redup" data-jumlah-terpilih aria-live="polite"><?= count($terpilih) ?> dipilih</span></legend>
            <?= pesan_galat('pengguna_id') ?>
            <ul class="ceklist daftar-pilih-anggota" id="anggota-daftar">
                <?php foreach ($calon as $u): ?>
                    <li data-nama="<?= e(mb_strtolower($u['nama'])) ?>">
                        <label class="ceklist-item">
                            <input type="checkbox" name="pengguna_id[]" value="<?= (int) $u['id'] ?>"<?= in_array((string) $u['id'], $terpilih, true) ? ' checked' : '' ?><?= attr_galat('pengguna_id') ?>>
                            <span class="ceklist-kotak" aria-hidden="true"><?= ikon('check', 14) ?></span>
                            <span class="daftar-utama"><span class="daftar-judul"><?= e($u['nama']) ?></span><span class="daftar-sub"><?= e($u['jenis_anggota']) ?></span></span>
                        </label>
                    </li>
                <?php endforeach; ?>
            </ul>
            <p class="redup pilih-anggota-kosong" data-cari-kosong hidden>Tidak ada anggota dengan nama tersebut.</p>
        </fieldset>
    </div>
<?php endif; ?>
<?= dialog_tutup($terpilih ? 'Tambah ' . count($terpilih) . ' anggota' : 'Tambah anggota', 'btn', ' data-tombol-anggota' . ($calon ? '' : ' disabled')) ?>
