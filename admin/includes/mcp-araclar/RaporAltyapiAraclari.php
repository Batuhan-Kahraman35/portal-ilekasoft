<?php
/**
 * Rapor ve altyapı araçları (salt okuma)
 *   gelir_gider_ozet → gelir-gider-raporu.php   firma_gor: kanal firması; komisyon KDV dahil (sayfayla aynı kural)
 *   abonelik_takip   → abonelik-takibi.php      alan adı, hosting, hat vb. yenilemeler
 *   cron_durum       → cron-yonetimi.php        görevlerin son çalışması ve hatalar (çıktı/parametre gövdesi dönmez)
 *   surum_notlari    → surum-notlari.php
 */

class McpGelirGiderOzet extends McpArac
{
    /** gelir-gider-raporu.php KOMISYON_KDV_APPLY ile aynı: kanal > pazaryeri > genel ayar */
    private const KOMISYON_KDV_APPLY = "
        OUTER APPLY (
            SELECT TOP 1 TRY_CAST(pa.PazaryeriAyarlari_Deger AS DECIMAL(5,2)) AS oran
            FROM dbo.PazaryeriAyarlari pa
            WHERE pa.PazaryeriAyarlari_Anahtar = 'KomisyonKdvOran' AND pa.PazaryeriAyarlari_Durum = 1
              AND (pa.PazaryeriAyarlari_EntegrasyonKanallari_id = k.EntegrasyonKanallari_id
                   OR (pa.PazaryeriAyarlari_EntegrasyonKanallari_id IS NULL AND pa.PazaryeriAyarlari_Pazaryerleri_id = s.PazaryeriSiparisleri_Pazaryerleri_id)
                   OR (pa.PazaryeriAyarlari_EntegrasyonKanallari_id IS NULL AND pa.PazaryeriAyarlari_Pazaryerleri_id IS NULL))
            ORDER BY CASE WHEN pa.PazaryeriAyarlari_EntegrasyonKanallari_id IS NOT NULL THEN 1
                          WHEN pa.PazaryeriAyarlari_Pazaryerleri_id IS NOT NULL THEN 2 ELSE 3 END
        ) kkdv";

    public function ad(): string
    {
        return 'gelir_gider_ozet';
    }

    public function sema(): array
    {
        return ['ozellik' => [
            'baslangic' => ['type' => 'string', 'description' => 'Siparis tarihi. Verilmezse bu ayin basi'],
            'bitis'     => ['type' => 'string', 'description' => 'Dahil. Verilmezse bugun'],
            'firma_id'  => ['type' => 'integer'],
            'kirilim'   => ['type' => 'string', 'enum' => ['ay', 'pazaryeri', 'firma', 'ay_pazaryeri'], 'description' => 'Varsayilan ay_pazaryeri'],
        ]];
    }

