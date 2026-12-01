<?php
/**
 * Domain Name API (domainnameapi.com) REST İstemcisi
 *
 * Kanal bilgileri veritabanından okunur (EntegrasyonKanallari):
 *  - KullaniciAdi → Bayi ID (__reseller başlığı)
 *  - Sifre        → API Anahtarı (X-API-KEY başlığı)
 *  - AyarJSON     → test_api_anahtari, BaseURL, TestBaseURL, Timeout, TestModu
 *
 * Doküman: https://www.domainnameapi.com/docs/
 * Hız sınırı: API anahtarı başına saniyede 5 istek; aşımda HTTP 429 + Retry-After.
 */

require_once __DIR__ . '/../db.php';

class DomainNameApiClient
{
    /** Entegrasyon adı: kanal bu ada göre bulunur */
    public const ENTEGRASYON_ADI = 'Domain Name API';

    private array $kanal;
    private array $ayar;
    private int $sonIstekMs = 0;

    /**
     * @param int|null $kanalId Belirtilmezse aktif (varsayılan öncelikli) kanal seçilir.
     * @throws RuntimeException Kanal bulunamazsa veya kimlik bilgisi eksikse
     */
    public function __construct(?int $kanalId = null)
    {
        $db = Database::getInstance();

        $sql = "
            SELECT TOP 1 k.*, e.Entegrasyonlar_Ad, e.Entegrasyonlar_AyarJSON
            FROM EntegrasyonKanallari k
            INNER JOIN Entegrasyonlar e ON k.EntegrasyonKanallari_Entegrasyonlar_id = e.Entegrasyonlar_id
            WHERE k.EntegrasyonKanallari_Durum = 1 AND e.Entegrasyonlar_Durum = 1
        ";
        $kanal = $kanalId !== null
            ? $db->fetchOne($sql . " AND k.EntegrasyonKanallari_id = ?", [$kanalId])
            : $db->fetchOne($sql . " AND e.Entegrasyonlar_Ad = ?
                ORDER BY k.EntegrasyonKanallari_Varsayilan DESC, k.EntegrasyonKanallari_id", [self::ENTEGRASYON_ADI]);

        if (!$kanal) {
            throw new RuntimeException(self::ENTEGRASYON_ADI . ' entegrasyon kanalı bulunamadı veya pasif.');
        }

        $this->kanal = $kanal;

        $entAyar   = json_decode((string) ($kanal['Entegrasyonlar_AyarJSON'] ?? ''), true) ?: [];
        $kanalAyar = json_decode((string) ($kanal['EntegrasyonKanallari_AyarJSON'] ?? ''), true) ?: [];
        $this->ayar = array_merge([
            'BaseURL'          => 'https://api.domainresellerapi.com/api/v1',
            'TestBaseURL'      => 'https://ote.domainresellerapi.com/api/v1',
            'TestModu'         => false,
            'Timeout'          => 30,
            'SayfaBoyutu'      => 500,   // API üst sınırı
            'IstekArasiMs'     => 250,   // 5 istek/sn sınırının altında kalmak için
            'DenemeSayisi'     => 3,     // 429 / ağ hatasında tekrar
        ], $entAyar, $kanalAyar);

        if (trim((string) $kanal['EntegrasyonKanallari_KullaniciAdi']) === '' || $this->apiAnahtari() === '') {
            throw new RuntimeException("Kanal [{$kanal['EntegrasyonKanallari_Ad']}] eksik bilgi: Bayi ID (Kullanıcı Adı) veya API Anahtarı (Şifre) boş.");
        }
    }

    public function kanalId(): int
    {
        return (int) $this->kanal['EntegrasyonKanallari_id'];
    }

    public function kanalAdi(): string
    {
        return (string) $this->kanal['EntegrasyonKanallari_Ad'];
    }

    /**
     * Hesaptaki tüm alan adları (sayfalı çekilir).
     *
     * @return array<string, array{domain:string, bitis:?string, otomatik_yenileme:bool, durum:mixed, kalan_gun:?int}>
     *         Anahtar: küçük harf alan adı
     */
    public function alanAdlariniListele(): array
    {
        $liste = [];
        $atla  = 0;
        $boyut = (int) $this->ayar['SayfaBoyutu'];

        do {
            $cevap = $this->istek('GET', '/domains', [
                'skipCount'      => $atla,
                'maxResultCount' => $boyut,
                'sorting'        => 'expirationDate asc',
            ]);

            $ogeler = $cevap['items'] ?? [];
            $toplam = (int) ($cevap['totalCount'] ?? count($ogeler));

            foreach ($ogeler as $oge) {
                $kayit = $this->alanAdiDonustur($oge);
                $liste[$kayit['domain']] = $kayit;
            }

            $atla += count($ogeler);
        } while (!empty($ogeler) && $atla < $toplam);

        return $liste;
    }

    /**
     * Tek alan adı detayı. Alan adı hesapta yoksa null döner.
     */
    public function alanAdiBilgisi(string $domain): ?array
    {
        try {
            $cevap = $this->istek('GET', '/domains/info', ['domainName' => mb_strtolower(trim($domain), 'UTF-8')]);
        } catch (RuntimeException $e) {
            // Dna.DomainService:Domain:10007 → bulunamadı / bu bayiye ait değil
            if (str_contains($e->getMessage(), '10007')) {
                return null;
            }
            throw $e;
        }

        return $this->alanAdiDonustur($cevap);
    }

    /**
     * TLD bazında 1 yıllık yenileme fiyatları (bayi fiyat grubu).
     *
     * @return array<string, array{fiyat:float, para_birimi:string}> Anahtar: "com.tr", "com" ...
     */
    public function yenilemeFiyatlari(): array
    {
        $fiyatlar = [];
        $atla = 0;

        do {
            $cevap  = $this->istek('GET', '/products/tlds', ['skipCount' => $atla, 'maxResultCount' => 1000]);
            $ogeler = $cevap['items'] ?? [];
            $toplam = (int) ($cevap['totalCount'] ?? count($ogeler));

            foreach ($ogeler as $tld) {
                $grup = null;
                foreach ($tld['prices'] ?? [] as $p) {
                    // Bayi grubu varsa o, yoksa ilk grup
                    if ($grup === null || ($p['priceGroup'] ?? '') === 'Reseller') {
                        $grup = $p;
                    }
                }
                foreach ($grup['renew'] ?? [] as $r) {
                    if ((int) ($r['period'] ?? 0) === 1) {
                        $fiyatlar[mb_strtolower($tld['name'], 'UTF-8')] = [
                            'fiyat'       => (float) $r['price'],
                            'para_birimi' => (string) ($r['currency'] ?? 'USD'),
                        ];
                        break;
                    }
                }
            }

            $atla += count($ogeler);
        } while (!empty($ogeler) && $atla < $toplam);

        return $fiyatlar;
    }

    /**
     * Alan adının TLD'sine göre fiyat bulur (en uzun eşleşme: "x.com.tr" → "com.tr", yoksa "tr").
     */
    public static function fiyatBul(string $domain, array $fiyatlar): ?array
    {
        $parcalar = explode('.', mb_strtolower($domain, 'UTF-8'));
        for ($i = 1, $n = count($parcalar); $i < $n; $i++) {
            $tld = implode('.', array_slice($parcalar, $i));
            if (isset($fiyatlar[$tld])) {
                return $fiyatlar[$tld];
            }
        }
        return null;
    }

    /**
     * Bayi bakiyesi: ['tryBalance' => .., 'usdBalance' => ..]
     */
    public function bakiye(): array
    {
        return $this->istek('GET', '/deposit/accounts/me');
    }

    // ------------------------------------------------------------------

    private function alanAdiDonustur(array $oge): array
    {
        $bitis = $oge['expirationDate'] ?? null;

        return [
            'domain'            => mb_strtolower((string) ($oge['domainName'] ?? ''), 'UTF-8'),
            'bitis'             => $bitis ? substr((string) $bitis, 0, 10) : null,
            'otomatik_yenileme' => in_array($oge['renewalMode'] ?? '', ['AutoRenew', 1, '1'], true),
            'durum'             => $oge['status'] ?? null,
            'kalan_gun'         => isset($oge['remainingDay']) ? (int) $oge['remainingDay'] : null,
        ];
    }

    private function apiAnahtari(): string
    {
        return trim((string) (!empty($this->ayar['TestModu'])
            ? ($this->ayar['test_api_anahtari'] ?? '')
            : $this->kanal['EntegrasyonKanallari_Sifre']));
    }

    /**
     * @throws RuntimeException HTTP / API hatasında
     */
    private function istek(string $metot, string $yol, array $sorgu = [], ?array $govde = null): array
    {
        $taban = rtrim((string) (!empty($this->ayar['TestModu']) ? $this->ayar['TestBaseURL'] : $this->ayar['BaseURL']), '/');
        $url   = $taban . $yol . ($sorgu ? '?' . http_build_query($sorgu) : '');

        $basliklar = [
            'X-API-KEY: ' . $this->apiAnahtari(),
            '__reseller: ' . trim((string) $this->kanal['EntegrasyonKanallari_KullaniciAdi']),
            'X-Correlation-ID: ' . bin2hex(random_bytes(8)),
            'Accept: application/json',
        ];
        if ($govde !== null) {
            $basliklar[] = 'Content-Type: application/json';
        }

        $deneme = 0;
        while (true) {
            $deneme++;
            $this->hizBekle();

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST  => $metot,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HEADER         => true,
                CURLOPT_TIMEOUT        => (int) $this->ayar['Timeout'],
                CURLOPT_HTTPHEADER     => $basliklar,
            ]);
            if ($govde !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($govde, JSON_UNESCAPED_UNICODE));
            }

