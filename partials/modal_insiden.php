<?php
defined('ROOT') || exit;

$opsi_unit = [];
foreach (semua_perlengkapan() as $u) {
    if ($u['kondisi'] === 'Hilang') {
        continue; // FIX-06: unit hilang tidak bisa diperiksa; kerusakan dilaporkan setelah barangnya ditemukan.
    }
    $opsi_unit[$u['id']] = label_unit($u) . ' · ' . $u['kondisi'];
}
$opsi_proyek_insiden = [];
foreach (urutkan_proyek(array_values(semua_proyek())) as $p) {
    $opsi_proyek_insiden[$p['id']] = $p['kode'] . ' · ' . $p['nama'];
}
?>
<?= dialog_buka('dialog-insiden', 'Laporkan insiden', 'Kerusakan atau masalah teknis pada unit studio.') ?>
<input type="hidden" name="aksi" value="lapor_insiden">
<div class="bidang">
    <label for="insiden-unit">Unit</label>
    <select id="insiden-unit" name="perlengkapan_id"<?= attr_galat('perlengkapan_id') ?>>
        <?= opsi($opsi_unit, lama('perlengkapan_id'), 'Pilih unit') ?>
    </select>
    <?= pesan_galat('perlengkapan_id') ?>
</div>
<div class="baris-bidang">
    <div class="bidang">
        <label for="insiden-jenis">Jenis</label>
        <select id="insiden-jenis" name="jenis" data-bawaan="Rusak"<?= attr_galat('jenis') ?>>
            <?= opsi(['Rusak' => 'Rusak', 'Masalah Teknis' => 'Masalah teknis'], lama('jenis', 'Rusak')) ?>
        </select>
    </div>
    <div class="bidang">
        <label for="insiden-kondisi">Ubah kondisi unit jadi</label>
        <select id="insiden-kondisi" name="kondisi" data-bawaan="Maintenance"<?= attr_galat('kondisi') ?>>
            <?= opsi(['Maintenance' => 'Maintenance', 'Rusak' => 'Rusak'], lama('kondisi', 'Maintenance')) ?>
        </select>
        <?= pesan_galat('kondisi') ?>
    </div>
</div>
<div class="bidang">
    <label for="insiden-proyek">Terjadi di proyek <span class="redup">(opsional)</span></label>
    <select id="insiden-proyek" name="proyek_id"<?= attr_galat('proyek_id') ?>>
        <?= opsi($opsi_proyek_insiden, lama('proyek_id'), 'Tidak terkait proyek') ?>
    </select>
    <?= pesan_galat('proyek_id') ?>
</div>
<div class="bidang">
    <label for="insiden-deskripsi">Deskripsi</label>
    <textarea id="insiden-deskripsi" name="deskripsi" maxlength="300" placeholder="Apa yang terjadi dan bagian mana yang bermasalah"<?= attr_galat('deskripsi') ?>><?= e(lama('deskripsi')) ?></textarea>
    <?= pesan_galat('deskripsi') ?>
</div>
<?= dialog_tutup('Kirim laporan', 'btn btn-bahaya') ?>

<?= dialog_buka('dialog-selesai-insiden', 'Selesaikan insiden', 'Unit studio') ?>
<input type="hidden" name="aksi" value="selesaikan_insiden">
<input type="hidden" name="id" value="">
<div class="bidang">
    <label for="selesai-insiden-kondisi">Kondisi akhir unit</label>
    <select id="selesai-insiden-kondisi" name="kondisi_akhir" data-bawaan="" required aria-required="true">
        <?= opsi(['Baik' => 'Baik — sudah diperbaiki/diperiksa, layak pakai', 'Maintenance' => 'Maintenance — masih perlu servis', 'Rusak' => 'Rusak — tidak layak pakai'], '', 'Pilih kondisi akhir unit') ?>
    </select>
    <p class="petunjuk">Wajib dipilih. Menyelesaikan insiden hanya menutup laporannya; pilih kondisi fisik unit saat ini. Hanya unit berkondisi Baik yang bisa dialokasikan. Bila unit masih punya insiden lain yang terbuka, kondisinya tidak diubah (tidak bisa menjadi Baik).</p>
