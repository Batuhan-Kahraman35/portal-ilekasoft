<?php
/**
 * n11 Marketplace API
 *
 * KARMA PROTOKOL — bu sınıfın en ayırt edici yanı:
 *   REST : bağlantı testi (satıcı ürün sorgusu, api.n11.com/ms/*)
 *   SOAP : siparişler, sipariş kalemi kabulü, fatura linki
 *          (api.n11.com/ws/orderService/, /ws/sellerInvoiceService/)
 *
 * Portal kapsamı: ürün, kategori, kargo şablonu ve müşteri soruları bu
 * sürümde yoktur.
 *
 * Sipariş uçları REST'te YOKTUR; /ms/order* yollarının tamamı HTTP 503
 * döndürür. Bu "servis geçici olarak kapalı" değil, "böyle bir servis yok"
 * anlamına gelir.
 *
 * Kimlik doğrulama:
 *   REST → appkey / appsecret başlıkları
 *   SOAP → zarf içinde <auth><appKey><appSecret></auth>
 *
 * Ortak altyapı PazaryeriApi sınıfındadır; soapIstek() ilk kez burada
 * kullanılmaktadır.
 */

require_once __DIR__ . '/PazaryeriApi.php';

class N11Api extends PazaryeriApi
{
    /** SOAP şema ad alanı */
    const SOAP_NS = 'http://www.n11.com/ws/schemas';

    /**
     * Senkron sayfa boyutu. DetailedOrderList ardışık çağrıyı reddeder
     * ("detailedOrders belli süre aralıklarıyla güncellenebilir"); 50'lik sayfalarla
     * ikinci sayfa hep bu hataya düşüyordu. 200 canlıda kabul edildi (22.10.2026),
     * böylece senkron çoğu kanalda tek istekte biter.
     */
    const SENKRON_SAYFA_BOYUTU = 200;

    /** KDV haritası için en fazla taranacak ürün sayfası (100'lük; 5.000 ürün) */
    const URUN_SAYFA_SINIRI = 50;

    public function __construct($userId = null, $kanalId = null)
    {
        parent::__construct('n11', $userId, $kanalId);
    }

    // =================================================================
    // Sözleşme
    // =================================================================

    protected function baseUrl($hizmet = 'varsayilan')
    {
        return rtrim($this->getConfig('BaseURL', 'https://api.n11.com'), '/');
    }

    /** REST başlıkları; SOAP kimliği zarfın içindedir */
    protected function authHeaders()
    {
        return [
            'appkey: '    . trim((string)$this->getConfig('AppKey', '')),
            'appsecret: ' . trim((string)$this->getConfig('AppSecret', ''))
        ];
    }

    protected function configDogrula()
    {
        if (empty($this->config['AppKey']) || empty($this->config['AppSecret'])) {
            return 'n11 kanal ayarlarında AppKey / AppSecret tanımlı değil.';
        }
        return '';
    }

    public static function kimlikAlanlari()
    {
        return [
            ['anahtar' => 'AppKey', 'etiket' => 'API Anahtarı (appkey)',
             'gizli' => false, 'zorunlu' => true,
             'aciklama' => 'so.n11.com > Hesabım > API Hesapları'],
            ['anahtar' => 'AppSecret', 'etiket' => 'API Şifresi (appsecret)',
             'gizli' => true, 'zorunlu' => true,
             'aciklama' => 'Panelden "Yeni API Şifresi Oluştur" ile üretilir ve e-posta ile gelir'],
        ];
    }

    protected function hataMesajiCoz($httpKod, $veri, $hamYanit)
    {
        if ($httpKod === 503) {
            return 'HTTP 503: Bu REST ucu n11 tarafında bulunmuyor. '
                 . 'Sipariş, kargo ve müşteri soruları SOAP servisleri üzerinden çalışır.';
        }
        if ($httpKod === 404 && strpos((string)$hamYanit, 'No Mapping Rule') !== false) {
            return 'HTTP 404: Böyle bir n11 REST ucu tanımlı değil.';
        }
        return parent::hataMesajiCoz($httpKod, $veri, $hamYanit);
    }

    // =================================================================
    // SOAP yardımcıları
    // =================================================================

