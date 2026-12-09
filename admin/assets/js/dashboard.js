/**
 * Dashboard - kişisel bölümler (yalnız Bilgi İşlem departmanına yüklenir)
 * InfoBox, takvim, saat akışı, takip, onay kuyruğu, cron sonuçları, hızlı iş ekleme.
 * escHtml() ve tumunuYukle() dashboard.php içindeki betikten gelir.
 */
(function () {
    'use strict';

    const AYLAR = ['Ocak', 'Şubat', 'Mart', 'Nisan', 'Mayıs', 'Haziran', 'Temmuz', 'Ağustos', 'Eylül', 'Ekim', 'Kasım', 'Aralık'];
    const GUNLER = ['Pzt', 'Sal', 'Çar', 'Per', 'Cum', 'Cmt', 'Paz'];
    const AKIS_TUR = {
        gorev:     { ikon: 'bi-alarm',              renk: 'text-primary',   ad: 'Görev' },
        mesaj:     { ikon: 'bi-chat-left-text',     renk: 'text-success',   ad: 'Mesaj' },
        ic_not:    { ikon: 'bi-sticky',             renk: 'text-warning',   ad: 'İç not' },
        ai:        { ikon: 'bi-robot',              renk: 'text-info',      ad: 'AI' },
        cron_hata: { ikon: 'bi-exclamation-octagon', renk: 'text-danger',   ad: 'Cron hatası' }
    };

    const bugun = new Date();
    let gorunenYil = bugun.getFullYear();
    let gorunenAy = bugun.getMonth() + 1;
    let seciliGun = tarihStr(bugun);

    function tarihStr(d) {
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }

    function trTarih(ymd) {
        if (!ymd) return '-';
        const p = ymd.substring(0, 10).split('-');
        return p[2] + '.' + p[1] + '.' + p[0] + (ymd.length > 10 ? ' ' + ymd.substring(11, 16) : '');
    }

    function takipsizKonu(konu) {
        return String(konu || '').replace(/^\[Takip\]\s*/i, '');
    }

    function ticketLink(id, metin, sinif) {
        return '<a href="/admin/ticket-detay?id=' + parseInt(id, 10) + '" class="text-decoration-none ' + (sinif || '') + '">' + escHtml(metin) + '</a>';
    }

    function istek(action, veri, basarili) {
        return $.post('', $.extend({ action: action }, veri || {}), function (res) {
            if (res && res.success) {
                basarili(res.data);
            } else {
                showToast(escHtml((res && res.message) || 'İşlem başarısız'), 'error');
            }
        }, 'json').fail(function (xhr) {
            if (xhr.status === 401 || (xhr.responseText && xhr.responseText.indexOf('login') !== -1)) {
                location.reload();
                return;
            }
            const mesaj = xhr.responseJSON && xhr.responseJSON.message;
            showToast(escHtml(mesaj || 'Sunucu hatası'), 'error');
        });
    }

    // ── InfoBox ─────────────────────────────────────────────
    function loadStats() {
        istek('kisisel_istatistik', null, function (d) {
            $('#ib_onay').text(d.onay_bekleyen);
            $('#ib_takip').text(d.takip);
            $('#ib_takip_proje_disi').text(d.takip_proje_disi > 0 ? '(' + d.takip_proje_disi + ' proje dışı)' : '');
            $('#ib_cron_hata').text(d.cron_hata);
            $('#kutu_cron').toggleClass('text-bg-dark', d.cron_hata === 0).toggleClass('text-bg-danger', d.cron_hata > 0);
        });
    }

    // ── Takvim ─────────────────────────────────────────────
    function takvimCiz(gunVerisi) {
        const ilk = new Date(gorunenYil, gorunenAy - 1, 1);
        const gunSayisi = new Date(gorunenYil, gorunenAy, 0).getDate();
        const bosluk = (ilk.getDay() + 6) % 7; // Pazartesi başlangıç
        const bugunStr = tarihStr(bugun);

        let html = GUNLER.map(function (g) { return '<div class="takvim-baslik">' + g + '</div>'; }).join('');
        for (let i = 0; i < bosluk; i++) html += '<div class="takvim-gun bos"></div>';

        for (let g = 1; g <= gunSayisi; g++) {
            const ymd = gorunenYil + '-' + String(gorunenAy).padStart(2, '0') + '-' + String(g).padStart(2, '0');
            const v = gunVerisi[ymd];
            let noktalar = '';
            if (v) {
                if (v.gorev > 0) noktalar += '<span class="takvim-nokta nokta-gorev" title="' + v.gorev + ' görev"></span>';
                if (v.takip > 0) noktalar += '<span class="takvim-nokta nokta-takip" title="' + v.takip + ' takip"></span>';
            }
            const sinif = ['takvim-gun'];
            if (ymd === bugunStr) sinif.push('bugun');
            if (ymd === seciliGun) sinif.push('secili');
            html += '<div class="' + sinif.join(' ') + '" data-gun="' + ymd + '" role="button" tabindex="0">' +
                '<span class="takvim-no">' + g + '</span><span class="takvim-noktalar">' + noktalar + '</span></div>';
        }

        $('#takvim').html(html);
        $('#takvim_baslik').text(AYLAR[gorunenAy - 1] + ' ' + gorunenYil);
    }

    function loadTakvim() {
        istek('takvim', { yil: gorunenYil, ay: gorunenAy }, function (data) {
            const gunVerisi = {};
            (data || []).forEach(function (r) {
                gunVerisi[r.gun] = { gorev: parseInt(r.gorev, 10) || 0, takip: parseInt(r.takip, 10) || 0 };
            });
            takvimCiz(gunVerisi);
        });
    }

    // ── Saat akışı ──────────────────────────────────────────
    function loadGun() {
        $('#akis_tarih').text('— ' + trTarih(seciliGun));
        istek('gun', { tarih: seciliGun }, function (d) {
            const akis = d.akis || [];
            if (!akis.length) {
                $('#akis').html('<div class="text-center text-muted py-3">Bu gün için kayıt yok</div>');
                return;
            }
            let html = '<ul class="akis-liste">';
            akis.forEach(function (r) {
                const tur = AKIS_TUR[r.tur] || { ikon: 'bi-dot', renk: 'text-muted', ad: r.tur };
                let baslik;
                if (r.tur === 'cron_hata') {
                    baslik = '<strong>' + escHtml(r.baslik) + '</strong>';
                } else if (r.tur === 'gorev') {
                    baslik = '<strong>' + escHtml(r.baslik) + '</strong> · ' + ticketLink(r.ticket_id, takipsizKonu(r.detay), 'text-muted');
                } else {
                    baslik = ticketLink(r.ticket_id, takipsizKonu(r.baslik), 'fw-semibold');
                }
                const detay = r.tur === 'gorev' ? '' : '<div class="small text-muted text-truncate">' + escHtml(r.detay) + '</div>';
                html += '<li class="akis-satir">' +
                    '<span class="akis-saat">' + escHtml(r.saat) + '</span>' +
                    '<i class="bi ' + tur.ikon + ' ' + tur.renk + ' akis-ikon" title="' + escHtml(tur.ad) + '"></i>' +
                    '<div class="akis-icerik">' + baslik + detay + '</div>' +
                    '</li>';
            });
            html += '</ul>';
            $('#akis').html(html);
        });
    }

    // ── Takip ──────────────────────────────────────────────
    function loadTakip() {
        istek('takip', null, function (data) {
            if (!data || !data.length) {
                $('#tbl_takip').html('<tr><td colspan="3" class="text-center text-muted py-3">Açık takip yok</td></tr>');
                return;
            }
            const simdi = new Date();
            let html = '';
            data.forEach(function (r) {
                const proje = r.proje
                    ? '<span class="badge text-bg-light border">' + escHtml(r.proje) + '</span>'
                    : '<span class="badge text-bg-warning">Proje dışı</span>';
                let siradaki = '<small class="text-muted">—</small>';
                if (r.sonraki_gorev) {
                    const gecti = r.sonraki_tarih && new Date(r.sonraki_tarih.replace(' ', 'T')) < simdi;
                    siradaki = '<div class="small">' + escHtml(r.sonraki_gorev) + '</div>' +
                        '<small class="' + (gecti ? 'text-danger fw-semibold' : 'text-muted') + '">' + trTarih(r.sonraki_tarih) + '</small>';
                }
                html += '<tr>' +
                    '<td>' + ticketLink(r.Tickets_id, takipsizKonu(r.Tickets_konu), 'fw-semibold') +
                    '<div><span class="badge" style="background-color:' + escHtml(r.durum_renk || '#6c757d') + '">' + escHtml(r.durum_ad) + '</span></div></td>' +
                    '<td>' + proje + '</td>' +
                    '<td>' + siradaki + '</td>' +
                    '</tr>';
            });
            $('#tbl_takip').html(html);
        });
    }

    // ── Onay kuyruğu ────────────────────────────────────────
    function loadOnay() {
        istek('onay', null, function (data) {
            if (!data || !data.length) {
                $('#tbl_onay').html('<tr><td colspan="4" class="text-center text-muted py-3">Onay bekleyen iş yok</td></tr>');
                return;
            }
            let html = '';
            data.forEach(function (r) {
                const id = parseInt(r.Tickets_id, 10);
                html += '<tr>' +
                    '<td><a href="/admin/ai-asistan?id=' + id + '" class="text-decoration-none"><span class="ticket-no">' + escHtml(r.Tickets_no) + '</span></a></td>' +
                    '<td><a href="/admin/ai-asistan?id=' + id + '" class="text-decoration-none fw-semibold">' + escHtml(r.Tickets_konu) + '</a></td>' +
                    '<td><span class="badge text-bg-' + escHtml(r.durum_renk || 'secondary') + '">' + escHtml(r.durum_ad) + '</span></td>' +
                    '<td><small class="text-muted">' + trTarih(r.son_islem) + '</small></td>' +
                    '</tr>';
            });
            $('#tbl_onay').html(html);
        });
    }

    // ── Cron sonuçları ──────────────────────────────────────
    function loadCron() {
        istek('cron_bugun', null, function (d) {
            const cron = d.cron || [];
            if (!cron.length) {
                $('#tbl_cron').html('<tr><td colspan="5" class="text-center text-muted py-3">Tanımlı cron görevi yok</td></tr>');
            } else {
                let html = '';
                cron.forEach(function (r) {
                    const hata = parseInt(r.hata, 10) || 0;
                    const calisan = parseInt(r.calisan, 10) || 0;
                    html += '<tr' + (hata > 0 ? ' class="table-danger"' : '') + '>' +
                        '<td><span class="fw-semibold">' + escHtml(r.ad) + '</span> <small class="text-muted">' + escHtml(r.kod) + '</small></td>' +
                        '<td class="text-end">' + (parseInt(r.calisma, 10) || 0) + '</td>' +
                        '<td class="text-end">' + (hata > 0 ? '<span class="badge text-bg-danger">' + hata + '</span>' : '0') + '</td>' +
                        '<td class="text-end">' + (calisan > 0 ? '<span class="badge text-bg-warning">' + calisan + '</span>' : '0') + '</td>' +
                        '<td><small class="text-muted">' + trTarih(r.son) + '</small></td>' +
                        '</tr>';
                });
                $('#tbl_cron').html(html);
            }

            const ai = d.ai_hata || [];
            if (!ai.length) {
                $('#cron_ai_hata').html('');
                return;
            }
            let html = '<div class="border-top p-3"><div class="fw-semibold text-danger mb-2"><i class="bi bi-robot me-1"></i>Bugün hata veren AI oturumları</div><ul class="mb-0 small">';
            ai.forEach(function (r) {
                html += '<li>' + trTarih(r.son) + ' · ' + ticketLink(r.Tickets_id, r.Tickets_no) + ' — ' + escHtml(r.hata) + '</li>';
            });
            $('#cron_ai_hata').html(html + '</ul></div>');
        });
    }

    // ── Hızlı iş ekleme ─────────────────────────────────────
    let arananBaslik = null;

    function hizliAra() {
        const baslik = $.trim($('#hizli_baslik').val());
        if (baslik.length < 3) {
            showToast('Başlık en az 3 karakter olmalı', 'warning');
            return;
        }
        const $btn = $('#btn_hizli_ara').prop('disabled', true);
        istek('hizli_ara', { baslik: baslik }, function (data) {
            arananBaslik = baslik;
            $('#btn_hizli_ekle').prop('disabled', false);
            if (!data || !data.length) {
                $('#hizli_sonuc').html('<div class="alert alert-success py-2 mb-0"><i class="bi bi-check-circle me-1"></i>Benzer kayıt bulunamadı, ekleyebilirsiniz.</div>');
                return;
            }
            let html = '<div class="alert alert-warning py-2 mb-2"><i class="bi bi-exclamation-triangle me-1"></i>' + data.length +
                ' benzer kayıt bulundu. Aynı işse yeni kayıt açmayın, mevcut ticket\'a yazın.</div><ul class="list-group">';
            data.forEach(function (r) {
                html += '<li class="list-group-item d-flex justify-content-between align-items-center py-2">' +
                    '<span>' + ticketLink(r.id, r.no + ' — ' + r.konu) + (r.proje ? ' <small class="text-muted">' + escHtml(r.proje) + '</small>' : '') + '</span>' +
                    '<span class="badge ' + (r.kapali ? 'text-bg-secondary' : 'text-bg-primary') + '">' + escHtml(r.durum) + '</span></li>';
            });
            $('#hizli_sonuc').html(html + '</ul>');
        }).always(function () { $btn.prop('disabled', false); });
    }

    function hizliEkle(e) {
        e.preventDefault();
        const baslik = $.trim($('#hizli_baslik').val());
        if (arananBaslik === null || baslik !== arananBaslik) {
            showToast('Önce bu başlıkla mevcut kayıtları arayın', 'warning');
            return;
        }
        const $btn = $('#btn_hizli_ekle').prop('disabled', true);
        istek('hizli_ekle', {
            baslik: baslik,
            proje: $('#hizli_proje').val() || '',
            hatirlatma: $('#hizli_hatirlatma').val() || '',
            not: $.trim($('#hizli_not').val())
        }, function (d) {
            arananBaslik = null;
            $('#form_hizli')[0].reset();
            $('#hizli_proje').val('').trigger('change');
            $('#hizli_sonuc').html('<div class="alert alert-success py-2 mb-0"><i class="bi bi-check-circle me-1"></i>' +
                ticketLink(d.ticket_id, d.ticket_no) + ' açıldı.' +
                (d.gorev_hata ? ' <span class="text-danger">Görev eklenemedi: ' + escHtml(d.gorev_hata) + '</span>' : '') + '</div>');
            showToast('Takip kaydı açıldı: ' + escHtml(d.ticket_no), d.gorev_hata ? 'warning' : 'success');
            kisiselYukle();
        }).always(function () {
            $btn.prop('disabled', arananBaslik === null);
        });
    }

    // ── Genel ──────────────────────────────────────────────
    window.kisiselYukle = function () {
        loadStats();
        loadTakvim();
        loadGun();
        loadTakip();
        loadOnay();
        loadCron();
    };

    $(function () {
        $('#hizli_proje').select2({ theme: 'bootstrap-5', width: '100%', language: { noResults: function () { return 'Sonuç yok'; } } });

        $('#btn_hizli_ac').on('click', function (e) {
            e.preventDefault();
            bootstrap.Collapse.getOrCreateInstance(document.getElementById('panel_hizli')).toggle();
        });
        $('#btn_hizli_ara').on('click', hizliAra);
        $('#form_hizli').on('submit', hizliEkle);
        $('#hizli_baslik').on('input', function () {
            // Başlık değişirse arama yeniden yapılmalı
            $('#btn_hizli_ekle').prop('disabled', $.trim(this.value) !== arananBaslik);
        });

        $('#takvim_onceki, #takvim_sonraki').on('click', function () {
            gorunenAy += this.id === 'takvim_onceki' ? -1 : 1;
            if (gorunenAy < 1) { gorunenAy = 12; gorunenYil--; }
            if (gorunenAy > 12) { gorunenAy = 1; gorunenYil++; }
            loadTakvim();
        });
        $('#takvim').on('click keydown', '.takvim-gun[data-gun]', function (e) {
            if (e.type === 'keydown' && e.key !== 'Enter' && e.key !== ' ') return;
            seciliGun = $(this).data('gun');
            $('#takvim .takvim-gun').removeClass('secili');
            $(this).addClass('secili');
            loadGun();
        });
    });
})();
