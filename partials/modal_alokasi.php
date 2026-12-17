<?php
defined('ROOT') || exit;

$id_dialog = 'dialog-alokasi-' . $kd['id'];
$milik_dialog = modal_awal() === $id_dialog;
$nilai = fn (string $kunci, string $bawaan = '') => $milik_dialog ? lama($kunci, $bawaan) : $bawaan;
$galat_di = fn (string $kunci) => $milik_dialog ? pesan_galat($kunci) : '';
$attr_di = fn (string $kunci) => $milik_dialog ? attr_galat($kunci) : '';

// FIX-05: hanya unit yang lolos aturan yang sama dengan server (cek_unit_untuk_proyek); unit lain tidak ditampilkan.
$unit_kategori = kandidat_unit_alokasi($kd, $proyek);
$opsi_pemilik = [];
foreach ($anggota as $a) {
    $opsi_pemilik[$a['pengguna']['id']] = $a['pengguna']['nama'];
}
$sumber_pilih = $nilai('sumber', 'Studio');
$sisa = pemenuhan_kebutuhan($kd)['sisa'];
?>
<?= dialog_buka($id_dialog, 'Alokasi: ' . judul_kebutuhan($kd), keterangan_kebutuhan($kd) . ' · butuh ' . $kd['jumlah'] . ' · tersisa ' . $sisa, 'dialog dialog-lebar') ?>
<input type="hidden" name="aksi" value="tambah_alokasi">
<input type="hidden" name="kebutuhan_id" value="<?= (int) $kd['id'] ?>">
<fieldset class="bidang">
    <legend>Sumber barang</legend>
    <div class="pilihan-sumber">
        <?php foreach (['Studio' => ['camera', 'Unit inventaris studio'], 'Rental' => ['truck', 'Sewa dari vendor luar'], 'Milik Kru' => ['user', 'Dibawa anggota tim']] as $sumber => [$ikon_sumber, $ket_sumber]): ?>
            <label class="pil">
                <input type="radio" name="sumber" value="<?= e($sumber) ?>" data-bawaan="Studio"<?= $sumber_pilih === $sumber ? ' checked' : '' ?>>
                <span class="pil-isi"><?= ikon($ikon_sumber, 18) ?><span><strong><?= e($sumber) ?></strong><span class="kecil redup"><?= e($ket_sumber) ?></span></span></span>
            </label>
        <?php endforeach; ?>
    </div>
</fieldset>
<div class="bidang" data-saat="sumber=Studio">
    <label for="<?= e($id_dialog) ?>-unit">Unit inventaris</label>
    <select id="<?= e($id_dialog) ?>-unit" name="perlengkapan_id"<?= $attr_di('perlengkapan_id') ?><?= $unit_kategori ? '' : ' aria-describedby="' . e($id_dialog) . '-unit-kosong"' ?>>
        <option value=""><?= $unit_kategori ? 'Pilih unit' : 'Tidak ada unit tersedia' ?></option>
        <?php foreach ($unit_kategori as $unit): ?>
            <option value="<?= (int) $unit['id'] ?>"<?= $nilai('perlengkapan_id') === (string) $unit['id'] ? ' selected' : '' ?>><?= e(label_unit($unit)) ?></option>
        <?php endforeach; ?>
    </select>
    <?= $galat_di('perlengkapan_id') ?>
    <?php if ($unit_kategori): ?>
        <p class="petunjuk">Hanya unit <?= e(nama_kategori($kd['kategori_id'])) ?> yang aktif, berkondisi Baik, dan belum dialokasikan atau dipinjam.</p>
    <?php else: ?>
        <p class="petunjuk teks-kuning" id="<?= e($id_dialog) ?>-unit-kosong" data-unit-kosong>Tidak ada unit Studio yang tersedia untuk dialokasikan. Kebutuhan ini tetap bisa dipenuhi dengan Rental atau Milik Kru.</p>
    <?php endif; ?>
</div>
<div class="baris-bidang" data-saat="sumber=Rental|Milik Kru">
    <div class="bidang">
        <label for="<?= e($id_dialog) ?>-barang">Nama barang</label>
        <input id="<?= e($id_dialog) ?>-barang" name="nama_barang" type="text" maxlength="60" value="<?= e($nilai('nama_barang', $kd['acuan'])) ?>" data-bawaan="<?= e($kd['acuan']) ?>"<?= $attr_di('nama_barang') ?>>
        <?= $galat_di('nama_barang') ?>
    </div>
    <div class="bidang">
        <label for="<?= e($id_dialog) ?>-jumlah">Jumlah</label>
        <input id="<?= e($id_dialog) ?>-jumlah" name="jumlah" type="number" min="1" max="<?= (int) $sisa ?>" step="1" value="<?= e($nilai('jumlah', '1')) ?>" data-bawaan="1"<?= $attr_di('jumlah') ?>>
        <?= $galat_di('jumlah') ?>
        <p class="petunjuk">Maksimal <?= (int) $sisa ?> sesuai sisa kebutuhan. Unit studio selalu dihitung satu per alokasi.</p>
    </div>
    <div class="bidang" data-saat="sumber=Rental">
        <label for="<?= e($id_dialog) ?>-vendor">Vendor rental</label>
        <input id="<?= e($id_dialog) ?>-vendor" name="vendor" type="text" maxlength="60" value="<?= e($nilai('vendor')) ?>" placeholder="Contoh: Rental Kamera Malang"<?= $attr_di('vendor') ?>>
        <?= $galat_di('vendor') ?>
    </div>
    <div class="bidang" data-saat="sumber=Milik Kru">
        <label for="<?= e($id_dialog) ?>-pemilik">Pemilik barang</label>
        <select id="<?= e($id_dialog) ?>-pemilik" name="pemilik_id"<?= $attr_di('pemilik_id') ?>>
            <?= opsi($opsi_pemilik, $nilai('pemilik_id'), $opsi_pemilik ? 'Pilih anggota tim' : 'Belum ada anggota tim') ?>
        </select>
        <?= $galat_di('pemilik_id') ?>
    </div>
</div>
<div class="baris-bidang">
    <div class="bidang">
        <label for="<?= e($id_dialog) ?>-status">Status</label>
        <select id="<?= e($id_dialog) ?>-status" name="status" data-bawaan="Dikonfirmasi">
            <?= opsi(['Dikonfirmasi' => 'Dikonfirmasi', 'Direncanakan' => 'Direncanakan (menunggu)'], $nilai('status', 'Dikonfirmasi')) ?>
        </select>
        <?= $galat_di('status') ?>
        <p class="petunjuk" data-saat="sumber=Rental">Pilih Direncanakan jika vendor belum mengonfirmasi.</p>
    </div>
    <div class="bidang">
        <label for="<?= e($id_dialog) ?>-catatan">Catatan <span class="redup">(opsional)</span></label>
        <input id="<?= e($id_dialog) ?>-catatan" name="catatan" type="text" maxlength="120" value="<?= e($nilai('catatan')) ?>">
    </div>
</div>
<p class="kecil redup">Periode pemakaian otomatis <?= e(rentang_tgl(...rentang_alokasi($proyek))) ?>, dari hari persiapan sampai acara selesai.</p>
<?= dialog_tutup('Simpan alokasi') ?>
