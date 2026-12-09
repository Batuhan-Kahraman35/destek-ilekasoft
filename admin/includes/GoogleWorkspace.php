<?php
/**
 * Google Workspace API Katmanı — OrnekYazilim Destek
 *
 * Admin SDK Directory API (kullanıcı, grup üyeliği, birim, alan adı) + Enterprise License Manager API.
 * Portal'daki GoogleWorkspace sınıfının destek şemasına uyarlanmış hâlidir; Composer bağımlılığı yoktur,
 * servis hesabı JWT'si openssl ile imzalanır, istekler ham cURL ile atılır.
 *
 * Ayarlar veritabanından okunur (Entegrasyon_Kod = GOOGLE_WORKSPACE, varsayılan kanal):
 *   Kanal_Kullanici     → adına işlem yapılacak süper yönetici
 *   Kanal_Sifre         → servis hesabı JSON anahtarı
 *   Kanal_Parametreler  → Scopes, customer, lisans_urun, lisans_sku
 *
 * Yetki: Admin Console → Alan genelinde yetki (servis hesabı client_id + Scopes).
 * Google kullanıcı ID'si 21 hanelidir, METİN olarak tutulur.
 */

class GoogleWorkspace
{
    const ENTEGRASYON_KOD = 'GOOGLE_WORKSPACE';
    const TOKEN_URL       = 'https://oauth2.googleapis.com/token';
    const DIRECTORY_URL   = 'https://admin.googleapis.com/admin/directory/v1';
    const LISANS_URL      = 'https://licensing.googleapis.com/apps/licensing/v1';
    const TOKEN_OMRU_SN   = 3300;   // 55 dk (Google 60 dk veriyor)
    const SAYFA_BOYUTU    = 200;

    private $db;
    private array $config = [];
    private array $anahtar = [];
    private int $kanalId = 0;
    private ?int $userId;
    private string $hata = '';

    /** Kanal bazlı token önbelleği: [kanalId => ['token' => ..., 'zaman' => ts]] */
    private static array $tokenlar = [];

