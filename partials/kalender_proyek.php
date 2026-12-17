<?php
defined('ROOT') || exit;

// FIX-09 kartu "Kalender proyek" (satu komponen untuk tiga dashboard dan pages/kalender.php). Variabel:
//   $kal        = data_kalender($pengguna, ...)  (sudah disaring hak akses di SQL)
//   $kal_dasar  = halaman dashboard peran ini, tujuan form GET bila JavaScript tidak berjalan.
// Tanpa JavaScript: tombol bulan dan tanggal adalah tombol submit form GET (?bulan=&tanggal=). Dengan JavaScript (app.js):
// memilih tanggal tanpa memuat ulang halaman; ganti bulan memuat fragmen ini dari pages/kalender.php.
// Satu daftar proyek per bulan (bukan per tanggal); tiap baris membawa rentang tanggalnya untuk penyaringan di browser.
$aksi_kal = url($kal_dasar) . '#kalender';
$jumlah_pilih = count($kal['per_tanggal'][$kal['pilih']] ?? []);
$untuk_user = ($pengguna['peran'] ?? '') === 'us';
?>
<section class="kartu kalender" id="kalender" data-kalender data-kalender-bulan="<?= e($kal['bulan']) ?>" data-kalender-sumber="<?= e(url('pages/kalender.php')) ?>" aria-labelledby="kalender-judul">
    <div class="kartu-kepala">
        <div>
            <h2 id="kalender-judul">Kalender proyek</h2>
            <p><?= $untuk_user ? 'Jadwal proyek yang Anda ikuti sebagai PIC atau kru.' : 'Jadwal kegiatan proyek dari tanggal mulai sampai selesai.' ?></p>
        </div>
        <a class="tautan-kecil" href="<?= e(url('pages/proyek.php')) ?>"><?= $untuk_user ? 'Semua proyek saya' : 'Semua proyek' ?></a>
    </div>
    <div class="kalender-isi">
        <div class="kalender-bulan">
            <form class="kalender-nav" method="get" action="<?= e($aksi_kal) ?>" data-kalender-nav>
                <h3 class="kalender-judul-bulan" data-kalender-judul aria-live="polite"><?= e($kal['judul']) ?></h3>
                <div class="kalender-tombol">
                    <button type="submit" class="tombol-ikon" name="bulan" value="<?= e($kal['sebelum']) ?>" data-kalender-aksi="sebelum" aria-label="Bulan sebelumnya, <?= e($kal['sebelum_judul']) ?>"><?= ikon('chevron-left', 18) ?></button>
                    <button type="submit" class="btn btn-sekunder btn-kecil" name="bulan" value="<?= e($kal['bulan_ini']) ?>" data-kalender-aksi="hari-ini" aria-label="Hari ini, <?= e(judul_tanggal_kalender($kal['hari_ini'])) ?>">Hari ini</button>
                    <button type="submit" class="tombol-ikon" name="bulan" value="<?= e($kal['sesudah']) ?>" data-kalender-aksi="sesudah" aria-label="Bulan berikutnya, <?= e($kal['sesudah_judul']) ?>"><?= ikon('chevron-right', 18) ?></button>
                </div>
            </form>
            <form method="get" action="<?= e($aksi_kal) ?>" data-kalender-form>
                <input type="hidden" name="bulan" value="<?= e($kal['bulan']) ?>">
                <div class="kalender-grid" role="group" aria-label="Tanggal <?= e($kal['judul']) ?>">
                    <?php foreach (HARI_KALENDER as $nama_hari_k): ?><span class="kalender-hari" aria-hidden="true"><?= e($nama_hari_k) ?></span><?php endforeach; ?>
                    <?php for ($i = 0; $i < $kal['kosong_awal']; $i++): ?><span class="kalender-sel-kosong" aria-hidden="true"></span><?php endfor; ?>
                    <?php foreach ($kal['per_tanggal'] as $tanggal_k => $id_k): ?>
                        <?php
                        $jml_k = count($id_k);
                        $hari_ini_k = $tanggal_k === $kal['hari_ini'];
                        $pilih_k = $tanggal_k === $kal['pilih'];
                        $label_k = judul_tanggal_kalender($tanggal_k) . ', ' . ($jml_k ? $jml_k . ' proyek' : 'tidak ada proyek') . ($hari_ini_k ? ', hari ini' : '');
                        ?>
                        <button type="submit" name="tanggal" value="<?= e($tanggal_k) ?>" class="kalender-tanggal<?= $hari_ini_k ? ' kalender-hari-ini' : '' ?><?= $jml_k ? ' kalender-ada' : '' ?>" data-tanggal="<?= e($tanggal_k) ?>" data-jumlah="<?= $jml_k ?>" data-judul="<?= e(judul_tanggal_kalender($tanggal_k)) ?>" aria-pressed="<?= $pilih_k ? 'true' : 'false' ?>"<?= $hari_ini_k ? ' aria-current="date"' : '' ?> aria-label="<?= e($label_k) ?>">
                            <span class="kalender-angka"><?= (int) substr($tanggal_k, 8, 2) ?></span>
                            <span class="kalender-titik" aria-hidden="true"><?php for ($j = 0; $j < min(3, $jml_k); $j++): ?><i></i><?php endfor; ?><?= $jml_k > 3 ? '<b>+</b>' : '' ?></span>
                        </button>
                    <?php endforeach; ?>
                </div>
            </form>
            <p class="kecil redup kalender-petunjuk">Titik menandai tanggal yang memiliki jadwal proyek. Pilih tanggal untuk melihat daftarnya.</p>
        </div>
        <div class="kalender-jadwal" data-kalender-jadwal>
            <div class="kalender-jadwal-kepala">
                <h3 data-kalender-pilih-judul><?= e(judul_tanggal_kalender($kal['pilih'])) ?></h3>
                <p class="kecil redup" data-kalender-jumlah aria-live="polite"><?= e(teks_jumlah_kalender($jumlah_pilih)) ?></p>
            </div>
            <p class="pemberitahuan pemberitahuan-error kalender-galat" role="alert" data-kalender-galat hidden></p>
            <ul class="daftar kalender-daftar" data-kalender-daftar>
                <?php foreach ($kal['proyek'] as $p_k): ?>
                    <?php $mulai_k = substr($p_k['mulai'], 0, 10); $selesai_k = substr($p_k['selesai'], 0, 10); ?>
                    <li data-kalender-proyek="<?= (int) $p_k['id'] ?>" data-mulai="<?= e($mulai_k) ?>" data-selesai="<?= e($selesai_k) ?>"<?= $mulai_k <= $kal['pilih'] && $kal['pilih'] <= $selesai_k ? '' : ' hidden' ?>>
                        <a class="daftar-baris daftar-tautan" href="<?= e(url('pages/proyek-detail.php?id=' . (int) $p_k['id'])) ?>">
                            <span class="daftar-utama">
                                <span class="daftar-judul teks-pecah"><?= e($p_k['nama']) ?></span>
                                <span class="daftar-sub"><?= e($p_k['kode']) ?> · <?= e($p_k['lokasi'] !== '' ? $p_k['lokasi'] : 'Lokasi belum diisi') ?></span>
                                <span class="daftar-sub"><?= ikon('calendar-days', 14) ?> <?= e(jadwal_kalender($p_k)) ?></span>
                            </span>
                            <?= badge($p_k['status']) ?>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
            <div data-kalender-kosong<?= $jumlah_pilih ? ' hidden' : '' ?>>
                <?= kosong('Tidak ada jadwal proyek pada tanggal ini.', $kal['proyek'] ? 'Pilih tanggal bertitik untuk melihat proyek lain di bulan ini.' : 'Belum ada jadwal proyek di ' . $kal['judul'] . '.') ?>
            </div>
        </div>
    </div>
</section>
