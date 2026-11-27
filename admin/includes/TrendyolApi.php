<?php
/**
 * Trendyol Marketplace API
 *
 * Ortak altyapı PazaryeriApi sınıfındadır. Bu sınıfta yalnızca Trendyol'a
 * özgü olanlar bulunur: uç yolları, yanıt ayrıştırma ve alan eşlemesi.
 * Veritabanına yazma, doğrulama, hata yönetimi ve durum takibi ortak katmanda.
 *
 * Ayarlar veritabanından okunur:
 *   Entegrasyonlar.Entegrasyonlar_AyarJSON               → {"BaseURL":"...","EntegrasyonReferansKodu":"..."}
 *   EntegrasyonKanallari.EntegrasyonKanallari_AyarJSON   → {"SaticiId":"...","ApiKey":"...","ApiSecret":"..."}
 *
 * Kimlik doğrulama: Basic base64(ApiKey:ApiSecret)
 * User-Agent zorunludur: "{SaticiId} - {EntegrasyonReferansKodu}"
 *
 * Portal kapsamı: bağlantı testi, sipariş, iade, paket durumu, kargo etiketi,
 * fatura linki bildirimi ve toplu istek (batch) takibi. Ürün/kategori/marka/
 * soru işlemleri bu sürümde yoktur.
 */

require_once __DIR__ . '/PazaryeriApi.php';

class TrendyolApi extends PazaryeriApi
{
    /** Sipariş sorgusunda tarih aralığı en fazla 2 hafta olabilir */
    const SIPARIS_GUN_SINIRI = 14;

    public function __construct($userId = null, $kanalId = null)
    {
        parent::__construct('trendyol', $userId, $kanalId);
    }

    // =================================================================
    // Sözleşme
    // =================================================================

    protected function baseUrl($hizmet = 'varsayilan')
    {
        // Trendyol tüm hizmetleri tek adres üzerinden sunar; $hizmet yok sayılır.
        return rtrim($this->config['BaseURL'] ?? 'https://apigw.trendyol.com', '/');
    }

    protected function authHeaders()
    {
        $token = base64_encode(($this->config['ApiKey'] ?? '') . ':' . ($this->config['ApiSecret'] ?? ''));

        $referans  = trim($this->config['EntegrasyonReferansKodu'] ?? '');
        $saticiId  = trim((string)($this->config['SaticiId'] ?? ''));
        $userAgent = $referans !== ''
            ? $saticiId . ' - ' . $referans
            : $saticiId . ' - SelfIntegration';

        return [
            'Authorization: Basic ' . $token,
            'User-Agent: ' . $userAgent
        ];
    }

    protected function configDogrula()
    {
        if (empty($this->config['SaticiId'])) {
            return 'Trendyol kanal ayarlarında SaticiId tanımlı değil.';
        }
        if (empty($this->config['ApiKey']) || empty($this->config['ApiSecret'])) {
            return 'Trendyol kanal ayarlarında ApiKey / ApiSecret tanımlı değil.';
        }
        return '';
    }

    public static function kimlikAlanlari()
    {
        return [
            ['anahtar' => 'SaticiId', 'etiket' => 'Satıcı ID (Cari ID)',
             'gizli' => false, 'zorunlu' => true,
             'aciklama' => 'Trendyol Satıcı Paneli > Entegrasyon Bilgileri'],
            ['anahtar' => 'ApiKey', 'etiket' => 'API Key',
             'gizli' => false, 'zorunlu' => true, 'aciklama' => ''],
            ['anahtar' => 'ApiSecret', 'etiket' => 'API Secret',
             'gizli' => true, 'zorunlu' => true, 'aciklama' => ''],
            ['anahtar' => 'EntegrasyonReferansKodu', 'etiket' => 'Entegrasyon Referans Kodu',
             'gizli' => false, 'zorunlu' => false,
             'aciklama' => 'User-Agent başlığında kullanılır: "{SaticiId} - {referans}"'],
        ];
    }

    /** Trendyol hata gövdesi: {"errors":[{"key":"...","message":"..."}]} */
    protected function hataMesajiCoz($httpKod, $veri, $hamYanit)
    {
        if ($httpKod === 401 || $httpKod === 403) {
            return 'HTTP ' . $httpKod . ': Yetkisiz erişim. API Key/Secret, Satıcı ID '
                 . 've User-Agent (Entegrasyon Referans Kodu) bilgilerini kontrol edin.';
        }
        return parent::hataMesajiCoz($httpKod, $veri, $hamYanit);
    }

    private function saticiId()
    {
        return rawurlencode((string)$this->config['SaticiId']);
    }

    /**
     * Sipariş uçlarının ortak öneki.
     * Sipariş, iade ve paket işlemlerinin tamamı /integration/order altındadır;
     * "/integration" öneki olmadan çağrılan uçlar HTTP 556 döndürür.
     */
    private function siparisYolu($ek = '')
    {
        return '/integration/order/sellers/' . $this->saticiId() . $ek;
    }

