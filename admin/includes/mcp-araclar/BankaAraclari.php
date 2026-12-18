<?php
/**
 * Banka araçları (salt okuma)
 *   banka_bakiyeler      → banka-hesap-bakiyeleri.php
 *   banka_hareket_ara    → banka-hesap-hareketleri.php
 *   banka_senkron_durum  → banka-api-log.php
 *
 * Yalnız aktif hesaplar (bankaHesap_durum = 1). Sayfada firma_gor açıksa kullanıcının firmasıyla kısıtlanır.
 * banka_ApiKimlik kimlik bilgisi alanları (kullanıcı, şifre, endpoint, ek ayar) hiçbir araçta seçilmez.
 */

class McpBankaBakiyeler extends McpArac
{
    public function ad(): string
    {
        return 'banka_bakiyeler';
    }

    public function sema(): array
    {
        return ['ozellik' => [
            'banka_id' => ['type' => 'integer', 'description' => 'Yalniz bu banka'],
            'firma_id' => ['type' => 'integer', 'description' => 'Yalniz bu firmanin hesaplari'],
            'ifade'    => ['type' => 'string', 'description' => 'IBAN, hesap no, aciklama veya banka adinda arama'],
        ]];
    }

    public function calistir(array $arg, McpCagri $c): array
    {
        [$kisitSql, $p] = PortalMcpYardimci::firmaKosulu($c, 'h.bankaHesap_firma_id');
        $w = "h.bankaHesap_durum = 1" . $kisitSql;
        if (!empty($arg['banka_id'])) {
            $w .= " AND h.bankaHesap_banka_id = ?";
            $p[] = (int)$arg['banka_id'];
        }
        if (!empty($arg['firma_id'])) {
            $w .= " AND h.bankaHesap_firma_id = ?";
            $p[] = (int)$arg['firma_id'];
        }
        if (($ifade = trim((string)($arg['ifade'] ?? ''))) !== '') {
            $w .= " AND (h.bankaHesap_iban LIKE ? OR h.bankaHesap_no LIKE ? OR h.bankaHesap_aciklama LIKE ? OR b.banka_adi LIKE ?)";
            array_push($p, "%{$ifade}%", "%{$ifade}%", "%{$ifade}%", "%{$ifade}%");
        }

        // Bakiye: bankanın bildirdiği (bankaHesap_bakiye), yoksa son hareketin kalan bakiyesi (panelle aynı kural)
        $satirlar = $c->db()->fetchAll(
            "SELECT h.bankaHesap_id AS hesap_id, b.banka_id, b.banka_adi AS banka, f.firma_id, f.firma_adi AS firma,
                    h.bankaHesap_iban AS iban, h.bankaHesap_no AS hesap_no, h.bankaHesap_sube_adi AS sube,
                    h.bankaHesap_aciklama AS aciklama, ISNULL(sh.para_birimi, 'TRY') AS para_birimi,
                    COALESCE(h.bankaHesap_bakiye, sh.bakiye) AS bakiye,
                    CASE WHEN h.bankaHesap_bakiye IS NOT NULL THEN 'BANKA' WHEN sh.bakiye IS NOT NULL THEN 'SON_HAREKET' END AS bakiye_kaynak,
                    h.bankaHesap_bloke AS bloke, h.bankaHesap_kmhLimit AS kmh_limit,
                    CASE WHEN COALESCE(h.bankaHesap_bakiye, sh.bakiye) IS NULL THEN NULL
                         WHEN h.bankaHesap_kmhLimit IS NOT NULL
                              THEN COALESCE(h.bankaHesap_bakiye, sh.bakiye) - ISNULL(h.bankaHesap_bloke, 0) + h.bankaHesap_kmhLimit
                         ELSE COALESCE(h.bankaHesap_kullanilabilirBakiye, COALESCE(h.bankaHesap_bakiye, sh.bakiye) - ISNULL(h.bankaHesap_bloke, 0))
                    END AS kullanilabilir,
                    CONVERT(VARCHAR(19), h.bankaHesap_sonSenkronTarihi, 120) AS son_senkron,
                    CONVERT(VARCHAR(19), sh.tarih, 120) AS son_hareket,
                    CAST(h.bankaHesap_otomatik AS INT) AS otomatik_senkron
             FROM banka_Hesap h
             INNER JOIN bankalar b ON b.banka_id = h.bankaHesap_banka_id
             LEFT JOIN Firmalar f ON f.firma_id = h.bankaHesap_firma_id
             OUTER APPLY (
                 SELECT TOP 1 hh.banka_HesapHareketleriRemainingBalance AS bakiye, hh.banka_HesapHareketleriDateTime AS tarih,
                        hh.banka_HesapHareketleriCurrencyType AS para_birimi
                 FROM banka_HesapHareketleri hh
                 WHERE hh.banka_HesapId = h.bankaHesap_id
                 ORDER BY hh.banka_HesapHareketleriDateTime DESC, hh.banka_HesapHareketleriID DESC
             ) sh
             WHERE {$w}
             ORDER BY b.banka_adi, h.bankaHesap_no",
            $p
        );

        $toplam = [];
        $hesaplar = [];
        foreach ($satirlar as $s) {
            $s = PortalMcpYardimci::sayilar($s, ['bakiye', 'bloke', 'kmh_limit', 'kullanilabilir']);
            $s['otomatik_senkron'] = (bool)$s['otomatik_senkron'];
            // Senkronu 7 günden eski ve bakiyesi son hareketten gelen hesap: bakiye güncel olmayabilir
            $s['bakiye_eski_olabilir'] = $s['bakiye_kaynak'] === 'SON_HAREKET'
                && (!$s['son_senkron'] || strtotime($s['son_senkron']) < strtotime('-7 days'));
            $pb = $s['para_birimi'];
            $toplam[$pb] ??= ['bakiye' => 0.0, 'kullanilabilir' => 0.0, 'hesap' => 0];
            $toplam[$pb]['bakiye'] += (float)$s['bakiye'];
            $toplam[$pb]['kullanilabilir'] += (float)$s['kullanilabilir'];
            $toplam[$pb]['hesap']++;
            $hesaplar[] = $s;
        }
        foreach ($toplam as &$t) {
            $t['bakiye'] = round($t['bakiye'], 2);
            $t['kullanilabilir'] = round($t['kullanilabilir'], 2);
        }
        unset($t);

        return [
            'hesap_sayisi'       => count($hesaplar),
            'para_birimi_toplam' => $toplam,
            'hesaplar'           => $hesaplar,
            'panel'              => PortalMcpYardimci::panelLinki($c, 'banka-hesap-bakiyeleri'),
        ];
    }
}

