<?php
/**
 * Görev: ai_takip_kuyrukla
 *
 * Otomatik mail takibi açık ticket'lardan sırası gelenleri tek bir AI takip oturumuna kuyruklar.
 * Kontrolü AI Asistan çalıştırıcısı (ai-calistirici.ps1, takip modu) yapar: Gmail'i yalnız okur,
 * gelişme varsa ticket'a iç not yazar ve atanan kişiye bildirim gönderir.
 *
 * Ticket başına ayar (ticket-ajan.php ac/guncelle --takip-sorgu / --takip-aralik / --takip-kapat):
 *   Tickets_takip_sorgu        Gmail arama ifadesi (ör. from:banka.com.tr)
 *   Tickets_takip_aralik_dk    Kontrol aralığı (dakika)
 *   Tickets_takip_son_kontrol  Son başarılı kontrol (çalıştırıcı yazar)
 *
 * Zamanlayıcı yalnız "sırası gelen var mı" diye bakar; sıklık ticket'tan gelir.
 * Kapatan durumdaki (Kapalı) ticket'lar taranmaz. Kuyrukta/çalışan takip oturumu varsa yenisi açılmaz.
 */

function gorev_ai_takip_kuyrukla(array $params, $db): array
{
    ob_start();

    $islemKullaniciId = (int)cronAyar($db, 'ai_takip_kullanici_id', '16');

    $kuyrukta = $db->fetchOne("SELECT Tanim_AI_Durumlari_id AS id FROM dbo.Tanim_AI_Durumlari WHERE Tanim_AI_Durumlari_kod = 'kuyrukta'");
    if (!$kuyrukta) {
        return ['durum' => 2, 'sonuc' => "Tanim_AI_Durumlari'nda 'kuyrukta' kodu yok.", 'cikti' => ob_get_clean()];
    }

    $bekleyen = $db->fetchOne("
        SELECT TOP 1 o.Ticket_AI_Oturumlari_id AS id
        FROM dbo.Ticket_AI_Oturumlari o
        INNER JOIN dbo.Tanim_AI_Durumlari d ON d.Tanim_AI_Durumlari_id = o.Ticket_AI_Oturumlari_durum_id
        WHERE o.Ticket_AI_Oturumlari_takip = 1 AND o.Durum = 1
          AND d.Tanim_AI_Durumlari_kod IN ('kuyrukta', 'calisiyor')
    ");
    if ($bekleyen) {
        return ['durum' => 1, 'sonuc' => "Bekleyen takip oturumu var (#{$bekleyen['id']}), yeni kuyruk acilmadi.", 'cikti' => ob_get_clean()];
    }

    $adaylar = $db->fetchAll("
        SELECT t.Tickets_id, t.Tickets_konu, t.Tickets_takip_aralik_dk,
               CONVERT(VARCHAR(16), t.Tickets_takip_son_kontrol, 120) AS son_kontrol
        FROM dbo.Tickets t
        LEFT JOIN dbo.Ticket_Durumlar dur ON dur.Ticket_Durumlar_id = t.Tickets_durum_id
        WHERE t.Durum = 1
          AND t.Tickets_takip_sorgu IS NOT NULL AND t.Tickets_takip_aralik_dk IS NOT NULL
          AND ISNULL(dur.Ticket_Durumlar_kapatma_durumu, 0) = 0
          AND (t.Tickets_takip_son_kontrol IS NULL
               OR DATEADD(MINUTE, t.Tickets_takip_aralik_dk, t.Tickets_takip_son_kontrol) <= GETDATE())
        ORDER BY t.Tickets_takip_son_kontrol
    ") ?: [];

    if (!$adaylar) {
        return ['durum' => 1, 'sonuc' => 'Sirasi gelen takip yok.', 'cikti' => ob_get_clean()];
    }

    foreach ($adaylar as $a) {
        echo "  #{$a['Tickets_id']} {$a['Tickets_konu']} (aralik {$a['Tickets_takip_aralik_dk']} dk, son kontrol: " . ($a['son_kontrol'] ?? '-') . ")\n";
    }

    $now = app_now();
    $oturumId = (int)$db->insert('dbo.Ticket_AI_Oturumlari', [
        'Ticket_AI_Oturumlari_durum_id' => (int)$kuyrukta['id'],
        'Ticket_AI_Oturumlari_takip'    => 1,
        'OlusturanKullanici'            => $islemKullaniciId,
        'OlusturmaTarihi'               => $now,
        'Durum'                         => 1,
    ]);
    if ($oturumId <= 0) {
        return ['durum' => 2, 'sonuc' => 'Takip oturumu olusturulamadi.', 'cikti' => ob_get_clean()];
    }

    // Çalıştırıcı ticket bilgisini çalışma anında DB'den okur; mesaj yalnız kontrol edilecek id'leri taşır
    $idler = array_map(static fn($a) => (int)$a['Tickets_id'], $adaylar);
    $db->insert('dbo.Ticket_AI_Mesajlar', [
        'Ticket_AI_Mesajlar_oturum_id' => $oturumId,
        'Ticket_AI_Mesajlar_rol'       => 'kullanici',
        'Ticket_AI_Mesajlar_icerik'    => json_encode(['ticketlar' => $idler]),
        'Ticket_AI_Mesajlar_durum_id'  => (int)$kuyrukta['id'],
        'OlusturanKullanici'           => $islemKullaniciId,
        'OlusturmaTarihi'              => $now,
        'Durum'                        => 1,
    ]);

    return [
        'durum' => 1,
        'sonuc' => count($idler) . " ticket takip kuyruguna alindi (oturum #{$oturumId}): #" . implode(', #', $idler),
        'cikti' => ob_get_clean(),
    ];
}