    public function calistir(array $arg, McpCagri $c): array
    {
        $bas = substr(self::tarihCoz($arg['baslangic'] ?? null) ?? date('Y-m-01'), 0, 10);
        $bit = substr(self::tarihCoz($arg['bitis'] ?? null) ?? date('Y-m-d'), 0, 10);
        [$kisit, $kp] = PortalMcpYardimci::firmaKosulu($c, 'k.EntegrasyonKanallari_Firmalar_id');

        $temel = "FROM dbo.PazaryeriSiparisleri s
                  INNER JOIN dbo.EntegrasyonKanallari k ON k.EntegrasyonKanallari_id = s.PazaryeriSiparisleri_EntegrasyonKanallari_id
                  INNER JOIN dbo.tanim_Pazaryerleri p ON p.Pazaryerleri_id = s.PazaryeriSiparisleri_Pazaryerleri_id
                  LEFT JOIN dbo.Firmalar f ON f.firma_id = k.EntegrasyonKanallari_Firmalar_id
                  OUTER APPLY (SELECT SUM(c.PazaryeriSiparisKalemleri_KomisyonTutar) AS komisyon,
                                      SUM(CASE WHEN c.PazaryeriSiparisKalemleri_KomisyonTutar IS NULL THEN 1 ELSE 0 END) AS bos
                               FROM dbo.PazaryeriSiparisKalemleri c
                               WHERE c.PazaryeriSiparisKalemleri_PazaryeriSiparisleri_id = s.PazaryeriSiparisleri_id
                                 AND c.PazaryeriSiparisKalemleri_Durum = 1) ko
                  " . self::KOMISYON_KDV_APPLY;
        $w = "s.PazaryeriSiparisleri_Durum = 1 AND ISNULL(s.PazaryeriSiparisleri_DurumKod, '') NOT IN ('iptal', 'iade')" . $kisit;
        $p = $kp;
        if (!empty($arg['firma_id'])) {
            $w .= ' AND k.EntegrasyonKanallari_Firmalar_id = ?';
            $p[] = (int)$arg['firma_id'];
        }
        $tarihW = $w . ' AND s.PazaryeriSiparisleri_SiparisTarihi >= CAST(? AS DATE) AND s.PazaryeriSiparisleri_SiparisTarihi < DATEADD(DAY, 1, CAST(? AS DATE))';
        $tp = array_merge($p, [$bas, $bit]);

        $firmaAdi = "ISNULL(NULLIF(f.firma_adi, ''), f.firma_unvan)";
        $grup = match ($arg['kirilim'] ?? 'ay_pazaryeri') {
            'ay'        => ['CONVERT(CHAR(7), s.PazaryeriSiparisleri_SiparisTarihi, 120)' => 'ay'],
            'pazaryeri' => ['p.Pazaryerleri_Ad' => 'pazaryeri'],
            'firma'     => [$firmaAdi => 'firma'],
            default     => ['CONVERT(CHAR(7), s.PazaryeriSiparisleri_SiparisTarihi, 120)' => 'ay', 'p.Pazaryerleri_Ad' => 'pazaryeri'],
        };
        $sec = implode(', ', array_map(static fn($ifade, $ad) => "{$ifade} AS {$ad}", array_keys($grup), $grup));
        $grupla = implode(', ', array_keys($grup));

        $satirlar = $c->db()->fetchAll(
            "SELECT {$sec}, COUNT(*) AS siparis,
                    SUM(ISNULL(s.PazaryeriSiparisleri_ToplamTutar, 0)) AS satis,
                    SUM(ISNULL(ko.komisyon, 0) * (1 + ISNULL(kkdv.oran, 0) / 100.0)) AS komisyon_kdv_dahil,
                    SUM(CASE WHEN ko.bos > 0 THEN 1 ELSE 0 END) AS komisyonu_gelmemis_siparis
             {$temel} WHERE {$tarihW}
             GROUP BY {$grupla} ORDER BY {$grupla}",
            $tp
        );
        $toplam = ['siparis' => 0, 'satis' => 0.0, 'komisyon_kdv_dahil' => 0.0];
        foreach ($satirlar as &$s) {
            $s = PortalMcpYardimci::sayilar($s, ['satis', 'komisyon_kdv_dahil']);
            $s['siparis'] = (int)$s['siparis'];
            $s['komisyonu_gelmemis_siparis'] = (int)$s['komisyonu_gelmemis_siparis'];
            $s['net'] = round($s['satis'] - $s['komisyon_kdv_dahil'], 2);
            $toplam['siparis'] += $s['siparis'];
            $toplam['satis'] += $s['satis'];
            $toplam['komisyon_kdv_dahil'] += $s['komisyon_kdv_dahil'];
        }
        unset($s);
        $toplam['satis'] = round($toplam['satis'], 2);
        $toplam['komisyon_kdv_dahil'] = round($toplam['komisyon_kdv_dahil'], 2);
        $toplam['net'] = round($toplam['satis'] - $toplam['komisyon_kdv_dahil'], 2);
        $toplam['marj_yuzde'] = $toplam['satis'] > 0 ? round($toplam['net'] / $toplam['satis'] * 100, 2) : null;

        // Ödeme: ödenen tarih aralığında, ödenmeyen tüm zamanlar (sayfayla aynı), yalnız ödeme servisi olan pazaryerleri
        $odeme = array_map(static function ($o) {
            $o = PortalMcpYardimci::sayilar($o, ['odenen_tutar', 'odenmeyen_tutar']);
            foreach (['odenen_adet', 'odenmeyen_adet', 'geciken_adet'] as $a) {
                $o[$a] = (int)$o[$a];
            }
            return $o;
        }, $c->db()->fetchAll(
            "SELECT p.Pazaryerleri_Ad AS pazaryeri,
                    SUM(CASE WHEN s.PazaryeriSiparisleri_OdemeDurumu = 'odendi'
                              AND s.PazaryeriSiparisleri_SiparisTarihi >= CAST(? AS DATE)
                              AND s.PazaryeriSiparisleri_SiparisTarihi < DATEADD(DAY, 1, CAST(? AS DATE)) THEN 1 ELSE 0 END) AS odenen_adet,
                    SUM(CASE WHEN s.PazaryeriSiparisleri_OdemeDurumu = 'odendi'
                              AND s.PazaryeriSiparisleri_SiparisTarihi >= CAST(? AS DATE)
                              AND s.PazaryeriSiparisleri_SiparisTarihi < DATEADD(DAY, 1, CAST(? AS DATE))
                             THEN ISNULL(s.PazaryeriSiparisleri_ToplamTutar, 0) ELSE 0 END) AS odenen_tutar,
                    SUM(CASE WHEN ISNULL(s.PazaryeriSiparisleri_OdemeDurumu, '') <> 'odendi' THEN 1 ELSE 0 END) AS odenmeyen_adet,
                    SUM(CASE WHEN ISNULL(s.PazaryeriSiparisleri_OdemeDurumu, '') <> 'odendi' THEN ISNULL(s.PazaryeriSiparisleri_ToplamTutar, 0) ELSE 0 END) AS odenmeyen_tutar,
                    SUM(CASE WHEN s.PazaryeriSiparisleri_OdemeDurumu = 'bekliyor' AND s.PazaryeriSiparisleri_OdemeTarihi < CAST(GETDATE() AS DATE) THEN 1 ELSE 0 END) AS geciken_adet
             FROM dbo.PazaryeriSiparisleri s
             INNER JOIN dbo.EntegrasyonKanallari k ON k.EntegrasyonKanallari_id = s.PazaryeriSiparisleri_EntegrasyonKanallari_id
             INNER JOIN dbo.tanim_Pazaryerleri p ON p.Pazaryerleri_id = s.PazaryeriSiparisleri_Pazaryerleri_id
             WHERE {$w} AND ISNULL(JSON_VALUE(p.Pazaryerleri_Yetenekler, '$.odeme'), 'false') = 'true'
             GROUP BY p.Pazaryerleri_Ad ORDER BY p.Pazaryerleri_Ad",
            array_merge([$bas, $bit, $bas, $bit], $p)
        ));

        return [
            'aralik'  => ['baslangic' => $bas, 'bitis' => $bit],
            'ozet'    => $toplam,
            'kirilim' => $satirlar,
            'odeme'   => $odeme,
            'not'     => 'Iptal ve iade siparisler haric. Komisyon KDV dahildir (PazaryeriAyarlari.KomisyonKdvOran). Odenmeyen tutarlar tum zamanlari kapsar.',
        ];
    }
}