class McpBankaHareketAra extends McpArac
{
    public function ad(): string
    {
        return 'banka_hareket_ara';
    }

    public function sema(): array
    {
        return ['ozellik' => [
            'baslangic'   => ['type' => 'string', 'description' => 'YYYY-MM-DD veya GG.AA.YYYY. Verilmezse son 30 gun'],
            'bitis'       => ['type' => 'string', 'description' => 'YYYY-MM-DD veya GG.AA.YYYY (dahil)'],
            'ifade'       => ['type' => 'string', 'description' => 'Karsi taraf adi, aciklama, VKN veya dekont no icinde arama'],
            'borc_alacak' => ['type' => 'string', 'enum' => ['A', 'B'], 'description' => 'A: gelen (alacak), B: giden (borc)'],
            'banka_id'    => ['type' => 'integer'],
            'firma_id'    => ['type' => 'integer'],
            'hesap_id'    => ['type' => 'integer', 'description' => 'banka_bakiyeler > hesap_id'],
            'para_birimi' => ['type' => 'string', 'description' => 'TRY, USD, EUR'],
            'min_tutar'   => ['type' => 'number', 'description' => 'Mutlak tutar alt siniri'],
            'max_tutar'   => ['type' => 'number', 'description' => 'Mutlak tutar ust siniri'],
            'masraf'      => ['type' => 'boolean', 'description' => 'true: yalniz banka masraflari, false: masraflar haric'],
            'limit'       => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'description' => 'Varsayilan 50'],
        ]];
    }

    public function calistir(array $arg, McpCagri $c): array
    {
        $bas = self::tarihCoz($arg['baslangic'] ?? null) ?? date('Y-m-d', strtotime('-30 days'));
        $bit = self::tarihCoz($arg['bitis'] ?? null);

        [$kisitSql, $p] = PortalMcpYardimci::firmaKosulu($c, 'bh.bankaHesap_firma_id');
        $w = "bh.bankaHesap_durum = 1" . $kisitSql . " AND h.banka_HesapHareketleriDateTime >= ?";
        $p[] = substr($bas, 0, 10);
        if ($bit) {
            $w .= " AND h.banka_HesapHareketleriDateTime < DATEADD(DAY, 1, CAST(? AS DATE))";
            $p[] = substr($bit, 0, 10);
        }
        $esit = ['borc_alacak' => 'h.banka_HesapHareketleriBorcAlacak', 'banka_id' => 'bh.bankaHesap_banka_id',
                 'firma_id' => 'bh.bankaHesap_firma_id', 'hesap_id' => 'h.banka_HesapId',
                 'para_birimi' => 'h.banka_HesapHareketleriCurrencyType'];
        foreach ($esit as $anahtar => $kolon) {
            if (isset($arg[$anahtar]) && $arg[$anahtar] !== '') {
                $w .= " AND {$kolon} = ?";
                $p[] = is_int($arg[$anahtar]) ? $arg[$anahtar] : strtoupper(trim((string)$arg[$anahtar]));
            }
        }
        if (isset($arg['masraf'])) {
            $w .= " AND ISNULL(h.banka_HesapHareketleriCost, 0) = ?";
            $p[] = $arg['masraf'] ? 1 : 0;
        }
        if (isset($arg['min_tutar'])) {
            $w .= " AND ABS(h.banka_HesapHareketleriAmount) >= ?";
            $p[] = (float)$arg['min_tutar'];
        }
        if (isset($arg['max_tutar'])) {
            $w .= " AND ABS(h.banka_HesapHareketleriAmount) <= ?";
            $p[] = (float)$arg['max_tutar'];
        }
        if (($ifade = trim((string)($arg['ifade'] ?? ''))) !== '') {
            $w .= " AND (h.banka_HesapHareketleriName LIKE ? OR h.banka_HesapHareketleriDescription LIKE ? OR h.VknOrTc LIKE ? OR h.ReceiptNo LIKE ?)";
            array_push($p, "%{$ifade}%", "%{$ifade}%", "%{$ifade}%", "%{$ifade}%");
        }
        // Gizleme kuralları (banka-hesap-hareketleri.php > Gizleme Kuralları): özet ve listede yer almaz
        $w .= " AND NOT EXISTS (
                    SELECT 1 FROM banka_HareketGizleme g
                    WHERE g.Durum = 1
                      AND h.banka_HesapHareketleriName LIKE REPLACE(g.banka_HareketGizleme_Desen, '*', '%')
                      AND h.banka_HesapHareketleriDateTime >= g.banka_HareketGizleme_Baslangic
                      AND (g.banka_HareketGizleme_Bitis IS NULL
                           OR h.banka_HesapHareketleriDateTime < DATEADD(DAY, 1, g.banka_HareketGizleme_Bitis))
                )";

        $from = "FROM banka_HesapHareketleri h
                 INNER JOIN banka_Hesap bh ON bh.bankaHesap_id = h.banka_HesapId
                 WHERE {$w}";

        // Özet tüm eşleşen kayıtlar üzerinden, liste limitli
        $ozet = $c->db()->fetchAll(
            "SELECT h.banka_HesapHareketleriCurrencyType AS para_birimi, COUNT(*) AS adet,
                    SUM(CASE WHEN h.banka_HesapHareketleriBorcAlacak = 'A' THEN ABS(h.banka_HesapHareketleriAmount) ELSE 0 END) AS toplam_gelen,
                    SUM(CASE WHEN h.banka_HesapHareketleriBorcAlacak = 'B' THEN ABS(h.banka_HesapHareketleriAmount) ELSE 0 END) AS toplam_giden
             {$from}
             GROUP BY h.banka_HesapHareketleriCurrencyType",
            $p
        );
        $toplamAdet = 0;
        foreach ($ozet as &$o) {
            $o = PortalMcpYardimci::sayilar($o, ['toplam_gelen', 'toplam_giden']);
            $o['adet'] = (int)$o['adet'];
            $o['net'] = round($o['toplam_gelen'] - $o['toplam_giden'], 2);
            $toplamAdet += $o['adet'];
        }
        unset($o);

        $limit = self::limit($arg, 50, 500);
        $satirlar = $c->db()->fetchAll(
            "SELECT TOP ({$limit}) h.banka_HesapHareketleriID AS hareket_id,
                    CONVERT(VARCHAR(19), h.banka_HesapHareketleriDateTime, 120) AS tarih,
                    b.banka_adi AS banka, f.firma_adi AS firma, bh.bankaHesap_no AS hesap_no, bh.bankaHesap_id AS hesap_id,
                    h.banka_HesapHareketleriBorcAlacak AS borc_alacak,
                    ABS(h.banka_HesapHareketleriAmount) AS tutar, h.banka_HesapHareketleriCurrencyType AS para_birimi,
                    h.banka_HesapHareketleriRemainingBalance AS kalan_bakiye,
                    h.banka_HesapHareketleriName AS karsi_taraf, h.VknOrTc AS vkn_tc, h.banka_HesapHareketleriIBAN AS karsi_iban,
                    h.banka_HesapHareketleriDescription AS aciklama, h.ReceiptNo AS dekont_no,
                    CAST(ISNULL(h.banka_HesapHareketleriCost, 0) AS INT) AS masraf
             FROM banka_HesapHareketleri h
             INNER JOIN banka_Hesap bh ON bh.bankaHesap_id = h.banka_HesapId
             LEFT JOIN bankalar b ON b.banka_id = bh.bankaHesap_banka_id
             LEFT JOIN Firmalar f ON f.firma_id = bh.bankaHesap_firma_id
             WHERE {$w}
             ORDER BY h.banka_HesapHareketleriDateTime DESC, h.banka_HesapHareketleriID DESC",
            $p
        );
        $hareketler = array_map(static function ($s) {
            $s = PortalMcpYardimci::sayilar($s, ['tutar', 'kalan_bakiye']);
            $s['vkn_tc'] = PortalMcpYardimci::vknTc($s['vkn_tc']);
            $s['hareket_id'] = (int)$s['hareket_id'];
            $s['masraf'] = (bool)$s['masraf'];
            return $s;
        }, $satirlar);

        return [
            'aralik'      => ['baslangic' => substr($bas, 0, 10), 'bitis' => $bit ? substr($bit, 0, 10) : date('Y-m-d')],
            'toplam_adet' => $toplamAdet,
            'donen_adet'  => count($hareketler),
            'eksik'       => $toplamAdet > count($hareketler),
            'ozet'        => $ozet,
            'hareketler'  => $hareketler,
            'panel'       => PortalMcpYardimci::panelLinki($c, 'banka-hesap-hareketleri'),
        ];
    }
}