            $ham       = curl_exec($ch);
            $httpKodu  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $baslikBoy = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
            $curlHata  = curl_error($ch);
            curl_close($ch);

            if ($ham === false) {
                if ($deneme < (int) $this->ayar['DenemeSayisi']) {
                    sleep($deneme);
                    continue;
                }
                throw new RuntimeException("Bağlantı hatası: {$curlHata}");
            }

            $baslik = substr($ham, 0, $baslikBoy);
            $icerik = substr($ham, $baslikBoy);

            if ($httpKodu === 429 && $deneme < (int) $this->ayar['DenemeSayisi']) {
                $bekle = preg_match('/^Retry-After:\s*(\d+)/mi', $baslik, $m) ? (int) $m[1] : 1;
                sleep(max(1, min($bekle, 30)));
                continue;
            }

            $veri = json_decode($icerik, true);

            if ($httpKodu >= 200 && $httpKodu < 300 && is_array($veri)) {
                return $veri;
            }

            $mesaj = is_array($veri)
                ? trim(($veri['error']['code'] ?? $veri['code'] ?? '') . ' ' . ($veri['error']['message'] ?? $veri['message'] ?? json_encode($veri, JSON_UNESCAPED_UNICODE)))
                : trim($icerik);

            throw new RuntimeException("HTTP {$httpKodu}: " . mb_substr($mesaj, 0, 500));
        }
    }

    private function hizBekle(): void
    {
        $simdi = (int) (microtime(true) * 1000);
        $fark  = $simdi - $this->sonIstekMs;
        if ($this->sonIstekMs > 0 && $fark < (int) $this->ayar['IstekArasiMs']) {
            usleep(((int) $this->ayar['IstekArasiMs'] - $fark) * 1000);
        }
        $this->sonIstekMs = (int) (microtime(true) * 1000);
    }
}