</div>
<?= dialog_tutup('Tandai selesai') ?>
<?php
// FIX-06 tindak lanjut laporan kehilangan. Bila formulir dibuka kembali karena galat, teks informasinya disusun lagi dari id
// laporan yang dikirim (teks dari tombol tidak ikut tersimpan).
$teks_ins_lama = static function (string $modal): array {
    lingkup_form($modal);
    $id = lama('id');
    lingkup_form('');
    $ins = $id !== '' ? (semua_insiden()[(int) $id] ?? null) : null;
    return $ins && $ins['jenis'] === 'Hilang' ? teks_dialog_kehilangan($ins) : ['_unit' => '', '_proyek' => '', '_laporan' => '', '_status' => '', '_recheck' => ''];
};
?>
<?php if (boleh('kehilangan.selesaikan')): ?>
    <?php $t_sel = $teks_ins_lama('dialog-selesaikan-kehilangan'); ?>
    <?= dialog_buka('dialog-selesaikan-kehilangan', 'Selesaikan kehilangan', 'Barang tidak ditemukan · keputusan administratif Admin') ?>
    <input type="hidden" name="aksi" value="selesaikan_kehilangan">
    <input type="hidden" name="id" value="<?= e(lama('id')) ?>">
    <dl class="info-ringkas">
        <div>
            <dt>Unit</dt>
            <dd data-isi-teks="_unit"><?= e($t_sel['_unit']) ?></dd>
        </div>
        <div>
            <dt>Proyek</dt>
            <dd data-isi-teks="_proyek"><?= e($t_sel['_proyek']) ?></dd>
        </div>
        <div>
            <dt>Laporan</dt>
            <dd data-isi-teks="_laporan"><?= e($t_sel['_laporan']) ?></dd>
        </div>
        <div>
            <dt>Recheck lapangan</dt>
            <dd data-isi-teks="_recheck"><?= e($t_sel['_recheck']) ?></dd>
        </div>
    </dl>
    <div class="bidang">
        <label for="selesaikan-kehilangan-catatan">Dasar keputusan</label>
        <textarea id="selesaikan-kehilangan-catatan" name="catatan" maxlength="300" required aria-required="true" placeholder="Upaya pencarian yang sudah dilakukan dan tindak lanjutnya (mis. penggantian oleh penanggung jawab)"<?= attr_galat('catatan') ?>><?= e(lama('catatan')) ?></textarea>
        <?= pesan_galat('catatan') ?>
        <p class="petunjuk">Tidak ada transaksi pengembalian yang dibuat. Unit tetap berkondisi Hilang dan tidak dapat dialokasikan; tanggungan unit ini di proyek dianggap selesai. Bila kelak ditemukan, catat lewat "Barang ditemukan".</p>
    </div>
    <ul class="ceklist">
        <li>
            <label class="ceklist-item">
                <input type="checkbox" name="konfirmasi" value="1">
                <span class="ceklist-kotak" aria-hidden="true"><?= ikon('check', 14) ?></span>
                <span class="daftar-utama"><span class="daftar-judul">Barang tidak ditemukan dan kasus kehilangan ini diselesaikan. Lanjutkan?</span><span class="daftar-sub">Nama Anda dan waktu penyelesaian dicatat pada laporan.</span></span>
            </label>
        </li>
    </ul>
    <?= pesan_galat('konfirmasi') ?>
    <?= dialog_tutup('Selesaikan kehilangan', 'btn btn-bahaya') ?>
<?php endif; ?>
<?php if (boleh('kehilangan.pulihkan')): ?>
    <?php $t_pul = $teks_ins_lama('dialog-pulihkan-kehilangan'); ?>
    <?= dialog_buka('dialog-pulihkan-kehilangan', 'Barang ditemukan', 'Catat barang yang dilaporkan hilang sudah diterima kembali dan diperiksa') ?>
    <input type="hidden" name="aksi" value="pulihkan_kehilangan">
    <input type="hidden" name="id" value="<?= e(lama('id')) ?>">
    <dl class="info-ringkas">
        <div>
            <dt>Unit</dt>
            <dd data-isi-teks="_unit"><?= e($t_pul['_unit']) ?></dd>
        </div>
        <div>
            <dt>Proyek</dt>
            <dd data-isi-teks="_proyek"><?= e($t_pul['_proyek']) ?></dd>
        </div>
        <div>
            <dt>Laporan</dt>
            <dd data-isi-teks="_laporan"><?= e($t_pul['_laporan']) ?></dd>
        </div>
        <div>
            <dt>Status</dt>
            <dd data-isi-teks="_status"><?= e($t_pul['_status']) ?></dd>
        </div>
        <div>
            <dt>Recheck lapangan</dt>
            <dd data-isi-teks="_recheck"><?= e($t_pul['_recheck']) ?></dd>
        </div>
    </dl>
    <div class="baris-bidang">
        <div class="bidang">
            <label for="pulihkan-kondisi">Kondisi hasil pemeriksaan</label>
            <select id="pulihkan-kondisi" name="kondisi" required aria-required="true"<?= attr_galat('kondisi') ?>>
                <?= opsi(['Baik' => 'Baik — layak pakai', 'Maintenance' => 'Maintenance — perlu servis', 'Rusak' => 'Rusak — tidak layak pakai'], lama('kondisi'), 'Pilih kondisi') ?>
            </select>
            <?= pesan_galat('kondisi') ?>
        </div>
        <div class="bidang">
            <label for="pulihkan-waktu">Waktu diterima kembali</label>
            <input id="pulihkan-waktu" name="waktu" type="datetime-local" value="<?= e(lama('waktu', waktu_input(sekarang()))) ?>"<?= attr_galat('waktu') ?>>
            <?= pesan_galat('waktu') ?>
        </div>
    </div>
    <div class="bidang">
        <label for="pulihkan-catatan">Catatan <span class="redup">(wajib jika Maintenance/Rusak)</span></label>
        <textarea id="pulihkan-catatan" name="catatan" maxlength="300" placeholder="Di mana barang ditemukan dan hasil pemeriksaannya"<?= attr_galat('catatan') ?>><?= e(lama('catatan')) ?></textarea>
        <?= pesan_galat('catatan') ?>
        <p class="petunjuk">Dicatat sebagai transaksi pengembalian untuk barang keluar asal. Kondisi Maintenance/Rusak otomatis menjadi insiden baru. Status proyek tidak berubah. Petugas penerima: <?= e(nama_pengguna($_SESSION['user_id'] ?? null)) ?>.</p>
    </div>
    <ul class="ceklist">
        <li>
            <label class="ceklist-item">
                <input type="checkbox" name="konfirmasi" value="1">
                <span class="ceklist-kotak" aria-hidden="true"><?= ikon('check', 14) ?></span>
                <span class="daftar-utama"><span class="daftar-judul">Barang sudah diterima kembali secara fisik dan kondisinya sudah diperiksa.</span></span>
            </label>
        </li>
    </ul>
    <?= pesan_galat('konfirmasi') ?>
    <?= dialog_tutup('Catat barang ditemukan') ?>
<?php endif; ?>
