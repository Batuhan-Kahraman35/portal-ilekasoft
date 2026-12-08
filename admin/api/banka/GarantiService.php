<?php
/**
 * Garanti BBVA API Servisi (Elektronik Hesap Özeti - EHÖ)
 *
 * OAuth 2.0 client_credentials; token tek kullanımlıktır, her istekten önce yenisi alınır.
 * Servisler (POST JSON, gateway_url altında):
 *   /balancesandmovements/accountinformation/account/v1/getaccountinformation
 *   /balancesandmovements/accountinformation/transaction/v1/gettransactions
 *
 * Kimlik eşlemesi (banka_ApiKimlik.apiKimlik_ekAyarlar JSON):
 *   client_id, client_secret, scope (oob), token_url, gateway_url, redirect_uri,
 *   consent_id : EHÖ tanımı sonrası bankanın verdiği Consent ID (zorunlu)
 *
 * Hesap sorgusu: unitNum = bankaHesap_sube_kodu, accountNum = bankaHesap_no, IBAN = bankaHesap_iban.
 *
 * Kısıtlar (banka dokümanı): tarih aralığı en fazla 30 gün, pageSize en fazla 500,
 * şube ve hesap no birlikte gönderilmeli, IBAN hesapla uyumlu olmalı.
 *
 * @author ÖRNEK Soft
 * @version 1.0
 */

namespace App\Services\Banka;

require_once __DIR__ . '/BaseBankaService.php';

class GarantiService extends BaseBankaService
{
    private const YOL_HESAP  = '/balancesandmovements/accountinformation/account/v1/getaccountinformation';
    private const YOL_HAREKET = '/balancesandmovements/accountinformation/transaction/v1/gettransactions';
    private const MAKS_GUN = 30;
    private const SAYFA_BOYUTU = 500;
    private const MAKS_SAYFA = 200;

    /** ekAyarlar JSON'unu diziye çöz */
    private function cfg(): array
    {
        $c = json_decode((string)($this->apiKimlik['apiKimlik_ekAyarlar'] ?? ''), true);
        return is_array($c) ? $c : [];
    }

    private function consentId(): string
    {
        $id = trim((string)($this->cfg()['consent_id'] ?? ''));
        if ($id === '') {
            throw new \Exception('Garanti consent_id (EHÖ tanım numarası) tanımlı değil.');
        }
        return $id;
    }

