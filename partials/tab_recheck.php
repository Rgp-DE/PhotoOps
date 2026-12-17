<?php
defined('ROOT') || exit;

// FIX-08 tab "Recheck Lapangan" (detail proyek). Variabel dari halaman: $proyek, $pid, $pengguna.
//   - PIC proyek (status Belum diperiksa): formulir Ada/Tidak ditemukan per unit Studio dan jumlah ditemukan per barang
//     Rental/Milik Kru, catatan wajib bila ada yang tidak ditemukan, lalu satu kali konfirmasi.
//   - Super Admin, Petugas Inventaris, dan kru: hanya melihat status, pemeriksa, waktu, dan hasil.
//   - Setelah dikonfirmasi hasilnya tetap (histori); penerimaan fisik sesudahnya ditampilkan terpisah per barang.
$daftar_r = barang_recheck($pid);
$status_r = status_recheck($proyek, $daftar_r);
$rekam_r = $status_r['rekam'];
$isi_r = $status_r['kode'] === 'belum' && pic_recheck($proyek);
$label_sumber = fn (string $sumber) => '<span class="sumber sumber-' . e(strtolower(str_replace(' ', '-', $sumber))) . '">' . e($sumber) . '</span>';
$judul_barang = fn (array $a) => $a['sumber'] === 'Studio' ? keterangan_sumber($a) . ' · ' . nama_barang_alokasi($a) : nama_barang_alokasi($a);
$pemilik_barang = fn (array $a) => $a['sumber'] === 'Rental' ? 'Vendor ' . $a['vendor'] : ($a['sumber'] === 'Milik Kru' ? 'Milik ' . nama_pengguna($a['pemilik_id']) : '');

// Angka ringkasan (kuantitas fisik). Formulir: dihitung ulang oleh JavaScript saat pilihan berubah.
if ($rekam_r) {
    $angka_r = ['total' => $rekam_r['diperiksa'], 'ditemukan' => $rekam_r['ditemukan'], 'tidak' => $rekam_r['tidak_ditemukan'], 'belum' => 0];
} else {
    $angka_r = ['total' => array_sum(array_column($daftar_r, 'jumlah')), 'ditemukan' => 0, 'tidak' => 0, 'belum' => array_sum(array_column($daftar_r, 'jumlah'))];
}
?>
<section class="kartu recheck" data-recheck="<?= e($status_r['kode']) ?>">
    <div class="kartu-kepala">
        <div>
            <h2>Recheck lapangan</h2>
            <p>Periksa seluruh perlengkapan sebelum meninggalkan lokasi proyek.</p>
        </div>
        <div class="aksi-baris"><?= badge_recheck($status_r) ?></div>
    </div>
    <dl class="info-ringkas recheck-info">
        <div>
            <dt>Proyek</dt>
            <dd><?= e($proyek['kode'] . ' · ' . $proyek['nama']) ?> · <?= e($proyek['status']) ?></dd>
        </div>
        <?php if ($rekam_r): ?>
            <div>
                <dt>Diperiksa oleh</dt>
                <dd data-recheck-oleh><?= e(nama_pengguna($rekam_r['diperiksa_oleh'])) ?><?= $rekam_r['diperiksa_oleh'] !== (int) $proyek['pic_id'] ? ' <span class="redup">(PIC saat itu; PIC sekarang ' . e(nama_pengguna($proyek['pic_id'])) . ')</span>' : ' <span class="redup">(PIC)</span>' ?></dd>
            </div>
            <div>
                <dt>Dikonfirmasi</dt>
                <dd data-recheck-waktu><?= e(waktu_recheck($rekam_r['waktu'])) ?></dd>
            </div>
        <?php else: ?>
            <div>
                <dt>PIC</dt>
                <dd><?= e(nama_pengguna($proyek['pic_id'])) ?><?= $isi_r ? ' <span class="redup">(Anda)</span>' : '' ?></dd>
            </div>
            <div>
                <dt>Dikonfirmasi</dt>
                <dd class="redup">Belum dikonfirmasi</dd>
            </div>
        <?php endif; ?>
    </dl>

    <?php if ($status_r['kode'] === 'tidak_bisa'): ?>
        <?= kosong('Belum dapat diperiksa', $status_r['ket']) ?>
    <?php else: ?>
        <div class="grid-kpi recheck-angka" data-recheck-ringkasan>
            <div class="kartu kpi">
                <p class="kpi-label">Harus diperiksa</p>
                <p class="kpi-angka" data-recheck-angka="total"><?= $angka_r['total'] ?></p>
                <p class="kpi-ket">unit fisik</p>
            </div>
            <div class="kartu kpi">
                <p class="kpi-label">Ditemukan</p>
                <p class="kpi-angka teks-hijau" data-recheck-angka="ditemukan"><?= $angka_r['ditemukan'] ?></p>
                <p class="kpi-ket">unit</p>
            </div>
            <div class="kartu kpi">
                <p class="kpi-label">Tidak ditemukan</p>
                <p class="kpi-angka<?= $angka_r['tidak'] ? ' teks-merah' : '' ?>" data-recheck-angka="tidak"><?= $angka_r['tidak'] ?></p>
                <p class="kpi-ket">unit</p>
            </div>
            <div class="kartu kpi">
                <p class="kpi-label">Belum diperiksa</p>
                <p class="kpi-angka" data-recheck-angka="belum"><?= $angka_r['belum'] ?></p>
                <p class="kpi-ket">unit</p>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($rekam_r): ?>
        <?php