    private function soapAdres($servis)
    {
        $adresler = [
            'siparis' => $this->getConfig('SoapSiparis', 'https://api.n11.com/ws/orderService/'),
            'fatura'  => $this->getConfig('SoapFatura',  'https://api.n11.com/ws/sellerInvoiceService/'),
            // Hakediş: REST'te karşılığı yok; resmi portalda belgelenmemiş ama WSDL yayında ve çalışıyor
            'hakedis' => $this->getConfig('SoapHakedis', 'https://api.n11.com/ws/settlementService/'),
        ];
        return $adresler[$servis] ?? $adresler['siparis'];
    }

    /** Kimlik bloğu; her SOAP çağrısında zarfın başında yer alır */
    private function soapAuth()
    {
        return '<auth>'
             . '<appKey>' . htmlspecialchars((string)$this->getConfig('AppKey', ''), ENT_XML1) . '</appKey>'
             . '<appSecret>' . htmlspecialchars((string)$this->getConfig('AppSecret', ''), ENT_XML1) . '</appSecret>'
             . '</auth>';
    }

    /** SOAP zarfı üret */
    private function soapZarf($operasyon, $govde)
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
             . '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"'
             . ' xmlns:sch="' . self::SOAP_NS . '">'
             . '<soapenv:Header/><soapenv:Body>'
             . '<sch:' . $operasyon . 'Request>'
             . $this->soapAuth()
             . $govde
             . '</sch:' . $operasyon . 'Request>'
             . '</soapenv:Body></soapenv:Envelope>';
    }

    /** Operasyonu çağır ve XML kökünü döndür */
    private function soapCagir($servis, $operasyon, $govde)
    {
        return $this->soapIstek(
            $this->soapAdres($servis),
            $this->soapZarf($operasyon, $govde),
            'SOAP ' . $operasyon
        );
    }

    /**
     * SimpleXML düğümünü diziye çevir.
     * Boş XML düğümü (<taxId/>) json dönüşümünde [] olur; DB'ye dizi
     * gönderilince sqlsrv parametre hatası verir. Boş düğümler null'a çevrilir.
     */
    private function xmlDizi($dugum)
    {
        $dizi = json_decode(json_encode($dugum), true) ?: [];

        $temizle = function ($v) use (&$temizle) {
            if (!is_array($v)) {
                return $v;
            }
            if ($v === []) {
                return null;
            }
            return array_map($temizle, $v);
        };

        return array_map($temizle, $dizi);
    }

    // =================================================================
    // Bağlantı testi
    // =================================================================

    public function baglantiTest()
    {
        $sonuc = $this->istek('GET', '/ms/product-query', null,
                              ['page' => 0, 'size' => 1], 'Bağlantı Testi');

        if (!$sonuc['basarili']) {
            return ['basarili' => false, 'mesaj' => $sonuc['hata']];
        }

        $toplam = (int)($sonuc['veri']['totalElements'] ?? 0);

        return [
            'basarili' => true,
            'mesaj'    => 'Bağlantı başarılı. Mağazadaki ürün sayısı: ' . $toplam,
            'veri'     => $sonuc['veri']
        ];
    }

    // =================================================================
    // Siparişler (SOAP)
    // =================================================================

    /**
     * Siparişleri listele (SOAP DetailedOrderList).
     * Kalemler de aynı yanıtta geldiği için ayrı detay çağrısı gerekmez.
     *
     * @param array $filtre startDate / endDate (timestamp), status
     */
    public function siparisleriListele(array $filtre = [], $sayfa = 0, $boyut = 50)
    {
        $bas = !empty($filtre['startDate']) ? date('d/m/Y', (int)$filtre['startDate']) : '';
        $bit = !empty($filtre['endDate'])   ? date('d/m/Y', (int)$filtre['endDate'])   : '';

        $govde = '<searchData>'
               . '<productId></productId>'
               . '<status>' . htmlspecialchars((string)($filtre['status'] ?? ''), ENT_XML1) . '</status>'
               . '<buyerName></buyerName><orderNumber></orderNumber>'
               . '<productSellerCode></productSellerCode><recipient></recipient>'
               . '<sameDayDelivery></sameDayDelivery>'
               . '<period><startDate>' . $bas . '</startDate><endDate>' . $bit . '</endDate></period>'
               . '<sortForUpdateDate>false</sortForUpdateDate><updateDateSortOrder></updateDateSortOrder>'
               . '</searchData>'
               . '<pagingData><currentPage>' . (int)$sayfa . '</currentPage>'
               . '<pageSize>' . (int)$boyut . '</pageSize></pagingData>';

        $sonuc = $this->soapCagir('siparis', 'DetailedOrderList', $govde);

        if (!$sonuc['basarili']) {
            return ['basarili' => false, 'hata' => $sonuc['hata'],
                    'siparisler' => [], 'toplam' => 0, 'toplamSayfa' => 0];
        }

        $siparisler = [];
        foreach ($sonuc['xml']->xpath('//orderList/order') ?: [] as $o) {
            $siparisler[] = $this->xmlDizi($o);
        }

        $toplam = 0;
        $sayfaSayisi = 0;
        foreach ($sonuc['xml']->xpath('//pagingData') ?: [] as $p) {
            $toplam      = (int)($p->totalCount ?? 0);
            $sayfaSayisi = (int)($p->pageCount  ?? 0);
        }

        return [
            'basarili'    => true,
            'hata'        => '',
            'siparisler'  => $siparisler,
            'toplam'      => $toplam,
            'toplamSayfa' => $sayfaSayisi
        ];
    }

    /** Siparişleri çek ve veritabanına yaz */
    public function siparisleriSenkronla($gunSayisi = 14)
    {
        $bitis     = time();
        $baslangic = $bitis - ((int)$gunSayisi * 86400);
        $toplam    = 0;
        $sayfa     = 0;

        do {
            $sonuc = $this->siparisleriListele(
                ['startDate' => $baslangic, 'endDate' => $bitis], $sayfa, self::SENKRON_SAYFA_BOYUTU);

            if (!$sonuc['basarili']) {
                return ['basarili' => false, 'hata' => $sonuc['hata'], 'adet' => $toplam];
            }

            foreach ($sonuc['siparisler'] as $s) {
                if ($this->siparisKaydet($this->siparisNotrle($s))) {
                    $toplam++;
                }
            }

            $sayfa++;
        } while ($sayfa < (int)($sonuc['toplamSayfa'] ?? 0) && $sayfa < 50);

        return ['basarili' => true, 'hata' => '', 'adet' => $toplam];
    }

    // =================================================================
    // Ödeme (SOAP SettlementService)
    // =================================================================

    /** Hakediş dönemleri (GetSettlementList); tarih biçimi yyyy-mm-dd */
    private function hakedisDonemleri($bas, $bit)
    {
        $donemler = [];
        $sayfa = 0;
        do {
            $sonuc = $this->soapCagir('hakedis', 'GetSettlementList',
                '<startDate>' . date('Y-m-d', $bas) . '</startDate><endDate>' . date('Y-m-d', $bit) . '</endDate>'
                . '<pagingData><currentPage>' . $sayfa . '</currentPage><pageSize>100</pageSize></pagingData>');
            if (!$sonuc['basarili']) {
                return ['basarili' => false, 'hata' => $sonuc['hata'], 'tarihler' => []];
            }
            foreach ($sonuc['xml']->xpath('//settlementList') ?: [] as $d) {
                $t = trim((string)($d->settlementDate ?? ''));
                if ($t !== '') {
                    $donemler[$t] = true;
                }
            }
            $sayfaSayisi = 0;
            foreach ($sonuc['xml']->xpath('//settlementListData/metadata') ?: [] as $m) {
                $sayfaSayisi = (int)($m->pageCount ?? 0);
            }
            $sayfa++;
        } while ($sayfa < $sayfaSayisi && $sayfa < 50);

        return ['basarili' => true, 'hata' => '', 'tarihler' => array_keys($donemler)];
    }

    /**
     * Ödeme durumunu sipariş bazında yazar (yetenek: odeme).
     * GetSettlementList ile hakediş dönemleri, her dönem için GetSettlementDetail ile kalem dökümü alınır:
     *   orderItemSettlement: orderNumber, orderItemId (= kalem DisId), settlementAmount (net), remittanceDate (havale)
     * n11 bir kalemi yalnız hakediş dönemine girince listeler; vade önceden bilinmez.
     *   Ödendi    = siparişin tüm kalemleri dökümde ve havale tarihleri geçmiş
     *   Bekliyor  = kalemlerin bir kısmı dökümde yok veya havale tarihi ileride (tarih: en geç havale tarihi)
     *   Teslim edilmiş ama hiç dökümde olmayan sipariş de bekliyor (tarih boş) yazılır.
     * Kapsam: son 'OdemeSenkronGun' (varsayılan 120) gündeki, iptal / iade olmayan, ödendi işaretlenmemiş siparişler.
     */
    public function odemeleriSenkronla($gunSayisi = 0)
    {
        $gun = max((int)$gunSayisi, (int)$this->ayar('OdemeSenkronGun', 120));

        $satirlar = $this->db->fetchAll("
            SELECT s.PazaryeriSiparisleri_SiparisNo AS no, s.PazaryeriSiparisleri_DurumKod AS durum,
                   s.PazaryeriSiparisleri_SiparisTarihi AS tarih, c.PazaryeriSiparisKalemleri_DisId AS kalem
            FROM dbo.PazaryeriSiparisleri s
            LEFT JOIN dbo.PazaryeriSiparisKalemleri c
                   ON c.PazaryeriSiparisKalemleri_PazaryeriSiparisleri_id = s.PazaryeriSiparisleri_id
                  AND c.PazaryeriSiparisKalemleri_Durum = 1
            WHERE s.PazaryeriSiparisleri_EntegrasyonKanallari_id = ?
              AND s.PazaryeriSiparisleri_Durum = 1
              AND ISNULL(s.PazaryeriSiparisleri_DurumKod, '') NOT IN ('iptal', 'iade')
              AND ISNULL(s.PazaryeriSiparisleri_OdemeDurumu, '') <> 'odendi'
              AND ISNULL(s.PazaryeriSiparisleri_SiparisNo, '') <> ''
              AND s.PazaryeriSiparisleri_SiparisTarihi >= DATEADD(DAY, -?, GETDATE())
        ", [$this->kanalId, $gun]) ?: [];
        if (!$satirlar) {
            return ['basarili' => true, 'hata' => '', 'adet' => 0, 'kayit' => 0];
        }

        // Sipariş no → {durum, kalemler[]}; en eski sipariş tarihi dönem aralığının başı
        $siparisler = [];
        $enEski = null;
        foreach ($satirlar as $r) {
            $no = (string)$r['no'];
            $siparisler[$no] ??= ['durum' => (string)$r['durum'], 'kalemler' => []];
            if ((string)$r['kalem'] !== '') {
                $siparisler[$no]['kalemler'][(string)$r['kalem']] = true;
            }
            $t = $r['tarih'] instanceof DateTimeInterface ? $r['tarih']->getTimestamp() : strtotime((string)$r['tarih']);
            if ($t && ($enEski === null || $t < $enEski)) {
                $enEski = $t;
            }
        }

        // Hakediş dönemleri: en eski siparişten bugüne (+15 gün: ileri tarihli dönemler), 30 günlük dilimler
        $tarihler = [];
        foreach ($this->tarihDilimle($enEski - 86400, time() + 15 * 86400, 30) as $dilim) {
            $d = $this->hakedisDonemleri($dilim['bas'], $dilim['bit']);
            if (!$d['basarili']) {
                return ['basarili' => false, 'hata' => $d['hata'], 'adet' => 0];
            }
            foreach ($d['tarihler'] as $t) {
                $tarihler[$t] = true;
            }
        }

        // Dönem dökümleri → kalem bazında net ve havale tarihi (yalnız aday siparişler)
        $kalemOdeme = [];   // siparişNo → [kalemId => ['net' => , 'havale' => ]]
        foreach (array_keys($tarihler) as $tarih) {
            $sayfa = 0;
            do {
                $sonuc = $this->soapCagir('hakedis', 'GetSettlementDetail',
                    '<date>' . htmlspecialchars($tarih, ENT_XML1) . '</date>'
                    . '<pagingData><currentPage>' . $sayfa . '</currentPage><pageSize>100</pageSize></pagingData>');
                if (!$sonuc['basarili']) {
                    return ['basarili' => false, 'hata' => $sonuc['hata'], 'adet' => 0];
                }
                foreach ($sonuc['xml']->xpath('//orderItemSettlement') ?: [] as $k) {
                    $no = trim((string)($k->orderNumber ?? ''));
                    if (!isset($siparisler[$no])) {
                        continue;
                    }
                    $kalemId = trim((string)($k->orderItemId ?? '')) ?: ('?' . count($kalemOdeme[$no] ?? []));
                    $kalemOdeme[$no][$kalemId] = [
                        'net'    => (float)($k->settlementAmount ?? 0),
                        'havale' => trim((string)($k->remittanceDate ?? '')) ?: trim((string)($k->settlementDate ?? '')),
                    ];
                }
                $sayfaSayisi = 0;
                foreach ($sonuc['xml']->xpath('//orderItemSettlementDataList/metadata') ?: [] as $m) {
                    $sayfaSayisi = (int)($m->pageCount ?? 0);
                }
                $sayfa++;
            } while ($sayfa < $sayfaSayisi && $sayfa < 100);
        }

        $adet  = 0;
        $bugun = date('Y-m-d');
        $simdi = date('Y-m-d H:i:s');
        foreach ($siparisler as $no => $s) {
            $odemeler = $kalemOdeme[$no] ?? [];
            // Dökümde yok: yalnız teslim edilmiş sipariş "bekliyor" yazılır, diğerleri boş kalır
            if (!$odemeler && $s['durum'] !== 'teslim') {
                continue;
            }
            $net    = 0.0;
            $havale = null;
            $hepsiGecti = true;
            foreach ($odemeler as $o) {
                $net += $o['net'];
                if ($o['havale'] === '' || $o['havale'] > $bugun) {
                    $hepsiGecti = false;
                }
                if ($o['havale'] !== '' && (!$havale || $o['havale'] > $havale)) {
                    $havale = $o['havale'];
                }
            }
            // Tüm kalemler dökümde mi (kalem listesi yoksa dökümdeki kalemler esas alınır)
            $eksikKalem = $s['kalemler'] && array_diff_key($s['kalemler'], $odemeler);
            $odendi = $odemeler && $hepsiGecti && !$eksikKalem;

            if ($this->db->update('PazaryeriSiparisleri', [
                'PazaryeriSiparisleri_OdemeDurumu'          => $odendi ? 'odendi' : 'bekliyor',
                'PazaryeriSiparisleri_OdemeTarihi'          => $havale ? $havale . ' 00:00:00' : null,
                'PazaryeriSiparisleri_OdenenTutar'          => $odemeler ? round($net, 2) : null,
                'PazaryeriSiparisleri_OdemeReferans'        => null,   // serviste ödeme referansı yok
                'PazaryeriSiparisleri_OdemeGuncellemeTarihi' => $simdi,
            ], [
                'PazaryeriSiparisleri_EntegrasyonKanallari_id' => $this->kanalId,
                'PazaryeriSiparisleri_SiparisNo'               => (string)$no,
            ])) {
                $adet++;
            }
        }

        return ['basarili' => true, 'hata' => '', 'adet' => $adet, 'kayit' => count($siparisler),
                'donem' => count($tarihler)];
    }

    /** n11 siparişi → nötr sipariş */
    private function siparisNotrle(array $s)
    {
        // SOAP tek kalemde diziyi sarmalamayabilir; normalize edilir
        $ham = $s['orderItemList']['orderItem'] ?? [];
        if (isset($ham['id'])) {
            $ham = [$ham];
        }

        $kalemler = [];
        foreach ((array)$ham as $it) {
            $kalemler[] = [
                'disId'         => (string)($it['id'] ?? ''),
                'barkod'        => $it['gtin'] ?? null,
                'stokKodu'      => $it['productSellerCode'] ?? null,
                'disUrunId'     => (string)($it['stockKeepingUnitId'] ?? ''),
                'urunAdi'       => $it['productName'] ?? null,
                'miktar'        => (int)($it['quantity'] ?? 1),
                'birimFiyat'    => isset($it['price'])      ? (float)$it['price']      : null,
                // Fatura "Mağaza fatura tutarı" (sellerInvoiceAmount) ile kesilir; n11'in
                // karşıladığı indirim (totalMallDiscountPrice) satıcı fiyatını etkilemez.
                // dueAmount alıcının ödediği tutardır, yalnız yedek olarak kullanılır.
                'toplamTutar'   => isset($it['sellerInvoiceAmount']) ? (float)$it['sellerInvoiceAmount']
                                 : (isset($it['dueAmount']) ? (float)$it['dueAmount'] : null),
                'indirimTutar'  => isset($it['sellerDiscount']) ? (float)$it['sellerDiscount'] : null,
                // Sipariş kaleminde KDV yok; satıcının n11 ürün kaydındaki vatRate (stok kodu ile)
                'kdvOran'       => $this->urunKdvOrani($it['productSellerCode'] ?? null),
                'komisyonTutar' => isset($it['commission']) ? (float)$it['commission'] : null,
                'hamDurum'      => is_scalar($it['status'] ?? null) ? (string)$it['status'] : null,
                'ham'           => $it
            ];
        }

        $alici   = $s['shippingAddress'] ?? [];
        $fatura  = $s['billingAddress']  ?? [];
        $musteri = $s['buyer']           ?? [];

        return [
            'disId'          => (string)($s['id'] ?? ($s['orderNumber'] ?? '')),
            'siparisNo'      => (string)($s['orderNumber'] ?? ''),
            'paketNo'        => null,   // n11'de paket kavramı yok
            'durumKod'       => $this->kalemlerdenDurum($kalemler) ?? $this->siparisDurumKodu($s['status'] ?? ''),
            'hamDurum'       => is_scalar($s['status'] ?? null) ? (string)$s['status'] : null,
            'toplamTutar'    => isset($s['totalAmount']) ? (float)$s['totalAmount'] : null,
            'paraBirimi'     => 'TRY',
            'musteriAdi'     => $musteri['fullName'] ?? null,
            'aliciAdi'       => $alici['fullName']   ?? null,
            'eposta'         => $musteri['email']    ?? null,
            'telefon'        => $alici['gsm']        ?? null,
            'tckn'           => $musteri['tcId'] ?? ($s['citizenshipId'] ?? null),
            'vergiNo'        => $fatura['taxId']     ?? ($musteri['taxId'] ?? null),
            'vergiDairesi'   => $fatura['taxHouse']  ?? ($musteri['taxOffice'] ?? null),
            'il'             => $alici['city']         ?? null,
            'ilce'           => $alici['district']     ?? null,
            'semt'           => $alici['neighborhood'] ?? null,
            'teslimatAdresi' => $alici,
            'faturaAdresi'   => $fatura,
            'kargoFirmasi'   => $this->kargoFirmasiBul($ham),
            'kargoTakipNo'   => $this->kargoTakipBul($ham),
            'siparisTarihi'  => $this->n11Tarih($s['createDate'] ?? null),
            'kalemler'       => $kalemler,
            'ham'            => $s
        ];
    }

    /** @var array<string,float>|null stockCode → vatRate (nesne ömrü boyunca bir kez yüklenir) */
    private $kdvHaritasi = null;

    /**
     * Satıcının n11 ürün kaydındaki KDV oranı (GET /ms/product-query, stockCode ile).
     * Bulunamazsa null döner; varsayılan oran UYGULANMAZ (fatura kesimi o kalemde durur).
     * Servis yanıt vermezse harita boş kalır, kalem kaydı önceki oranı korur (siparisKalemleriKaydet).
     */
    private function urunKdvOrani($stokKodu)
    {
        $stokKodu = trim((string)$stokKodu);
        if ($stokKodu === '') {
            return null;
        }

        if ($this->kdvHaritasi === null) {
            $this->kdvHaritasi = [];
            for ($sayfa = 0; $sayfa < self::URUN_SAYFA_SINIRI; $sayfa++) {
                $r = $this->istek('GET', '/ms/product-query', null,
                                  ['page' => $sayfa, 'size' => 100], 'Ürün KDV Oranları');
                if (!$r['basarili']) {
                    break;
                }
                $liste = $r['veri']['content'] ?? [];
                foreach ($liste as $u) {
                    $sk = trim((string)($u['stockCode'] ?? ''));
                    if ($sk !== '' && isset($u['vatRate']) && is_numeric($u['vatRate'])) {
                        $this->kdvHaritasi[$sk] = (float)$u['vatRate'];
                    }
                }
                if (!$liste || !empty($r['veri']['last'])) {
                    break;
                }
            }
        }

        return $this->kdvHaritasi[$stokKodu] ?? null;
    }

    /** Kargo bilgisi kalem düzeyinde taşınır; ilk dolu olan alınır */
    private function kargoFirmasiBul($kalemler)
    {
        foreach ((array)$kalemler as $it) {
            $ad = $it['shipmentInfo']['shipmentCompany']['name'] ?? null;
            if ($ad) {
                return (string)$ad;
            }
        }
        return null;
    }

    private function kargoTakipBul($kalemler)
    {
        foreach ((array)$kalemler as $it) {
            $no = $it['shipmentInfo']['trackingNumber'] ?? null;
            if ($no && is_scalar($no)) {
                return (string)$no;
            }
        }
        return null;
    }

    /** n11 tarihleri "dd/MM/yyyy HH:mm" biçimindedir */
    private function n11Tarih($metin)
    {
        $metin = trim((string)$metin);
        if ($metin === '') {
            return null;
        }
        $d = DateTime::createFromFormat('d/m/Y H:i', $metin)
          ?: DateTime::createFromFormat('d/m/Y', $metin);

        return $d ? $d->format('Y-m-d H:i:s') : $this->isoTarih($metin);
    }

    private function siparisDurumKodu($durum)
    {
        if (!is_scalar($durum)) {
            return 'diger';
        }
        switch (strtolower(trim((string)$durum))) {
            case 'new': case 'created': case '1':      return 'yeni';
            case 'approved': case 'picking': case '2': return 'hazirlaniyor';
            case 'shipped': case '3':                  return 'kargoda';
            case 'delivered': case 'completed': case '5': return 'teslim';
            case 'rejected': case 'cancelled':         return 'iptal';
            case 'returned': case 'claim':             return 'iade';
            default:                                   return 'diger';
        }
    }

    /**
     * Sipariş düzeyindeki durum ayrım yapmaz ('2' = İşlemde; kargoda ve teslim
     * edilmiş siparişler de böyle gelir). Gerçek aşama kalemlerdedir.
     * Kalem durumları: 1 İşlem bekliyor, 2 Ödendi, 3 Geçersiz, 4 İptal, 5 Kabul edildi,
     * 6 Kargoda, 7 Teslim edildi, 8 Reddedildi, 9 İade edildi, 10 Tamamlandı
     * (6/7/10 canlı veriyle doğrulandı, 22.10.2026).
     * İptal olmayan kalemlerin en GERİDEKİ aşaması alınır; hepsi iptalse iptal.
     * Kalem durumu çözülemezse null döner, sipariş düzeyi eşlemesi kullanılır.
     */
    private function kalemlerdenDurum(array $kalemler)
    {
        $harita = [
            '1' => 'yeni', '2' => 'yeni', '5' => 'hazirlaniyor', '6' => 'kargoda',
            '7' => 'teslim', '10' => 'teslim', '9' => 'iade',
            '3' => 'iptal', '4' => 'iptal', '8' => 'iptal'
        ];
        $sira = ['yeni' => 1, 'hazirlaniyor' => 2, 'kargoda' => 3, 'teslim' => 4, 'iade' => 5];

        $kodlar = [];
        foreach ($kalemler as $k) {
            $kod = $harita[(string)($k['hamDurum'] ?? '')] ?? null;
            if ($kod === null) {
                return null;
            }
            $kodlar[] = $kod;
        }
        if (!$kodlar) {
            return null;
        }

        $aktif = array_values(array_filter($kodlar, fn($d) => $d !== 'iptal'));
        if (!$aktif) {
            return 'iptal';
        }
        usort($aktif, fn($a, $b) => $sira[$a] <=> $sira[$b]);
        return $aktif[0];
    }

    /**
     * Paket durumu güncelle — n11'de sipariş kalemi kabul edilir.
     * @param string $durum 'Picking' → OrderItemAccept
     */
    public function paketDurumGuncelle($paketId, $durum, array $kalemler = [], array $ek = [])
    {
        if (!$paketId) {
            return ['basarili' => false, 'hata' => 'Sipariş kalemi kimliği boş.'];
        }
        if (strtolower($durum) !== 'picking') {
            return ['basarili' => false,
                    'hata' => 'n11 yalnızca sipariş kalemi kabul işlemini destekler.'];
        }

        $govde = '<orderItemList><orderItem><id>' . (int)$paketId . '</id></orderItem></orderItemList>'
               . '<numberOfPackages>1</numberOfPackages>';

        $sonuc = $this->soapCagir('siparis', 'OrderItemAccept', $govde);

        return [
            'basarili' => $sonuc['basarili'],
            'hata'     => $sonuc['hata'],
            'mesaj'    => $sonuc['basarili'] ? 'Sipariş kalemi kabul edildi.' : ''
        ];
    }

    // =================================================================
    // Fatura linki (SOAP SellerInvoiceService)
    // =================================================================

    /** n11 linkte dosya uzantısı ister (pdf/png/jpeg); girişsiz sayfa .pdf adresiyle verilir */
    public function faturaLinkPdfZorunlu()
    {
        return true;
    }

    /**
     * Fatura linkini siparişe kaydet (SaveLinkSellerInvoice).
     * Sipariş başına tek aktif link vardır; yeniden gönderim öncekinin yerine geçer.
     * Kimlik sipariş NUMARASIDIR (orderNumber), n11 iç sipariş id'si değil.
     * invoiceNumber / invoiceDateTime yurt içinde opsiyonel; numara 3 alfanümerik + 13 rakam
     * kalıbına uymuyorsa gönderilmez (n11 değer doğrulaması siparişi reddettirmesin).
     *
     * @param string $paketId siparişin dış kimliği (yedek; siparisNo verilmezse kullanılır)
     * @param array  $fatura  link, numara, tarih (ms), siparisNo
     */
    public function faturaLinkGonder($paketId, array $fatura)
    {
        $siparisNo = trim((string)($fatura['siparisNo'] ?? '')) ?: trim((string)$paketId);
        $link      = trim((string)($fatura['link'] ?? ''));

        if ($siparisNo === '') {
            return ['basarili' => false, 'hata' => 'Sipariş numarası boş.'];
        }
        if (!preg_match('~^https://.+\.(pdf|png|jpe?g)$~i', $link)) {
            return ['basarili' => false,
                    'hata' => 'n11 fatura linki https olmalı ve pdf/png/jpeg uzantısıyla bitmeli: ' . $link];
        }

        $govde = '<url>' . htmlspecialchars($link, ENT_XML1) . '</url>'
               . '<orderNumber>' . htmlspecialchars($siparisNo, ENT_XML1) . '</orderNumber>';

        $numara = strtoupper(trim((string)($fatura['numara'] ?? '')));
        if (preg_match('/^[A-Z0-9]{3}20[2-9][0-9][0-9]{9}$/', $numara)) {
            $govde .= '<invoiceNumber>' . $numara . '</invoiceNumber>';
            if (!empty($fatura['tarih'])) {
                $govde .= '<invoiceDateTime>' . (int)$fatura['tarih'] . '</invoiceDateTime>';
            }
        }

        $sonuc = $this->soapCagir('fatura', 'SaveLinkSellerInvoice', $govde);

        return ['basarili' => $sonuc['basarili'], 'hata' => $sonuc['hata']];
    }

    // =================================================================
    // Desteklenmeyenler
    //
    // İade servisi: OrderService'te iade listeleme operasyonu yok.
    // Kargo etiketi: karşılığı yok.
    // Bu yetenekler tanim_Pazaryerleri JSON'unda kapalıdır.
    // =================================================================
}