    public function __construct($db, ?int $userId = null)
    {
        $this->db     = $db;
        $this->userId = $userId;

        $kanal = $db->fetchOne("
            SELECT TOP 1 ek.*
            FROM EntegrasyonKanallari ek
            INNER JOIN Entegrasyon e ON ek.Kanal_Entegrasyon_Id = e.Entegrasyon_Id
            WHERE e.Entegrasyon_Kod = ?
              AND e.Entegrasyon_Durum = 1
              AND ek.Kanal_Varsayilan = 1
              AND ek.Kanal_Durum = 1
            ORDER BY ek.Kanal_Id
        ", [self::ENTEGRASYON_KOD]);

        if (!$kanal) {
            $this->hata = 'Google Workspace entegrasyon kanalı bulunamadı veya pasif.';
            return;
        }

        $this->kanalId = (int)$kanal['Kanal_Id'];
        $this->config = array_merge(
            ['customer' => 'my_customer', 'lisans_urun' => 'Google-Apps', 'lisans_sku' => ''],
            json_decode((string)($kanal['Kanal_Parametreler'] ?? ''), true) ?: [],
            ['admin' => trim((string)($kanal['Kanal_Kullanici'] ?? ''))]
        );
        $this->anahtar = json_decode((string)($kanal['Kanal_Sifre'] ?? ''), true) ?: [];

        if (empty($this->config['Scopes']) || !is_array($this->config['Scopes'])) {
            $this->hata = 'Kanal parametrelerinde Scopes tanımlı değil.';
        } elseif ($this->config['admin'] === '') {
            $this->hata = 'Kanalda yönetici e-postası (Kanal_Kullanici) tanımlı değil.';
        } elseif (($this->anahtar['type'] ?? '') !== 'service_account' || empty($this->anahtar['private_key'])) {
            $this->hata = 'Kanal şifre alanında geçerli bir servis hesabı JSON anahtarı yok.';
        }
    }

    public function hazirMi(): bool
    {
        return $this->hata === '';
    }

    public function getHata(): string
    {
        return $this->hata;
    }

    // ================================================================
    // Kimlik doğrulama
    // ================================================================

    private static function b64url(string $v): string
    {
        return rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
    }

    /** Servis hesabı JWT'si ile yönetici adına erişim token'ı al (önbellekli) */
    private function token(bool $zorla = false): ?string
    {
        $onbellek = self::$tokenlar[$this->kanalId] ?? null;
        if (!$zorla && $onbellek && (time() - $onbellek['zaman']) < self::TOKEN_OMRU_SN) {
            return $onbellek['token'];
        }

        $simdi  = time();
        $baslik = self::b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $icerik = self::b64url(json_encode([
            'iss'   => $this->anahtar['client_email'],
            'sub'   => $this->config['admin'],
            'scope' => implode(' ', $this->config['Scopes']),
            'aud'   => self::TOKEN_URL,
            'iat'   => $simdi,
            'exp'   => $simdi + 3600,
        ]));

        if (!openssl_sign($baslik . '.' . $icerik, $imza, $this->anahtar['private_key'], 'sha256WithRSAEncryption')) {
            $this->hata = 'JWT imzalanamadı, servis hesabı anahtarı geçersiz.';
            return null;
        }

        $c = curl_init(self::TOKEN_URL);
        curl_setopt_array($c, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion'  => $baslik . '.' . $icerik . '.' . self::b64url($imza),
            ]),
        ]);
        $ham  = curl_exec($c);
        $kod  = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        $cHat = curl_error($c);
        curl_close($c);

        $j = json_decode((string)$ham, true) ?: [];

        if ($cHat !== '' || $kod !== 200 || empty($j['access_token'])) {
            $hata = $cHat !== ''
                ? 'Google bağlantı hatası: ' . $cHat
                : 'Token alınamadı: ' . ($j['error'] ?? $kod) . ' ' . ($j['error_description'] ?? '');
            $this->logla('GW_TOKEN', '', ['url' => self::TOKEN_URL], $hata, $kod, 0, null);
            $this->hata = $hata;
            return null;
        }

        self::$tokenlar[$this->kanalId] = ['token' => $j['access_token'], 'zaman' => $simdi];
        return $j['access_token'];
    }

    // ================================================================
    // Transport
    // ================================================================

    /**
     * @param string $islem  Log işlem tipi (GW_KULLANICI_AC vb.)
     * @param string $hedef  Log alıcı alanı (e-posta / grup)
     * @param bool   $logla  Okuma çağrılarında false; hata olursa yine yazılır
     * @return array ['success' => bool, 'http' => int, 'data' => ?array, 'message' => string]
     */
    private function istek(string $yontem, string $url, ?array $govde, string $islem, string $hedef = '', bool $logla = true): array
    {
        if (!$this->hazirMi()) {
            return ['success' => false, 'http' => 0, 'data' => null, 'message' => $this->hata];
        }

        $deneme = 0;
        do {
            $token = $this->token($deneme > 0);
            if (!$token) {
                return ['success' => false, 'http' => 0, 'data' => null, 'message' => $this->hata];
            }

            $bas = microtime(true);
            $c = curl_init($url);
            $basliklar = ['Authorization: Bearer ' . $token, 'Accept: application/json'];
            curl_setopt_array($c, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 30,
                CURLOPT_CUSTOMREQUEST  => $yontem,
            ]);
            if ($govde !== null) {
                $basliklar[] = 'Content-Type: application/json';
                curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($govde, JSON_UNESCAPED_UNICODE));
            }
            curl_setopt($c, CURLOPT_HTTPHEADER, $basliklar);

            $ham  = curl_exec($c);
            $kod  = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
            $cHat = curl_error($c);
            curl_close($c);
            $sure = (int)round((microtime(true) - $bas) * 1000);

            $deneme++;
            // 401: token yenilenir. 429/5xx: bir kez bekleyip tekrar denenir.
            $tekrar = $deneme === 1 && ($kod === 401 || $kod === 429 || $kod >= 500);
            if ($tekrar && $kod !== 401) {
                sleep(1);
            }
        } while ($tekrar);

        $j = json_decode((string)$ham, true);

        if ($cHat !== '') {
            $hata = 'Google bağlantı hatası: ' . $cHat;
        } elseif ($kod >= 200 && $kod < 300) {
            $hata = '';
        } else {
            $hata = 'HTTP ' . $kod . ': ' . ($j['error']['message'] ?? 'bilinmeyen hata');
        }

        // Gövdede şifre olabilir; loga yalnız alan adları yazılır
        $logIstek = ['yontem' => $yontem, 'url' => $url];
        if ($govde !== null) {
            $logIstek['alanlar'] = array_keys($govde);
        }

        // Okumada 404 / 400 "bulunamadı" anlamına gelir (bkz. uyelik), hata olarak loglanmaz
        if ($logla || ($hata !== '' && !($yontem === 'GET' && in_array($kod, [400, 404], true)))) {
            $this->logla($islem, $hedef, $logIstek, $hata, $kod, $sure, $yontem === 'GET' ? null : $ham);
        }

        return [
            'success' => $hata === '',
            'http'    => $kod,
            'data'    => is_array($j) ? $j : null,
            'message' => $hata,
        ];
    }

    private static function kodla(string $anahtar): string
    {
        return rawurlencode(trim($anahtar));
    }

    // ================================================================
    // Kullanıcılar
    // ================================================================

    /**
     * Ad, soyad veya e-postada arama (Directory API serbest metin sorgusu).
     * @param string $ifade Boşsa ilk $limit kullanıcı
     */
    public function kullaniciAra(string $ifade, int $limit = 20, bool $askidakiler = true): array
    {
        $sorgu = trim($ifade) !== '' ? "'" . str_replace("'", '', trim($ifade)) . "'" : '';
        if (!$askidakiler) {
            $sorgu = trim($sorgu . ' isSuspended=false');
        }

        $url = self::DIRECTORY_URL . '/users?customer=' . rawurlencode($this->config['customer'])
             . '&maxResults=' . max(1, min($limit, self::SAYFA_BOYUTU))
             . '&orderBy=email'
             . '&fields=' . rawurlencode('users(id,primaryEmail,name(givenName,familyName),suspended,orgUnitPath,lastLoginTime,creationTime)')
             . ($sorgu !== '' ? '&query=' . rawurlencode($sorgu) : '');

        $r = $this->istek('GET', $url, null, 'GW_KULLANICI_ARA', '', false);
        if (!$r['success']) {
            return ['success' => false, 'data' => [], 'message' => $r['message']];
        }

        return ['success' => true, 'data' => array_map([self::class, 'kullaniciNormalize'], $r['data']['users'] ?? []), 'message' => ''];
    }

    /** Tek kullanıcı; bulunamazsa success=true, data=null */
    public function kullaniciGetir(string $kullanici): array
    {
        $r = $this->istek('GET', self::DIRECTORY_URL . '/users/' . self::kodla($kullanici), null, 'GW_KULLANICI_GETIR', $kullanici, false);

        if ($r['http'] === 404) {
            return ['success' => true, 'data' => null, 'message' => ''];
        }
        if (!$r['success']) {
            return ['success' => false, 'data' => null, 'message' => $r['message']];
        }
        return ['success' => true, 'data' => self::kullaniciNormalize($r['data']), 'message' => ''];
    }

    /** Yeni hesap; ilk girişte şifre değişimi zorunlu */
    public function hesapAc(string $ad, string $soyad, string $eposta, string $sifre, string $birim = '/'): array
    {
        $r = $this->istek('POST', self::DIRECTORY_URL . '/users', [
            'primaryEmail'              => trim($eposta),
            'name'                      => ['givenName' => trim($ad), 'familyName' => trim($soyad)],
            'password'                  => $sifre,
            'changePasswordAtNextLogin' => true,
            'orgUnitPath'               => $birim !== '' ? $birim : '/',
        ], 'GW_KULLANICI_AC', $eposta);

        return self::sonuc($r);
    }

    public function askiyaAl(string $kullanici): array
    {
        return self::sonuc($this->istek('PATCH', self::DIRECTORY_URL . '/users/' . self::kodla($kullanici),
            ['suspended' => true], 'GW_ASKIYA_AL', $kullanici));
    }

    // ================================================================
    // Gruplar
    // ================================================================

    /**
     * Gruplar; $kullanici verilirse yalnız o kullanıcının üye olduğu gruplar.
     * @param string $ifade Grup adı / e-postası içinde arama (istemci tarafında süzülür)
     */
    public function gruplar(string $ifade = '', string $kullanici = ''): array
    {
        $liste = [];
        $sayfa = null;

        do {
            $url = self::DIRECTORY_URL . '/groups?maxResults=' . self::SAYFA_BOYUTU
                 . ($kullanici !== ''
                     ? '&userKey=' . self::kodla($kullanici)
                     : '&customer=' . rawurlencode($this->config['customer']))
                 . '&fields=' . rawurlencode('groups(id,email,name,description,directMembersCount),nextPageToken')
                 . ($sayfa ? '&pageToken=' . rawurlencode($sayfa) : '');

            $r = $this->istek('GET', $url, null, 'GW_GRUP_LISTE', $kullanici, false);
            if (!$r['success']) {
                return ['success' => false, 'data' => [], 'message' => $r['message']];
            }

            foreach ($r['data']['groups'] ?? [] as $g) {
                $liste[] = [
                    'email'    => (string)($g['email'] ?? ''),
                    'ad'       => (string)($g['name'] ?? ''),
                    'aciklama' => (string)($g['description'] ?? ''),
                    'uye_sayisi' => (int)($g['directMembersCount'] ?? 0),
                ];
            }
            $sayfa = $r['data']['nextPageToken'] ?? null;
        } while ($sayfa);

        $ifade = mb_strtolower(trim($ifade), 'UTF-8');
        if ($ifade !== '') {
            $liste = array_values(array_filter($liste, static fn($g) =>
                str_contains(mb_strtolower($g['email'] . ' ' . $g['ad'], 'UTF-8'), $ifade)));
        }

        return ['success' => true, 'data' => $liste, 'message' => ''];
    }

    /** Grubun doğrudan üyeleri */
    public function grupUyeleri(string $grup): array
    {
        $liste = [];
        $sayfa = null;

        do {
            $url = self::DIRECTORY_URL . '/groups/' . self::kodla($grup) . '/members?maxResults=' . self::SAYFA_BOYUTU
                 . '&fields=' . rawurlencode('members(email,role,type,status),nextPageToken')
                 . ($sayfa ? '&pageToken=' . rawurlencode($sayfa) : '');

            $r = $this->istek('GET', $url, null, 'GW_GRUP_UYELERI', $grup, false);
            if ($r['http'] === 404) {
                return ['success' => false, 'data' => [], 'message' => "Grup bulunamadı: {$grup}"];
            }
            if (!$r['success']) {
                return ['success' => false, 'data' => [], 'message' => $r['message']];
            }

            foreach ($r['data']['members'] ?? [] as $m) {
                $liste[] = [
                    'email' => (string)($m['email'] ?? ''),
                    'rol'   => (string)($m['role'] ?? ''),
                    'tip'   => (string)($m['type'] ?? ''),
                    'durum' => (string)($m['status'] ?? ''),
                ];
            }
            $sayfa = $r['data']['nextPageToken'] ?? null;
        } while ($sayfa);

        return ['success' => true, 'data' => $liste, 'message' => ''];
    }

    /**
     * Üyelik: data = ['rol' => ...] veya null (üye değil).
     * Önce grubun varlığı doğrulanır; Google üye olmayan adres için 400 "memberKey" veya 404 döner.
     */
    public function uyelik(string $grup, string $uye): array
    {
        $g = $this->istek('GET', self::DIRECTORY_URL . '/groups/' . self::kodla($grup) . '?fields=email', null, 'GW_GRUP_GETIR', $grup, false);
        if ($g['http'] === 404) {
            return ['success' => false, 'data' => null, 'message' => "Grup bulunamadı: {$grup}"];
        }
        if (!$g['success']) {
            return ['success' => false, 'data' => null, 'message' => $g['message']];
        }

        $r = $this->istek('GET', self::DIRECTORY_URL . '/groups/' . self::kodla($grup) . '/members/' . self::kodla($uye),
            null, 'GW_GRUP_UYELIK', $uye, false);

        if ($r['http'] === 404 || ($r['http'] === 400 && str_contains($r['message'], 'memberKey'))) {
            return ['success' => true, 'data' => null, 'message' => ''];
        }
        if (!$r['success']) {
            return ['success' => false, 'data' => null, 'message' => $r['message']];
        }
        return ['success' => true, 'data' => ['rol' => (string)($r['data']['role'] ?? '')], 'message' => ''];
    }

    public function grupUyeEkle(string $grup, string $uye, string $rol = 'MEMBER'): array
    {
        return self::sonuc($this->istek('POST', self::DIRECTORY_URL . '/groups/' . self::kodla($grup) . '/members',
            ['email' => trim($uye), 'role' => $rol], 'GW_GRUP_UYE_EKLE', $grup . ' <- ' . $uye));
    }

    public function grupUyeCikar(string $grup, string $uye): array
    {
        return self::sonuc($this->istek('DELETE', self::DIRECTORY_URL . '/groups/' . self::kodla($grup) . '/members/' . self::kodla($uye),
            null, 'GW_GRUP_UYE_CIKAR', $grup . ' -> ' . $uye));
    }

    // ================================================================
    // Organizasyon birimleri / alan adları
    // ================================================================

    /** Birim yolları; API kök birimi döndürmediği için "/" başa eklenir */
    public function birimler(): array
    {
        $r = $this->istek('GET', self::DIRECTORY_URL . '/customer/' . rawurlencode($this->config['customer'])
            . '/orgunits?type=all', null, 'GW_BIRIM_LISTE', '', false);

        if (!$r['success']) {
            return ['success' => false, 'data' => [], 'message' => $r['message']];
        }

        $diger = array_map(static fn($o) => (string)$o['orgUnitPath'], $r['data']['organizationUnits'] ?? []);
        sort($diger);

        return ['success' => true, 'data' => array_merge(['/'], $diger), 'message' => ''];
    }

    /** Doğrulanmış alan adları, birincil önde */
    public function alanAdlari(): array
    {
        $r = $this->istek('GET', self::DIRECTORY_URL . '/customer/' . rawurlencode($this->config['customer'])
            . '/domains', null, 'GW_ALAN_LISTE', '', false);

        if (!$r['success']) {
            return ['success' => false, 'data' => [], 'message' => $r['message']];
        }

        $liste = [];
        foreach ($r['data']['domains'] ?? [] as $d) {
            if (empty($d['verified'])) continue;
            $liste[] = ['alan' => $d['domainName'], 'birincil' => !empty($d['isPrimary'])];
        }
        usort($liste, static fn($a, $b) => [$b['birincil'], $a['alan']] <=> [$a['birincil'], $b['alan']]);

        return ['success' => true, 'data' => $liste, 'message' => ''];
    }

    // ================================================================
    // Lisans
    // ================================================================

    private function lisansAdresi(): string
    {
        return self::LISANS_URL . '/product/' . rawurlencode($this->config['lisans_urun'])
             . '/sku/' . rawurlencode($this->config['lisans_sku']) . '/user';
    }

    /** Lisans yoksa atar (otomatik lisanslama açıksa zaten vardır) */
    public function lisansAta(string $eposta): array
    {
        if ($this->config['lisans_sku'] === '') {
            return ['success' => false, 'data' => null, 'message' => 'Kanal parametrelerinde lisans_sku tanımlı değil.'];
        }

        $var = $this->istek('GET', $this->lisansAdresi() . '/' . self::kodla($eposta), null, 'GW_LISANS_KONTROL', $eposta, false);
        if ($var['success']) {
            return ['success' => true, 'data' => ['zaten_vardi' => true], 'message' => ''];
        }
        if ($var['http'] !== 404) {
            return ['success' => false, 'data' => null, 'message' => $var['message']];
        }

        return self::sonuc($this->istek('POST', $this->lisansAdresi(), ['userId' => trim($eposta)], 'GW_LISANS_ATA', $eposta));
    }

    // ================================================================
    // Yardımcılar
    // ================================================================

    /** API kullanıcı nesnesini düz diziye çevirir (id METİN kalır) */
    private static function kullaniciNormalize(array $u): array
    {
        return [
            'id'        => (string)($u['id'] ?? ''),
            'email'     => (string)($u['primaryEmail'] ?? ''),
            'ad'        => (string)($u['name']['givenName'] ?? ''),
            'soyad'     => (string)($u['name']['familyName'] ?? ''),
            'askida'    => !empty($u['suspended']),
            'birim'     => (string)($u['orgUnitPath'] ?? '/'),
            'son_giris' => self::tarih($u['lastLoginTime'] ?? null),
            'olusturma' => self::tarih($u['creationTime'] ?? null),
        ];
    }

    /** RFC3339 → yerel saat; hiç giriş yapmamışsa Google 1970 döner → null */
    private static function tarih(?string $deger): ?string
    {
        if (!$deger) return null;
        $ts = strtotime($deger);
        if ($ts === false || $ts <= 0) return null;
        return (new DateTime('@' . $ts))->setTimezone(new DateTimeZone('Europe/Istanbul'))->format('Y-m-d H:i:s');
    }

    private static function sonuc(array $r): array
    {
        $d = $r['success'] && $r['data'] ? $r['data'] : null;
        return [
            'success' => $r['success'],
            'http'    => $r['http'],
            'data'    => $d && isset($d['primaryEmail']) ? self::kullaniciNormalize($d) : $d,
            'message' => $r['message'],
        ];
    }

    /** EntegrasyonLoglari'na yaz. Anahtar, token ve şifre asla yazılmaz. */
    private function logla(string $islem, string $hedef, array $logIstek, string $hata, int $httpKod, int $sureMs, $hamYanit): void
    {
        if ($this->kanalId <= 0) return;

        try {
            $this->db->insert('EntegrasyonLoglari', [
                'Log_Kanal_Id'     => $this->kanalId,
                'Log_Islem'        => mb_substr($islem, 0, 100),
                'Log_Alici'        => $hedef !== '' ? mb_substr($hedef, 0, 500) : null,
                'Log_Istek'        => json_encode($logIstek + ['http' => $httpKod], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'Log_Yanit'        => is_string($hamYanit) && $hamYanit !== '' ? mb_substr($hamYanit, 0, 4000) : null,
                'Log_Durum'        => $hata === '' ? 'SUCCESS' : 'ERROR',
                'Log_Hata_Kodu'    => $hata !== '' ? (string)$httpKod : null,
                'Log_Hata_Mesaj'   => $hata !== '' ? mb_substr($hata, 0, 500) : null,
                'Log_Sure_Ms'      => $sureMs,
                'Log_IP'           => $_SERVER['REMOTE_ADDR'] ?? null,
                'Log_Kullanici_Id' => $this->userId,
            ]);
        } catch (Exception $e) {
            error_log('GoogleWorkspace log hatası: ' . $e->getMessage());
        }
    }
}
