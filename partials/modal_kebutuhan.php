<?php
defined('ROOT') || exit;

$opsi_preset = [];
foreach (semua_preset() as $preset_opsi) {
    $opsi_preset[$preset_opsi['id']] = $preset_opsi['nama'] . ' · ' . count(item_preset($preset_opsi['id'])) . ' item';
}
// Model perlengkapan = nama model unit Studio aktif per kategori (model_per_kategori(), DISTINCT). Daftarnya dikirim sekali
// sebagai JSON (data-model); assets/js/app.js (susunModel) menyaring opsi sesuai kategori tanpa reload. Opsi awal di bawah
// dirender server untuk kategori yang sedang terisi (form dibuka ulang sesudah galat validasi).
// Model historis/di luar inventaris yang tersimpan (data-awal + data-awal-kategori) tetap jadi opsi selama kategorinya sama,
// sehingga tidak hilang saat form ubah dibuka atau disimpan tanpa diganti.
$model_kategori = model_per_kategori();
$kategori_form = lama('kategori_id');
$acuan_form = lama('acuan');
$opsi_model = [];
foreach ($model_kategori[(int) $kategori_form] ?? [] as $model) {
    $opsi_model[$model] = $model;
}
if ($acuan_form !== '' && !isset($opsi_model[$acuan_form])) {
    $opsi_model[$acuan_form] = $acuan_form . ' (di luar inventaris)';
}
?>
<?= dialog_buka('dialog-kebutuhan', lama('id') !== '' ? 'Ubah kebutuhan' : 'Tambah kebutuhan', 'Barang yang dibutuhkan proyek, sebelum dialokasikan.') ?>
<input type="hidden" name="aksi" value="simpan_kebutuhan">
<input type="hidden" name="id" value="<?= e(lama('id')) ?>">
<div class="bidang">
    <label for="kebutuhan-kategori">Kategori</label>
    <select id="kebutuhan-kategori" name="kategori_id"<?= attr_galat('kategori_id') ?>>
        <?= opsi(opsi_kategori(), $kategori_form, 'Pilih kategori') ?>
    </select>
    <?= pesan_galat('kategori_id') ?>
</div>
<div class="bidang">
    <label for="kebutuhan-acuan">Model perlengkapan <span class="redup">(opsional)</span></label>
    <select id="kebutuhan-acuan" name="acuan" data-model="<?= e(json_encode((object) $model_kategori, JSON_UNESCAPED_UNICODE)) ?>" data-model-kategori="kategori_id"
        data-awal="<?= e($acuan_form) ?>" data-awal-kategori="<?= e($kategori_form) ?>"<?= $kategori_form === '' ? ' disabled' : '' ?><?= attr_galat('acuan') ?>>
        <?= $kategori_form === '' ? '<option value="">Pilih kategori terlebih dahulu</option>' : opsi($opsi_model, $acuan_form, 'Model bebas') ?>
    </select>
    <p class="petunjuk">Acuan bagi petugas saat memilih unit. Pilih Model bebas jika model apa pun dari kategori ini bisa dipakai.</p>
    <?= pesan_galat('acuan') ?>
</div>
<div class="bidang">
    <label for="kebutuhan-jumlah">Jumlah</label>
    <input id="kebutuhan-jumlah" name="jumlah" type="number" min="1" max="50" value="<?= e(lama('jumlah', '1')) ?>" data-bawaan="1"<?= attr_galat('jumlah') ?>>
    <?= pesan_galat('jumlah') ?>
</div>
<?= dialog_tutup('Simpan kebutuhan') ?>

<?= dialog_buka('dialog-isi-preset', 'Isi dari preset', 'Kebutuhan dari preset ditambahkan ke proyek ini. Item yang modelnya sudah ada dilewati.') ?>
<input type="hidden" name="aksi" value="isi_preset">
<div class="bidang">
    <label for="isi-preset">Preset</label>
    <select id="isi-preset" name="preset_id"<?= attr_galat('preset_id') ?>>
        <?= opsi($opsi_preset, lama('preset_id'), 'Pilih preset') ?>
    </select>
    <?= pesan_galat('preset_id') ?>
</div>
<?= dialog_tutup('Tambahkan ke kebutuhan') ?>