class McpAbonelikTakip extends McpArac
{
    public function ad(): string
    {
        return 'abonelik_takip';
    }

    public function sema(): array
    {
        return ['ozellik' => [
            'ifade'    => ['type' => 'string', 'description' => 'Alan adi / abonelik bilgisi, aciklama, cari veya urun adinda arama'],
            'gun'      => ['type' => 'integer', 'minimum' => 0, 'maximum' => 730, 'description' => 'Son odeme tarihi bugunden itibaren bu kadar gun icinde olanlar (gecikenler dahil)'],
            'geciken'  => ['type' => 'boolean', 'description' => 'true: yalniz son odeme tarihi gecmis olanlar'],
            'alan_adi' => ['type' => 'boolean', 'description' => 'true: yalniz alan adi urunleri'],
            'durum'    => ['type' => 'string', 'enum' => ['aktif', 'pasif', 'hepsi'], 'description' => 'Varsayilan aktif'],
            'limit'    => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'description' => 'Varsayilan 100'],
        ]];
    }

    public function calistir(array $arg, McpCagri $c): array
    {
        $w = '1=1';
        $p = [];
        $durum = $arg['durum'] ?? 'aktif';
        if ($durum !== 'hepsi') {
            $w .= ' AND a.abonelik_durum = ?';
            $p[] = $durum === 'pasif' ? 0 : 1;
        }
        if (!empty($arg['geciken'])) {
            $w .= ' AND a.abonelik_son_odeme_tarihi < CAST(GETDATE() AS DATE)';
        } elseif (isset($arg['gun'])) {
            $w .= ' AND a.abonelik_son_odeme_tarihi < DATEADD(DAY, ?, CAST(GETDATE() AS DATE))';
            $p[] = (int)$arg['gun'] + 1;
        }
        if (!empty($arg['alan_adi'])) {
            $w .= " AND (u.urun_hizmet_adi LIKE '%ALAN ADI%' OR u.urun_hizmet_adi LIKE N'%Alan Adı%' OR u.urun_hizmet_adi LIKE '%Domain%')";
        }
        if (($ifade = trim((string)($arg['ifade'] ?? ''))) !== '') {
            $w .= ' AND (a.abonelik_bilgi LIKE ? OR a.abonelik_aciklama LIKE ? OR c.cari_adi LIKE ? OR u.urun_hizmet_adi LIKE ?)';
            array_push($p, "%{$ifade}%", "%{$ifade}%", "%{$ifade}%", "%{$ifade}%");
        }
        $from = "FROM Abonelikler a
                 LEFT JOIN Cari c ON c.cari_id = a.abonelik_cari_id
                 LEFT JOIN Urun_Hizmet u ON u.urun_hizmet_id = a.abonelik_urun_hizmet_id
                 WHERE {$w}";
        $ozet = $c->db()->fetchOne(
            "SELECT COUNT(*) AS toplam,
                    SUM(CASE WHEN a.abonelik_son_odeme_tarihi < CAST(GETDATE() AS DATE) THEN 1 ELSE 0 END) AS geciken,
                    SUM(CASE WHEN a.abonelik_son_odeme_tarihi >= CAST(GETDATE() AS DATE)
                              AND a.abonelik_son_odeme_tarihi < DATEADD(DAY, 8, CAST(GETDATE() AS DATE)) THEN 1 ELSE 0 END) AS yedi_gun_icinde,
                    SUM(CASE WHEN a.abonelik_odeme_sekli = 0 THEN ISNULL(a.abonelik_tl_tutar, 0) ELSE 0 END) AS tl_toplam,
                    SUM(CASE WHEN a.abonelik_odeme_sekli = 1 THEN ISNULL(a.abonelik_dolar_tutar, 0) ELSE 0 END) AS usd_toplam
             {$from}",
            $p
        );
        $limit = self::limit($arg, 100, 500);
        $liste = array_map(static function ($s) {
            $s = PortalMcpYardimci::sayilar($s, ['tl_tutar', 'usd_tutar']);
            $s['kalan_gun'] = $s['kalan_gun'] === null ? null : (int)$s['kalan_gun'];
            $s['aktif'] = (bool)$s['aktif'];
            return $s;
        }, $c->db()->fetchAll(
            "SELECT TOP ({$limit}) a.abonelik_id, u.urun_hizmet_adi AS urun, a.abonelik_bilgi AS bilgi, a.abonelik_aciklama AS aciklama,
                    c.cari_adi AS cari, CASE WHEN a.abonelik_odeme_sekli = 1 THEN 'USD' ELSE 'TL' END AS odeme_sekli,
                    a.abonelik_tl_tutar AS tl_tutar, a.abonelik_dolar_tutar AS usd_tutar, a.abonelik_periyot AS periyot_gun,
                    CONVERT(VARCHAR(10), a.abonelik_son_odeme_tarihi, 23) AS son_odeme,
                    DATEDIFF(DAY, CAST(GETDATE() AS DATE), a.abonelik_son_odeme_tarihi) AS kalan_gun,
                    CAST(a.abonelik_durum AS INT) AS aktif
             {$from}
             ORDER BY a.abonelik_son_odeme_tarihi, a.abonelik_sira_no",
            $p
        ));

        return [
            'ozet' => [
                'toplam'          => (int)($ozet['toplam'] ?? 0),
                'geciken'         => (int)($ozet['geciken'] ?? 0),
                'yedi_gun_icinde' => (int)($ozet['yedi_gun_icinde'] ?? 0),
                'tl_toplam'       => round((float)($ozet['tl_toplam'] ?? 0), 2),
                'usd_toplam'      => round((float)($ozet['usd_toplam'] ?? 0), 2),
            ],
            'abonelikler' => $liste,
        ];
    }
}

