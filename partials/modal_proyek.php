<?php
defined('ROOT') || exit;

$judul_proyek = lama('id') !== '' ? 'Ubah proyek' : 'Proyek baru';
// Jadwal = date picker native + jam 24 jam tersegmentasi (HH : MM), bukan datetime-local yang bisa tampil AM/PM mengikuti locale
// perangkat; server menggabungkan dan memeriksanya (waktu_jadwal_form).
// Batas date picker mulai acara: besok (H+1) menurut tanggal aplikasi (tanggal nyata Asia/Jakarta, kecuali mode demo/uji).
// Form memakai novalidate, sehingga waktu mulai historis pada form ubah yang tidak diganti tetap terkirim; tanggal yang
// diketik manual dicegah JavaScript saat submit (galatJadwal) dan diperiksa ulang di server (validasi_proyek, ubah_proyek).
$min_mulai = tanggal_mulai_minimal();
// Batas persiapan tidak diisi manual: ditampilkan read-only, dihitung server saat menyimpan (H-1 pukul 20.00).
// Tampilan awal memakai fungsi server yang sama; JavaScript memperbaruinya saat Mulai acara diubah. Selama jam belum
// sah, pratinjau hanya memakai tanggal (jam dianggap 23:59), sama seperti di JavaScript.
$jam_pratinjau = preg_match(POLA_JAM_24, lama('mulai_jam')) ? lama('mulai_jam') : '23:59';
[$mulai_form] = waktu_jadwal_form(lama('mulai_tanggal'), $jam_pratinjau, 'mulai');
$lama_jadwal = lama('_mulai_tersimpan') !== '' ? ['mulai' => lama('_mulai_tersimpan'), 'deadline_persiapan' => lama('_deadline_tersimpan')] : null;
$deadline_tampil = $mulai_form ? tgl(deadline_untuk_jadwal($mulai_form, $lama_jadwal), 'lengkap') : 'Belum ditentukan';
// Jam 24 jam tersegmentasi: segmen HH, separator ':' permanen, segmen MM dalam satu kotak. Segmen hanya menerima angka
// (assets/js/app.js, segmen jam); nilai yang dikirim tetap satu field '<nama>_jam' = 'HH:MM' (hidden, data-jam) yang
// disusun dari kedua segmen tanpa ditebak/diubah, lalu diperiksa ketat di server (waktu_jadwal_form).
$input_jam = function (string $nama): string {
    $nilai = lama($nama . '_jam');
    [$hh, $mm] = preg_match('/^(\d{0,2}):(\d{0,2})$/', $nilai, $m) ? [$m[1], $m[2]] : ['', ''];
    $segmen = fn (string $bagian, string $isi, string $ph, string $label) => '<input id="proyek-' . $nama . '-' . $bagian . '" type="text" inputmode="numeric"'
        . ' autocomplete="off" placeholder="' . $ph . '" aria-label="' . e($label) . '" value="' . e($isi) . '" data-segmen-jam="' . $bagian . '"' . attr_galat($nama) . '>';
    return '<div class="input-jam" role="group" aria-label="' . e('Jam ' . $nama . ' acara, format 24 jam') . '">'
        . $segmen('hh', $hh, 'HH', 'Jam ' . $nama . ' acara, 00 sampai 23')
        . '<span class="input-jam-pemisah" aria-hidden="true">:</span>'
        . $segmen('mm', $mm, 'MM', 'Menit ' . $nama . ' acara, 00 sampai 59')
        . '<input type="hidden" name="' . $nama . '_jam" value="' . e($nilai) . '" data-jam>'
        . '</div>';
};
?>
<?= dialog_buka('dialog-proyek', $judul_proyek, 'Jadwal, klien, dan PIC yang bertanggung jawab.', 'dialog dialog-lebar') ?>
<input type="hidden" name="aksi" value="simpan_proyek">
<input type="hidden" name="id" value="<?= e(lama('id')) ?>">
<div class="bidang">
    <label for="proyek-nama">Nama proyek</label>
    <input id="proyek-nama" name="nama" type="text" maxlength="80" value="<?= e(lama('nama')) ?>" placeholder="Contoh: Wedding Arunika & Dimas"<?= attr_galat('nama') ?>>
    <?= pesan_galat('nama') ?>