// Hasil final + keadaan fisik terkini per barang (dipisah: hasil recheck tidak berubah oleh penerimaan sesudahnya).
        $tercakup_r = $rekam_r['detail'];
        $baru_r = array_values(array_filter($daftar_r, fn ($b) => !isset($tercakup_r[(int) $b['alokasi']['id']])));
        ?>
        <p class="recheck-ket" data-recheck-ringkas><?= e($status_r['ket']) ?></p>
        <?php if ($rekam_r['catatan'] !== ''): ?>
            <p class="recheck-ket kecil">Catatan PIC: <?= e($rekam_r['catatan']) ?></p>
        <?php endif; ?>
        <?php if ($rekam_r['tidak_tercakup'] > 0): ?>
            <div class="pemberitahuan pemberitahuan-peringatan pemberitahuan-kartu" role="status" data-recheck-cakupan><?= ikon('triangle-alert') ?><span>Cakupan recheck sebagian: <?= (int) $rekam_r['tidak_tercakup'] ?> dari <?= (int) $rekam_r['keluar_sebelum'] ?> unit yang keluar sudah kembali atau kehilangannya sudah diselesaikan sebelum recheck dikonfirmasi, sehingga tidak ikut diperiksa PIC. Hasil di bawah hanya mencakup <?= (int) $rekam_r['diperiksa'] ?> unit yang masih tercatat di proyek saat itu dan bukan bukti bahwa seluruh barang proyek diperiksa sebelum meninggalkan lokasi.</span></div>
        <?php endif; ?>
        <ul class="daftar recheck-daftar">
            <?php foreach ($tercakup_r as $aid_r => $d_r): ?>
                <?php $a_r = cari_alokasi($aid_r); if (!$a_r) { continue; } $s_r = serah_alokasi($aid_r); ?>
                <li class="recheck-baris" data-recheck-hasil="<?= (int) $aid_r ?>">
                    <div class="recheck-barang">
                        <p class="daftar-judul teks-pecah"><?= e($judul_barang($a_r)) ?> <?= $label_sumber($a_r['sumber']) ?></p>
                        <?php if ($pemilik_barang($a_r) !== ''): ?>
                            <p class="daftar-sub"><?= e($pemilik_barang($a_r)) ?></p>
                        <?php endif; ?>
                        <p class="daftar-sub"><?= badge_recheck_alokasi($a_r) ?><?= $a_r['sumber'] !== 'Studio' ? ' <span class="redup">seharusnya ' . $d_r['jumlah_diperiksa'] . ' · ditemukan ' . $d_r['jumlah_ditemukan'] . '</span>' : '' ?></p>
                        <?php if ($d_r['catatan'] !== ''): ?>
                            <p class="kecil teks-pecah">Catatan: <?= e($d_r['catatan']) ?></p>
                        <?php endif; ?>
                        <?php if ($d_r['kembali_sebelum'] > 0): ?>
                            <p class="kecil teks-kuning" data-recheck-sebelum><?= (int) $d_r['kembali_sebelum'] ?> unit lain dari barang ini sudah kembali/diselesaikan sebelum recheck dan tidak ikut diperiksa.</p>
                        <?php endif; ?>
                        <p class="kecil redup" data-fisik-terkini>Penerimaan fisik saat ini: <?php
                        if (($s_r['sisa'] ?? 0) === 0) {
                            echo e('sudah diterima kembali di Studio' . (!empty($s_r['kembali_terakhir']) ? ' (' . tgl($s_r['kembali_terakhir'], 'singkat_jam') . ')' : '')) . ($d_r['tidak_ditemukan'] > 0 ? ' · <span class="teks-hijau">diterima setelah recheck; hasil recheck tetap tercatat</span>' : '');
                        } elseif (!empty($s_r['hilang'])) {
                            echo e('dilaporkan hilang · ' . teks_status_kehilangan($s_r['hilang']));
                        } elseif (!empty($s_r['hilang_selesai'])) {
                            echo e(teks_status_kehilangan($s_r['hilang_selesai']));
                        } else {
                            echo e(($s_r['jumlah_kembali'] ?? 0) > 0 ? 'kembali ' . $s_r['jumlah_kembali'] . ' dari ' . $s_r['jumlah_keluar'] . ' unit, sisa ' . $s_r['sisa'] . ' di proyek' : 'belum diterima kembali (masih tercatat di proyek)');
                        }
                        ?></p>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($baru_r): ?>
            <div class="pemberitahuan pemberitahuan-info pemberitahuan-kartu" role="status" data-recheck-tidak-tercakup><?= ikon('info') ?><span><?= count($baru_r) ?> barang tercatat keluar setelah recheck dan tidak termasuk hasil di atas: <?= e(implode(', ', array_map(fn ($b) => $judul_barang($b['alokasi']), $baru_r))) ?>.</span></div>
        <?php endif; ?>

    <?php elseif ($status_r['kode'] === 'belum' && !$isi_r): ?>
        <div class="pemberitahuan pemberitahuan-info pemberitahuan-kartu" role="status" data-recheck-menunggu><?= ikon('info') ?><span>Menunggu <?= e(nama_pengguna($proyek['pic_id'])) ?> (PIC proyek) mengonfirmasi recheck lapangan. Hanya PIC proyek yang mengisi recheck; hasilnya tampil di sini dan di Serah Terima.</span></div>
        <ul class="daftar recheck-daftar">
            <?php foreach ($daftar_r as $b_r): ?>
                <li class="recheck-baris">
                    <div class="recheck-barang">
                        <p class="daftar-judul teks-pecah"><?= e($judul_barang($b_r['alokasi'])) ?> <?= $label_sumber($b_r['alokasi']['sumber']) ?></p>
                        <p class="daftar-sub"><?= e(trim($pemilik_barang($b_r['alokasi']) . ($b_r['alokasi']['sumber'] !== 'Studio' ? ' · seharusnya ' . $b_r['jumlah'] . ' unit' : ''), ' ·')) ?></p>
                        <?php if ($b_r['hilang']): ?>
                            <p class="kecil teks-merah"><?= e('Dilaporkan hilang · ' . teks_status_kehilangan($b_r['hilang'])) ?></p>
                        <?php endif; ?>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>

    <?php elseif ($isi_r): ?>
        <?php lingkup_form('form-recheck'); ?>
        <form method="post" class="recheck-form" id="form-recheck" data-recheck-form novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="aksi" value="konfirmasi_recheck">
            <input type="hidden" name="proyek_id" value="<?= (int) $pid ?>">
            <p class="recheck-ket">Tandai setiap unit Studio <strong>Ada</strong> atau <strong>Tidak ditemukan</strong>, dan isi jumlah ditemukan untuk barang Rental/Milik Kru. Recheck bukan pengembalian: barang tetap tercatat di proyek sampai diterima di Serah Terima.</p>
            <?= pesan_galat('recheck') ?>
            <ul class="daftar recheck-daftar">
                <?php foreach ($daftar_r as $b_r): ?>
                    <?php
                    $a_r = $b_r['alokasi'];
                    $aid_r = (int) $a_r['id'];
                    $studio_r = $a_r['sumber'] === 'Studio';
                    $h_lama = lama('hasil_' . $aid_r);
                    $j_lama = lama('ditemukan_' . $aid_r);
                    $c_lama = lama('catatan_item_' . $aid_r);
                    $kurang_lama = $studio_r ? $h_lama === 'tidak' : ($j_lama !== '' && ctype_digit($j_lama) && (int) $j_lama < $b_r['jumlah']);
                    $id_r = 'recheck-' . $aid_r;
                    ?>
                    <li class="recheck-baris" data-recheck-baris data-jumlah="<?= (int) $b_r['jumlah'] ?>" data-studio="<?= $studio_r ? '1' : '0' ?>">
                        <input type="hidden" name="diperiksa[<?= $aid_r ?>]" value="<?= (int) $b_r['jumlah'] ?>">
                        <div class="recheck-barang">
                            <p class="daftar-judul teks-pecah" id="<?= $id_r ?>-judul"><?= e($judul_barang($a_r)) ?> <?= $label_sumber($a_r['sumber']) ?></p>
                            <?php if (!$studio_r): ?>
                                <p class="daftar-sub"><?= e($pemilik_barang($a_r)) ?></p>
                            <?php endif; ?>
                            <?php if ($b_r['hilang']): ?>
                                <p class="kecil teks-merah" data-recheck-konteks-hilang><?= e('Sedang dilaporkan hilang (' . teks_status_kehilangan($b_r['hilang']) . '). Bila unit ini ada di lokasi, pilih Ada; tindak lanjut laporannya tetap oleh Petugas Inventaris.') ?></p>
                            <?php endif; ?>
                        </div>
                        <?php if ($studio_r): ?>
                            <div class="recheck-pilih" role="radiogroup" aria-labelledby="<?= $id_r ?>-judul">
                                <label class="pil"><input type="radio" name="hasil[<?= $aid_r ?>]" value="ada"<?= $h_lama === 'ada' ? ' checked' : '' ?><?= attr_galat('item_' . $aid_r) ?>><span class="pil-isi"><?= ikon('circle-check', 16) ?><span>Ada</span></span></label>
                                <label class="pil pil-bahaya"><input type="radio" name="hasil[<?= $aid_r ?>]" value="tidak"<?= $h_lama === 'tidak' ? ' checked' : '' ?>><span class="pil-isi"><?= ikon('x', 16) ?><span>Tidak ditemukan</span></span></label>
                            </div>
                        <?php else: ?>
                            <div class="recheck-jumlah">
                                <div class="bidang">
                                    <label for="<?= $id_r ?>-seharusnya">Seharusnya</label>
                                    <input id="<?= $id_r ?>-seharusnya" type="text" value="<?= (int) $b_r['jumlah'] ?> unit" readonly tabindex="-1">
                                </div>
                                <div class="bidang">
                                    <label for="<?= $id_r ?>-ditemukan">Ditemukan</label>
                                    <input id="<?= $id_r ?>-ditemukan" name="ditemukan[<?= $aid_r ?>]" type="number" min="0" max="<?= (int) $b_r['jumlah'] ?>" step="1" inputmode="numeric" value="<?= e($j_lama) ?>"<?= attr_galat('item_' . $aid_r) ?>>
                                </div>
                                <p class="recheck-kurang" data-recheck-kurang aria-live="polite"><?= $kurang_lama ? 'Tidak ditemukan ' . ($b_r['jumlah'] - (int) $j_lama) . ' unit' : '' ?></p>
                            </div>
                        <?php endif; ?>
                        <?= pesan_galat('item_' . $aid_r) ?>
                        <div class="bidang recheck-catatan" data-recheck-catatan<?= $kurang_lama || galat('catatan_' . $aid_r) !== '' ? '' : ' hidden' ?>>
                            <label for="<?= $id_r ?>-catatan">Catatan barang tidak ditemukan <span class="redup">(wajib)</span></label>
                            <textarea id="<?= $id_r ?>-catatan" name="catatan_item[<?= $aid_r ?>]" maxlength="300" rows="2" placeholder="Di mana terakhir terlihat, siapa yang membawa, upaya pencarian"<?= attr_galat('catatan_' . $aid_r) ?>><?= e($c_lama) ?></textarea>
                            <?= pesan_galat('catatan_' . $aid_r) ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
            <div class="recheck-kaki">
                <div class="bidang">
                    <label for="recheck-catatan-umum">Catatan umum <span class="redup">(opsional)</span></label>
                    <textarea id="recheck-catatan-umum" name="catatan" maxlength="300" rows="2" placeholder="Contoh: barang dikemas di mobil tim 2"<?= attr_galat('catatan') ?>><?= e(lama('catatan')) ?></textarea>
                    <?= pesan_galat('catatan') ?>
                </div>
                <div class="recheck-progres">
                    <p class="kecil" data-recheck-progres aria-live="polite">0 dari <?= count($daftar_r) ?> barang diperiksa</p>
                    <?= bilah(0) ?>
                </div>
                <p class="petunjuk">Pilihan belum tersimpan di server sampai dikonfirmasi; menutup atau memuat ulang halaman dapat menghapus pilihan yang belum dikonfirmasi.</p>
                <p class="petunjuk" data-recheck-syarat>Tandai semua barang dan isi catatan untuk barang yang tidak ditemukan untuk mengaktifkan tombol konfirmasi.</p>
                <button type="button" class="btn recheck-tombol" data-buka="dialog-recheck" data-tombol-recheck disabled><?= ikon('list-checks', 16) ?><span>Konfirmasi recheck lapangan</span></button>
            </div>
            <dialog class="dialog" id="dialog-recheck" aria-labelledby="dialog-recheck-judul">
                <div class="dialog-isi">
                    <div class="dialog-kepala">
                        <div>
                            <h2 id="dialog-recheck-judul">Konfirmasi recheck lapangan?</h2>
                            <p class="sub"><?= e($proyek['kode'] . ' · ' . $proyek['nama']) ?></p>
                        </div>
                        <button type="button" class="tombol-ikon" data-tutup aria-label="Tutup"><?= ikon('x', 20) ?></button>
                    </div>
                    <div class="dialog-badan">
                        <p data-recheck-ringkas-dialog><strong>—</strong></p>
                        <p class="kecil">Hasil disimpan sebagai catatan pemeriksaan atas nama <?= e($pengguna['nama']) ?> dengan waktu server, dan tidak dapat diubah setelah dikonfirmasi. Recheck bukan pengembalian dan bukan laporan kehilangan: barang tetap tercatat di proyek sampai diterima di Serah Terima, dan barang yang tidak ditemukan ditindaklanjuti Petugas Inventaris.</p>
                    </div>
                    <div class="dialog-kaki"><button type="button" class="btn btn-sekunder" data-tutup>Kembali memeriksa</button><button type="submit" class="btn">Konfirmasi recheck lapangan</button></div>
                </div>
            </dialog>
        </form>
        <?php lingkup_form(''); ?>
    <?php endif; ?>
</section>