class McpCronDurum extends McpArac
{
    private const DURUM = [0 => 'calisiyor', 1 => 'basarili', 2 => 'hatali'];

    public function ad(): string
    {
        return 'cron_durum';
    }

    public function sema(): array
    {
        return ['ozellik' => [
            'gorev'       => ['type' => 'string', 'description' => 'Gorev kodu veya adi (ornegin ornekholding_senkron). Verilmezse tum gorevler'],
            'hata_saat'   => ['type' => 'integer', 'minimum' => 1, 'maximum' => 720, 'description' => 'Hatali calismalar icin geriye donuk saat (varsayilan 24)'],
            'hata_limit'  => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100, 'description' => 'Donecek hatali calisma sayisi (varsayilan 20)'],
        ]];
    }

    public function calistir(array $arg, McpCagri $c): array
    {
        $db = $c->db();
        $gw = 'g.Durum = 1';
        $gp = [];
        if (($gorev = trim((string)($arg['gorev'] ?? ''))) !== '') {
            $gw .= ' AND (g.CronGorevler_GorevKodu = ? OR g.CronGorevler_Ad LIKE ?)';
            array_push($gp, $gorev, "%{$gorev}%");
        }

        $zamanlamalar = $db->fetchAll(
            "SELECT g.CronGorevler_Id AS gorev_id, g.CronGorevler_Ad AS gorev, g.CronGorevler_GorevKodu AS kod,
                    z.CronZamanlamalar_Ad AS zamanlama, z.CronZamanlamalar_CronIfadesi AS cron, CAST(z.Durum AS INT) AS aktif,
                    CONVERT(VARCHAR(19), sl.CronCalismaLog_BaslangicTarihi, 120) AS son_calisma,
                    sl.CronCalismaLog_CalismaDurum AS son_durum, sl.CronCalismaLog_SureSaniye AS son_sure_sn,
                    LEFT(sl.CronCalismaLog_Sonuc, 300) AS son_sonuc
             FROM CronGorevler g
             LEFT JOIN CronZamanlamalar z ON z.CronZamanlamalar_GorevId = g.CronGorevler_Id
             OUTER APPLY (SELECT TOP 1 l.CronCalismaLog_BaslangicTarihi, l.CronCalismaLog_CalismaDurum, l.CronCalismaLog_SureSaniye, l.CronCalismaLog_Sonuc
                          FROM CronCalismaLog l
                          WHERE l.CronCalismaLog_GorevId = g.CronGorevler_Id
                            AND (z.CronZamanlamalar_Id IS NULL OR l.CronCalismaLog_ZamanlamaId = z.CronZamanlamalar_Id)
                          ORDER BY l.CronCalismaLog_Id DESC) sl
             WHERE {$gw}
             ORDER BY g.CronGorevler_Ad, z.CronZamanlamalar_Id",
            $gp
        );
        foreach ($zamanlamalar as &$z) {
            $z['aktif'] = $z['aktif'] === null ? null : (bool)$z['aktif'];
            $z['son_durum'] = $z['son_durum'] === null ? null : (self::DURUM[(int)$z['son_durum']] ?? (string)$z['son_durum']);
            $z['son_sure_sn'] = $z['son_sure_sn'] === null ? null : (int)$z['son_sure_sn'];
            $z['gorev_id'] = (int)$z['gorev_id'];
        }
        unset($z);

        $saat = max(1, min(720, (int)($arg['hata_saat'] ?? 24)));
        $limit = max(0, min(100, (int)($arg['hata_limit'] ?? 20)));
        $bugun = $db->fetchOne(
            "SELECT SUM(CASE WHEN CronCalismaLog_CalismaDurum = 1 THEN 1 ELSE 0 END) AS basarili,
                    SUM(CASE WHEN CronCalismaLog_CalismaDurum = 2 THEN 1 ELSE 0 END) AS hatali,
                    SUM(CASE WHEN CronCalismaLog_CalismaDurum = 0 THEN 1 ELSE 0 END) AS calisiyor
             FROM CronCalismaLog WHERE CronCalismaLog_BaslangicTarihi >= CAST(GETDATE() AS DATE)"
        );
        $hatalar = $limit ? $db->fetchAll(
            "SELECT TOP ({$limit}) CONVERT(VARCHAR(19), l.CronCalismaLog_BaslangicTarihi, 120) AS baslangic, g.CronGorevler_Ad AS gorev,
                    z.CronZamanlamalar_Ad AS zamanlama, l.CronCalismaLog_SureSaniye AS sure_sn,
                    CASE l.CronCalismaLog_TetikleyenTur WHEN 0 THEN 'manuel' ELSE 'zamanlayici' END AS tetik,
                    LEFT(l.CronCalismaLog_Sonuc, 500) AS sonuc
             FROM CronCalismaLog l
             INNER JOIN CronGorevler g ON g.CronGorevler_Id = l.CronCalismaLog_GorevId
             LEFT JOIN CronZamanlamalar z ON z.CronZamanlamalar_Id = l.CronCalismaLog_ZamanlamaId
             WHERE l.CronCalismaLog_CalismaDurum = 2 AND l.CronCalismaLog_BaslangicTarihi >= DATEADD(HOUR, -?, GETDATE()) AND {$gw}
             ORDER BY l.CronCalismaLog_Id DESC",
            array_merge([$saat], $gp)
        ) : [];

        return [
            'bugun' => [
                'basarili'  => (int)($bugun['basarili'] ?? 0),
                'hatali'    => (int)($bugun['hatali'] ?? 0),
                'calisiyor' => (int)($bugun['calisiyor'] ?? 0),
            ],
            'zamanlamalar'   => $zamanlamalar,
            'hata_araligi_saat' => $saat,
            'son_hatalar'    => $hatalar,
        ];
    }
}