class McpBankaSenkronDurum extends McpArac
{
    public function ad(): string
    {
        return 'banka_senkron_durum';
    }

    public function sema(): array
    {
        return ['ozellik' => [
            'saat' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 168, 'description' => 'API logu icin geriye donuk saat (varsayilan 24)'],
        ]];
    }

    public function calistir(array $arg, McpCagri $c): array
    {
        $saat = max(1, min(168, (int)($arg['saat'] ?? 24)));
        [$kisitSql, $kp] = PortalMcpYardimci::firmaKosulu($c, 'h.bankaHesap_firma_id');

        $hesaplar = $c->db()->fetchAll(
            "SELECT h.bankaHesap_id AS hesap_id, b.banka_adi AS banka, f.firma_adi AS firma, h.bankaHesap_no AS hesap_no,
                    h.bankaHesap_aciklama AS aciklama, CAST(h.bankaHesap_otomatik AS INT) AS otomatik_senkron,
                    CONVERT(VARCHAR(19), h.bankaHesap_sonSenkronTarihi, 120) AS son_senkron,
                    DATEDIFF(MINUTE, h.bankaHesap_sonSenkronTarihi, GETDATE()) AS dakika_once,
                    h.bankaHesap_apiKimlik_id AS api_kimlik_id, CAST(ak.apiKimlik_durum AS INT) AS entegrasyon_aktif
             FROM banka_Hesap h
             INNER JOIN bankalar b ON b.banka_id = h.bankaHesap_banka_id
             LEFT JOIN Firmalar f ON f.firma_id = h.bankaHesap_firma_id
             LEFT JOIN banka_ApiKimlik ak ON ak.apiKimlik_id = h.bankaHesap_apiKimlik_id
             WHERE h.bankaHesap_durum = 1{$kisitSql}
             ORDER BY h.bankaHesap_sonSenkronTarihi, b.banka_adi",
            $kp
        );

        // API logu: yalnız son N saat (log_istek_tarihi DESC indeksi), kimlik bazında
        $kimlikler = array_values(array_unique(array_filter(array_map(static fn($h) => (int)$h['api_kimlik_id'], $hesaplar))));
        $loglar = [];
        if ($kimlikler) {
            $yer = implode(',', array_fill(0, count($kimlikler), '?'));
            $satirlar = $c->db()->fetchAll(
                "SELECT l.log_apiKimlik_id AS api_kimlik_id, COUNT(*) AS istek,
                        SUM(CASE WHEN l.log_basarili = 1 THEN 0 ELSE 1 END) AS hatali,
                        CONVERT(VARCHAR(19), MAX(CASE WHEN l.log_basarili = 1 THEN l.log_istek_tarihi END), 120) AS son_basarili,
                        CONVERT(VARCHAR(19), MAX(CASE WHEN l.log_basarili = 0 THEN l.log_istek_tarihi END), 120) AS son_hata_zamani,
                        AVG(l.log_sure_ms) AS ort_sure_ms
                 FROM banka_ApiLog l
                 WHERE l.log_istek_tarihi >= DATEADD(HOUR, -?, GETDATE()) AND l.log_apiKimlik_id IN ({$yer})
                 GROUP BY l.log_apiKimlik_id",
                array_merge([$saat], $kimlikler)
            );
            foreach ($satirlar as $s) {
                $loglar[(int)$s['api_kimlik_id']] = $s;
            }
            // Her kimliğin son hata mesajı
            $hatalar = $c->db()->fetchAll(
                "SELECT x.log_apiKimlik_id AS api_kimlik_id, x.log_islem_tipi AS islem, x.log_banka_hata_kodu AS hata_kodu,
                        LEFT(x.log_hata_mesaji, 300) AS hata
                 FROM (
                     SELECT l.log_apiKimlik_id, l.log_islem_tipi, l.log_banka_hata_kodu, l.log_hata_mesaji,
                            ROW_NUMBER() OVER (PARTITION BY l.log_apiKimlik_id ORDER BY l.log_istek_tarihi DESC) AS sira
                     FROM banka_ApiLog l
                     WHERE l.log_istek_tarihi >= DATEADD(HOUR, -?, GETDATE()) AND l.log_basarili = 0 AND l.log_apiKimlik_id IN ({$yer})
                 ) x WHERE x.sira = 1",
                array_merge([$saat], $kimlikler)
            );
            foreach ($hatalar as $h) {
                $loglar[(int)$h['api_kimlik_id']]['son_hata'] = $h;
            }
        }

        $gecikmeli = 0;
        foreach ($hesaplar as &$h) {
            $h['otomatik_senkron'] = (bool)$h['otomatik_senkron'];
            $h['entegrasyon_aktif'] = $h['entegrasyon_aktif'] === null ? null : (bool)$h['entegrasyon_aktif'];
            $h['dakika_once'] = $h['dakika_once'] === null ? null : (int)$h['dakika_once'];
            $l = $loglar[(int)$h['api_kimlik_id']] ?? null;
            $h['api_log'] = $l ? [
                'istek'           => (int)$l['istek'],
                'hatali'          => (int)$l['hatali'],
                'son_basarili'    => $l['son_basarili'],
                'son_hata_zamani' => $l['son_hata_zamani'],
                'ort_sure_ms'     => $l['ort_sure_ms'] !== null ? (int)$l['ort_sure_ms'] : null,
                'son_hata'        => $l['son_hata'] ?? null,
            ] : null;
            // Otomatik senkronlu hesapta 6 saatten eski senkron: gecikme
            $h['gecikmeli'] = $h['otomatik_senkron'] && ($h['dakika_once'] === null || $h['dakika_once'] > 360);
            $gecikmeli += $h['gecikmeli'] ? 1 : 0;
            unset($h['api_kimlik_id']);
        }
        unset($h);

        return [
            'log_araligi_saat' => $saat,
            'hesap_sayisi'     => count($hesaplar),
            'gecikmeli_hesap'  => $gecikmeli,
            'hesaplar'         => $hesaplar,
            'panel'            => PortalMcpYardimci::panelLinki($c, 'banka-api-log'),
        ];
    }
}
