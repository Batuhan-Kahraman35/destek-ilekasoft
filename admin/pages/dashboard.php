<?php
/**
 * Admin Panel - Default Dashboard
 * Ticket/Destek odaklı ana sayfa
 * NOT: Bu dosya anasayfa.php tarafından include edilir, doğrudan çağrılmaz!
 */

// $user ve $db değişkenleri anasayfa.php'den geliyor

$isAdmin = ((int)($user['departman_id'] ?? 0) === 1);
$kullaniciId = (int)($user['kullanici_id'] ?? 0);

// Site ayarlarını çek
$siteAyarlari = $db->fetchOne("SELECT TOP 1 site_ayarlari_site_title FROM dbo.tanim_site_ayarlari ORDER BY site_ayarlari_id DESC");
$siteTitle = $siteAyarlari['site_ayarlari_site_title'] ?? 'Portal';

// AJAX İşlemleri
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_POST['action'] ?? '';

    // Kişisel pano bölümleri yalnız Bilgi İşlem (departman 1) içindir
    $kisiselActionlar = ['kisisel_istatistik', 'takvim', 'gun', 'takip', 'onay', 'cron_bugun', 'hizli_ara', 'hizli_ekle'];
    if (in_array($action, $kisiselActionlar, true) && !$isAdmin) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Bu işlem için yetkiniz yok']);
        exit;
    }

    // [Takip] ile başlayan konu (LIKE'ta [ kaçışı)
    $takipKosul = "t.Tickets_konu LIKE N'[[]Takip]%'";

    // Onay bekleyen AI taslağı: oturum yanıt/onay bekliyor, ticket açık ve AI'nin son işleminden
    // sonra ticket'a (iç not dışında) mesaj yazılmamış. Yanıtı verilmiş/kapanmış oturumlar sayılmaz.
    $onayKosul = "o.Durum = 1 AND ad.Tanim_AI_Durumlari_kod IN ('yanit_bekliyor', 'onay_bekliyor')
        AND td.Ticket_Durumlar_kapatma_durumu = 0
        AND NOT EXISTS (SELECT 1 FROM Ticket_Mesajlar m
                        WHERE m.Ticket_Mesajlar_ticket_id = t.Tickets_id AND m.Durum = 1
                          AND m.Ticket_Mesajlar_ic_not = 0
                          AND m.OlusturmaTarihi > o.Ticket_AI_Oturumlari_son_islem)";
    $onayFrom = "FROM Ticket_AI_Oturumlari o
        INNER JOIN Tanim_AI_Durumlari ad ON ad.Tanim_AI_Durumlari_id = o.Ticket_AI_Oturumlari_durum_id
        INNER JOIN Tickets t ON t.Tickets_id = o.Ticket_AI_Oturumlari_ticket_id AND t.Durum = 1
        INNER JOIN Ticket_Durumlar td ON td.Ticket_Durumlar_id = t.Tickets_durum_id";

    // Hızlı ekleme: TicketAjanServis komutları panel kullanıcısı adına çalışır
    $panelAjan = function () use ($db, $kullaniciId) {
        require_once __DIR__ . '/../includes/TicketAjanServis.php';
        $k = $db->fetchOne("
            SELECT kullanici_id, kullanici_ad, kullanici_soyad, kullanici_departman_id
            FROM kullanicilar WHERE kullanici_id = ? AND kullanici_durum = 1
        ", [$kullaniciId]);
        if (!$k) {
            throw new Exception('Kullanıcı bulunamadı');
        }
        return ['kullanici' => $k, 'sahip' => $k, 'yetki' => ['is_admin' => true]];
    };

    try {
        switch ($action) {
            case 'dashboard_stats':
                $baseWhere = "t.Durum = 1";
                $params = [];

                if (!$isAdmin) {
                    $baseWhere .= " AND (t.Tickets_olusturan_kullanici_id = ? OR t.Tickets_atanan_kullanici_id = ?)";
                    $params = [$kullaniciId, $kullaniciId];
                }

                // Toplam açık ticket
                $acikTicket = $db->fetchOne("
                    SELECT COUNT(*) as sayi FROM Tickets t
                    INNER JOIN Ticket_Durumlar d ON t.Tickets_durum_id = d.Ticket_Durumlar_id
                    WHERE $baseWhere AND d.Ticket_Durumlar_kapatma_durumu = 0
                ", $params)['sayi'] ?? 0;

                // Bana atanan açık ticketlar
                $banaAtanan = $db->fetchOne("
                    SELECT COUNT(*) as sayi FROM Tickets t
                    INNER JOIN Ticket_Durumlar d ON t.Tickets_durum_id = d.Ticket_Durumlar_id
                    WHERE t.Durum = 1 AND t.Tickets_atanan_kullanici_id = ?
                      AND d.Ticket_Durumlar_kapatma_durumu = 0
                ", [$kullaniciId])['sayi'] ?? 0;

                // Bugün açılan ticketlar
                $bugunParams = $params;
                $bugunAcilan = $db->fetchOne("
                    SELECT COUNT(*) as sayi FROM Tickets t
                    WHERE $baseWhere
                      AND CAST(t.OlusturmaTarihi AS DATE) = CAST(GETDATE() AS DATE)
                ", $bugunParams)['sayi'] ?? 0;

                // Acil ticketlar
                $acilTicket = $db->fetchOne("
                    SELECT COUNT(*) as sayi FROM Tickets t
                    INNER JOIN Ticket_Durumlar d ON t.Tickets_durum_id = d.Ticket_Durumlar_id
                    INNER JOIN Ticket_Oncelikler o ON t.Tickets_oncelik_id = o.Ticket_Oncelikler_id
                    WHERE $baseWhere AND d.Ticket_Durumlar_kapatma_durumu = 0
                      AND o.Ticket_Oncelikler_ad = N'Acil'
                ", $params)['sayi'] ?? 0;

                echo json_encode(['success' => true, 'data' => [
                    'acik_ticket'   => intval($acikTicket),
                    'bana_atanan'   => intval($banaAtanan),
                    'bugun_acilan'  => intval($bugunAcilan),
                    'acil_ticket'   => intval($acilTicket),
                ]]);
                break;

            case 'son_ticketlar':
                $where = "t.Durum = 1 AND t.Tickets_durum_id = 1";
                $p = [];
                if (!$isAdmin) {
                    $where .= " AND (t.Tickets_olusturan_kullanici_id = ? OR t.Tickets_atanan_kullanici_id = ?)";
                    $p = [$kullaniciId, $kullaniciId];
                }

                $data = $db->fetchAll("
                    SELECT TOP 10
                        t.Tickets_id,
                        t.Tickets_no,
                        t.Tickets_konu,
                        d.Ticket_Durumlar_ad AS durum_ad,
                        d.Ticket_Durumlar_renk AS durum_renk,
                        o.Ticket_Oncelikler_ad AS oncelik_ad,
                        o.Ticket_Oncelikler_renk AS oncelik_renk,
                        ku.kullanici_ad + ' ' + ku.kullanici_soyad AS olusturan,
                        ka.kullanici_ad + ' ' + ka.kullanici_soyad AS atanan,
                        CONVERT(VARCHAR(16), t.OlusturmaTarihi, 120) AS tarih
                    FROM Tickets t
                    INNER JOIN Ticket_Durumlar d ON t.Tickets_durum_id = d.Ticket_Durumlar_id
                    INNER JOIN Ticket_Oncelikler o ON t.Tickets_oncelik_id = o.Ticket_Oncelikler_id
                    LEFT JOIN kullanicilar ku ON t.Tickets_olusturan_kullanici_id = ku.kullanici_id
                    LEFT JOIN kullanicilar ka ON t.Tickets_atanan_kullanici_id = ka.kullanici_id
                    WHERE $where
                    ORDER BY t.OlusturmaTarihi DESC
                ", $p);
                echo json_encode(['success' => true, 'data' => $data]);
                break;

            case 'bekleyen_ticketlar':
                // Son mesajı müşteri (ticket açan) tarafından yazılmış = admin yanıt bekleniyor
                $where = "t.Durum = 1 AND d.Ticket_Durumlar_kapatma_durumu = 0";
                $p = [];
                if (!$isAdmin) {
                    $where .= " AND t.Tickets_atanan_kullanici_id = ?";
                    $p = [$kullaniciId];
                }

                $data = $db->fetchAll("
                    SELECT TOP 10
                        t.Tickets_id,
                        t.Tickets_no,
                        t.Tickets_konu,
                        d.Ticket_Durumlar_ad AS durum_ad,
                        d.Ticket_Durumlar_renk AS durum_renk,
                        o.Ticket_Oncelikler_ad AS oncelik_ad,
                        o.Ticket_Oncelikler_renk AS oncelik_renk,
                        ku.kullanici_ad + ' ' + ku.kullanici_soyad AS olusturan,
                        CONVERT(VARCHAR(16), t.Tickets_son_yanit_tarihi, 120) AS son_yanit,
                        (SELECT COUNT(*) FROM Ticket_Mesajlar m WHERE m.Ticket_Mesajlar_ticket_id = t.Tickets_id AND m.Durum = 1) AS mesaj_sayisi
                    FROM Tickets t
                    INNER JOIN Ticket_Durumlar d ON t.Tickets_durum_id = d.Ticket_Durumlar_id
                    INNER JOIN Ticket_Oncelikler o ON t.Tickets_oncelik_id = o.Ticket_Oncelikler_id
                    LEFT JOIN kullanicilar ku ON t.Tickets_olusturan_kullanici_id = ku.kullanici_id
                    WHERE $where
                      AND (
                          -- Son mesajı müşteri yazmış (ic_not değil)
                          (SELECT TOP 1 Ticket_Mesajlar_yazan_kul_id
                           FROM Ticket_Mesajlar
                           WHERE Ticket_Mesajlar_ticket_id = t.Tickets_id
                             AND Durum = 1
                             AND Ticket_Mesajlar_ic_not = 0
                           ORDER BY OlusturmaTarihi DESC
                          ) = t.Tickets_olusturan_kullanici_id
                      )
                    ORDER BY o.Ticket_Oncelikler_sira ASC, t.Tickets_son_yanit_tarihi DESC
                ", $p);
                echo json_encode(['success' => true, 'data' => $data]);
                break;

            // ── Kişisel pano ──────────────────────────────────────────
            case 'kisisel_istatistik':
                $onay = $db->fetchOne("SELECT COUNT(*) AS sayi $onayFrom WHERE $onayKosul")['sayi'] ?? 0;

                $takip = $db->fetchOne("
                    SELECT COUNT(*) AS toplam,
                           SUM(CASE WHEN t.Tickets_kaynak_id IS NULL THEN 1 ELSE 0 END) AS proje_disi
                    FROM Tickets t
                    INNER JOIN Ticket_Durumlar d ON t.Tickets_durum_id = d.Ticket_Durumlar_id
                    WHERE t.Durum = 1 AND d.Ticket_Durumlar_kapatma_durumu = 0 AND $takipKosul
                ") ?: [];

                $cronHata = $db->fetchOne("
                    SELECT COUNT(*) AS sayi FROM CronCalismaLog
                    WHERE CronCalismaLog_BaslangicTarihi >= CAST(GETDATE() AS DATE)
                      AND CronCalismaLog_CalismaDurum = 2
                ")['sayi'] ?? 0;

                $aiHata = $db->fetchOne("
                    SELECT COUNT(*) AS sayi FROM Ticket_AI_Oturumlari o
                    INNER JOIN Tanim_AI_Durumlari d ON d.Tanim_AI_Durumlari_id = o.Ticket_AI_Oturumlari_durum_id
                    WHERE o.Durum = 1 AND d.Tanim_AI_Durumlari_kod = 'hata'
                      AND o.Ticket_AI_Oturumlari_son_islem >= CAST(GETDATE() AS DATE)
                ")['sayi'] ?? 0;

                echo json_encode(['success' => true, 'data' => [
                    'onay_bekleyen' => intval($onay),
                    'takip'         => intval($takip['toplam'] ?? 0),
                    'takip_proje_disi' => intval($takip['proje_disi'] ?? 0),
                    'cron_hata'     => intval($cronHata) + intval($aiHata),
                ]]);
                break;

            case 'takvim':
                $yil = (int)($_POST['yil'] ?? 0);
                $ay  = (int)($_POST['ay'] ?? 0);
                if ($yil < 2000 || $yil > 2100 || $ay < 1 || $ay > 12) {
                    throw new Exception('Geçersiz ay');
                }
                $bas = sprintf('%04d-%02d-01', $yil, $ay);
                $bit = date('Y-m-d', strtotime($bas . ' +1 month'));

                $data = $db->fetchAll("
                    SELECT CONVERT(VARCHAR(10), g.Ticket_Gorevler_hatirlatma_tarihi, 23) AS gun,
                           SUM(CASE WHEN $takipKosul THEN 0 ELSE 1 END) AS gorev,
                           SUM(CASE WHEN $takipKosul THEN 1 ELSE 0 END) AS takip
                    FROM Ticket_Gorevler g
                    INNER JOIN Tickets t ON t.Tickets_id = g.Ticket_Gorevler_ticket_id AND t.Durum = 1
                    LEFT JOIN Ticket_Durumlar gd ON gd.Ticket_Durumlar_id = g.Ticket_Gorevler_durum_id
                    WHERE g.Durum = 1 AND ISNULL(gd.Ticket_Durumlar_kapatma_durumu, 0) = 0
                      AND g.Ticket_Gorevler_hatirlatma_tarihi >= ? AND g.Ticket_Gorevler_hatirlatma_tarihi < ?
                    GROUP BY CONVERT(VARCHAR(10), g.Ticket_Gorevler_hatirlatma_tarihi, 23)
                ", [$bas, $bit]);
                echo json_encode(['success' => true, 'data' => $data]);
                break;

            case 'gun':
                $tarih = (string)($_POST['tarih'] ?? '');
                $dt = DateTime::createFromFormat('!Y-m-d', $tarih);
                if (!$dt || $dt->format('Y-m-d') !== $tarih) {
                    throw new Exception('Geçersiz tarih');
                }
                $bas = $tarih;
                $bit = $dt->modify('+1 day')->format('Y-m-d');

                // Saat akışı: görev hatırlatmaları, bana atanmış / [Takip] ticket mesajları,
                // AI yanıtları (ticket başına gün özeti) ve hatalı cron çalışmaları
                $data = $db->fetchAll("
                    SELECT TOP 200 CONVERT(VARCHAR(5), x.zaman, 108) AS saat, x.tur, x.ticket_id, x.ticket_no, x.baslik, x.detay
                    FROM (
                        SELECT g.Ticket_Gorevler_hatirlatma_tarihi AS zaman, CAST('gorev' AS VARCHAR(10)) AS tur,
                               t.Tickets_id AS ticket_id, t.Tickets_no AS ticket_no,
                               CAST(g.Ticket_Gorevler_baslik AS NVARCHAR(400)) AS baslik,
                               CAST(t.Tickets_konu AS NVARCHAR(400)) AS detay
                        FROM Ticket_Gorevler g
                        INNER JOIN Tickets t ON t.Tickets_id = g.Ticket_Gorevler_ticket_id AND t.Durum = 1
                        WHERE g.Durum = 1
                          AND g.Ticket_Gorevler_hatirlatma_tarihi >= ? AND g.Ticket_Gorevler_hatirlatma_tarihi < ?

                        UNION ALL
                        SELECT m.OlusturmaTarihi,
                               CAST(CASE WHEN m.Ticket_Mesajlar_ic_not = 1 THEN 'ic_not' ELSE 'mesaj' END AS VARCHAR(10)),
                               t.Tickets_id, t.Tickets_no,
                               CAST(t.Tickets_konu AS NVARCHAR(400)),
                               CAST(COALESCE(NULLIF(LTRIM(RTRIM(ISNULL(k.kullanici_ad, '') + ' ' + ISNULL(k.kullanici_soyad, ''))), ''),
                                             LTRIM(RTRIM(ISNULL(m.Ticket_Mesajlar_yazan_ad, '') + ' ' + ISNULL(m.Ticket_Mesajlar_yazan_soyad, '')))) AS NVARCHAR(400))
                        FROM Ticket_Mesajlar m
                        INNER JOIN Tickets t ON t.Tickets_id = m.Ticket_Mesajlar_ticket_id AND t.Durum = 1
                        LEFT JOIN kullanicilar k ON k.kullanici_id = m.Ticket_Mesajlar_yazan_kul_id
                        WHERE m.Durum = 1
                          AND m.OlusturmaTarihi >= ? AND m.OlusturmaTarihi < ?
                          AND (t.Tickets_atanan_kullanici_id = ? OR $takipKosul)

                        UNION ALL
                        SELECT MIN(am.OlusturmaTarihi), CAST('ai' AS VARCHAR(10)),
                               t.Tickets_id, t.Tickets_no,
                               CAST(t.Tickets_konu AS NVARCHAR(400)),
                               CAST(CAST(COUNT(*) AS VARCHAR(10)) + ' AI yanıtı' AS NVARCHAR(400))
                        FROM Ticket_AI_Mesajlar am
                        INNER JOIN Ticket_AI_Oturumlari o ON o.Ticket_AI_Oturumlari_id = am.Ticket_AI_Mesajlar_oturum_id
                        INNER JOIN Tickets t ON t.Tickets_id = o.Ticket_AI_Oturumlari_ticket_id AND t.Durum = 1
                        WHERE am.Ticket_AI_Mesajlar_rol = 'asistan'
                          AND am.OlusturmaTarihi >= ? AND am.OlusturmaTarihi < ?
                        GROUP BY t.Tickets_id, t.Tickets_no, t.Tickets_konu

                        UNION ALL
                        SELECT l.CronCalismaLog_BaslangicTarihi, CAST('cron_hata' AS VARCHAR(10)),
                               NULL, NULL,
                               CAST(cg.CronGorevler_Ad AS NVARCHAR(400)),
                               CAST(LEFT(ISNULL(l.CronCalismaLog_Sonuc, ''), 300) AS NVARCHAR(400))
                        FROM CronCalismaLog l
                        INNER JOIN CronGorevler cg ON cg.CronGorevler_Id = l.CronCalismaLog_GorevId
                        WHERE l.CronCalismaLog_CalismaDurum = 2
                          AND l.CronCalismaLog_BaslangicTarihi >= ? AND l.CronCalismaLog_BaslangicTarihi < ?
                    ) x
                    ORDER BY x.zaman
                ", [$bas, $bit, $bas, $bit, $kullaniciId, $bas, $bit, $bas, $bit]);

                $gorevler = $db->fetchAll("
                    SELECT g.Ticket_Gorevler_id, g.Ticket_Gorevler_baslik AS baslik,
                           CONVERT(VARCHAR(5), g.Ticket_Gorevler_hatirlatma_tarihi, 108) AS saat,
                           t.Tickets_id, t.Tickets_no, t.Tickets_konu,
                           CAST(ISNULL(gd.Ticket_Durumlar_kapatma_durumu, 0) AS INT) AS kapali,
                           CAST(CASE WHEN $takipKosul THEN 1 ELSE 0 END AS INT) AS takip
                    FROM Ticket_Gorevler g
                    INNER JOIN Tickets t ON t.Tickets_id = g.Ticket_Gorevler_ticket_id AND t.Durum = 1
                    LEFT JOIN Ticket_Durumlar gd ON gd.Ticket_Durumlar_id = g.Ticket_Gorevler_durum_id
                    WHERE g.Durum = 1
                      AND g.Ticket_Gorevler_hatirlatma_tarihi >= ? AND g.Ticket_Gorevler_hatirlatma_tarihi < ?
                    ORDER BY g.Ticket_Gorevler_hatirlatma_tarihi
                ", [$bas, $bit]);

                echo json_encode(['success' => true, 'data' => ['akis' => $data, 'gorevler' => $gorevler]]);
                break;

            case 'takip':
                $data = $db->fetchAll("
                    SELECT TOP 20
                        t.Tickets_id, t.Tickets_no, t.Tickets_konu,
                        kay.Ticket_Kaynak_ad AS proje,
                        d.Ticket_Durumlar_ad AS durum_ad, d.Ticket_Durumlar_renk AS durum_renk,
                        sg.baslik AS sonraki_gorev,
                        CONVERT(VARCHAR(16), sg.tarih, 120) AS sonraki_tarih,
                        CONVERT(VARCHAR(16), COALESCE(t.Tickets_son_yanit_tarihi, t.GuncellemeTarihi, t.OlusturmaTarihi), 120) AS son_hareket
                    FROM Tickets t
                    INNER JOIN Ticket_Durumlar d ON t.Tickets_durum_id = d.Ticket_Durumlar_id
                    LEFT JOIN Ticket_Kaynak kay ON kay.Ticket_Kaynak_id = t.Tickets_kaynak_id
                    OUTER APPLY (
                        SELECT TOP 1 g.Ticket_Gorevler_baslik AS baslik, g.Ticket_Gorevler_hatirlatma_tarihi AS tarih
                        FROM Ticket_Gorevler g
                        LEFT JOIN Ticket_Durumlar gd ON gd.Ticket_Durumlar_id = g.Ticket_Gorevler_durum_id
                        WHERE g.Ticket_Gorevler_ticket_id = t.Tickets_id AND g.Durum = 1
                          AND ISNULL(gd.Ticket_Durumlar_kapatma_durumu, 0) = 0
                        ORDER BY CASE WHEN g.Ticket_Gorevler_hatirlatma_tarihi IS NULL THEN 1 ELSE 0 END,
                                 g.Ticket_Gorevler_hatirlatma_tarihi
                    ) sg
                    WHERE t.Durum = 1 AND d.Ticket_Durumlar_kapatma_durumu = 0 AND $takipKosul
                    ORDER BY CASE WHEN sg.tarih IS NULL THEN 1 ELSE 0 END, sg.tarih,
                             COALESCE(t.Tickets_son_yanit_tarihi, t.GuncellemeTarihi, t.OlusturmaTarihi) DESC
                ");
                echo json_encode(['success' => true, 'data' => $data]);
                break;

            case 'onay':
                $data = $db->fetchAll("
                    SELECT TOP 20
                        t.Tickets_id, t.Tickets_no, t.Tickets_konu,
                        ad.Tanim_AI_Durumlari_ad AS durum_ad, ad.Tanim_AI_Durumlari_renk AS durum_renk,
                        CONVERT(VARCHAR(16), o.Ticket_AI_Oturumlari_son_islem, 120) AS son_islem
                    $onayFrom
                    WHERE $onayKosul
                    ORDER BY o.Ticket_AI_Oturumlari_son_islem DESC
                ");
                echo json_encode(['success' => true, 'data' => $data]);
                break;

            case 'cron_bugun':
                $data = $db->fetchAll("
                    SELECT g.CronGorevler_Ad AS ad, g.CronGorevler_GorevKodu AS kod,
                           ISNULL(x.calisma, 0) AS calisma, ISNULL(x.hata, 0) AS hata, ISNULL(x.calisan, 0) AS calisan,
                           CONVERT(VARCHAR(16), x.son, 120) AS son
                    FROM CronGorevler g
                    OUTER APPLY (
                        SELECT COUNT(*) AS calisma,
                               SUM(CASE WHEN l.CronCalismaLog_CalismaDurum = 2 THEN 1 ELSE 0 END) AS hata,
                               SUM(CASE WHEN l.CronCalismaLog_CalismaDurum = 0 THEN 1 ELSE 0 END) AS calisan,
                               MAX(l.CronCalismaLog_BaslangicTarihi) AS son
                        FROM CronCalismaLog l
                        WHERE l.CronCalismaLog_GorevId = g.CronGorevler_Id
                          AND l.CronCalismaLog_BaslangicTarihi >= CAST(GETDATE() AS DATE)
                    ) x
                    WHERE g.Durum = 1
                    ORDER BY g.CronGorevler_Ad
                ");

                $aiHata = $db->fetchAll("
                    SELECT TOP 5 t.Tickets_id, t.Tickets_no,
                           LEFT(ISNULL(o.Ticket_AI_Oturumlari_son_hata, ''), 200) AS hata,
                           CONVERT(VARCHAR(16), o.Ticket_AI_Oturumlari_son_islem, 120) AS son
                    FROM Ticket_AI_Oturumlari o
                    INNER JOIN Tanim_AI_Durumlari d ON d.Tanim_AI_Durumlari_id = o.Ticket_AI_Oturumlari_durum_id
                    INNER JOIN Tickets t ON t.Tickets_id = o.Ticket_AI_Oturumlari_ticket_id
                    WHERE o.Durum = 1 AND d.Tanim_AI_Durumlari_kod = 'hata'
                      AND o.Ticket_AI_Oturumlari_son_islem >= CAST(GETDATE() AS DATE)
                    ORDER BY o.Ticket_AI_Oturumlari_son_islem DESC
                ");

                echo json_encode(['success' => true, 'data' => ['cron' => $data, 'ai_hata' => $aiHata]]);
                break;

            case 'hizli_ara':
                $baslik = trim((string)($_POST['baslik'] ?? ''));
                if (mb_strlen($baslik, 'UTF-8') < 3) {
                    throw new Exception('Başlık en az 3 karakter olmalı');
                }
                $ajan  = $panelAjan();
                $sonuc = komutAra($db, preg_replace('/^\[Takip\]\s*/iu', '', $baslik), ['limit' => 10], $ajan);

                // Ekleme yalnız bu başlık arandıktan sonra yapılabilir
                $_SESSION['dashboard_hizli_ara'] = mb_strtolower($baslik, 'UTF-8');
                echo json_encode(['success' => true, 'data' => $sonuc['ticketlar']]);
                break;

            case 'hizli_ekle':
                $baslik = trim((string)($_POST['baslik'] ?? ''));
                $proje  = trim((string)($_POST['proje'] ?? ''));
                $hatirlatma = trim((string)($_POST['hatirlatma'] ?? ''));
                $not    = trim((string)($_POST['not'] ?? ''));

                if (mb_strlen($baslik, 'UTF-8') < 3) {
                    throw new Exception('Başlık en az 3 karakter olmalı');
                }
                if (($_SESSION['dashboard_hizli_ara'] ?? '') !== mb_strtolower($baslik, 'UTF-8')) {
                    throw new Exception('Eklemeden önce bu başlıkla mevcut kayıt araması yapın');
                }

                $ajan = $panelAjan();
                $konu = preg_match('/^\[Takip\]/iu', $baslik) ? $baslik : '[Takip] ' . $baslik;
                $gorevBaslik = trim(preg_replace('/^\[Takip\]\s*/iu', '', $baslik));

                // Hatırlatma tarihini ticket açılmadan doğrula (yarım kayıt kalmasın)
                if ($hatirlatma !== '') {
                    $tarih = GorevHatirlatma::tarihCoz($db, $hatirlatma);
                    if ($tarih <= app_now()) {
                        throw new Exception('Hatırlatma tarihi geçmişte olamaz');
                    }
                }

                $acilis = komutAc($db, $ajan, $konu, $not !== '' ? $not : $gorevBaslik, '', [
                    'proje'  => $proje !== '' ? $proje : null,
                    'durum'  => 'Beklemede',
                    'atanan' => 'ben',
                ]);
                unset($_SESSION['dashboard_hizli_ara']);

                $gorevHata = null;
                if ($hatirlatma !== '') {
                    try {
                        komutGorevEkle($db, (int)$acilis['ticket_id'], $ajan, [
                            'baslik'     => $gorevBaslik,
                            'hatirlatma' => $hatirlatma,
                        ], dirname(__DIR__, 2));
                    } catch (Exception $e) {
                        $gorevHata = $e->getMessage();
                    }
                }

                echo json_encode(['success' => true, 'data' => [
                    'ticket_id'  => (int)$acilis['ticket_id'],
                    'ticket_no'  => $acilis['ticket_no'],
                    'gorev_hata' => $gorevHata,
                ]]);
                break;

            default:
                echo json_encode(['success' => false, 'message' => 'Geçersiz işlem']);
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'Hata: ' . $e->getMessage()]);
    }
    exit;
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ana Sayfa - <?= htmlspecialchars($siteTitle) ?></title>

    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fontsource/source-sans-3@5.0.12/index.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.1/font/bootstrap-icons.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="/admin/assets/css/adminlte.min.css">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    <link rel="stylesheet" href="/admin/assets/css/custom.css">
    <?php if ($isAdmin): ?>
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
    <link rel="stylesheet" href="/admin/assets/css/dashboard.css?v=<?= @filemtime(__DIR__ . '/../assets/css/dashboard.css') ?>">
    <?php endif; ?>
    <style>
        .dashboard-card { transition: transform 0.2s, box-shadow 0.2s; border: none; }
        .dashboard-card:hover { transform: translateY(-3px); box-shadow: 0 8px 25px rgba(0,0,0,0.1); }
        .small-box .inner h3 { font-size: 2rem; font-weight: 700; }
        .small-box .inner p { font-size: 0.9rem; }
        .table-dashboard th { font-size: 0.8rem; text-transform: uppercase; letter-spacing: 0.5px; color: #6c757d; border-top: none; }
        .table-dashboard td { font-size: 0.85rem; vertical-align: middle; }
    </style>
</head>
<body class="layout-fixed sidebar-expand-lg sidebar-open bg-body-tertiary">
    <div class="app-wrapper">
        <?php include __DIR__ . '/../includes/header.php'; ?>
        <?php include __DIR__ . '/../includes/sidebar.php'; ?>

        <main class="app-main">
            <div class="app-content">
                <div class="container-fluid">

                    <!-- InfoBox'lar -->
                    <div class="row mb-4">
                        <div class="col-6 col-lg-3">
                            <div class="small-box text-bg-warning dashboard-card">
                                <div class="inner">
                                    <h3 id="ib_acik">-</h3>
                                    <p>Açık Ticket</p>
                                </div>
                                <div class="small-box-icon"><i class="bi bi-circle"></i></div>
                                <a href="/admin/ticket-liste" class="small-box-footer link-light link-underline-opacity-0 link-underline-opacity-50-hover">
                                    Listeye Git <i class="bi bi-arrow-right-circle ms-1"></i>
                                </a>
                            </div>
                        </div>
                        <div class="col-6 col-lg-3">
                            <div class="small-box text-bg-primary dashboard-card">
                                <div class="inner">
                                    <h3 id="ib_bana_atanan">-</h3>
                                    <p>Bana Atanan</p>
                                </div>
                                <div class="small-box-icon"><i class="bi bi-person-check"></i></div>
                                <a href="/admin/ticket-liste" class="small-box-footer link-light link-underline-opacity-0 link-underline-opacity-50-hover">
                                    Detaylar <i class="bi bi-arrow-right-circle ms-1"></i>
                                </a>
                            </div>
                        </div>
                        <div class="col-6 col-lg-3">
                            <div class="small-box text-bg-success dashboard-card">
                                <div class="inner">
                                    <h3 id="ib_bugun">-</h3>
                                    <p>Bugün Açılan</p>
                                </div>
                                <div class="small-box-icon"><i class="bi bi-calendar-plus"></i></div>
                                <a href="/admin/ticket-liste" class="small-box-footer link-light link-underline-opacity-0 link-underline-opacity-50-hover">
                                    Detaylar <i class="bi bi-arrow-right-circle ms-1"></i>
                                </a>
                            </div>
                        </div>
                        <div class="col-6 col-lg-3">
                            <div class="small-box text-bg-danger dashboard-card">
                                <div class="inner">
                                    <h3 id="ib_acil">-</h3>
                                    <p>Acil Ticket</p>
                                </div>
                                <div class="small-box-icon"><i class="bi bi-exclamation-triangle"></i></div>
                                <a href="/admin/ticket-liste" class="small-box-footer link-light link-underline-opacity-0 link-underline-opacity-50-hover">
                                    Detaylar <i class="bi bi-arrow-right-circle ms-1"></i>
                                </a>
                            </div>
                        </div>
                    </div>

                    <?php if ($isAdmin): ?>
                    <!-- Kişisel InfoBox'lar (yalnız Bilgi İşlem) -->
                    <div class="row mb-4">
                        <div class="col-6 col-lg">
                            <div class="small-box text-bg-primary dashboard-card">
                                <div class="inner">
                                    <h3><i class="bi bi-chat-square-dots"></i></h3>
                                    <p>AI Asistan</p>
                                </div>
                                <div class="small-box-icon"><i class="bi bi-stars"></i></div>
                                <a href="/admin/ai-asistan" class="small-box-footer link-light link-underline-opacity-0 link-underline-opacity-50-hover">
                                    Yeni Sohbet <i class="bi bi-arrow-right-circle ms-1"></i>
                                </a>
                            </div>
                        </div>
                        <div class="col-6 col-lg">
                            <div class="small-box text-bg-info dashboard-card">
                                <div class="inner">
                                    <h3 id="ib_onay">-</h3>
                                    <p>Onay Bekleyen</p>
                                </div>
                                <div class="small-box-icon"><i class="bi bi-robot"></i></div>
                                <a href="#kart_onay" class="small-box-footer link-light link-underline-opacity-0 link-underline-opacity-50-hover">
                                    Kuyruğa Git <i class="bi bi-arrow-down-circle ms-1"></i>
                                </a>
                            </div>
                        </div>
                        <div class="col-6 col-lg">
                            <div class="small-box text-bg-secondary dashboard-card">
                                <div class="inner">
                                    <h3 id="ib_takip">-</h3>
                                    <p>Takip Edilen <small id="ib_takip_proje_disi" class="opacity-75"></small></p>
                                </div>
                                <div class="small-box-icon"><i class="bi bi-binoculars"></i></div>
                                <a href="#kart_takip" class="small-box-footer link-light link-underline-opacity-0 link-underline-opacity-50-hover">
                                    Takiplere Git <i class="bi bi-arrow-down-circle ms-1"></i>
                                </a>
                            </div>
                        </div>
                        <div class="col-6 col-lg">
                            <div class="small-box text-bg-dark dashboard-card" id="kutu_cron">
                                <div class="inner">
                                    <h3 id="ib_cron_hata">-</h3>
                                    <p>Bugün Cron / AI Hatası</p>
                                </div>
                                <div class="small-box-icon"><i class="bi bi-gear-wide-connected"></i></div>
                                <a href="#kart_cron" class="small-box-footer link-light link-underline-opacity-0 link-underline-opacity-50-hover">
                                    Sonuçlara Git <i class="bi bi-arrow-down-circle ms-1"></i>
                                </a>
                            </div>
                        </div>
                        <div class="col-6 col-lg">
                            <div class="small-box text-bg-light dashboard-card border">
                                <div class="inner">
                                    <h3><i class="bi bi-lightning-charge"></i></h3>
                                    <p>Hızlı İş Ekle</p>
                                </div>
                                <div class="small-box-icon"><i class="bi bi-plus-square"></i></div>
                                <a href="#" id="btn_hizli_ac" class="small-box-footer link-dark link-underline-opacity-0 link-underline-opacity-50-hover">
                                    Formu Aç <i class="bi bi-arrow-down-circle ms-1"></i>
                                </a>
                            </div>
                        </div>
                    </div>

                    <!-- Hızlı iş ekleme (açılır panel) -->
                    <div class="collapse mb-4" id="panel_hizli">
                        <div class="card dashboard-card">
                            <div class="card-header">
                                <h3 class="card-title mb-0"><i class="bi bi-lightning-charge me-2"></i>Hızlı İş Ekle <small class="text-muted">— [Takip] ticket + görev olarak açılır</small></h3>
                            </div>
                            <div class="card-body">
                                <form id="form_hizli" autocomplete="off">
                                    <div class="row g-3">
                                        <div class="col-lg-5">
                                            <label class="form-label" for="hizli_baslik">Başlık <span class="text-danger">*</span></label>
                                            <input type="text" class="form-control" id="hizli_baslik" maxlength="190" placeholder="Örn: Tamrenk - bayi sitesi ödemesi" required>
                                        </div>
                                        <div class="col-lg-3">
                                            <label class="form-label" for="hizli_proje">Proje</label>
                                            <select class="form-select" id="hizli_proje">
                                                <option value="">Panel (proje dışı)</option>
                                                <?php foreach ($db->fetchAll("SELECT Ticket_Kaynak_kod, Ticket_Kaynak_ad FROM Ticket_Kaynak WHERE Durum = 1 AND Ticket_Kaynak_tip = 'web' ORDER BY Ticket_Kaynak_ad") as $p): ?>
                                                <option value="<?= htmlspecialchars($p['Ticket_Kaynak_kod']) ?>"><?= htmlspecialchars($p['Ticket_Kaynak_ad']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-lg-4">
                                            <label class="form-label" for="hizli_hatirlatma">Hatırlatma</label>
                                            <input type="datetime-local" class="form-control" id="hizli_hatirlatma">
                                        </div>
                                        <div class="col-12">
                                            <label class="form-label" for="hizli_not">Not</label>
                                            <textarea class="form-control" id="hizli_not" rows="3" placeholder="Muhatap, beklenen şey, sıradaki adım…"></textarea>
                                        </div>
                                    </div>
                                    <div class="d-flex gap-2 mt-3">
                                        <button type="button" class="btn btn-outline-primary" id="btn_hizli_ara"><i class="bi bi-search me-1"></i>Mevcut Kayıtları Ara</button>
                                        <button type="submit" class="btn btn-success" id="btn_hizli_ekle" disabled><i class="bi bi-plus-lg me-1"></i>Ekle</button>
                                    </div>
                                    <div id="hizli_sonuc" class="mt-3"></div>
                                </form>
                            </div>
                        </div>
                    </div>

                    <!-- Takvim + saat akışı -->
                    <div class="row mb-4">
                        <div class="col-lg-5 mb-4 mb-lg-0">
                            <div class="card dashboard-card h-100">
                                <div class="card-header d-flex justify-content-between align-items-center">
                                    <button type="button" class="btn btn-sm btn-outline-secondary" id="takvim_onceki" title="Önceki ay"><i class="bi bi-chevron-left"></i></button>
                                    <h3 class="card-title mb-0" id="takvim_baslik">-</h3>
                                    <button type="button" class="btn btn-sm btn-outline-secondary" id="takvim_sonraki" title="Sonraki ay"><i class="bi bi-chevron-right"></i></button>
                                </div>
                                <div class="card-body p-2">
                                    <div class="takvim" id="takvim"></div>
                                    <div class="small text-muted mt-2 px-1">
                                        <span class="takvim-nokta nokta-gorev"></span> Görev hatırlatması
                                        <span class="takvim-nokta nokta-takip ms-3"></span> Takip
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-lg-7">
                            <div class="card dashboard-card h-100">
                                <div class="card-header">
                                    <h3 class="card-title mb-0"><i class="bi bi-clock-history me-2"></i>Saat Akışı <small class="text-muted" id="akis_tarih"></small></h3>
                                </div>
                                <div class="card-body akis-govde" id="akis">
                                    <div class="text-center text-muted py-3">Yükleniyor...</div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Takip + onay kuyruğu -->
                    <div class="row mb-4">
                        <div class="col-lg-6 mb-4 mb-lg-0" id="kart_takip">
                            <div class="card dashboard-card h-100">
                                <div class="card-header">
                                    <h3 class="card-title mb-0"><i class="bi bi-binoculars me-2"></i>Takip Edilen İşler</h3>
                                </div>
                                <div class="card-body p-0">
                                    <div class="table-responsive">
                                        <table class="table table-hover table-dashboard mb-0">
                                            <thead>
                                                <tr>
                                                    <th>Konu</th>
                                                    <th>Proje</th>
                                                    <th>Sıradaki</th>
                                                </tr>
                                            </thead>
                                            <tbody id="tbl_takip">
                                                <tr><td colspan="3" class="text-center text-muted py-3">Yükleniyor...</td></tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-lg-6" id="kart_onay">
                            <div class="card dashboard-card h-100">
                                <div class="card-header">
                                    <h3 class="card-title mb-0"><i class="bi bi-robot me-2"></i>Onay Kuyruğu</h3>
                                </div>
                                <div class="card-body p-0">
                                    <div class="table-responsive">
                                        <table class="table table-hover table-dashboard mb-0">
                                            <thead>
                                                <tr>
                                                    <th>No</th>
                                                    <th>Konu</th>
                                                    <th>Durum</th>
                                                    <th>Son İşlem</th>
                                                </tr>
                                            </thead>
                                            <tbody id="tbl_onay">
                                                <tr><td colspan="4" class="text-center text-muted py-3">Yükleniyor...</td></tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Tablolar -->
                    <div class="row mb-4">
                        <!-- Yeni Açılan Ticketlar -->
                        <div class="col-lg-6">
                            <div class="card dashboard-card h-100">
                                <div class="card-header d-flex justify-content-between align-items-center">
                                    <h3 class="card-title mb-0"><i class="bi bi-ticket-perforated me-2"></i>Yeni Açılan Ticketlar</h3>
                                    <a href="/admin/ticket-ekle" class="btn btn-success btn-sm"><i class="bi bi-plus me-1"></i>Yeni</a>
                                </div>
                                <div class="card-body p-0">
                                    <div class="table-responsive">
                                        <table class="table table-hover table-dashboard mb-0">
                                            <thead>
                                                <tr>
                                                    <th>No</th>
                                                    <th>Konu</th>
                                                    <th>Öncelik</th>
                                                    <th>Durum</th>
                                                    <th>Tarih</th>
                                                </tr>
                                            </thead>
                                            <tbody id="tbl_son_ticketlar">
                                                <tr><td colspan="5" class="text-center text-muted py-3">Yükleniyor...</td></tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <!-- Bekleyen / Atanan Ticketlar -->
                        <div class="col-lg-6">
                            <div class="card dashboard-card h-100">
                                <div class="card-header">
                                    <h3 class="card-title mb-0"><i class="bi bi-hourglass-split me-2"></i>Yanıt Bekleyen Ticketlar</h3>
                                </div>
                                <div class="card-body p-0">
                                    <div class="table-responsive">
                                        <table class="table table-hover table-dashboard mb-0">
                                            <thead>
                                                <tr>
                                                    <th>No</th>
                                                    <th>Konu</th>
                                                    <th>Öncelik</th>
                                                    <th>Mesaj</th>
                                                    <th>Son Yanıt</th>
                                                </tr>
                                            </thead>
                                            <tbody id="tbl_bekleyen">
                                                <tr><td colspan="5" class="text-center text-muted py-3">Yükleniyor...</td></tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <?php if ($isAdmin): ?>
                    <!-- Cron sonuçları (bugün) -->
                    <div class="row mb-4" id="kart_cron">
                        <div class="col-12">
                            <div class="card dashboard-card">
                                <div class="card-header d-flex justify-content-between align-items-center">
                                    <h3 class="card-title mb-0"><i class="bi bi-gear-wide-connected me-2"></i>Cron Sonuçları (Bugün)</h3>
                                    <a href="/admin/cron-yonetimi" class="btn btn-outline-secondary btn-sm"><i class="bi bi-box-arrow-up-right me-1"></i>Cron Yönetimi</a>
                                </div>
                                <div class="card-body p-0">
                                    <div class="table-responsive">
                                        <table class="table table-hover table-dashboard mb-0">
                                            <thead>
                                                <tr>
                                                    <th>Görev</th>
                                                    <th class="text-end">Çalışma</th>
                                                    <th class="text-end">Hata</th>
                                                    <th class="text-end">Çalışan</th>
                                                    <th>Son Çalışma</th>
                                                </tr>
                                            </thead>
                                            <tbody id="tbl_cron">
                                                <tr><td colspan="5" class="text-center text-muted py-3">Yükleniyor...</td></tr>
                                            </tbody>
                                        </table>
                                    </div>
                                    <div id="cron_ai_hata"></div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                </div>
            </div>
        </main>

        <?php include __DIR__ . '/../includes/footer.php'; ?>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.11.8/dist/umd/popper.min.js" crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.7/dist/js/bootstrap.min.js" crossorigin="anonymous"></script>
    <script src="/admin/assets/js/adminlte.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.all.min.js"></script>
    <script src="/admin/assets/js/custom.js"></script>
    <script>
    function escHtml(str) {
        if (!str) return '';
        return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }

    const REFRESH_SURE = 60; // saniye

    function tumunuYukle() {
        loadDashboardStats();
        loadSonTicketlar();
        loadBekleyenTicketlar();
        if (typeof kisiselYukle === 'function') kisiselYukle();
    }

    $(document).ready(function() {
        tumunuYukle();
        setInterval(tumunuYukle, REFRESH_SURE * 1000);
    });

    function loadDashboardStats(callback) {
        $.post('', { action: 'dashboard_stats' }, function(res) {
            if (res && res.success) {
                const d = res.data;
                $('#ib_acik').text(d.acik_ticket ?? '-');
                $('#ib_bana_atanan').text(d.bana_atanan ?? '-');
                $('#ib_bugun').text(d.bugun_acilan ?? '-');
                $('#ib_acil').text(d.acil_ticket ?? '-');
            }
            if (typeof callback === 'function') callback();
        }, 'json').fail(function(xhr) {
            // Oturum süresi dolmuşsa sayfayı yenile
            if (xhr.status === 401 || (xhr.responseText && xhr.responseText.indexOf('login') !== -1)) {
                location.reload();
            }
            if (typeof callback === 'function') callback();
        });
    }

    // --- Ses Bildirimi ---
    let _audioCtx = null;
    function getAudioCtx() {
        if (!_audioCtx) _audioCtx = new (window.AudioContext || window.webkitAudioContext)();
        return _audioCtx;
    }

    function sesCaldir() {
        try {
            const ctx = getAudioCtx();
            // Çift ding: 880Hz → 1100Hz
            [880, 1100].forEach(function(frekans, i) {
                const osc  = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.type = 'sine';
                osc.frequency.setValueAtTime(frekans, ctx.currentTime + i * 0.18);
                gain.gain.setValueAtTime(0.4, ctx.currentTime + i * 0.18);
                gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + i * 0.18 + 0.5);
                osc.start(ctx.currentTime + i * 0.18);
                osc.stop(ctx.currentTime + i * 0.18 + 0.5);
            });
        } catch(e) { console.warn('Ses çalınamadı:', e); }
    }

    function yeniTicketBildirim(sayi, ilkKonu) {
        sesCaldir();

        // SweetAlert2 Toast
        Swal.fire({
            toast: true,
            position: 'top-end',
            icon: 'info',
            title: sayi + ' yeni ticket açıldı',
            text: ilkKonu ? '"' + ilkKonu + '"' : '',
            showConfirmButton: false,
            timer: 6000,
            timerProgressBar: true,
        });

        // Tarayıcı bildirim API (izin varsa)
        if (Notification && Notification.permission === 'granted') {
            new Notification('🎫 Yeni Ticket', {
                body: sayi + ' yeni ticket açıldı' + (ilkKonu ? ': ' + ilkKonu : ''),
                icon: '/admin/assets/img/favicon.png'
            });
        }
    }

    // Bilinen ticket ID seti (ilk yüklemede set edilir, sonraki yüklemelerde karşılaştırılır)
    let _bilinen_ticket_ids = null;
    let _ilk_yukleme = true;

    function loadSonTicketlar(callback) {
        $.post('', { action: 'son_ticketlar' }, function(res) {
            if (!res || !res.success || !res.data.length) {
                $('#tbl_son_ticketlar').html('<tr><td colspan="5" class="text-center text-muted py-3">Kayıt bulunamadı</td></tr>');
                _bilinen_ticket_ids = new Set();
                _ilk_yukleme = false;
                if (typeof callback === 'function') callback();
                return;
            }

            // Yeni ticket kontrolü
            const gelenIds = new Set(res.data.map(r => r.Tickets_id));
            if (!_ilk_yukleme && _bilinen_ticket_ids !== null) {
                const yeniIdler = [...gelenIds].filter(id => !_bilinen_ticket_ids.has(id));
                if (yeniIdler.length > 0) {
                    const ilkYeniTicket = res.data.find(r => yeniIdler.includes(r.Tickets_id));
                    yeniTicketBildirim(yeniIdler.length, ilkYeniTicket ? ilkYeniTicket.Tickets_konu : '');
                }
            }
            _bilinen_ticket_ids = gelenIds;
            _ilk_yukleme = false;

            let html = '';
            res.data.forEach(function(r) {
                html += '<tr>' +
                    '<td><a href="/admin/ticket-detay?id=' + r.Tickets_id + '" class="text-decoration-none"><span class="ticket-no">' + escHtml(r.Tickets_no) + '</span></a></td>' +
                    '<td><a href="/admin/ticket-detay?id=' + r.Tickets_id + '" class="text-decoration-none fw-semibold">' + escHtml(r.Tickets_konu) + '</a></td>' +
                    '<td><span class="badge" style="background-color:' + (r.oncelik_renk || '#6c757d') + '">' + escHtml(r.oncelik_ad) + '</span></td>' +
                    '<td><span class="badge" style="background-color:' + (r.durum_renk || '#6c757d') + '">' + escHtml(r.durum_ad) + '</span></td>' +
                    '<td><small class="text-muted">' + (r.tarih || '-') + '</small></td>' +
                    '</tr>';
            });
            $('#tbl_son_ticketlar').html(html);
            if (typeof callback === 'function') callback();
        }, 'json').fail(function(xhr) {
            if (xhr.status === 401 || (xhr.responseText && xhr.responseText.indexOf('login') !== -1)) {
                location.reload();
            }
            if (typeof callback === 'function') callback();
        });
    }

    function loadBekleyenTicketlar(callback) {
        $.post('', { action: 'bekleyen_ticketlar' }, function(res) {
            if (!res || !res.success || !res.data.length) {
                $('#tbl_bekleyen').html('<tr><td colspan="5" class="text-center text-muted py-3">Bekleyen ticket yok 🎉</td></tr>');
                if (typeof callback === 'function') callback();
                return;
            }
            let html = '';
            res.data.forEach(function(r) {
                html += '<tr>' +
                    '<td><a href="/admin/ticket-detay?id=' + r.Tickets_id + '" class="text-decoration-none"><span class="ticket-no">' + escHtml(r.Tickets_no) + '</span></a></td>' +
                    '<td><a href="/admin/ticket-detay?id=' + r.Tickets_id + '" class="text-decoration-none fw-semibold">' + escHtml(r.Tickets_konu) + '</a></td>' +
                    '<td><span class="badge" style="background-color:' + (r.oncelik_renk || '#6c757d') + '">' + escHtml(r.oncelik_ad) + '</span></td>' +
                    '<td><span class="badge text-bg-secondary">' + (r.mesaj_sayisi || 0) + '</span></td>' +
                    '<td><small class="text-muted">' + (r.son_yanit || '-') + '</small></td>' +
                    '</tr>';
            });
            $('#tbl_bekleyen').html(html);
            if (typeof callback === 'function') callback();
        }, 'json').fail(function(xhr) {
            if (xhr.status === 401 || (xhr.responseText && xhr.responseText.indexOf('login') !== -1)) {
                location.reload();
            }
            if (typeof callback === 'function') callback();
        });
    }
    </script>
    <?php if ($isAdmin): ?>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js" crossorigin="anonymous"></script>
    <script src="/admin/assets/js/dashboard.js?v=<?= @filemtime(__DIR__ . '/../assets/js/dashboard.js') ?>"></script>
    <?php endif; ?>
</body>
</html>