    /** Sipariş servisi dışındaki satıcı uçları (fatura linki vb.) */
    private function saticiYolu($ek = '')
    {
        return '/integration/sellers/' . $this->saticiId() . $ek;
    }

    // =================================================================
    // Bağlantı testi
    // =================================================================

    public function baglantiTest()
    {
        $sonuc = $this->istek('GET', '/integration/sellers/' . $this->saticiId() . '/addresses',
                              null, [], 'Bağlantı Testi');

        if (!$sonuc['basarili']) {
            return ['basarili' => false, 'mesaj' => $sonuc['hata']];
        }

        $adresler = $sonuc['veri']['supplierAddresses'] ?? [];
        return [
            'basarili' => true,
            'mesaj'    => 'Bağlantı başarılı. Tanımlı adres sayısı: ' . count($adresler),
            'veri'     => $sonuc['veri']
        ];
    }

    // =================================================================
    // Toplu istek (batch) takibi
    // =================================================================

    /**
     * Batch sonucunu sorgula; kayıt güncellemesini ortak katman yapar.
     * Trendyol batch sorgu ucu ürün servisi altındadır.
     */
    public function batchDurumGuncelle($batchId)
    {
        $batchId = trim((string)$batchId);
        if ($batchId === '') {
            return ['basarili' => false, 'hata' => 'Batch ID boş.'];
        }

        $sonuc = $this->istek('GET',
            '/integration/product/sellers/' . $this->saticiId()
                . '/products/batch-requests/' . rawurlencode($batchId),
            null, [], 'Batch Durum Sorgu');

        if (!$sonuc['basarili']) {
            $simdi = date('Y-m-d H:i:s');
            $this->db->update('PazaryeriBatchIstekleri', [
                'PazaryeriBatchIstekleri_SonKontrol'           => $simdi,
                'PazaryeriBatchIstekleri_GuncelleyenKullanici' => $this->userId,
                'PazaryeriBatchIstekleri_GuncellemeTarihi'     => $simdi
            ], [
                'PazaryeriBatchIstekleri_EntegrasyonKanallari_id' => $this->kanalId,
                'PazaryeriBatchIstekleri_BatchId'                 => $batchId
            ]);
            return ['basarili' => false, 'hata' => $sonuc['hata']];
        }

        $veri  = $sonuc['veri'] ?? [];
        $items = $veri['items'] ?? [];

        $kalemler = [];
        foreach ($items as $item) {
            $barkod = (string)($item['requestItem']['barcode'] ?? '');
            if ($barkod === '') {
                continue;
            }

            $basarili = strtoupper((string)($item['status'] ?? '')) === 'SUCCESS';
            $mesajlar = [];
            foreach ($item['failureReasons'] ?? [] as $sebep) {
                $mesajlar[] = is_array($sebep)
                    ? ($sebep['message'] ?? json_encode($sebep, JSON_UNESCAPED_UNICODE))
                    : (string)$sebep;
            }

            $kalemler[] = [
                'barkod'   => $barkod,
                'basarili' => $basarili,
                'hata'     => implode(' | ', $mesajlar)
            ];
        }

        // items boşken Trendyol henüz işlemeye başlamamıştır → beklemede kalır
        $tamamlandi = !empty($items)
                   && strtoupper((string)($veri['status'] ?? '')) !== 'PROCESSING';

        return $this->batchSonucIsle($batchId, [
            'tamamlandi' => $tamamlandi,
            'kalemler'   => $kalemler
        ]);
    }

    // =================================================================
    // Siparişler
    // =================================================================

    /**
     * @param array $filtre status, orderNumber, startDate/endDate (ms epoch)
     * @param int   $boyut  en fazla 200
     */
    public function siparisleriListele(array $filtre = [], $sayfa = 0, $boyut = 50)
    {
        $query = array_merge($filtre, [
            'page' => (int)$sayfa,
            'size' => min(200, (int)$boyut)
        ]);

        $sonuc = $this->istek('GET', '/integration/order/sellers/' . $this->saticiId() . '/orders',
                              null, $query, 'Sipariş Listele');

        if (!$sonuc['basarili']) {
            return ['basarili' => false, 'hata' => $sonuc['hata'],
                    'siparisler' => [], 'toplam' => 0, 'toplamSayfa' => 0];
        }

        return [
            'basarili'    => true,
            'hata'        => '',
            'siparisler'  => $sonuc['veri']['content'] ?? [],
            'toplam'      => (int)($sonuc['veri']['totalElements'] ?? 0),
            'sayfa'       => (int)($sonuc['veri']['page'] ?? 0),
            'toplamSayfa' => (int)($sonuc['veri']['totalPages'] ?? 0)
        ];
    }