</div>
<div class="baris-bidang">
    <div class="bidang">
        <label for="proyek-klien">Klien</label>
        <input id="proyek-klien" name="klien" type="text" maxlength="80" value="<?= e(lama('klien')) ?>"<?= attr_galat('klien') ?>>
        <?= pesan_galat('klien') ?>
    </div>
    <div class="bidang">
        <label for="proyek-lokasi">Lokasi</label>
        <input id="proyek-lokasi" name="lokasi" type="text" maxlength="80" value="<?= e(lama('lokasi')) ?>"<?= attr_galat('lokasi') ?>>
        <?= pesan_galat('lokasi') ?>
    </div>
</div>
<div class="baris-bidang">
    <div class="bidang">
        <label for="proyek-mulai">Mulai acara</label>
        <div class="input-waktu">
            <input id="proyek-mulai" name="mulai_tanggal" type="date" min="<?= e($min_mulai) ?>" value="<?= e(lama('mulai_tanggal')) ?>" data-jadwal-mulai<?= attr_galat('mulai') ?>>
            <?= $input_jam('mulai') ?>
        </div>
        <p class="petunjuk">Tanggal mulai minimal besok. Kolom jam format 24 jam (00:00–23:59).</p>
        <?= pesan_galat('mulai') ?>
    </div>
    <div class="bidang">
        <label for="proyek-selesai">Selesai acara</label>
        <div class="input-waktu">
            <input id="proyek-selesai" name="selesai_tanggal" type="date" min="<?= e($min_mulai) ?>" value="<?= e(lama('selesai_tanggal')) ?>" data-jadwal-setelah<?= attr_galat('selesai') ?>>
            <?= $input_jam('selesai') ?>
        </div>
        <?= pesan_galat('selesai') ?>
    </div>
</div>
<div class="baris-bidang">
    <div class="bidang">
        <label for="proyek-deadline">Batas persiapan barang</label>
        <output id="proyek-deadline" class="nilai-baca" data-deadline-otomatis data-jam="<?= e(JAM_DEADLINE_PERSIAPAN) ?>"><?= e($deadline_tampil) ?></output>
        <p class="petunjuk">Ditentukan otomatis berdasarkan H-1 tanggal mulai acara.</p>
        <span hidden data-isi-teks="_mulai_tersimpan"><?= e(lama('_mulai_tersimpan')) ?></span>
        <span hidden data-isi-teks="_deadline_tersimpan"><?= e(lama('_deadline_tersimpan')) ?></span>
    </div>
    <div class="bidang">
        <label for="proyek-pic">PIC proyek</label>
        <select id="proyek-pic" name="pic_id"<?= attr_galat('pic_id') ?>>
            <?= opsi(opsi_kru(), lama('pic_id'), 'Pilih PIC') ?>
        </select>
        <?= pesan_galat('pic_id') ?>
    </div>
</div>
<div class="bidang">
    <label for="proyek-status">Status</label>
    <select id="proyek-status" name="status" data-bawaan="Dijadwalkan"<?= attr_galat('status') ?>>
        <?= opsi(array_combine(daftar_status_proyek(), daftar_status_proyek()), lama('status', 'Dijadwalkan')) ?>
    </select>
    <?= pesan_galat('status') ?>
</div>
<div class="bidang">
    <label for="proyek-catatan">Catatan <span class="redup">(opsional)</span></label>
    <textarea id="proyek-catatan" name="catatan" maxlength="300"<?= attr_galat('catatan') ?>><?= e(lama('catatan')) ?></textarea>
    <?= pesan_galat('catatan') ?>
</div>
<?= dialog_tutup('Simpan proyek') ?>
