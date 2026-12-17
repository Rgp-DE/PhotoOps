<?php
defined('ROOT') || exit;

// FIX-06 dialog "Catat kehilangan" (Serah Terima). Satu dialog untuk semua unit; isi unit/proyek/transaksi keluar/PIC diisi
// dari tombol (data_dialog_kehilangan()) atau, bila formulir dibuka kembali karena galat, dari alokasi yang dikirim.
$isi_hilang = ['_unit' => '', '_proyek' => '', '_keluar' => '', '_pic' => '', '_recheck' => ''];
lingkup_form('dialog-kehilangan');
$aid_lama = lama('alokasi_id');
lingkup_form('');
if ($aid_lama !== '' && ($a_lama = cari_alokasi((int) $aid_lama)) && $a_lama['sumber'] === 'Studio') {
    $isi_hilang = data_dialog_kehilangan($a_lama);
}
?>
<?= dialog_buka('dialog-kehilangan', 'Catat kehilangan', 'Unit Studio yang sudah keluar dan belum kembali secara fisik.') ?>
<input type="hidden" name="aksi" value="catat_kehilangan">
<input type="hidden" name="proyek_id" value="<?= e(lama('proyek_id')) ?>">
<input type="hidden" name="alokasi_id" value="<?= e(lama('alokasi_id')) ?>">
<dl class="info-ringkas">
    <div>
        <dt>Unit</dt>
        <dd data-isi-teks="_unit"><?= e($isi_hilang['_unit']) ?></dd>
    </div>
    <div>
        <dt>Proyek</dt>
        <dd data-isi-teks="_proyek"><?= e($isi_hilang['_proyek']) ?></dd>
    </div>
    <div>
        <dt>Barang keluar</dt>
        <dd data-isi-teks="_keluar"><?= e($isi_hilang['_keluar']) ?></dd>
    </div>
    <div>
        <dt>PIC proyek</dt>
        <dd data-isi-teks="_pic"><?= e($isi_hilang['_pic']) ?></dd>
    </div>
    <div>
        <dt>Recheck lapangan</dt>
        <dd data-isi-teks="_recheck" data-kehilangan-recheck><?= e($isi_hilang['_recheck']) ?></dd>
    </div>
    <div>
        <dt>Pelapor</dt>
        <dd><?= e(nama_pengguna($_SESSION['user_id'] ?? null)) ?> · waktu laporan dicatat otomatis saat disimpan</dd>
    </div>
</dl>
<div class="bidang">
    <label for="kehilangan-kronologi">Kronologi</label>
    <textarea id="kehilangan-kronologi" name="kronologi" maxlength="300" required aria-required="true" placeholder="Kapan dan di mana barang terakhir terlihat, siapa yang membawa, dan upaya pencarian yang sudah dilakukan"<?= attr_galat('kronologi') ?>><?= e(lama('kronologi')) ?></textarea>
    <?= pesan_galat('kronologi') ?>
    <p class="petunjuk">Laporan ini tidak mencatat barang sebagai kembali. Unit tetap menjadi tanggungan proyek sampai ditemukan atau kasusnya diselesaikan Admin.</p>
</div>
<ul class="ceklist">
    <li>
        <label class="ceklist-item">
            <input type="checkbox" name="konfirmasi" value="1">
            <span class="ceklist-kotak" aria-hidden="true"><?= ikon('check', 14) ?></span>
            <span class="daftar-utama"><span class="daftar-judul">Perlengkapan akan dicatat sebagai hilang dan tidak dapat dialokasikan kembali sampai ditemukan serta diperiksa. Lanjutkan?</span></span>
        </label>
    </li>
</ul>
<?= pesan_galat('konfirmasi') ?>
<?= dialog_tutup('Catat kehilangan', 'btn btn-bahaya') ?>