    /** curl POST; [http, gövde] döner */
    private function post(string $url, string $govde, array $basliklar): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $govde,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT        => 90,
            CURLOPT_HTTPHEADER     => $basliklar,
        ]);

        $resp = curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($err) {
            throw new \Exception("Garanti bağlantı hatası: $err");
        }

        return [$http, (string)$resp];
    }

    /** Tek kullanımlık access token al */
    private function token(): string
    {
        $c = $this->cfg();
        $tokenUrl = trim((string)($c['token_url'] ?? ''));
        $clientId = trim((string)($c['client_id'] ?? ''));
        $secret   = trim((string)($c['client_secret'] ?? ''));

        if ($tokenUrl === '' || $clientId === '' || $secret === '') {
            throw new \Exception('Garanti kimlik bilgileri eksik (token_url / client_id / client_secret).');
        }

        $form = [
            'grant_type'    => 'client_credentials',
            'client_id'     => $clientId,
            'client_secret' => $secret,
            'scope'         => trim((string)($c['scope'] ?? '')) ?: 'oob',
        ];
        if (!empty($c['redirect_uri'])) {
            $form['redirect_uri'] = $c['redirect_uri'];
        }

        [$http, $resp] = $this->post($tokenUrl, http_build_query($form), [
            'Content-Type: application/x-www-form-urlencoded',
            'Accept: application/json',
        ]);

        // Banka token'ı callback adresine gönderir, callback'in yanıtını (JSON veya form) aynen döndürür
        $data = json_decode($resp, true);
        if (!is_array($data)) {
            parse_str($resp, $data);
        }
        if (empty($data['access_token'])) {
            $kod = (string)($data['error'] ?? $http);
            $aciklama = $data['error_description'] ?? substr($resp, 0, 200);
            throw new GarantiHata("Garanti token alınamadı (HTTP $http): $aciklama", $kod, $http);
        }

        return (string)$data['access_token'];
    }

    /**
     * Servis isteği gönder, hata varsa anlamlı exception fırlat
     *
     * @return array Yanıt gövdesi
     */
    private function istek(string $yol, array $parametreler): array
    {
        $gateway = rtrim(trim((string)($this->cfg()['gateway_url'] ?? '')), '/');
        if ($gateway === '') {
            throw new \Exception('Garanti gateway_url tanımlı değil.');
        }

        $govde = json_encode(['consentId' => $this->consentId()] + $parametreler, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        [$http, $resp] = $this->post($gateway . $yol, $govde, [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Bearer ' . $this->token(),
        ]);

        $data = json_decode($resp, true);

        if ($http === 429) {
            throw new GarantiHata('Garanti sorgu limiti aşıldı (HTTP 429).', '429', $http);
        }

        if (!is_array($data)) {
            throw new GarantiHata("Garanti yanıtı çözümlenemedi (HTTP $http): " . substr($resp, 0, 200), (string)$http, $http);
        }

        $sonuc = $data['result'] ?? null;
        if ($http >= 400 || (is_array($sonuc) && isset($sonuc['returnCode']) && (int)$sonuc['returnCode'] >= 400)) {
            $donus = $sonuc['returnCode'] ?? $http;
            $neden = $sonuc['reasonCode'] ?? '';
            $mesaj = $sonuc['messageText'] ?? ($data['error_description'] ?? $data['message'] ?? 'Bilinmeyen hata');
            $kod = $neden !== '' ? "$donus/$neden" : (string)$donus;
            throw new GarantiHata("Garanti hata ($kod): $mesaj", $kod, $http);
        }

        return $data;
    }

    /**
     * Hesabın sorgu parametrelerini (şube, hesap no, IBAN) hazırla
     */
    private function hesapParametreleri(array $hesap): array
    {
        $sube  = trim((string)($hesap['bankaHesap_sube_kodu'] ?? ''));
        $no    = trim((string)($hesap['bankaHesap_no'] ?? ''));
        $iban  = strtoupper(str_replace(' ', '', (string)($hesap['bankaHesap_iban'] ?? '')));

        if (!ctype_digit($sube) || !ctype_digit($no)) {
            throw new \Exception('Hesabın şube kodu / hesap no bilgisi eksik veya hatalı.');
        }

        $param = ['unitNum' => (int)$sube, 'accountNum' => (int)$no];
        if ($iban !== '') {
            $param['IBAN'] = $iban;
        }

        return $param;
    }

    /**
     * Hesap bilgisi (bakiye) sorgusu
     *
     * @return array|null İlk hesap kaydı
     */
    private function hesapBilgisiSorgula(array $hesapParam): ?array
    {
        $data = $this->istek(self::YOL_HESAP, $hesapParam);
        return $data['accounts'][0] ?? null;
    }

    /**
     * Tek parça (en fazla 30 gün) hareket sorgusu, tüm sayfalar
     */
    private function hareketSorgula(array $hesapParam, int $basTs, int $bitTs): array
    {
        $hareketler = [];

        for ($sayfa = 1; $sayfa <= self::MAKS_SAYFA; $sayfa++) {
            $data = $this->istek(self::YOL_HAREKET, $hesapParam + [
                'startDate' => date('Y-m-d\TH:i:s.000', $basTs),
                'endDate'   => date('Y-m-d\TH:i:s.000', $bitTs),
                'pageIndex' => $sayfa,
                'pageSize'  => self::SAYFA_BOYUTU,
            ]);

            $parca = $data['transactions'] ?? [];
            array_push($hareketler, ...$parca);

            if (count($parca) < self::SAYFA_BOYUTU) {
                break;
            }
        }

        return $hareketler;
    }

    /**
     * Y-m-d aralığını 30 günlük parçalara böl
     *
     * @return array<array{0:int,1:int}> [ [başlangıç ts, bitiş ts], ... ]
     */
    private function tarihAraliklari(string $baslangic, string $bitis): array
    {
        $start = strtotime($baslangic . ' 00:00:00');
        $end   = min(strtotime($bitis . ' 23:59:59'), time());

        $araliklar = [];
        $cur = $start;
        while ($cur <= $end) {
            $parcaBitis = min(strtotime('+' . (self::MAKS_GUN - 1) . ' days 23:59:59', $cur), $end);
            $araliklar[] = [$cur, $parcaBitis];
            $cur = $parcaBitis + 1;
        }

        return $araliklar;
    }

    /** "2020-12-25T12:53:07.867" -> "2020-12-25 12:53:07" */
    private function parseTarih(?string $t): string
    {
        $ts = $t ? strtotime($t) : false;
        return $ts ? date('Y-m-d H:i:s', $ts) : date('Y-m-d H:i:s');
    }

    private function ibanTemiz(?string $deger, string $kendiIban): ?string
    {
        $iban = strtoupper(str_replace(' ', '', (string)$deger));
        return preg_match('/^TR\d{24}$/', $iban) && $iban !== $kendiIban ? $iban : null;
    }

    private function dolu(?string ...$degerler): ?string
    {
        foreach ($degerler as $d) {
            if (($d = trim((string)$d)) !== '') {
                return $d;
            }
        }
        return null;
    }

    /** enrichmentInformation listesinden kodu verilen zenginleştirmenin değerini döndür */
    private function zengin(array $t, string $kod): array
    {
        foreach (($t['enrichmentInformation'] ?? []) as $e) {
            if (strtoupper(trim((string)($e['enrichmentCode'] ?? ''))) === $kod) {
                $v = $e['enrichmentValue'] ?? [];
                return is_array($v) ? $v : [];
            }
        }
        return [];
    }

    /**
     * Karşı taraf IBAN / unvan / VKN-TCKN bilgisini işlem yönüne göre çöz.
     * CORRACNT: karşı hesap, MUS: müşteri adları, EFT: gönderen/alıcı bilgileri.
     *
     * @return array{iban:?string, unvan:?string, vkn:?string}
     */
    private function karsiTaraf(array $t, string $borcAlacak, string $kendiIban): array
    {
        $corr = $this->zengin($t, 'CORRACNT');
        $mus  = $this->zengin($t, 'MUS');
        $eft  = $this->zengin($t, 'EFT');
        $gelen = $borcAlacak === 'A';

        $iban = $this->ibanTemiz($corr['corrIBAN'] ?? null, $kendiIban)
            ?? $this->ibanTemiz($gelen ? ($eft['senderIBANEFT'] ?? null) : ($eft['receiverIBANEFT'] ?? null), $kendiIban)
            ?? $this->ibanTemiz($gelen ? ($eft['receiverIBANEFT'] ?? null) : ($eft['senderIBANEFT'] ?? null), $kendiIban);

        $unvan = $this->dolu(
            $mus['corrNameSurnameText'] ?? null,
            $gelen ? ($eft['senderName'] ?? null) : ($eft['receiverName'] ?? null)
        );

        $vkn = $this->dolu($t['corrVKN'] ?? null, $t['corrTCKN'] ?? null, $gelen ? ($eft['senderVKN'] ?? null) : null);
        if ($vkn !== null && !preg_match('/^\d{10,11}$/', $vkn)) {
            $vkn = null;
        }

        return ['iban' => $iban, 'unvan' => $unvan, 'vkn' => $vkn];
    }

    /** transactions[] kaydı -> banka_HesapHareketleri normalize formatı */
    private function normalizeHareket(array $t, string $kendiIban): array
    {
        $tekil = $this->dolu($t['transactionInstanceId'] ?? null, $t['transactionReferenceId'] ?? null)
            ?? md5(json_encode([$t['activityDate'] ?? '', $t['amount'] ?? '', $t['balanceAfterTransaction'] ?? '', $t['explanation'] ?? '']));

        $tutar = floatval($t['amount'] ?? 0);
        $tip = strtoupper(trim((string)($t['txnCreditDebitIndicator'] ?? '')));
        $borcAlacak = in_array($tip, ['A', 'B'], true) ? $tip : ($tutar < 0 ? 'B' : 'A');

        $aciklama = $this->dolu($t['explanation'] ?? null, $this->zengin($t, 'DEK')['detailText'] ?? null);

        $karsi = $this->karsiTaraf($t, $borcAlacak, $kendiIban);

        $doviz = strtoupper(trim((string)($t['currencyCode'] ?? '')));

        return [
            'identifier'        => 'GRN-' . ($t['unitNum'] ?? '') . '-' . ($t['accountNum'] ?? '') . '-' . $tekil,
            // activityDate yalnız tarih taşır; saat transactionInstanceId zaman damgasında (2026-11-08T03:29:49.534548)
            'islemTarihi'       => $this->parseTarih(
                preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', (string)($t['transactionInstanceId'] ?? ''), $m)
                    ? $m[0] : ($t['activityDate'] ?? null)
            ),
            'tutar'             => abs($tutar),
            'borcAlacak'        => $borcAlacak,
            'aciklama'          => $aciklama,
            'karsiTarafIban'    => $karsi['iban'],
            'karsiTarafAdUnvan' => $karsi['unvan'],
            'vknTckn'           => $karsi['vkn'],
            'bakiye'            => floatval($t['balanceAfterTransaction'] ?? 0),
            'dovizKodu'         => in_array($doviz, ['', 'TL'], true) ? 'TRY' : $doviz,
            'receiptNo'         => null,
            'masraf'            => 0,
        ];
    }

    /** balances[] listesinden tipi verilen tutarı al */
    private function bakiyeTipi(array $a, string $tip): float
    {
        foreach (($a['balances'] ?? []) as $b) {
            if (strcasecmp((string)($b['type'] ?? ''), $tip) === 0) {
                return floatval($b['Amount'] ?? $b['amount'] ?? 0);
            }
        }
        return 0.0;
    }

    /**
     * Hesap bilgisi yanıtından bakiye alanlarını güncelle
     */
    private function hesapBilgisiYaz(int $hesapId, array $a): void
    {
        $this->db->execute("
            UPDATE banka_Hesap SET
                bankaHesap_bakiye = ?,
                bankaHesap_bloke = ?,
                bankaHesap_kullanilabilirBakiye = ?,
                bankaHesap_guncelleme_tarihi = GETDATE()
            WHERE bankaHesap_id = ?
        ", [
            $this->bakiyeTipi($a, 'Balance'),
            $this->bakiyeTipi($a, 'BlockedAmount'),
            $this->bakiyeTipi($a, 'AvailableBalance'),
            $hesapId,
        ]);
    }

    /**
     * API bağlantı testi (ilk hesabın hesap bilgisi)
     */
    public function testConnection(): array
    {
        $logId = $this->logBaslat('testConnection', null, 'Garanti bağlantı testi');

        try {
            $hesaplar = $this->getApiHesaplari();
            if (!$hesaplar) {
                throw new \Exception('Bu API kimliğine bağlı aktif hesap yok.');
            }

            $a = $this->hesapBilgisiSorgula($this->hesapParametreleri($hesaplar[0]));

            $this->logBasarili($logId, $a ? 1 : 0, 'Bağlantı başarılı.');

            return [
                'success' => true,
                'message' => 'Bağlantı başarılı! Hesap bilgisi alındı.',
                'data'    => ['hesap_sayisi' => $a ? 1 : 0],
            ];
        } catch (GarantiHata $e) {
            $this->logHatali($logId, $e->getMessage(), $e->bankaKodu, $e->http);
            return ['success' => false, 'message' => $e->getMessage(), 'data' => null];
        } catch (\Exception $e) {
            $this->logHatali($logId, $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage(), 'data' => null];
        }
    }

    /**
     * Tanımlı hesapların bakiye bilgilerini bankadan güncelle.
     * Hesaplar banka_Hesap'ta (şube + hesap no ile) tanımlı olmalı.
     */
    public function getHesaplar(): array
    {
        $logId = $this->logBaslat('getHesaplar', null, 'Garanti hesap bilgileri güncelleniyor');

        try {
            $sonuc = [];
            foreach ($this->getApiHesaplari() as $hesap) {
                $a = $this->hesapBilgisiSorgula($this->hesapParametreleri($hesap));
                if (!$a) {
                    continue;
                }
                $this->hesapBilgisiYaz((int)$hesap['bankaHesap_id'], $a);
                $doviz = strtoupper(trim((string)($a['currencyCode'] ?? '')));
                $sonuc[] = [
                    'dbId'       => (int)$hesap['bankaHesap_id'],
                    'iban'       => str_replace(' ', '', (string)($a['IBAN'] ?? $hesap['bankaHesap_iban'])),
                    'subeKod'    => (string)($a['unitNum'] ?? ''),
                    'hesapNo'    => (string)($a['accountNum'] ?? ''),
                    'bakiye'     => $this->bakiyeTipi($a, 'Balance'),
                    'paraBirimi' => in_array($doviz, ['', 'TL'], true) ? 'TRY' : $doviz,
                ];
            }

            $this->logBasarili($logId, count($sonuc), json_encode(['hesap_sayisi' => count($sonuc)]));

            return [
                'success' => true,
                'message' => count($sonuc) . ' hesap güncellendi.',
                'data'    => $sonuc,
                'count'   => count($sonuc),
            ];
        } catch (GarantiHata $e) {
            $this->logHatali($logId, $e->getMessage(), $e->bankaKodu, $e->http);
            return ['success' => false, 'message' => $e->getMessage(), 'data' => [], 'count' => 0];
        } catch (\Exception $e) {
            $this->logHatali($logId, $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage(), 'data' => [], 'count' => 0];
        }
    }

    /**
     * Belirli bir hesabın hareketlerini çek (30 günlük parçalar, sayfalı)
     */
    public function getHareketler(int $hesapId, string $baslangicTarih, string $bitisTarih): array
    {
        $hesap = $this->db->fetchOne("SELECT * FROM banka_Hesap WHERE bankaHesap_id = ?", [$hesapId]);
        if (!$hesap) {
            return ['success' => false, 'message' => 'Hesap bulunamadı', 'data' => [], 'count' => 0];
        }

        $istekOzet = json_encode(['hesapId' => $hesapId, 'baslangic' => $baslangicTarih, 'bitis' => $bitisTarih]);
        $logId = $this->logBaslat('getHareketler', $hesapId, $istekOzet);

        try {
            $param = $this->hesapParametreleri($hesap);
            $kendiIban = strtoupper(str_replace(' ', '', (string)($hesap['bankaHesap_iban'] ?? '')));
            $hareketler = [];

            foreach ($this->tarihAraliklari($baslangicTarih, $bitisTarih) as [$bas, $bit]) {
                foreach ($this->hareketSorgula($param, $bas, $bit) as $t) {
                    $hareketler[] = $this->normalizeHareket($t, $kendiIban);
                }
            }

            // Hareket yanıtında güncel bakiye yok; hesap bilgisi ayrıca sorgulanır, hata senkronu durdurmaz
            try {
                if ($a = $this->hesapBilgisiSorgula($param)) {
                    $this->hesapBilgisiYaz($hesapId, $a);
                }
            } catch (\Exception $e) {
                // Bakiye güncellenemedi; hareketler yine kaydedilir
            }

            $this->logBasarili($logId, count($hareketler), json_encode(['hareket_sayisi' => count($hareketler)]));

            return [
                'success' => true,
                'message' => count($hareketler) . ' hareket bulundu.',
                'data'    => $hareketler,
                'count'   => count($hareketler),
            ];
        } catch (GarantiHata $e) {
            $this->logHatali($logId, $e->getMessage(), $e->bankaKodu, $e->http);
            return ['success' => false, 'message' => $e->getMessage(), 'data' => [], 'count' => 0];
        } catch (\Exception $e) {
            $this->logHatali($logId, $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage(), 'data' => [], 'count' => 0];
        }
    }

    /**
     * Hesabı senkronize et (son senkrondan bugüne)
     */
    public function senkronize(int $hesapId): array
    {
        $logId = $this->logBaslat('senkronize', $hesapId, "Hesap ID: $hesapId senkronizasyonu");

        try {
            // Son senkron; yoksa ilk yükleme için geriye 30 gün
            $baslangic = $this->getSonSenkronTarihi($hesapId) ?? date('Y-m-d', strtotime('-' . self::MAKS_GUN . ' days'));
            $bitis     = date('Y-m-d');

            $result = $this->getHareketler($hesapId, $baslangic, $bitis);
            if (!$result['success']) {
                $this->logHatali($logId, $result['message']);
                return $result + ['inserted' => 0, 'skipped' => 0];
            }

            $inserted = 0;
            $skipped  = 0;
            foreach ($result['data'] as $hareket) {
                if ($this->hareketKaydet($hesapId, $hareket)) {
                    $inserted++;
                } else {
                    $skipped++;
                }
            }

            $this->sonSenkronGuncelle($hesapId, $inserted + $skipped);

            $message = "$inserted yeni kayıt eklendi, $skipped kayıt zaten mevcut.";
            $this->logBasarili($logId, $inserted, $message);

            return [
                'success'  => true,
                'message'  => $message,
                'inserted' => $inserted,
                'skipped'  => $skipped,
                'total'    => count($result['data']),
            ];
        } catch (\Exception $e) {
            $this->logHatali($logId, $e->getMessage());
            return ['success' => false, 'message' => 'Senkronizasyon hatası: ' . $e->getMessage(), 'inserted' => 0, 'skipped' => 0];
        }
    }

    /**
     * Tüm hesapları senkronize et
     */
    public function senkronizeTumu(): array
    {
        $results        = [];
        $toplamInserted = 0;
        $toplamSkipped  = 0;
        $basarili       = 0;
        $hatali         = 0;

        foreach ($this->getApiHesaplari() as $hesap) {
            $result = $this->senkronize($hesap['bankaHesap_id']);
            $results[] = [
                'hesap_id' => $hesap['bankaHesap_id'],
                'iban'     => $hesap['bankaHesap_iban'],
                'result'   => $result,
            ];
            if ($result['success']) {
                $basarili++;
                $toplamInserted += $result['inserted'] ?? 0;
                $toplamSkipped  += $result['skipped'] ?? 0;
            } else {
                $hatali++;
            }
        }

        return [
            'success' => $hatali === 0,
            'message' => "$basarili hesap başarılı, $hatali hesap hatalı. Toplam $toplamInserted yeni kayıt.",
            'results' => $results,
            'summary' => [
                'basarili'        => $basarili,
                'hatali'          => $hatali,
                'toplam_inserted' => $toplamInserted,
                'toplam_skipped'  => $toplamSkipped,
            ],
        ];
    }

    /** Günlük sorgu limiti aşıldı: HTTP 429 */
    protected function limitHataKodlari(): array
    {
        return ['429'];
    }
}

/**
 * Garanti servis hatası (banka hata kodu + HTTP durumu log'a yazılır)
 */
class GarantiHata extends \Exception
{
    public function __construct(string $mesaj, public string $bankaKodu, public ?int $http = null)
    {
        parent::__construct($mesaj);
    }
}