class McpSurumNotlari extends McpArac
{
    public function ad(): string
    {
        return 'surum_notlari';
    }

    public function sema(): array
    {
        return ['ozellik' => [
            'ifade'     => ['type' => 'string', 'description' => 'Versiyon, modul, baslik veya aciklamada arama'],
            'tip'       => ['type' => 'string', 'description' => 'FEATURE, BUGFIX, IMPROVEMENT ...'],
            'baslangic' => ['type' => 'string'],
            'bitis'     => ['type' => 'string'],
            'aciklama'  => ['type' => 'boolean', 'description' => 'true: uzun aciklama metni de doner'],
            'limit'     => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => 'Varsayilan 20'],
        ]];
    }

    public function calistir(array $arg, McpCagri $c): array
    {
        $w = 's.surum_durum = 1';
        $p = [];
        if (($ifade = trim((string)($arg['ifade'] ?? ''))) !== '') {
            $w .= ' AND (s.surum_versiyon LIKE ? OR s.surum_modul LIKE ? OR s.surum_baslik LIKE ? OR s.surum_aciklama LIKE ?)';
            array_push($p, "%{$ifade}%", "%{$ifade}%", "%{$ifade}%", "%{$ifade}%");
        }
        if (!empty($arg['tip'])) {
            $w .= ' AND s.surum_tip = ?';
            $p[] = strtoupper(trim((string)$arg['tip']));
        }
        if ($bas = self::tarihCoz($arg['baslangic'] ?? null)) {
            $w .= ' AND s.surum_tarih >= ?';
            $p[] = substr($bas, 0, 10);
        }
        if ($bit = self::tarihCoz($arg['bitis'] ?? null)) {
            $w .= ' AND s.surum_tarih < DATEADD(DAY, 1, CAST(? AS DATE))';
            $p[] = substr($bit, 0, 10);
        }
        $limit = max(1, min(200, (int)($arg['limit'] ?? 20)));
        $aciklama = !empty($arg['aciklama']) ? ', s.surum_aciklama AS aciklama' : '';
        $son = $c->db()->fetchOne("SELECT TOP 1 surum_versiyon FROM Sistem_Surum_Notlari WHERE surum_durum = 1 ORDER BY surum_tarih DESC, surum_id DESC");

        return [
            'son_versiyon' => $son['surum_versiyon'] ?? null,
            'surumler'     => $c->db()->fetchAll(
                "SELECT TOP ({$limit}) s.surum_versiyon AS versiyon, CONVERT(VARCHAR(16), s.surum_tarih, 120) AS tarih,
                        s.surum_tip AS tip, s.surum_kategori AS kategori, s.surum_modul AS modul, s.surum_baslik AS baslik{$aciklama}
                 FROM Sistem_Surum_Notlari s WHERE {$w}
                 ORDER BY s.surum_tarih DESC, s.surum_id DESC",
                $p
            ),
        ];
    }
}
