(function () {
    var body = document.body;
    var pemicuTerakhir = null;

    function nilaiBidang(form, nama) {
        var pilihan = form.querySelectorAll('[name="' + nama + '"]');
        for (var i = 0; i < pilihan.length; i++) {
            var el = pilihan[i];
            if (el.type === 'radio' || el.type === 'checkbox') {
                if (el.checked) {
                    return el.value;
                }
            } else {
                return el.value;
            }
        }
        return '';
    }

    function perbaruiSaat(cakupan) {
        cakupan.querySelectorAll('[data-saat]').forEach(function (el) {
            var form = el.closest('form');
            if (!form) {
                return;
            }
            var aturan = el.getAttribute('data-saat').split('=');
            var cocok = aturan[1].split('|').indexOf(nilaiBidang(form, aturan[0])) !== -1;
            el.hidden = !cocok;
        });
    }

    var BULAN_SINGKAT = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    // 'YYYY-MM-DD HH:MM' -> '9 Des 2026 · 20.00' (sama dengan tgl(..., 'lengkap') di PHP).
    function teksWaktu(nilai) {
        var m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(nilai);
        return m ? (+m[3]) + ' ' + BULAN_SINGKAT[+m[2] - 1] + ' ' + m[1] + ' · ' + m[4] + '.' + m[5] : '';
    }

    function teksIsi(form, kunci) {
        var el = form.querySelector('[data-isi-teks="' + kunci + '"]');
        return el ? el.textContent.trim() : '';
    }

    // Pratinjau batas persiapan otomatis (perhitungan yang menentukan tetap di server: deadline_untuk_jadwal()).
    // H-1 = satu hari kalender sebelum tanggal mulai (dihitung dengan tanggal UTC agar tidak bergantung zona waktu browser),
    // pukul data-jam. Bila tanggal mulai sama dengan yang tersimpan, deadline tersimpan yang tampil (tidak dihitung ulang).
    // Jadwal proyek = date picker native (data-jadwal-mulai / data-jadwal-setelah) + jam 24 jam tersegmentasi dalam satu
    // .input-waktu; nilai jam 'HH:MM' ada di field hidden data-jam. Aturan jam sama dengan POLA_JAM_24 di server.
    var POLA_JAM = /^([01][0-9]|2[0-3]):[0-5][0-9]$/;
    var POLA_TANGGAL = /^\d{4}-\d{2}-\d{2}$/;

    function jamPasangan(tanggal) {
        var grup = tanggal.closest('.input-waktu');
        return grup ? grup.querySelector('[data-jam]') : null;
    }

    // 'YYYY-MM-DDTHH:MM' dari tanggal + jam; jamCadangan dipakai bila jam belum sah; '' bila belum lengkap.
    function nilaiJadwal(tanggal, jamCadangan) {
        var jam = jamPasangan(tanggal);
        var j = jam && POLA_JAM.test(jam.value) ? jam.value : (jamCadangan || '');
        return POLA_TANGGAL.test(tanggal.value) && j ? tanggal.value + 'T' + j : '';
    }

    // Jam tersegmentasi (modal_proyek.php, .input-jam): segmen HH dan MM hanya menerima angka, maksimal dua digit; ':' adalah
    // separator permanen (bukan bagian isian). Field hidden data-jam (dikirim sebagai mulai_jam/selesai_jam) = HH + ':' + MM
    // apa adanya: tidak dilengkapi nol, tidak ditebak. Isian belum lengkap/tidak sah ditolak galatJadwal() dan server.
    function segmenJam(el) {
        var kotak = el.closest('.input-jam');
        return { hh: kotak.querySelector('[data-segmen-jam="hh"]'), mm: kotak.querySelector('[data-segmen-jam="mm"]'), nilai: kotak.querySelector('[data-jam]') };
    }

    function susunJam(s) {
        s.nilai.value = s.hh.value || s.mm.value ? s.hh.value + ':' + s.mm.value : '';
    }

    // Segmen diisi dari nilai jam form (Ubah proyek, form dibuka kembali karena galat) atau dikosongkan (Proyek baru).
    function isiSegmenJam(cakupan) {
        cakupan.querySelectorAll('.input-jam').forEach(function (kotak) {
            var nilai = kotak.querySelector('[data-jam]');
            var m = /^(\d{0,2}):(\d{0,2})$/.exec(nilai.value);
            kotak.querySelector('[data-segmen-jam="hh"]').value = m ? m[1] : '';
            kotak.querySelector('[data-segmen-jam="mm"]').value = m ? m[2] : '';
            if (!m) {
                nilai.value = '';
            }
        });
    }

    // posisi: 'pilih' = pilih seluruh isi (ketikan berikutnya menggantinya), atau posisi kursor.
    function fokusSegmen(el, posisi) {
        el.focus();
        if (posisi === 'pilih') {
            el.select();
        } else {
            el.setSelectionRange(posisi, posisi);
        }
    }

    // Ketikan pada segmen: selain angka dibuang (AM/PM tidak bisa diketik). Digit ketiga pada segmen yang sudah penuh:
    //   - jam berisi dua digit yang tidak sah (> 23, misalnya 24): digit diteruskan ke menit, sehingga '2400' tampil apa adanya
    //     sebagai 24 : 00 lalu ditolak saat simpan (tidak diubah menjadi jam lain);
    //   - selain itu (koreksi jam/menit yang sudah terisi): digit memulai isian baru, seperti segmen input tanggal native.
    // Dua digit jam yang sah (00–23) -> fokus ke menit; dari menit fokus tidak pernah dipindah otomatis.
    function ketikSegmenJam(el) {
        var s = segmenJam(el);
        var angka = el.value.replace(/\D/g, '');
        if (angka.length > 2) {
            var pos = el.selectionStart || 1;
            var baru = /\d/.test(el.value.charAt(pos - 1)) ? el.value.charAt(pos - 1) : '';
            var sebelum = (el.value.slice(0, pos - 1) + el.value.slice(pos)).replace(/\D/g, '').slice(0, 2);
            if (el === s.hh && baru && +sebelum > 23) {
                el.value = sebelum;
                s.mm.value = baru;
                susunJam(s);
                fokusSegmen(s.mm, 1);
                return;
            }
            angka = baru || sebelum;
        }
        if (el.value !== angka) {
            el.value = angka;
        }
        susunJam(s);
        if (el === s.hh && angka.length === 2 && +angka <= 23) {
            fokusSegmen(s.mm, 'pilih');
        }
    }

    // Panah kiri di awal menit / Backspace pada menit kosong -> kembali ke jam; panah kanan di akhir jam, ':' atau '.' -> menit.
    function tombolSegmenJam(ev) {
        var el = ev.target;
        var s = segmenJam(el);
        var diAwal = el.selectionStart === 0 && el.selectionEnd === 0;
        var diAkhir = el.selectionStart === el.value.length && el.selectionEnd === el.value.length;
        if (el === s.mm && ((ev.key === 'Backspace' && el.value === '') || (ev.key === 'ArrowLeft' && diAwal))) {
            ev.preventDefault();
            fokusSegmen(s.hh, s.hh.value.length);
        } else if (el === s.hh && ((ev.key === 'ArrowRight' && diAkhir) || ev.key === ':' || ev.key === '.')) {
            ev.preventDefault();
            fokusSegmen(s.mm, ev.key === 'ArrowRight' ? 0 : 'pilih');
        }
    }

    // Tempel '09:30' atau '0930' mengisi kedua segmen apa adanya (24:00 tetap tampil lalu ditolak saat simpan). Teks lain
    // (misalnya '8:00 PM') tidak ditempel dan diberi pesan. Satu/dua digit ditangani sebagai ketikan biasa.
    function tempelSegmenJam(ev) {
        var el = ev.target;
        var teks = ((ev.clipboardData && ev.clipboardData.getData('text')) || '').trim();
        if (/^\d{1,2}$/.test(teks)) {
            return;
        }
        ev.preventDefault();
        var m = /^(\d{2}):?(\d{2})$/.exec(teks);
        if (!m) {
            tampilkanGalatBidang(el, 'Tempel jam dalam format 24 jam HH:MM, contoh 09:30.');
            return;
        }
        var s = segmenJam(el);
        s.hh.value = m[1];
        s.mm.value = m[2];
        susunJam(s);
        hapusGalatJadwal(el.form);
        aturBatasJadwal(el.form);
        fokusSegmen(s.mm, 2);
    }

    function aturDeadlineOtomatis(form, mulai) {
        var tampil = form.querySelector('[data-deadline-otomatis]');
        if (!tampil) {
            return;
        }
        // Selama jam belum sah, pratinjau hanya memakai tanggal (jam dianggap 23:59), sama dengan modal_proyek.php.
        var m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(nilaiJadwal(mulai, '23:59'));
        if (!m) {
            tampil.textContent = 'Belum ditentukan';
            return;
        }
        var nilaiMulai = m[1] + '-' + m[2] + '-' + m[3] + ' ' + m[4] + ':' + m[5];
        var mulaiTersimpan = teksIsi(form, '_mulai_tersimpan');
        var deadlineTersimpan = teksIsi(form, '_deadline_tersimpan');
        var hasil;
        if (mulaiTersimpan.slice(0, 10) === nilaiMulai.slice(0, 10) && deadlineTersimpan !== '' && deadlineTersimpan <= nilaiMulai) {
            hasil = deadlineTersimpan;
        } else {
            var h = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3] - 1));
            hasil = h.getUTCFullYear() + '-' + ('0' + (h.getUTCMonth() + 1)).slice(-2) + '-' + ('0' + h.getUTCDate()).slice(-2)
                + ' ' + (tampil.getAttribute('data-jam') || '20:00');
        }
        tampil.textContent = teksWaktu(hasil);
    }

    // Batas date picker jadwal mengikuti tanggal mulai: selesai tidak sebelum mulai. Batas minimal mulai (H+1) dari server ada
    // di atribut min input tanggal mulai. Hanya bantuan pemilihan; server tetap memvalidasi.
    function aturBatasJadwal(cakupan) {
        cakupan.querySelectorAll('[data-jadwal-mulai]').forEach(function (mulai) {
            var form = mulai.form;
            if (!form) {
                return;
            }
            var acuan = mulai.value || mulai.getAttribute('min') || '';
            form.querySelectorAll('[data-jadwal-setelah]').forEach(function (el) {
                if (acuan) {
                    el.min = acuan;
                } else {
                    el.removeAttribute('min');
                }
            });
            aturDeadlineOtomatis(form, mulai);
        });
    }

    // 'YYYY-MM-DD...' -> '8 Nov 2026' (sama dengan tgl() di PHP).
    function teksTanggal(nilai) {
        var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(nilai);
        return m ? (+m[3]) + ' ' + BULAN_SINGKAT[+m[2] - 1] + ' ' + m[1] : '';
    }

    // Pemeriksaan jadwal sebelum submit. Form memakai novalidate (dibiarkan, agar waktu mulai historis yang tidak diubah tetap
    // terkirim), sehingga atribut min saja tidak mencegah submit tanggal yang diketik manual. Aturannya sama dengan
    // galat_mulai_lampau() dan validasi_proyek() di server; batas H+1 diambil dari atribut min yang dihitung server menurut
    // tanggal aplikasi (bukan jam perangkat). Server tetap memvalidasi ulang. Hasil: [bidang, pesan] atau null.
    // Isian kosong/tidak lengkap dibiarkan ke server (pesannya sudah spesifik per bidang).
    function galatJadwal(form) {
        var mulai = form.querySelector('[data-jadwal-mulai]');
        if (!mulai) {
            return null;
        }
        var selesai = form.querySelector('[data-jadwal-setelah]');
        var bidang = [[mulai, 'mulai'], [selesai, 'selesai']];
        for (var i = 0; i < bidang.length; i++) {
            var jam = bidang[i][0] ? jamPasangan(bidang[i][0]) : null;
            if (jam && jam.value !== '' && !POLA_JAM.test(jam.value)) {
                // Nilai di luar rentang (jam > 23, menit > 59) didahulukan atas isian yang belum lengkap; fokus ke segmen bermasalah.
                var s = segmenJam(jam);
                var hhSalah = s.hh.value.length === 2 && +s.hh.value > 23;
                var mmSalah = s.mm.value.length === 2 && +s.mm.value > 59;
                var segmen = hhSalah || (!mmSalah && s.hh.value.length < 2) ? s.hh : s.mm;
                return [segmen, hhSalah || mmSalah
                    ? 'Jam ' + bidang[i][1] + ' tidak valid. Gunakan format 24 jam HH:MM (00:00–23:59).'
                    : 'Jam ' + bidang[i][1] + ' belum lengkap. Isi jam (HH) dan menit (MM) dua digit, contoh 09:30.'];
            }
        }
        var nilai = nilaiJadwal(mulai);
        if (!nilai) {
            return null;
        }
        var min = mulai.getAttribute('min') || '';
        var tersimpan = teksIsi(form, '_mulai_tersimpan').replace(' ', 'T').slice(0, 16);
        if (POLA_TANGGAL.test(min) && nilai < min + 'T00:00' && nilai !== tersimpan) {
            return [mulai, tersimpan
                ? 'Waktu mulai baru paling awal besok (' + teksTanggal(min) + '). Waktu mulai yang tersimpan (' + teksWaktu(tersimpan) + ') tetap boleh dipertahankan.'
                : 'Mulai acara paling awal besok (' + teksTanggal(min) + '). Proyek perlu direncanakan sebelum hari pelaksanaan.'];
        }
        var nilaiSelesai = selesai ? nilaiJadwal(selesai) : '';
        if (nilaiSelesai && nilaiSelesai < nilai) {
            return [selesai, 'Waktu selesai harus setelah waktu mulai.'];
        }
        return null;
    }

    // Pesan galat dengan markup yang sama seperti pesan_galat()/attr_galat() di PHP; ditandai data-galat-klien agar hilang
    // lagi begitu jadwal diubah.
    function tampilkanGalatBidang(el, pesan) {
        var bidang = el.closest('.bidang') || el.parentNode;
        // Segmen jam tidak punya name: kuncinya diambil dari input tanggal pasangannya (mulai_tanggal -> galat-mulai).
        var sumber = el.name ? el : (el.closest('.input-waktu') || bidang).querySelector('[name]');
        var id = 'galat-' + sumber.name.replace(/_(tanggal|jam)$/, '');
        bidang.querySelectorAll('.galat').forEach(function (lama) {
            lama.remove();
        });
        var p = document.createElement('p');
        p.className = 'galat';
        p.id = id;
        p.setAttribute('data-galat-klien', '');
        p.textContent = pesan;
        bidang.appendChild(p);
        el.setAttribute('aria-invalid', 'true');
        el.setAttribute('aria-describedby', id);
        el.focus();
    }

    function hapusGalatJadwal(form) {
        form.querySelectorAll('.galat[data-galat-klien]').forEach(function (p) {
            form.querySelectorAll('[aria-describedby="' + p.id + '"]').forEach(function (el) {
                el.removeAttribute('aria-invalid');
                el.removeAttribute('aria-describedby');
            });
            p.remove();
        });
    }

    // Modal Tambah anggota tim: pencarian nama di browser (tanpa request), hitungan pilihan, dan tombol "Tambah N anggota".
    // Anggota yang tercentang tetap terkirim walau barisnya tersembunyi oleh pencarian.
    function perbaruiPilihAnggota(wadah) {
        var form = wadah.closest('form');
        var n = wadah.querySelectorAll('input[name="pengguna_id[]"]:checked').length;
        var jumlah = wadah.querySelector('[data-jumlah-terpilih]');
        if (jumlah) {
            jumlah.textContent = n + ' dipilih';
        }
        var tombol = form ? form.querySelector('[data-tombol-anggota]') : null;
        if (tombol) {
            tombol.disabled = n === 0;
            tombol.textContent = n > 0 ? 'Tambah ' + n + ' anggota' : 'Tambah anggota';
        }
    }

    function saringAnggota(wadah) {
        var cari = wadah.querySelector('[data-cari-anggota]');
        var kata = cari ? cari.value.trim().toLowerCase() : '';
        var tampil = 0;
        wadah.querySelectorAll('[data-nama]').forEach(function (baris) {
            var cocok = kata === '' || baris.getAttribute('data-nama').indexOf(kata) !== -1;
            baris.hidden = !cocok;
            if (cocok) {
                tampil++;
            }
        });
        var kosongCari = wadah.querySelector('[data-cari-kosong]');
        if (kosongCari) {
            kosongCari.hidden = tampil !== 0;
        }
    }

    function resetPilihAnggota(dialog) {
        dialog.querySelectorAll('[data-pilih-anggota]').forEach(function (wadah) {
            var cari = wadah.querySelector('[data-cari-anggota]');
            if (cari) {
                cari.value = '';
            }
            wadah.querySelectorAll('input[name="pengguna_id[]"]').forEach(function (k) {
                k.checked = false;
            });
            saringAnggota(wadah);
            perbaruiPilihAnggota(wadah);
        });
    }

    // Dropdown model perlengkapan (form kebutuhan) bergantung pada kategori. Daftar model per kategori dikirim server sekali
    // (data-model, JSON {kategori_id: [model, ...]}); opsinya disusun ulang di sini setiap kategori berubah, tanpa reload.
    // Tanpa kategori: nonaktif. Selalu ada opsi "Model bebas" (nilai kosong). Model tersimpan yang tidak ada di inventaris
    // (data-awal) tetap ditawarkan selama kategorinya masih kategori awal (data-awal-kategori), agar data lama tidak hilang.
    // Model terpilih yang tidak cocok dengan kategori baru dikembalikan ke Model bebas.
    function susunModel(pilih, nilai) {
        var kategori = pilih.form ? pilih.form.elements[pilih.getAttribute('data-model-kategori')] : null;
        var kat = kategori ? kategori.value : '';
        var daftar = {};
        try {
            daftar = JSON.parse(pilih.getAttribute('data-model') || '{}') || {};
        } catch (galat) {
            daftar = {};
        }
        var model = kat && Array.isArray(daftar[kat]) ? daftar[kat].slice() : [];
        var awal = pilih.getAttribute('data-awal') || '';
        var opsi = [];
        if (!kat) {
            opsi.push(['', 'Pilih kategori terlebih dahulu']);
        } else {
            opsi.push(['', 'Model bebas']);
            model.forEach(function (m) {
                opsi.push([m, m]);
            });
            if (awal && kat === (pilih.getAttribute('data-awal-kategori') || '') && model.indexOf(awal) === -1) {
                opsi.push([awal, awal + ' (di luar inventaris)']);
            }
        }
        pilih.textContent = '';
        opsi.forEach(function (o) {
            var el = document.createElement('option');
            el.value = o[0];
            el.textContent = o[1];
            pilih.appendChild(el);
        });
        var ada = opsi.some(function (o) {
            return o[0] === nilai;
        });
        pilih.value = ada ? nilai : '';
        pilih.disabled = !kat;
    }

    function isiForm(dialog, data) {
        var form = dialog.querySelector('form');
        if (!form) {
            return;
        }
        Array.prototype.forEach.call(form.elements, function (el) {
            if (!el.name || el.name === 'csrf') {
                return;
            }
            var nama = el.name.replace(/\[\]$/, '');
            var ada = Object.prototype.hasOwnProperty.call(data, nama);
            // Model perlengkapan: opsinya baru disusun sesudah kategori terisi (di bawah); nilai yang dimuat dicatat sebagai nilai awal.
            if (el.hasAttribute('data-model')) {
                el.setAttribute('data-awal', ada && data[nama] !== null ? String(data[nama]) : '');
                return;
            }
            // Field hidden dipertahankan bila tidak ada di data, kecuali nilai jam tersegmentasi (data-jam): dikosongkan untuk
            // Proyek baru agar jam proyek yang terakhir diubah tidak terbawa.
            if (el.type === 'hidden' && !ada && nama !== 'id' && !el.hasAttribute('data-jam')) {
                return;
            }
            var nilai = ada ? data[nama] : (el.getAttribute('data-bawaan') || '');
            if (el.type === 'checkbox' || el.type === 'radio') {
                var daftar = Array.isArray(nilai) ? nilai.map(String) : [String(nilai)];
                el.checked = daftar.indexOf(el.value) !== -1;
            } else {
                el.value = nilai === null ? '' : String(nilai);
            }
        });
        form.querySelectorAll('[data-model]').forEach(function (pilih) {
            var kategori = form.elements[pilih.getAttribute('data-model-kategori')];
            pilih.setAttribute('data-awal-kategori', kategori ? kategori.value : '');
            susunModel(pilih, pilih.getAttribute('data-awal'));
        });
        dialog.querySelectorAll('.galat').forEach(function (el) {
            el.remove();
        });
        dialog.querySelectorAll('[aria-invalid]').forEach(function (el) {
            el.removeAttribute('aria-invalid');
            el.removeAttribute('aria-describedby');
        });
        dialog.querySelectorAll('[data-isi-teks]').forEach(function (el) {
            var kunci = el.getAttribute('data-isi-teks');
            if (!el.hasAttribute('data-teks-asli')) {
                el.setAttribute('data-teks-asli', el.textContent);
            }
            el.textContent = Object.prototype.hasOwnProperty.call(data, kunci) ? data[kunci] : el.getAttribute('data-teks-asli');
        });
        var kirim = form.querySelector('[type="submit"][data-isi-teks="_tombol"]');
        if (kirim && data._kelas) {
            kirim.className = data._kelas;
        }
        perbaruiSaat(dialog);
    }

    function bukaDialog(id, pemicu) {
        var dialog = document.getElementById(id);
        if (!dialog || typeof dialog.showModal !== 'function' || dialog.open) {
            return;
        }
        if (pemicu && pemicu.hasAttribute('data-isi')) {
            try {
                isiForm(dialog, JSON.parse(pemicu.getAttribute('data-isi')) || {});
            } catch (galat) {
                isiForm(dialog, {});
            }
        } else {
            perbaruiSaat(dialog);
        }
        isiSegmenJam(dialog);
        aturBatasJadwal(dialog);
        dialog.querySelectorAll('[data-pilih-anggota]').forEach(function (wadah) {
            saringAnggota(wadah);
            perbaruiPilihAnggota(wadah);
        });
        pemicuTerakhir = pemicu || document.activeElement;
        dialog.showModal();
        var fokus = dialog.querySelector('[aria-invalid="true"], [autofocus], .dialog-badan input:not([type="hidden"]):not([disabled]), .dialog-badan select, .dialog-badan textarea');
        if (fokus) {
            fokus.focus();
        }
    }

    function aturSidebar(terbuka) {
        var tombol = document.querySelector('[data-sidebar-toggle]');
        var latar = document.querySelector('[data-sidebar-tutup]');
        body.classList.toggle('menu-terbuka', terbuka);
        if (tombol) {
            tombol.setAttribute('aria-expanded', terbuka ? 'true' : 'false');
            tombol.setAttribute('aria-label', terbuka ? 'Tutup menu' : 'Buka menu');
        }
        if (latar) {
            latar.hidden = !terbuka;
        }
        if (terbuka) {
            var pertama = document.querySelector('#sidebar a, #sidebar button');
            if (pertama) {
                pertama.focus();
            }
        } else if (tombol) {
            tombol.focus();
        }
    }

    function hitungPersiapan(form) {
        var kotak = form.querySelectorAll('input[name="diperiksa[]"]');
        var centang = form.querySelectorAll('input[name="diperiksa[]"]:checked').length;
        var angka = form.querySelector('[data-progres-angka]');
        var isi = form.querySelector('.bilah-isi');
        if (angka) {
            angka.textContent = centang;
        }
        if (isi && kotak.length) {
            isi.style.width = Math.round(centang / kotak.length * 100) + '%';
        }
        var persen = form.querySelector('[data-progres-persen]');
        if (persen && kotak.length) {
            persen.textContent = Math.round(centang / kotak.length * 100);
        }
        var periksa = form.querySelector('[data-status-periksa]');
        if (periksa) {
            periksa.textContent = centang === 0 ? 'Belum ada barang yang diperiksa' : (centang < kotak.length ? 'Sebagian barang sudah diperiksa' : 'Semua barang sudah diperiksa');
        }
        var berubah = form.querySelector('[data-belum-disimpan]');
        if (berubah) {
            berubah.hidden = !Array.prototype.some.call(kotak, function (k) {
                return k.checked !== k.defaultChecked;
            });
        }
    }

    // FIX-08 Recheck lapangan: hitung ulang ringkasan (kuantitas fisik), tampilkan catatan wajib bila ada yang tidak ditemukan,
    // dan aktifkan tombol konfirmasi hanya bila semua barang sudah ditandai dan catatan wajib terisi. Validasi akhir di server.
    function hitungRecheck(form) {
        var total = 0;
        var temu = 0;
        var tidak = 0;
        var belum = 0;
        var barisSelesai = 0;
        var catatanKurang = 0;
        var baris = form.querySelectorAll('[data-recheck-baris]');
        baris.forEach(function (b) {
            var jumlah = parseInt(b.getAttribute('data-jumlah'), 10) || 0;
            var ditemukan = null;
            total += jumlah;
            if (b.getAttribute('data-studio') === '1') {
                var pilih = b.querySelector('input[type="radio"]:checked');
                if (pilih) {
                    ditemukan = pilih.value === 'ada' ? jumlah : 0;
                }
            } else {
                var isian = b.querySelector('input[name^="ditemukan["]');
                var teks = isian ? isian.value.trim() : '';
                if (/^\d+$/.test(teks) && parseInt(teks, 10) <= jumlah) {
                    ditemukan = parseInt(teks, 10);
                }
                var kurangEl = b.querySelector('[data-recheck-kurang]');
                if (kurangEl) {
                    kurangEl.textContent = ditemukan === null ? (teks === '' ? '' : 'Isi angka 0 sampai ' + jumlah) : (ditemukan < jumlah ? 'Tidak ditemukan ' + (jumlah - ditemukan) + ' unit' : 'Lengkap');
                    kurangEl.classList.toggle('recheck-lengkap', ditemukan === jumlah);
                }
            }
            var kotakCatatan = b.querySelector('[data-recheck-catatan]');
            var kurang = ditemukan !== null && ditemukan < jumlah;
            if (kotakCatatan) {
                kotakCatatan.hidden = !kurang && !kotakCatatan.querySelector('.galat');
                var area = kotakCatatan.querySelector('textarea');
                if (kurang && area && area.value.trim().length < 5) {
                    catatanKurang++;
                }
            }
            b.classList.toggle('recheck-kurang-baris', kurang);
            if (ditemukan === null) {
                belum += jumlah;
            } else {
                barisSelesai++;
                temu += ditemukan;
                tidak += jumlah - ditemukan;
            }
        });
        var angka = { total: total, ditemukan: temu, tidak: tidak, belum: belum };
        var wadah = form.closest('[data-recheck]') || form;
        Object.keys(angka).forEach(function (k) {
            var el = wadah.querySelector('[data-recheck-angka="' + k + '"]');
            if (el) {
                el.textContent = angka[k];
                if (k === 'tidak') {
                    el.classList.toggle('teks-merah', angka[k] > 0);
                }
            }
        });
        var progres = form.querySelector('[data-recheck-progres]');
        if (progres) {
            progres.textContent = barisSelesai + ' dari ' + baris.length + ' barang diperiksa' + (tidak ? ' · ' + tidak + ' unit tidak ditemukan' : '');
        }
        var isi = form.querySelector('.recheck-progres .bilah-isi');
        if (isi && baris.length) {
            isi.style.width = Math.round(barisSelesai / baris.length * 100) + '%';
        }
        var siap = baris.length > 0 && barisSelesai === baris.length && catatanKurang === 0;
        var tombol = form.querySelector('[data-tombol-recheck]');
        if (tombol) {
            tombol.disabled = !siap;
        }
        var syarat = form.querySelector('[data-recheck-syarat]');
        if (syarat) {
            syarat.textContent = siap ? 'Semua barang sudah ditandai. Periksa kembali sebelum konfirmasi.'
                : (barisSelesai < baris.length ? (baris.length - barisSelesai) + ' barang belum ditandai.' : '') + (catatanKurang ? ' ' + catatanKurang + ' catatan barang tidak ditemukan belum diisi (minimal 5 karakter).' : '');
        }
        var ringkas = form.querySelector('[data-recheck-ringkas-dialog]');
        if (ringkas) {
            ringkas.textContent = 'Ditemukan ' + temu + ' dari ' + total + ' unit' + (tidak ? ', tidak ditemukan ' + tidak + ' unit.' : '. Seluruh barang ditemukan.');
        }
    }

    // FIX-09 Kalender proyek (Dashboard). Isi kalender dirender server dan sudah disaring hak akses. JavaScript hanya memilih
    // tanggal (menyaring daftar proyek bulan itu yang sudah ada di halaman) dan memuat bulan lain sebagai fragmen HTML dari
    // pages/kalender.php. Bila gagal dimuat, kalender yang sedang tampil dipertahankan dengan pesan galat, bukan jadwal kosong.
    // Tanpa JavaScript, tombol bulan dan tanggal mengirim form GET biasa.
    function aturRovingKalender(kal) {
        var tombol = kal.querySelectorAll('[data-tanggal]');
        var ada = kal.querySelector('[data-tanggal][aria-pressed="true"]') || tombol[0];
        tombol.forEach(function (b) {
            b.tabIndex = b === ada ? 0 : -1;
        });
    }

    function simpanAlamatKalender(bulan, tanggal) {
        if (!window.history || !history.replaceState || !window.URL) {
            return;
        }
        try {
            var u = new URL(location.href);
            u.searchParams.set('bulan', bulan);
            if (tanggal) {
                u.searchParams.set('tanggal', tanggal);
            } else {
                u.searchParams.delete('tanggal');
            }
            history.replaceState(history.state, '', u.toString());
        } catch (galat) {
            // Alamat hanya kenyamanan (muat ulang tetap di bulan/tanggal yang sama); kalender tetap berfungsi tanpanya.
        }
    }

    function pilihTanggalKalender(kal, tanggal) {
        var terpilih = null;
        kal.querySelectorAll('[data-tanggal]').forEach(function (b) {
            var ya = b.getAttribute('data-tanggal') === tanggal;
            b.setAttribute('aria-pressed', ya ? 'true' : 'false');
            b.tabIndex = ya ? 0 : -1;
            if (ya) {
                terpilih = b;
            }
        });
        if (!terpilih) {
            return;
        }
        var jumlah = 0;
        kal.querySelectorAll('[data-kalender-proyek]').forEach(function (li) {
            var tampil = li.getAttribute('data-mulai') <= tanggal && tanggal <= li.getAttribute('data-selesai');
            li.hidden = !tampil;
            if (tampil) {
                jumlah++;
            }
        });
        kal.querySelector('[data-kalender-pilih-judul]').textContent = terpilih.getAttribute('data-judul');
        kal.querySelector('[data-kalender-jumlah]').textContent = jumlah ? jumlah + ' proyek' : 'Tidak ada proyek';
        kal.querySelector('[data-kalender-kosong]').hidden = jumlah > 0;
        kal.querySelector('[data-kalender-galat]').hidden = true;
        simpanAlamatKalender(kal.getAttribute('data-kalender-bulan'), tanggal);
    }

    // Hasil true = ditangani di sini (form GET tidak dikirim); false = biarkan form GET biasa berjalan.
    function muatBulanKalender(kal, bulan, aksi) {
        var sumber = kal.getAttribute('data-kalender-sumber');
        if (!sumber || !window.fetch) {
            return false;
        }
        var galat = kal.querySelector('[data-kalender-galat]');
        var judulLama = kal.querySelector('[data-kalender-judul]').textContent;
        kal.setAttribute('aria-busy', 'true');
        fetch(sumber + '?bulan=' + encodeURIComponent(bulan), { credentials: 'same-origin', headers: { Accept: 'text/html' } })
            .then(function (r) {
                if (!r.ok) {
                    throw new Error('HTTP ' + r.status);
                }
                return r.text();
            })
            .then(function (html) {
                var wadah = document.createElement('template');
                wadah.innerHTML = html;
                var baru = wadah.content.querySelector('[data-kalender]');
                // Sesi berakhir mengalihkan ke halaman masuk (tanpa kartu kalender): diperlakukan sebagai gagal, bukan bulan kosong.
                if (!baru || baru.getAttribute('data-kalender-bulan') !== bulan) {
                    throw new Error('Fragmen kalender tidak sah');
                }
                kal.replaceWith(baru);
                aturRovingKalender(baru);
                simpanAlamatKalender(bulan, '');
                var fokus = baru.querySelector('[data-kalender-aksi="' + aksi + '"]');
                if (fokus) {
                    fokus.focus();
                }
            })
            .catch(function () {
                kal.removeAttribute('aria-busy');
                if (galat) {
                    galat.textContent = 'Jadwal bulan itu gagal dimuat, jadi yang tampil masih ' + judulLama + '. Periksa koneksi lalu coba lagi, atau muat ulang halaman (bila sesi berakhir, Anda akan diminta masuk lagi).';
                    galat.hidden = false;
                }
            });
        return true;
    }

    document.addEventListener('click', function (ev) {
        var kal = ev.target.closest && ev.target.closest('[data-kalender]');
        if (!kal) {
            return;
        }
        var tanggal = ev.target.closest('[data-tanggal]');
        if (tanggal) {
            ev.preventDefault();
            pilihTanggalKalender(kal, tanggal.getAttribute('data-tanggal'));
            return;
        }
        var nav = ev.target.closest('[data-kalender-aksi]');
        if (!nav) {
            return;
        }
        if (kal.getAttribute('aria-busy') === 'true') {
            ev.preventDefault();
            return;
        }
        var hariIni = kal.querySelector('.kalender-hari-ini[data-tanggal]');
        if (nav.getAttribute('data-kalender-aksi') === 'hari-ini' && hariIni) {
            ev.preventDefault();
            pilihTanggalKalender(kal, hariIni.getAttribute('data-tanggal'));
            hariIni.focus();
            return;
        }
        if (muatBulanKalender(kal, nav.value, nav.getAttribute('data-kalender-aksi'))) {
            ev.preventDefault();
        }
    });

    // Panah kiri/kanan = hari sebelum/sesudah, atas/bawah = minggu sebelum/sesudah, Home/End = awal/akhir bulan.
    // Hanya memindahkan fokus; Enter/Spasi memilih tanggal.
    document.addEventListener('keydown', function (ev) {
        var tombol = ev.target.closest && ev.target.closest('[data-tanggal]');
        var kal = tombol && tombol.closest('[data-kalender]');
        if (!kal) {
            return;
        }
        var semua = Array.prototype.slice.call(kal.querySelectorAll('[data-tanggal]'));
        var posisi = semua.indexOf(tombol);
        var langkah = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 }[ev.key];
        var tujuan = null;
        if (langkah) {
            tujuan = semua[posisi + langkah] || null;
        } else if (ev.key === 'Home') {
            tujuan = semua[0];
        } else if (ev.key === 'End') {
            tujuan = semua[semua.length - 1];
        }
        if (tujuan) {
            ev.preventDefault();
            tombol.tabIndex = -1;
            tujuan.tabIndex = 0;
            tujuan.focus();
        }
    });

    document.addEventListener('click', function (ev) {
        var buka = ev.target.closest('[data-buka]');
        if (buka) {
            ev.preventDefault();
            bukaDialog(buka.getAttribute('data-buka'), buka);
            return;
        }

        var tutup = ev.target.closest('[data-tutup]');
        if (tutup) {
            var induk = tutup.closest('dialog');
            if (induk) {
                induk.close();
            }
            return;
        }

        if (ev.target.tagName === 'DIALOG') {
            ev.target.close();
            return;
        }

        if (ev.target.closest('[data-sidebar-toggle]')) {
            aturSidebar(!body.classList.contains('menu-terbuka'));
            return;
        }

        if (ev.target.closest('[data-sidebar-tutup]')) {
            aturSidebar(false);
            return;
        }

        var lihat = ev.target.closest('[data-lihat-sandi]');
        if (lihat) {
            var sandi = document.getElementById(lihat.getAttribute('data-lihat-sandi'));
            if (sandi) {
                var tampil = sandi.type === 'password';
                sandi.type = tampil ? 'text' : 'password';
                lihat.setAttribute('aria-pressed', tampil ? 'true' : 'false');
                lihat.setAttribute('aria-label', tampil ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi');
                lihat.querySelector('[data-ikon-tampil]').hidden = tampil;
                lihat.querySelector('[data-ikon-sembunyi]').hidden = !tampil;
            }
            return;
        }

        var semua = ev.target.closest('[data-centang-semua]');
        if (semua) {
            var formP = semua.closest('form');
            var kotakP = formP.querySelectorAll('input[name="diperiksa[]"]:not(:disabled)');
            var semuaTercentang = Array.prototype.every.call(kotakP, function (k) { return k.checked; });
            kotakP.forEach(function (k) {
                k.checked = !semuaTercentang;
            });
            semua.textContent = semuaTercentang ? 'Centang semua' : 'Kosongkan semua';
            hitungPersiapan(formP);
        }
    });

    // Klik pada kotak jam di luar segmen (separator, tepi) memfokuskan segmen jam, atau menit bila jam sudah dua digit.
    // Barang eksternal per proyek (FIX-04): kelompok proyek dibuka/ditutup lewat tombol kepala (aria-expanded + hidden).
    // Status awal dirender server (kelompok tujuan ?proyek=... terbuka). Tautan dan tombol aksi berada di luar tombol ini.
    // Kelompok kategori di Unit inventaris memakai tombol [data-eks-toggle] yang sama.
    function aturKelompok(tombol, buka) {
        var isi = document.getElementById(tombol.getAttribute('aria-controls'));
        if (!isi) {
            return;
        }
        tombol.setAttribute('aria-expanded', buka ? 'true' : 'false');
        isi.hidden = !buka;
    }

    // Anchor ke barang (#alokasi-...) atau kelompok (#eks-proyek-...): buka kelompoknya bila tertutup, lalu gulir ke sana.
    // Tanpa anchor, kelompok tujuan (data-eks-tujuan) yang digulir ke layar.
    function tujuKelompok() {
        var sasaran = null;
        if (location.hash.length > 1) {
            try {
                sasaran = document.querySelector(location.hash);
            } catch (galat) {
                sasaran = null;
            }
        }
        if (!sasaran || !sasaran.closest('[data-eks-proyek]')) {
            sasaran = document.querySelector('[data-eks-tujuan]');
        }
        var kelompok = sasaran ? sasaran.closest('[data-eks-proyek]') : null;
        if (!kelompok) {
            return;
        }
        var tombol = kelompok.querySelector('[data-eks-toggle]');
        if (tombol && tombol.getAttribute('aria-expanded') !== 'true') {
            aturKelompok(tombol, true);
        }
        sasaran.scrollIntoView({ block: sasaran === kelompok ? 'start' : 'center' });
    }

    document.addEventListener('click', function (ev) {
        var tombol = ev.target.closest && ev.target.closest('[data-eks-toggle]');
        if (tombol) {
            aturKelompok(tombol, tombol.getAttribute('aria-expanded') !== 'true');
        }
    });

    window.addEventListener('hashchange', tujuKelompok);

    document.addEventListener('click', function (ev) {
        var kotak = ev.target.closest && ev.target.closest('.input-jam');
        if (kotak && !ev.target.hasAttribute('data-segmen-jam')) {
            var s = segmenJam(kotak.querySelector('[data-segmen-jam]'));
            fokusSegmen(s.hh.value.length < 2 ? s.hh : s.mm, 'pilih');
        }
    });

    document.addEventListener('paste', function (ev) {
        if (ev.target.hasAttribute && ev.target.hasAttribute('data-segmen-jam')) {
            tempelSegmenJam(ev);
        }
    });

    document.addEventListener('input', function (ev) {
        if (!ev.target.hasAttribute) {
            return;
        }
        if (ev.target.hasAttribute('data-segmen-jam')) {
            ketikSegmenJam(ev.target);
        }
        if ((ev.target.hasAttribute('data-jadwal-mulai') || ev.target.hasAttribute('data-segmen-jam')) && ev.target.form) {
            aturBatasJadwal(ev.target.form);
        }
        if ((ev.target.hasAttribute('data-jadwal-mulai') || ev.target.hasAttribute('data-jadwal-setelah') || ev.target.hasAttribute('data-segmen-jam')) && ev.target.form) {
            hapusGalatJadwal(ev.target.form);
        }
        if (ev.target.hasAttribute('data-cari-anggota')) {
            saringAnggota(ev.target.closest('[data-pilih-anggota]'));
        }
        var formRecheck = ev.target.closest && ev.target.closest('[data-recheck-form]');
        if (formRecheck) {
            hitungRecheck(formRecheck);
        }
    });

    document.addEventListener('change', function (ev) {
        var el = ev.target;
        if (el.form && el.name) {
            perbaruiSaat(el.form);
        }
        if (el.hasAttribute('data-jadwal-mulai') && el.form) {
            aturBatasJadwal(el.form);
        }
        if (el.form && el.name) {
            el.form.querySelectorAll('[data-model-kategori="' + el.name + '"]').forEach(function (pilih) {
                susunModel(pilih, pilih.value);
            });
        }
        if (el.hasAttribute('data-kirim-otomatis') && el.form) {
            el.form.submit();
        }
        if (el.hasAttribute('data-pilih-semua')) {
            el.form.querySelectorAll('input[name="' + el.getAttribute('data-pilih-semua') + '"]:not(:disabled)').forEach(function (k) {
                k.checked = el.checked;
            });
        }
        var persiapan = el.closest('[data-persiapan]');
        if (persiapan) {
            hitungPersiapan(persiapan);
        }
        var recheck = el.closest('[data-recheck-form]');
        if (recheck) {
            hitungRecheck(recheck);
        }
        var pilihAnggota = el.closest('[data-pilih-anggota]');
        if (pilihAnggota && el.type === 'checkbox') {
            perbaruiPilihAnggota(pilihAnggota);
        }
    });

    document.addEventListener('submit', function (ev) {
        var salah = galatJadwal(ev.target);
        if (salah) {
            ev.preventDefault();
            tampilkanGalatBidang(salah[0], salah[1]);
            return;
        }
        var tombol = ev.target.querySelector('[type="submit"]');
        if (tombol) {
            setTimeout(function () {
                tombol.disabled = true;
            }, 0);
        }
    });

    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && body.classList.contains('menu-terbuka')) {
            aturSidebar(false);
        }
        // Enter di kotak pencarian anggota tidak mengirim form (yang dikirim hanya pilihan centang).
        if (ev.key === 'Enter' && ev.target.hasAttribute && ev.target.hasAttribute('data-cari-anggota')) {
            ev.preventDefault();
        }
        if (ev.target.hasAttribute && ev.target.hasAttribute('data-segmen-jam')) {
            tombolSegmenJam(ev);
        }
    });

    document.querySelectorAll('dialog').forEach(function (dialog) {
        dialog.addEventListener('close', function () {
            resetPilihAnggota(dialog);
            if (pemicuTerakhir && typeof pemicuTerakhir.focus === 'function') {
                pemicuTerakhir.focus();
            }
            pemicuTerakhir = null;
        });
    });

    perbaruiSaat(document);
    tujuKelompok();
    document.querySelectorAll('[data-recheck-form]').forEach(hitungRecheck);
    document.querySelectorAll('[data-kalender]').forEach(aturRovingKalender);

    var modalAwal = body.getAttribute('data-modal-awal');
    if (modalAwal) {
        bukaDialog(modalAwal, null);
    }
})();