    /**
     * Siparişleri çek ve veritabanına yaz.
     * Tarih aralığı 2 haftalık dilimlere bölünür (Trendyol sınırı).
     */
    public function siparisleriSenkronla($gunSayisi = 14)
    {
        $bitis     = time();
        $baslangic = $bitis - ((int)$gunSayisi * 86400);
        $toplam    = 0;

        foreach ($this->tarihDilimle($baslangic, $bitis, self::SIPARIS_GUN_SINIRI) as $dilim) {
            $sayfa = 0;
            do {
                $sonuc = $this->siparisleriListele([
                    'startDate' => $dilim['bas'] * 1000,
                    'endDate'   => $dilim['bit'] * 1000
                ], $sayfa, 200);

                if (!$sonuc['basarili']) {
                    return ['basarili' => false, 'hata' => $sonuc['hata'], 'adet' => $toplam];
                }

                foreach ($sonuc['siparisler'] as $s) {
                    if ($this->siparisKaydet($this->siparisNotrle($s))) {
                        $toplam++;
                    }
                }

                $sayfa++;
            } while ($sayfa < (int)($sonuc['toplamSayfa'] ?? 0));
        }

        return ['basarili' => true, 'hata' => '', 'adet' => $toplam];
    }

    /**
     * Komisyonları cari hesap ekstresinden (finance/che settlements) çekip sipariş kalemlerine yazar.
     * Sipariş servisi komisyon tutarı vermez. Kayıtlar yalnız TESLİM EDİLEN siparişler için oluşur;
     * tarih filtresi işlem (teslim) tarihidir, aralık en fazla 15 gün, sayfa boyutu 500/1000.
     * Eşleme: orderNumber = SiparisNo, barcode = Barkod. Aynı barkodlu birden fazla kalem varsa
     * komisyon kalem tutarına göre paylaştırılır.
     */
    public function komisyonlariSenkronla($gunSayisi = 30)
    {
        $bitis     = time();
        $baslangic = $bitis - ((int)$gunSayisi * 86400);

        // orderNumber|barcode => [tutar, oran]
        $komisyonlar = [];
        foreach ($this->tarihDilimle($baslangic, $bitis, 15) as $dilim) {
            $sayfa = 0;
            do {
                $sonuc = $this->istek('GET',
                    '/integration/finance/che/sellers/' . $this->saticiId() . '/settlements', null, [
                        'transactionType' => 'Sale',
                        'startDate'       => $dilim['bas'] * 1000,
                        'endDate'         => $dilim['bit'] * 1000,
                        'page'            => $sayfa,
                        'size'            => 1000
                    ], 'Komisyon (Cari Ekstre)');

                if (!$sonuc['basarili']) {
                    return ['basarili' => false, 'hata' => $sonuc['hata'], 'adet' => 0];
                }

                foreach ($sonuc['veri']['content'] ?? [] as $r) {
                    if (empty($r['orderNumber']) || !isset($r['commissionAmount'])) {
                        continue;
                    }
                    $anahtar = $r['orderNumber'] . '|' . ($r['barcode'] ?? '');
                    $komisyonlar[$anahtar]['tutar'] = ($komisyonlar[$anahtar]['tutar'] ?? 0) + abs((float)$r['commissionAmount']);
                    $komisyonlar[$anahtar]['oran']  = isset($r['commissionRate']) ? (float)$r['commissionRate'] : null;
                }

                $sayfa++;
            } while ($sayfa < (int)($sonuc['veri']['totalPages'] ?? 0));
        }

        $adet  = 0;
        $simdi = date('Y-m-d H:i:s');
        foreach ($komisyonlar as $anahtar => $k) {
            [$siparisNo, $barkod] = explode('|', $anahtar, 2);

            $kalemler = $this->db->fetchAll("
                SELECT c.PazaryeriSiparisKalemleri_id AS id, ISNULL(c.PazaryeriSiparisKalemleri_ToplamTutar, 0) AS tutar
                FROM dbo.PazaryeriSiparisKalemleri c
                INNER JOIN dbo.PazaryeriSiparisleri s
                        ON s.PazaryeriSiparisleri_id = c.PazaryeriSiparisKalemleri_PazaryeriSiparisleri_id
                WHERE s.PazaryeriSiparisleri_EntegrasyonKanallari_id = ?
                  AND s.PazaryeriSiparisleri_SiparisNo = ?
                  AND s.PazaryeriSiparisleri_Durum = 1   -- bölünmüş siparişin kapanan paketi pay almaz
                  AND ISNULL(c.PazaryeriSiparisKalemleri_Barkod, '') = ?
            ", [$this->kanalId, $siparisNo, $barkod]) ?: [];

            if (!$kalemler) {
                continue;
            }

            $toplamTutar = array_sum(array_column($kalemler, 'tutar'));
            foreach ($kalemler as $kalem) {
                $pay = $toplamTutar > 0 ? (float)$kalem['tutar'] / $toplamTutar : 1 / count($kalemler);
                $this->db->update('PazaryeriSiparisKalemleri', [
                    'PazaryeriSiparisKalemleri_KomisyonTutar'       => round($k['tutar'] * $pay, 2),
                    'PazaryeriSiparisKalemleri_KomisyonOran'        => $k['oran'],
                    'PazaryeriSiparisKalemleri_GuncelleyenKullanici' => $this->userId,
                    'PazaryeriSiparisKalemleri_GuncellemeTarihi'    => $simdi
                ], ['PazaryeriSiparisKalemleri_id' => (int)$kalem['id']]);
                $adet++;
            }
        }

        return ['basarili' => true, 'hata' => '', 'adet' => $adet, 'kayit' => count($komisyonlar)];
    }

    /**
     * Cari ekstre (settlements) kayıtları. Tarih filtresi işlem (teslim / iade) tarihidir,
     * aralık en fazla 15 gün, sayfa boyutu en fazla 1000.
     * @param string $tip Sale | Return
     */
    private function ekstreKayitlari($tip, $baslangic, $bitis)
    {
        $kayitlar = [];
        foreach ($this->tarihDilimle($baslangic, $bitis, 15) as $dilim) {
            $sayfa = 0;
            do {
                $sonuc = $this->istek('GET',
                    '/integration/finance/che/sellers/' . $this->saticiId() . '/settlements', null, [
                        'transactionType' => $tip,
                        'startDate'       => $dilim['bas'] * 1000,
                        'endDate'         => $dilim['bit'] * 1000,
                        'page'            => $sayfa,
                        'size'            => 1000
                    ], 'Ödeme (Cari Ekstre ' . $tip . ')');

                if (!$sonuc['basarili']) {
                    return ['basarili' => false, 'hata' => $sonuc['hata'], 'kayitlar' => []];
                }
                foreach ($sonuc['veri']['content'] ?? [] as $r) {
                    $kayitlar[] = $r;
                }
                $sayfa++;
            } while ($sayfa < (int)($sonuc['veri']['totalPages'] ?? 0));
        }
        return ['basarili' => true, 'hata' => '', 'kayitlar' => $kayitlar];
    }

    /**
     * Ödeme durumunu cari ekstreden paket bazında siparişlere yazar (yetenek: odeme).
     * Satış kaydı teslimde oluşur; her adet ayrı kayıttır.
     *   paymentDate    : vade (hakediş) tarihi
     *   paymentOrderId : ödeme emri; vade gelmeden de atanabilir
     * Ödendi = paketin tüm satış kayıtlarında ödeme emri var ve vade geçmiş. Aksi halde bekliyor.
     * Ödenen tutar = satış sellerRevenue − aynı sipariş + barkoddaki iade sellerRevenue (net hakediş).
     * Teslim edilmemiş siparişin kaydı yoktur, ödeme kolonları boş kalır.
     * Ödeme emri teslimden ~4-5 hafta sonra kesinleştiği için aralık en az 'OdemeSenkronGun' (varsayılan 45) gündür.
     */
    public function odemeleriSenkronla($gunSayisi = 0)
    {
        $gun       = max((int)$gunSayisi, (int)$this->ayar('OdemeSenkronGun', 45));
        $bitis     = time();
        $baslangic = $bitis - ($gun * 86400);

        $satis = $this->ekstreKayitlari('Sale', $baslangic, $bitis);
        if (!$satis['basarili']) {
            return ['basarili' => false, 'hata' => $satis['hata'], 'adet' => 0];
        }
        $iade = $this->ekstreKayitlari('Return', $baslangic, $bitis);
        if (!$iade['basarili']) {
            return ['basarili' => false, 'hata' => $iade['hata'], 'adet' => 0];
        }

        // Paket bazında topla (paket no yoksa sipariş no)
        $paketler = [];
        foreach ($satis['kayitlar'] as $r) {
            $paketNo   = (string)($r['shipmentPackageId'] ?? '');
            $siparisNo = (string)($r['orderNumber'] ?? '');
            if ($paketNo === '' && $siparisNo === '') {
                continue;
            }
            $a = $paketNo !== '' ? $paketNo : 'S:' . $siparisNo;
            $paketler[$a] ??= ['paketNo' => $paketNo, 'siparisNo' => $siparisNo, 'net' => 0.0,
                               'kayit' => 0, 'odenmis' => 0, 'vade' => 0, 'ref' => [], 'barkod' => []];

            $vade   = !empty($r['paymentDate']) ? (int)((int)$r['paymentDate'] / 1000) : 0;
            $odendi = !empty($r['paymentOrderId']) && $vade > 0 && $vade <= $bitis;

            $paketler[$a]['net']     += (float)($r['sellerRevenue'] ?? 0);
            $paketler[$a]['kayit']   += 1;
            $paketler[$a]['odenmis'] += $odendi ? 1 : 0;
            $paketler[$a]['vade']     = max($paketler[$a]['vade'], $vade);
            if (!empty($r['paymentOrderId'])) {
                $paketler[$a]['ref'][(string)$r['paymentOrderId']] = true;
            }
            $paketler[$a]['barkod'][(string)($r['barcode'] ?? '')] = true;
        }

        // İadeler: aynı siparişte aynı barkodu satan pakete, yoksa siparişin ilk paketine düşülür
        foreach ($iade['kayitlar'] as $r) {
            $siparisNo = (string)($r['orderNumber'] ?? '');
            $barkod    = (string)($r['barcode'] ?? '');
            $hedef = null;
            foreach ($paketler as $a => $p) {
                if ($p['siparisNo'] !== $siparisNo) {
                    continue;
                }
                $hedef ??= $a;
                if (isset($p['barkod'][$barkod])) {
                    $hedef = $a;
                    break;
                }
            }
            if ($hedef !== null) {
                $paketler[$hedef]['net'] -= (float)($r['sellerRevenue'] ?? 0);
            }
        }

        $adet  = 0;
        $simdi = date('Y-m-d H:i:s');
        foreach ($paketler as $p) {
            $alanlar = [
                'PazaryeriSiparisleri_OdemeDurumu'          => $p['odenmis'] === $p['kayit'] ? 'odendi' : 'bekliyor',
                'PazaryeriSiparisleri_OdemeTarihi'          => $p['vade'] > 0 ? date('Y-m-d H:i:s', $p['vade']) : null,
                'PazaryeriSiparisleri_OdenenTutar'          => round($p['net'], 2),
                'PazaryeriSiparisleri_OdemeReferans'        => $p['ref'] ? mb_substr(implode(',', array_keys($p['ref'])), 0, 100, 'UTF-8') : null,
                'PazaryeriSiparisleri_OdemeGuncellemeTarihi' => $simdi,
            ];
            $kosul = ['PazaryeriSiparisleri_EntegrasyonKanallari_id' => $this->kanalId];
            if ($p['paketNo'] !== '') {
                $kosul['PazaryeriSiparisleri_PaketNo'] = $p['paketNo'];
            } else {
                $kosul['PazaryeriSiparisleri_SiparisNo'] = $p['siparisNo'];
            }
            if ($this->db->update('PazaryeriSiparisleri', $alanlar, $kosul)) {
                $adet++;
            }
        }

        return ['basarili' => true, 'hata' => '', 'adet' => $adet, 'kayit' => count($paketler)];
    }

    /** Trendyol siparişi → nötr sipariş */
    private function siparisNotrle(array $s)
    {
        $adres  = $s['shipmentAddress'] ?? ($s['invoiceAddress'] ?? []);
        $fatura = $s['invoiceAddress'] ?? [];
        $paket  = $s['shipmentPackages'][0] ?? [];

        $kalemler = [];
        foreach ($s['lines'] ?? [] as $line) {
            // Trendyol satır alanları BİRİM değerdir: amount = indirimsiz birim, price = indirimli birim,
            // discount = birim indirim. Satır tutarı = price × quantity (komisyon paylaştırması buna dayanır).
            $adet  = (int)($line['quantity'] ?? 1) ?: 1;
            $birim = isset($line['price']) ? (float)$line['price'] : (isset($line['amount']) ? (float)$line['amount'] : null);
            $kalemler[] = [
                'disId'         => (string)($line['id'] ?? ''),
                'barkod'        => $line['barcode'] ?? null,
                'stokKodu'      => $line['merchantSku'] ?? null,
                'disUrunId'     => (string)($line['productCode'] ?? ''),
                'urunAdi'       => $line['productName'] ?? null,
                'miktar'        => $adet,
                'birimFiyat'    => $line['price'] ?? null,
                'toplamTutar'   => $birim !== null ? round($birim * $adet, 2) : null,
                'indirimTutar'  => isset($line['discount']) ? round((float)$line['discount'] * $adet, 2) : null,
                'kdvOran'       => $line['vatBaseAmount'] ?? null,
                'komisyonOran'  => $line['commissionRate'] ?? null,
                'hamDurum'      => $line['orderLineItemStatusName'] ?? null,
                'ham'           => $line
            ];
        }

        $musteri = trim(($s['customerFirstName'] ?? '') . ' ' . ($s['customerLastName'] ?? ''));
        $alici   = trim(($adres['firstName'] ?? '') . ' ' . ($adres['lastName'] ?? ''));

        return [
            // Paket bazlı kayıt: bölünen siparişte her paket ayrı satırdır (orderNumber ortak)
            'disId'          => (string)($s['shipmentPackageId'] ?? ($s['id'] ?? ($s['orderNumber'] ?? ''))),
            'siparisNo'      => (string)($s['orderNumber'] ?? ''),
            'paketNo'        => (string)($s['shipmentPackageId'] ?? ($paket['id'] ?? '')),
            // Bölünüp kapanan paket (yerine yeni paketler açılır) listede gösterilmez
            'pasif'          => strcasecmp((string)($s['status'] ?? ''), 'UnPacked') === 0,
            'durumKod'       => $this->siparisDurumKodu($s['status'] ?? ''),
            'hamDurum'       => $s['status'] ?? null,
            'toplamTutar'    => $s['totalPrice'] ?? null,
            'paraBirimi'     => $s['currencyCode'] ?? 'TRY',
            'musteriAdi'     => $musteri ?: null,
            'aliciAdi'       => $alici ?: null,
            'eposta'         => $s['customerEmail'] ?? null,
            'telefon'        => $adres['phone'] ?? null,
            'tckn'           => $s['tcIdentityNumber'] ?? null,
            'vergiNo'        => $fatura['taxNumber'] ?? null,
            'vergiDairesi'   => $fatura['taxOffice'] ?? null,
            'il'             => $adres['city']     ?? null,
            'ilce'           => $adres['district'] ?? null,
            'semt'           => $adres['neighborhood'] ?? null,
            'teslimatAdresi' => $adres,
            'faturaAdresi'   => $fatura,
            'kargoFirmasi'   => $s['cargoProviderName'] ?? null,
            'kargoTakipNo'   => $paket['cargoTrackingNumber'] ?? ($s['cargoTrackingNumber'] ?? null),
            'kargoBarkod'    => $s['cargoTrackingLink'] ?? null,
            'siparisTarihi'  => $this->msTarih($s['orderDate'] ?? null),
            'terminTarihi'   => $this->msTarih($s['agreedDeliveryDate'] ?? null),
            'tahminiTeslim'  => $this->msTarih($s['estimatedDeliveryEndDate'] ?? null),
            'kalemler'       => $kalemler,
            'ham'            => $s
        ];
    }

    /** Trendyol sipariş durumu → yerel normalize kod */
    private function siparisDurumKodu($durum)
    {
        switch (strtolower((string)$durum)) {
            case 'created':    case 'awaiting':   return 'yeni';
            case 'picking':    case 'invoiced':   return 'hazirlaniyor';
            case 'shipped':                       return 'kargoda';
            case 'delivered':                     return 'teslim';
            case 'cancelled':  case 'unsupplied': return 'iptal';
            case 'returned':                      return 'iade';
            default:                              return 'diger';
        }
    }

    // =================================================================
    // Paket işlemleri (kargo etiketi, durum, fatura)
    // =================================================================

    /**
     * Paket statüsünü güncelle.
     * @param string $durum Picking | Invoiced
     * @param array  $kalemler [['lineId'=>int,'quantity'=>int], ...]
     */
    public function paketDurumGuncelle($paketId, $durum, array $kalemler = [], array $ek = [])
    {
        if (!$paketId) {
            return ['basarili' => false, 'hata' => 'Paket ID boş.'];
        }

        // NOT: storeFrontCode başlığı Trendyol tarafında geçersiz sayılıyor, gönderilmez.
        $sonuc = $this->istek('PUT',
            $this->siparisYolu('/shipment-packages/' . rawurlencode((string)$paketId)),
            ['status' => $durum, 'lines' => $kalemler, 'params' => (object)$ek],
            [], 'Paket Durum Güncelle');

        return [
            'basarili' => $sonuc['basarili'],
            'hata'     => $sonuc['hata'],
            'mesaj'    => $sonuc['basarili'] ? "Paket statüsü '{$durum}' olarak güncellendi." : ''
        ];
    }

    /**
     * e-Fatura / e-Arşiv bağlantısını Trendyol'a bildir.
     * POST /integration/sellers/{id}/seller-invoice-links (201; aynı pakete tekrar → 409)
     * Eski ".../shipment-packages/{pid}/invoices" yolu resmi dokümanda yok.
     *
     * @param array $fatura ['link'=>, 'numara'=>, 'tarih'=> ms epoch]
     */
    public function faturaLinkGonder($paketId, array $fatura)
    {
        if (!$paketId) {
            return ['basarili' => false, 'hata' => 'Paket ID boş.'];
        }

        $sonuc = $this->istek('POST', $this->saticiYolu('/seller-invoice-links'), [
            'invoiceLink'       => $fatura['link']   ?? '',
            'shipmentPackageId' => (int)$paketId,
            'invoiceNumber'     => $fatura['numara'] ?? null,
            'invoiceDateTime'   => isset($fatura['tarih']) ? (int)$fatura['tarih'] : null
        ], [], 'Fatura Linki Gönder');

        // 409: bu pakete link daha önce gönderilmiş — bildirim yerinde, başarı sayılır
        if (!$sonuc['basarili'] && (int)$sonuc['httpKod'] === 409) {
            return ['basarili' => true, 'hata' => '', 'onceden' => true];
        }
        return ['basarili' => $sonuc['basarili'], 'hata' => $sonuc['hata']];
    }

    /**
     * Pakete gönderilmiş fatura linkini sil (yeni link ancak bundan sonra gönderilebilir).
     * POST /integration/sellers/{id}/seller-invoice-links/delete (202)
     * gövde: serviceSourceId = paket ID, channelId = 1 (Trendyol), customerId
     *
     * @param array $siparisHam Siparişin ham verisi (customerId için)
     */
    public function faturaLinkSil($paketId, array $siparisHam = [])
    {
        if (!$paketId) {
            return ['basarili' => false, 'hata' => 'Paket ID boş.'];
        }
        $musteriId = (int)($siparisHam['customerId'] ?? 0);
        if ($musteriId <= 0) {
            return ['basarili' => false, 'hata' => 'Siparişin Trendyol müşteri numarası (customerId) bulunamadı.'];
        }

        $sonuc = $this->istek('POST', $this->saticiYolu('/seller-invoice-links/delete'), [
            'serviceSourceId' => (int)$paketId,
            'channelId'       => 1,
            'customerId'      => $musteriId
        ], [], 'Fatura Linki Sil');

        return ['basarili' => $sonuc['basarili'], 'hata' => $sonuc['hata']];
    }

    /** Ortak kargo etiketi talebi oluştur */
    public function kargoEtiketiOlustur($paketId)
    {
        if (!$paketId) {
            return ['basarili' => false, 'hata' => 'Paket ID boş.'];
        }

        $sonuc = $this->istek('POST',
            $this->siparisYolu('/shipment-packages/' . rawurlencode((string)$paketId) . '/common-label'),
            null, [], 'Kargo Etiketi Oluştur');

        return [
            'basarili' => $sonuc['basarili'] || in_array($sonuc['httpKod'], [200, 201, 202], true),
            'hata'     => $sonuc['hata']
        ];
    }

    /** Oluşturulan etiketin ZPL içeriğini çek */
    public function kargoEtiketiGetir($paketId)
    {
        if (!$paketId) {
            return ['basarili' => false, 'hata' => 'Paket ID boş.', 'zpl' => null];
        }

        $sonuc = $this->istek('GET',
            $this->siparisYolu('/shipment-packages/' . rawurlencode((string)$paketId) . '/common-label'),
            null, [], 'Kargo Etiketi Getir');

        if (!$sonuc['basarili']) {
            return ['basarili' => false, 'hata' => $sonuc['hata'], 'zpl' => null];
        }

        // ZPL içeriği content / barcode / zpl alanlarından herhangi birinde gelebilir;
        // bazen liste olarak döner.
        $veri = $sonuc['veri'];
        $zpl  = $veri['content'] ?? ($veri['barcode'] ?? ($veri['zpl'] ?? null));
        if (!$zpl && !empty($veri[0]['content'])) {
            $zpl = $veri[0]['content'];
        }

        return [
            'basarili' => (bool)$zpl,
            'zpl'      => $zpl,
            'hata'     => $zpl ? '' : 'ZPL içeriği alınamadı.'
        ];
    }

    // =================================================================
    // İadeler
    // =================================================================

    public function iadeleriListele(array $filtre = [], $sayfa = 0, $boyut = 50)
    {
        $query = array_merge($filtre, ['page' => (int)$sayfa, 'size' => (int)$boyut]);

        $sonuc = $this->istek('GET', $this->siparisYolu('/claims'), null, $query, 'İade Listele');

        if (!$sonuc['basarili']) {
            return ['basarili' => false, 'hata' => $sonuc['hata'], 'iadeler' => [], 'toplam' => 0];
        }

        $veri = $sonuc['veri'] ?? [];
        return [
            'basarili'    => true,
            'hata'        => '',
            'iadeler'     => $veri['content'] ?? [],
            'toplam'      => (int)($veri['totalElements'] ?? count($veri['content'] ?? [])),
            'toplamSayfa' => (int)($veri['totalPages'] ?? 1)
        ];
    }

    /** İadeleri çek ve veritabanına yaz */
    public function iadeleriSenkronla($gunSayisi = 30)
    {
        $bitis     = time();
        $baslangic = $bitis - ((int)$gunSayisi * 86400);
        $toplam    = 0;

        foreach ($this->tarihDilimle($baslangic, $bitis, self::SIPARIS_GUN_SINIRI) as $dilim) {
            $sayfa = 0;
            do {
                $sonuc = $this->iadeleriListele([
                    'startDate' => $dilim['bas'] * 1000,
                    'endDate'   => $dilim['bit'] * 1000
                ], $sayfa, 50);

                if (!$sonuc['basarili']) {
                    return ['basarili' => false, 'hata' => $sonuc['hata'], 'adet' => $toplam];
                }

                foreach ($sonuc['iadeler'] as $i) {
                    if ($this->iadeKaydet($this->iadeNotrle($i))) {
                        $toplam++;
                    }
                }

                $sayfa++;
            } while ($sayfa < (int)($sonuc['toplamSayfa'] ?? 0));
        }

        return ['basarili' => true, 'hata' => '', 'adet' => $toplam];
    }

    /**
     * Trendyol iadesi → nötr iade
     *
     * Yanıt yapısı [CANLI 17.11.2026]: items[] → { orderLine{barcode, productName, price},
     * claimItems[] → { claimItemStatus{name}, customerClaimItemReason{name}, customerNote } }.
     * Her claimItem iade edilen BİR adettir. Eski yapı (üstte claimItems[]) yedek olarak okunur.
     *
     * Durum kalemlerden toplanır (bkz. iadeDurumTopla); tutar ve miktar iptal / reddedilen
     * kalemler hariç hesaplanır (sipariş "tam iade mi" kararı bunlara dayanır).
     */
    private function iadeNotrle(array $i)
    {
        $gruplar = [];
        foreach ($i['items'] ?? [] as $it) {
            $gruplar[] = [$it['orderLine'] ?? [], $it['claimItems'] ?? []];
        }
        if (!$gruplar && !empty($i['claimItems'])) {
            foreach ($i['claimItems'] as $ci) {
                $gruplar[] = [$ci['orderLine'] ?? $ci, [$ci]];
            }
        }

        $kalemler = [];
        $durumlar = [];
        $tutar    = 0.0;
        $sebep    = null;
        $aciklama = null;
        $ilkDurum = null;
        foreach ($gruplar as [$satir, $ciler]) {
            $gecerli = 0;
            $kalemSebep = null;
            foreach ($ciler as $ci) {
                $ham = $ci['claimItemStatus']['name'] ?? null;
                $kod = $this->iadeDurumKodu($ham);
                $durumlar[] = $kod;
                $ilkDurum   = $ilkDurum ?? $ham;
                $r = $ci['customerClaimItemReason'] ?? ($ci['trendyolClaimItemReason'] ?? ($ci['claimReason'] ?? null));
                $kalemSebep = $kalemSebep ?? (is_array($r) ? ($r['name'] ?? null) : $r);
                $not = trim((string)($ci['customerNote'] ?? ($ci['customerExplanation'] ?? '')));
                if ($aciklama === null && $not !== '') { $aciklama = $not; }
                if (!in_array($kod, ['iptal', 'reddedildi'], true)) { $gecerli++; }
            }
            $fiyat = isset($satir['price']) ? (float)$satir['price'] : null;
            $sebep = $sebep ?? $kalemSebep;
            $tutar += (float)$fiyat * $gecerli;
            $kalemler[] = [
                'barkod'  => $satir['barcode']     ?? null,
                'urunAdi' => $satir['productName'] ?? null,
                'miktar'  => $gecerli,              // iptal / reddedilen hariç iade adedi
                'talep'   => count($ciler),         // talep edilen adet
                'fiyat'   => $fiyat,
                'sebep'   => $kalemSebep
            ];
        }

        $durumKod = $this->iadeDurumTopla($durumlar);
        $musteri  = trim(($i['customerFirstName'] ?? '') . ' ' . ($i['customerLastName'] ?? ''));

        return [
            'disId'      => (string)($i['id'] ?? ($i['claimId'] ?? '')),
            'siparisNo'  => (string)($i['orderNumber'] ?? ''),
            'paketNo'    => (string)($i['orderShipmentPackageId'] ?? ''),
            'durumKod'   => $durumKod,
            'hamDurum'   => $ilkDurum ?? ($i['status'] ?? null),
            'sebep'      => $sebep,
            'aciklama'   => $aciklama,
            'musteriAdi' => $musteri ?: null,
            'tutar'      => $gruplar ? round($tutar, 2) : null,
            'iadeTarihi' => $this->msTarih($i['claimDate'] ?? ($i['createdDate'] ?? null)),
            'kalemler'   => $kalemler,
            'ham'        => $i
        ];
    }

    /**
     * Kalem durumlarından iade durumu: biri açıksa açık; değilse biri onaylandıysa
     * onaylandı; değilse reddedildi; hepsi iptalse iptal.
     */
    private function iadeDurumTopla(array $kodlar)
    {
        foreach (['acik', 'onaylandi', 'reddedildi', 'iptal'] as $k) {
            if (in_array($k, $kodlar, true)) return $k;
        }
        return 'diger';
    }

    /**
     * claimItemStatus.name → nötr kod. Trendyol durumları: Created, WaitingInAction,
     * WaitingFraudCheck, InAnalysis, Unresolved (açık) · Accepted · Rejected · Cancelled
     */
    private function iadeDurumKodu($durum)
    {
        $d = strtolower((string)$durum);
        if ($d === '') return 'diger';
        if (strpos($d, 'accept')  !== false || strpos($d, 'approved') !== false) return 'onaylandi';
        if (strpos($d, 'reject')  !== false)                                     return 'reddedildi';
        if (strpos($d, 'cancel')  !== false)                                     return 'iptal';
        if (strpos($d, 'waiting') !== false || strpos($d, 'created') !== false
            || strpos($d, 'analysis') !== false || strpos($d, 'unresolved') !== false) return 'acik';
        return 'diger';
    }
}
