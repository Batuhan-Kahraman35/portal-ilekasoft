<?php
/**
 * Personel / PDKS araçları (salt okuma)
 *   personel_ara      → personel-yonetimi.php         firma_gor: k.kullanici_firma_id
 *   pdks_giris_cikis  → pdks-giris-cikis.php          sube_gor kapalıysa kişi + alt kademesi (kullanici_ust_id)
 *   izin_kayitlari    → personel-izin-yonetimi.php    firma_gor: k.kullanici_firma_id
 *   puantaj_ozet      → personel-puantaj-hesapla.php  firma_gor: k.kullanici_firma_id (yalnız gün sayıları, maaş yok)
 *   zimmet_ara        → zimmet-yonetimi.php           firma_gor: zimmetli personelin firması
 *
 * Hiçbir araç maaş, şifre, konum, IP, cihaz kimliği veya selfie döndürmez. TC ve IBAN maskelenir.
 * zimmet-onay-takip.php bilerek bağlanmadı (firma kısıtı yok, TC döndürüyor).
 */

final class PortalMcpPersonel
{
    /** PDKS kapsamı: sube_gor yoksa kişinin kendisi + ust_id hiyerarşisindeki alt kademesi */
    public static function pdksKapsam(McpCagri $c, string $kolon): array
    {
        if (!empty($c->yetki['is_admin']) || !empty($c->yetki['can_view_sube'])) {
            return ['', []];
        }
        $ekip = array_map('intval', array_column($c->db()->fetchAll(
            "WITH Ekip AS (
                 SELECT kullanici_id FROM kullanicilar WHERE kullanici_id = ?
                 UNION ALL
                 SELECT k.kullanici_id FROM kullanicilar k INNER JOIN Ekip e ON k.kullanici_ust_id = e.kullanici_id
             )
             SELECT kullanici_id FROM Ekip OPTION (MAXRECURSION 20)",
            [$c->kullaniciId()]
        ), 'kullanici_id'));
        if (!$ekip) {
            return [' AND 1 = 0', []];
        }
        return [' AND ' . $kolon . ' IN (' . implode(',', array_fill(0, count($ekip), '?')) . ')', $ekip];
    }

    /** İzin durumu: ID veya kod/ad → izin_durum_id */
    public static function izinDurumId(McpCagri $c, $deger): ?int
    {
        if ($deger === null || $deger === '') {
            return null;
        }
        if (is_int($deger) || ctype_digit((string)$deger)) {
            return (int)$deger;
        }
        $d = $c->db()->fetchOne(
            "SELECT TOP 1 izin_durum_id FROM tanim_izin_durumlari
             WHERE izin_durum_kod = ? OR izin_durum_adi = ? OR izin_durum_adi LIKE ? ORDER BY izin_durum_sira_no",
            [strtoupper(trim((string)$deger)), trim((string)$deger), '%' . trim((string)$deger) . '%']
        );
        if (!$d) {
            throw new McpAracHata("Izin durumu bulunamadi: {$deger}");
        }
        return (int)$d['izin_durum_id'];
    }
}

class McpPersonelAra extends McpArac
{
    public function ad(): string
    {
        return 'personel_ara';
    }

    public function sema(): array
    {
        return ['ozellik' => [
            'ifade'        => ['type' => 'string', 'description' => 'Ad, soyad veya e-posta icinde arama'],
            'firma_id'     => ['type' => 'integer'],
            'departman_id' => ['type' => 'integer', 'description' => 'Calisma departmani'],
            'sube_id'      => ['type' => 'integer'],
            'durum'        => ['type' => 'string', 'enum' => ['aktif', 'pasif', 'hepsi'], 'description' => 'Varsayilan aktif'],
            'limit'        => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'description' => 'Varsayilan 50'],
        ]];
    }

    public function calistir(array $arg, McpCagri $c): array
    {
        [$w, $p] = PortalMcpYardimci::firmaKosulu($c, 'k.kullanici_firma_id');
        $w = '1=1' . $w;
        $durum = $arg['durum'] ?? 'aktif';
        if ($durum !== 'hepsi') {
            $w .= ' AND k.kullanici_durum = ?';
            $p[] = $durum === 'pasif' ? 0 : 1;
        }
        foreach (['firma_id' => 'k.kullanici_firma_id', 'departman_id' => 'k.kullanici_calisma_departman_id', 'sube_id' => 'k.kullanici_sube_id'] as $a => $kolon) {
            if (!empty($arg[$a])) {
                $w .= " AND {$kolon} = ?";
                $p[] = (int)$arg[$a];
            }
        }
        if (($ifade = trim((string)($arg['ifade'] ?? ''))) !== '') {
            $w .= " AND (k.kullanici_ad + ' ' + k.kullanici_soyad LIKE ? OR k.kullanici_email LIKE ?)";
            array_push($p, "%{$ifade}%", "%{$ifade}%");
        }

        $from = "FROM kullanicilar k
                 LEFT JOIN Firmalar f ON f.firma_id = k.kullanici_firma_id
                 LEFT JOIN Departmanlar d ON d.departman_id = k.kullanici_calisma_departman_id
                 LEFT JOIN Subeler s ON s.sube_id = k.kullanici_sube_id
                 LEFT JOIN kullanicilar u ON u.kullanici_id = k.kullanici_ust_id
                 WHERE {$w}";
        $toplam = (int)($c->db()->fetchOne("SELECT COUNT(*) AS n {$from}", $p)['n'] ?? 0);
        $limit = self::limit($arg, 50, 500);

        $satirlar = $c->db()->fetchAll(
            "SELECT TOP ({$limit}) k.kullanici_id, k.kullanici_ad + ' ' + k.kullanici_soyad AS ad_soyad,
                    k.kullanici_email AS email, k.kullanici_telefon AS telefon, CAST(k.kullanici_durum AS INT) AS aktif,
                    f.firma_adi AS firma, d.departman_adi AS departman, s.sube_adi AS sube,
                    u.kullanici_ad + ' ' + u.kullanici_soyad AS ust_yonetici,
                    CONVERT(VARCHAR(10), k.kullanici_ise_giris_tarihi, 23) AS ise_giris,
                    CONVERT(VARCHAR(10), k.kullanici_ise_cikis_tarihi, 23) AS ise_cikis,
                    k.kullanici_tc_kimlik_no AS tc, k.kullanici_iban AS iban,
                    CONVERT(VARCHAR(19), k.kullanici_son_giris_tarihi, 120) AS son_panel_girisi
             {$from}
             ORDER BY k.kullanici_ad, k.kullanici_soyad",
            $p
        );
        $personel = array_map(static function ($s) {
            $s['kullanici_id'] = (int)$s['kullanici_id'];
            $s['aktif'] = (bool)$s['aktif'];
            $s['tc'] = McpArac::tcMaskele($s['tc']);
            $s['iban'] = McpArac::ibanMaskele($s['iban']);
            return $s;
        }, $satirlar);

        return [
            'toplam_adet' => $toplam,
            'donen_adet'  => count($personel),
            'eksik'       => $toplam > count($personel),
            'personel'    => $personel,
        ];
    }
}

class McpPdksGirisCikis extends McpArac
{
    private const TIP = ['giris' => 'Giris', 'mola_giris' => 'Mola', 'mola_cikis' => 'Mola bitis', 'cikis' => 'Cikis'];

    public function ad(): string
    {
        return 'pdks_giris_cikis';
    }

    public function sema(): array
    {
        return ['ozellik' => [
            'baslangic'    => ['type' => 'string', 'description' => 'YYYY-MM-DD veya GG.AA.YYYY. Verilmezse bugun'],
            'bitis'        => ['type' => 'string', 'description' => 'Dahil. Verilmezse baslangic gunu'],
            'kullanici_id' => ['type' => 'integer'],
            'ifade'        => ['type' => 'string', 'description' => 'Personel adinda arama'],
            'sube_id'      => ['type' => 'integer'],
            'ham_kayit'    => ['type' => 'boolean', 'description' => 'true: gun ozetine ek olarak tek tek okutmalar (en fazla 500)'],
        ]];
    }

    public function calistir(array $arg, McpCagri $c): array
    {
        $bas = substr(self::tarihCoz($arg['baslangic'] ?? null) ?? date('Y-m-d'), 0, 10);
        $bit = substr(self::tarihCoz($arg['bitis'] ?? null) ?? $bas, 0, 10);
        if ((strtotime($bit) - strtotime($bas)) / 86400 > 62) {
            throw new McpAracHata('Tarih araligi en fazla 62 gun olabilir.');
        }

        [$w, $p] = PortalMcpPersonel::pdksKapsam($c, 'g.kullanici_id');
        $w = "g.zaman >= ? AND g.zaman < DATEADD(DAY, 1, CAST(? AS DATE))" . $w;
        array_unshift($p, $bas, $bit);
        if (!empty($arg['kullanici_id'])) {
            $w .= ' AND g.kullanici_id = ?';
            $p[] = (int)$arg['kullanici_id'];
        }
        if (!empty($arg['sube_id'])) {
            $w .= ' AND g.sube_id = ?';
            $p[] = (int)$arg['sube_id'];
        }
        if (($ifade = trim((string)($arg['ifade'] ?? ''))) !== '') {
            $w .= " AND k.kullanici_ad + ' ' + k.kullanici_soyad LIKE ?";
            $p[] = "%{$ifade}%";
        }
        $from = "FROM Personel_GirisCikis g
                 LEFT JOIN kullanicilar k ON k.kullanici_id = g.kullanici_id
                 LEFT JOIN Subeler s ON s.sube_id = g.sube_id
                 WHERE {$w}";

        // Gün özeti: ilk giriş, son çıkış, mola sayısı
        $gunler = $c->db()->fetchAll(
            "SELECT CONVERT(VARCHAR(10), CAST(g.zaman AS DATE), 23) AS tarih, g.kullanici_id,
                    MAX(k.kullanici_ad + ' ' + k.kullanici_soyad) AS personel,
                    MIN(CASE WHEN g.tip = 'giris' THEN CONVERT(VARCHAR(5), g.zaman, 108) END) AS ilk_giris,
                    MAX(CASE WHEN g.tip = 'cikis' THEN CONVERT(VARCHAR(5), g.zaman, 108) END) AS son_cikis,
                    SUM(CASE WHEN g.tip = 'mola_giris' THEN 1 ELSE 0 END) AS mola,
                    SUM(CASE WHEN g.otomatik = 1 THEN 1 ELSE 0 END) AS otomatik_kayit,
                    COUNT(*) AS okutma,
                    MAX(s.sube_adi) AS sube
             {$from}
             GROUP BY CAST(g.zaman AS DATE), g.kullanici_id
             ORDER BY CAST(g.zaman AS DATE) DESC, MAX(k.kullanici_ad + ' ' + k.kullanici_soyad)",
            $p
        );
        foreach ($gunler as &$g) {
            foreach (['kullanici_id', 'mola', 'otomatik_kayit', 'okutma'] as $a) {
                $g[$a] = (int)$g[$a];
            }
            $g['cikis_yok'] = $g['ilk_giris'] !== null && $g['son_cikis'] === null;
            $g['sure_dk'] = ($g['ilk_giris'] && $g['son_cikis'])
                ? (int)((strtotime("{$g['tarih']} {$g['son_cikis']}") - strtotime("{$g['tarih']} {$g['ilk_giris']}")) / 60)
                : null;
        }
        unset($g);

        $sonuc = [
            'aralik'       => ['baslangic' => $bas, 'bitis' => $bit],
            'kapsam'       => (!empty($c->yetki['is_admin']) || !empty($c->yetki['can_view_sube'])) ? 'tum_personel' : 'kendi_ve_alt_kademe',
            'gun_ozeti'    => $gunler,
            'not'          => 'Sistemde mesai/vardiya saati tanimi yok; gec kalma hesaplanmaz. sure_dk ilk giris ile son cikis arasidir.',
        ];

        if (!empty($arg['ham_kayit'])) {
            $sonuc['okutmalar'] = array_map(static function ($s) {
                $s['tip'] = self::TIP[$s['tip']] ?? $s['tip'];
                $s['otomatik'] = (bool)$s['otomatik'];
                return $s;
            }, $c->db()->fetchAll(
                "SELECT TOP 500 CONVERT(VARCHAR(19), g.zaman, 120) AS zaman, g.kullanici_id,
                        k.kullanici_ad + ' ' + k.kullanici_soyad AS personel, g.tip, s.sube_adi AS sube,
                        CAST(g.otomatik AS INT) AS otomatik
                 {$from}
                 ORDER BY g.zaman DESC",
                $p
            ));
        }
        return $sonuc;
    }
}

class McpIzinKayitlari extends McpArac
{
    public function ad(): string
    {
        return 'izin_kayitlari';
    }

    public function sema(): array
    {
        return ['ozellik' => [
            'baslangic'    => ['type' => 'string', 'description' => 'Verilmezse bu ayin basi'],
            'bitis'        => ['type' => 'string', 'description' => 'Dahil. Verilmezse bugun'],
            'kullanici_id' => ['type' => 'integer'],
            'ifade'        => ['type' => 'string', 'description' => 'Personel adinda arama'],
            'izin_durum'   => ['type' => 'string', 'description' => 'ID, kod (YILLIK_IZIN, RAPORLU, GELMEDI ...) veya ad'],
            'firma_id'     => ['type' => 'integer'],
            'limit'        => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'description' => 'Varsayilan 100'],
        ]];
    }

    public function calistir(array $arg, McpCagri $c): array
    {
        $bas = substr(self::tarihCoz($arg['baslangic'] ?? null) ?? date('Y-m-01'), 0, 10);
        $bit = substr(self::tarihCoz($arg['bitis'] ?? null) ?? date('Y-m-d'), 0, 10);

        [$kisit, $p] = PortalMcpYardimci::firmaKosulu($c, 'k.kullanici_firma_id');
        // Panelle aynı: aktif izin satırı, işten çıkış sonrası günler hariç, personel departmanları
        $w = "p.puantaj_aktif = 1 AND p.puantaj_izin_durum_id IS NOT NULL
              AND (k.kullanici_ise_cikis_tarihi IS NULL OR p.puantaj_tarih <= CONVERT(DATE, k.kullanici_ise_cikis_tarihi))
              AND (dep.departman_personel = 1 OR dep.departman_personel IS NULL)
              AND p.puantaj_tarih BETWEEN ? AND ?" . $kisit;
        $p = array_merge([$bas, $bit], $p);
        if (!empty($arg['kullanici_id'])) {
            $w .= ' AND p.puantaj_kullanici_id = ?';
            $p[] = (int)$arg['kullanici_id'];
        }
        if (($izin = PortalMcpPersonel::izinDurumId($c, $arg['izin_durum'] ?? null)) !== null) {
            $w .= ' AND p.puantaj_izin_durum_id = ?';
            $p[] = $izin;
        }
        if (!empty($arg['firma_id'])) {
            $w .= ' AND k.kullanici_firma_id = ?';
            $p[] = (int)$arg['firma_id'];
        }
        if (($ifade = trim((string)($arg['ifade'] ?? ''))) !== '') {
            $w .= " AND k.kullanici_ad + ' ' + k.kullanici_soyad LIKE ?";
            $p[] = "%{$ifade}%";
        }
        $from = "FROM Personel_Puantaj p
                 INNER JOIN kullanicilar k ON k.kullanici_id = p.puantaj_kullanici_id
                 LEFT JOIN Departmanlar dep ON dep.departman_id = k.kullanici_calisma_departman_id
                 LEFT JOIN Firmalar f ON f.firma_id = k.kullanici_firma_id
                 LEFT JOIN tanim_izin_durumlari izd ON izd.izin_durum_id = p.puantaj_izin_durum_id
                 WHERE {$w}";

        $ozet = array_map(static function ($o) {
            $o['gun'] = (int)$o['gun'];
            $o['personel'] = (int)$o['personel'];
            $o['gun_carpani'] = (float)$o['gun_carpani'];
            return $o;
        }, $c->db()->fetchAll(
            "SELECT izd.izin_durum_kod AS kod, izd.izin_durum_adi AS ad, izd.izin_durum_gun_carpani AS gun_carpani,
                    COUNT(*) AS gun, COUNT(DISTINCT p.puantaj_kullanici_id) AS personel
             {$from}
             GROUP BY izd.izin_durum_kod, izd.izin_durum_adi, izd.izin_durum_gun_carpani, izd.izin_durum_sira_no
             ORDER BY izd.izin_durum_sira_no",
            $p
        ));

        $limit = self::limit($arg, 100, 500);
        $kayitlar = $c->db()->fetchAll(
            "SELECT TOP ({$limit}) CONVERT(VARCHAR(10), p.puantaj_tarih, 23) AS tarih, p.puantaj_kullanici_id AS kullanici_id,
                    k.kullanici_ad + ' ' + k.kullanici_soyad AS personel, f.firma_adi AS firma, dep.departman_adi AS departman,
                    izd.izin_durum_kod AS kod, izd.izin_durum_adi AS izin
             {$from}
             ORDER BY p.puantaj_tarih DESC, personel",
            $p
        );
        $toplam = array_sum(array_column($ozet, 'gun'));

        return [
            'aralik'      => ['baslangic' => $bas, 'bitis' => $bit],
            'toplam_adet' => $toplam,
            'donen_adet'  => count($kayitlar),
            'eksik'       => $toplam > count($kayitlar),
            'tur_ozeti'   => $ozet,
            'kayitlar'    => $kayitlar,
            'not'         => 'Kaydi olmayan gunler "Geldi" sayilir. Izin bakiyesi (hak edis) sistemde tutulmaz. gun_carpani < 0 olan turler ucretsizdir.',
        ];
    }
}

class McpPuantajOzet extends McpArac
{
    public function ad(): string
    {
        return 'puantaj_ozet';
    }

    public function sema(): array
    {
        return ['ozellik' => [
            'ay'           => ['type' => 'integer', 'minimum' => 1, 'maximum' => 12, 'description' => 'Donemin basladigi ay. Verilmezse bu ay'],
            'yil'          => ['type' => 'integer', 'minimum' => 2020, 'maximum' => 2100],
            'donem_id'     => ['type' => 'integer', 'description' => 'Puantaj donemi. Verilmezse tum donemler (her personel kendi donemiyle)'],
            'kullanici_id' => ['type' => 'integer'],
            'firma_id'     => ['type' => 'integer'],
            'sube_id'      => ['type' => 'integer'],
            'ifade'        => ['type' => 'string', 'description' => 'Personel adinda arama'],
        ]];
    }

    /** personel-puantaj-hesapla.php ile aynı dönem aralığı kuralı */
    private static function donemAraligi(array $d, int $ay, int $yil): ?array
    {
        $basGun = (int)$d['donem_baslangic_gun'];
        $bitGun = (int)$d['donem_bitis_gun'];
        $gunSayi = static fn(int $a, int $y) => cal_days_in_month(CAL_GREGORIAN, $a, $y);
        if ($basGun > $bitGun) {
            $sAy = $ay === 12 ? 1 : $ay + 1;
            $sYil = $ay === 12 ? $yil + 1 : $yil;
            $bas = sprintf('%04d-%02d-%02d', $yil, $ay, min($basGun, $gunSayi($ay, $yil)));
            $bit = sprintf('%04d-%02d-%02d', $sYil, $sAy, min($bitGun, $gunSayi($sAy, $sYil)));
        } else {
            $bas = sprintf('%04d-%02d-%02d', $yil, $ay, min($basGun, $gunSayi($ay, $yil)));
            $bit = sprintf('%04d-%02d-%02d', $yil, $ay, min($bitGun, $gunSayi($ay, $yil)));
        }
        $bugun = date('Y-m-d');
        if ($bas > $bugun) {
            return null;
        }
        return ['baslangic' => $bas, 'bitis' => $bit, 'hesap_bitis' => min($bit, $bugun)];
    }

    public function calistir(array $arg, McpCagri $c): array
    {
        $ay = (int)($arg['ay'] ?? date('n'));
        $yil = (int)($arg['yil'] ?? date('Y'));
        $db = $c->db();

        $donemSql = 'SELECT donem_id, donem_adi, donem_baslangic_gun, donem_bitis_gun FROM tanim_personel_puantaj_donem WHERE donem_durum = 1';
        $dp = [];
        if (!empty($arg['donem_id'])) {
            $donemSql .= ' AND donem_id = ?';
            $dp[] = (int)$arg['donem_id'];
        }
        $donemler = [];
        foreach ($db->fetchAll($donemSql, $dp) as $d) {
            if ($ar = self::donemAraligi($d, $ay, $yil)) {
                $donemler[(int)$d['donem_id']] = ['ad' => $d['donem_adi']] + $ar;
            }
        }
        if (!$donemler) {
            throw new McpAracHata('Bu ay icin baslamis aktif puantaj donemi yok.');
        }
        $turler = $db->fetchAll(
            "SELECT izin_durum_id, izin_durum_kod, izin_durum_adi, izin_durum_gun_carpani FROM tanim_izin_durumlari
             WHERE izin_durum_durum = 1 ORDER BY izin_durum_sira_no"
        );

        [$kisit, $kp] = PortalMcpYardimci::firmaKosulu($c, 'k.kullanici_firma_id');
        $personel = [];
        foreach ($donemler as $donemId => $dn) {
            $w = "k.kullanici_puantaj_donem_id = ? AND (k.kullanici_durum = 1 OR (k.kullanici_durum = 0 AND k.kullanici_ise_cikis_tarihi >= ?))" . $kisit;
            $p = array_merge([$donemId, $dn['baslangic']], $kp);
            foreach (['kullanici_id' => 'k.kullanici_id', 'firma_id' => 'k.kullanici_firma_id', 'sube_id' => 'k.kullanici_sube_id'] as $a => $kolon) {
                if (!empty($arg[$a])) {
                    $w .= " AND {$kolon} = ?";
                    $p[] = (int)$arg[$a];
                }
            }
            if (($ifade = trim((string)($arg['ifade'] ?? ''))) !== '') {
                $w .= " AND k.kullanici_ad + ' ' + k.kullanici_soyad LIKE ?";
                $p[] = "%{$ifade}%";
            }

            // İzin günleri: personelin fiili aralığında (işe giriş / çıkış ve bugünle sınırlı)
            $satirlar = $db->fetchAll(
                "SELECT k.kullanici_id, k.kullanici_ad + ' ' + k.kullanici_soyad AS personel, f.firma_adi AS firma,
                        CONVERT(VARCHAR(10), k.kullanici_ise_giris_tarihi, 23) AS ise_giris,
                        CONVERT(VARCHAR(10), k.kullanici_ise_cikis_tarihi, 23) AS ise_cikis,
                        pp.puantaj_izin_durum_id AS izin_id, COUNT(pp.puantaj_id) AS gun
                 FROM kullanicilar k
                 LEFT JOIN Firmalar f ON f.firma_id = k.kullanici_firma_id
                 LEFT JOIN Personel_Puantaj pp ON pp.puantaj_kullanici_id = k.kullanici_id AND pp.puantaj_aktif = 1
                      AND pp.puantaj_izin_durum_id IS NOT NULL
                      AND pp.puantaj_tarih BETWEEN ? AND ?
                      AND (k.kullanici_ise_giris_tarihi IS NULL OR pp.puantaj_tarih >= CAST(k.kullanici_ise_giris_tarihi AS DATE))
                      AND (k.kullanici_ise_cikis_tarihi IS NULL OR pp.puantaj_tarih <= CAST(k.kullanici_ise_cikis_tarihi AS DATE))
                 WHERE {$w}
                 GROUP BY k.kullanici_id, k.kullanici_ad, k.kullanici_soyad, f.firma_adi, k.kullanici_ise_giris_tarihi,
                          k.kullanici_ise_cikis_tarihi, pp.puantaj_izin_durum_id
                 ORDER BY k.kullanici_ad, k.kullanici_soyad",
                array_merge([$dn['baslangic'], $dn['hesap_bitis']], $p)
            );

            foreach ($satirlar as $s) {
                $kid = (int)$s['kullanici_id'];
                if (!isset($personel[$kid])) {
                    $fBas = max($dn['baslangic'], $s['ise_giris'] ?: $dn['baslangic']);
                    $fBit = min($dn['hesap_bitis'], $s['ise_cikis'] ?: $dn['hesap_bitis']);
                    $fiili = $fBit >= $fBas ? (int)((strtotime($fBit) - strtotime($fBas)) / 86400) + 1 : 0;
                    $personel[$kid] = [
                        'kullanici_id' => $kid, 'personel' => $s['personel'], 'firma' => $s['firma'], 'donem' => $dn['ad'],
                        'fiili_aralik' => $fiili ? "{$fBas} / {$fBit}" : null, 'fiili_gun' => $fiili,
                        'izinler' => [], 'izin_toplam' => 0, 'ucretsiz_gun' => 0.0,
                    ];
                }
                if ($s['izin_id'] !== null) {
                    $personel[$kid]['izinler'][(int)$s['izin_id']] = (int)$s['gun'];
                }
            }
        }

        $carpan = array_column($turler, 'izin_durum_gun_carpani', 'izin_durum_id');
        $kod = array_column($turler, 'izin_durum_kod', 'izin_durum_id');
        foreach ($personel as &$pr) {
            $izinler = [];
            foreach ($pr['izinler'] as $id => $gun) {
                $izinler[$kod[$id] ?? (string)$id] = $gun;
                if ($id !== 1) {   // GELDI dışındakiler
                    $pr['izin_toplam'] += $gun;
                }
                if (isset($carpan[$id]) && (float)$carpan[$id] < 0) {
                    $pr['ucretsiz_gun'] += $gun * abs((float)$carpan[$id]);
                }
            }
            $pr['izinler'] = $izinler;
            // Panelle aynı: kaydı olmayan günler "Geldi"
            $pr['geldi_gun'] = max(0, $pr['fiili_gun'] - $pr['izin_toplam']);
            $pr['ucretli_gun'] = max(0, $pr['fiili_gun'] - $pr['ucretsiz_gun']);
        }
        unset($pr);

        return [
            'donemler' => array_values(array_map(
                static fn($id, $d) => ['donem_id' => $id, 'ad' => $d['ad'], 'baslangic' => $d['baslangic'], 'bitis' => $d['bitis'], 'hesap_bitis' => $d['hesap_bitis']],
                array_keys($donemler), $donemler
            )),
            'personel_sayisi' => count($personel),
            'personel'        => array_values($personel),
            'not'             => 'Gun sayilari personel-puantaj-hesapla ile ayni kuralla hesaplanir; maas ve kesinti tutarlari bu aracta yoktur.',
        ];
    }
}

class McpZimmetAra extends McpArac
{
    public function ad(): string
    {
        return 'zimmet_ara';
    }

    public function sema(): array
    {
        return ['ozellik' => [
            'kullanici_id' => ['type' => 'integer', 'description' => 'Zimmetli personel'],
            'ifade'        => ['type' => 'string', 'description' => 'Urun adi, seri no veya belge no icinde arama'],
            'islem'        => ['type' => 'string', 'enum' => ['teslim', 'iade'], 'description' => 'Verilmezse ikisi de'],
            'acik_zimmet'  => ['type' => 'boolean', 'description' => 'true: hareket listesi yerine personel bazinda uzerindeki net zimmet'],
            'baslangic'    => ['type' => 'string'],
            'bitis'        => ['type' => 'string'],
            'limit'        => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'description' => 'Varsayilan 100'],
        ]];
    }

    public function calistir(array $arg, McpCagri $c): array
    {
        [$kisit, $p] = PortalMcpYardimci::firmaKosulu($c, 'pr.kullanici_firma_id');
        $w = "sh.stok_hareket_belge_tipi = 'ZIMMET' AND sh.stok_hareket_durum = 1" . $kisit;
        if (!empty($arg['kullanici_id'])) {
            $w .= ' AND sh.stok_hareket_personel_id = ?';
            $p[] = (int)$arg['kullanici_id'];
        }
        if (($ifade = trim((string)($arg['ifade'] ?? ''))) !== '') {
            $w .= ' AND (uh.urun_hizmet_adi LIKE ? OR sh.stok_hareket_seri_no LIKE ? OR sh.stok_hareket_fatura_no LIKE ?)';
            array_push($p, "%{$ifade}%", "%{$ifade}%", "%{$ifade}%");
        }
        $from = "FROM Stok_Hareket sh
                 INNER JOIN Urun_Hizmet uh ON uh.urun_hizmet_id = sh.urun_hizmet_id
                 LEFT JOIN Kategoriler kt ON kt.kategori_id = uh.urun_hizmet_kategori_id
                 LEFT JOIN kullanicilar pr ON pr.kullanici_id = sh.stok_hareket_personel_id";

        if (!empty($arg['acik_zimmet'])) {
            $satirlar = $c->db()->fetchAll(
                "SELECT sh.stok_hareket_personel_id AS kullanici_id, MAX(pr.kullanici_ad + ' ' + pr.kullanici_soyad) AS personel,
                        CAST(MAX(CAST(pr.kullanici_durum AS INT)) AS INT) AS personel_aktif,
                        uh.urun_hizmet_adi AS urun, kt.kategori_adi AS kategori,
                        SUM(CASE WHEN sh.stok_hareket_tipi = 1 THEN sh.stok_hareket_miktar ELSE -sh.stok_hareket_miktar END) AS net_miktar
                 {$from}
                 WHERE {$w} AND sh.stok_hareket_personel_id IS NOT NULL
                 GROUP BY sh.stok_hareket_personel_id, uh.urun_hizmet_adi, kt.kategori_adi
                 HAVING SUM(CASE WHEN sh.stok_hareket_tipi = 1 THEN sh.stok_hareket_miktar ELSE -sh.stok_hareket_miktar END) > 0
                 ORDER BY personel, urun",
                $p
            );
            $liste = array_map(static function ($s) {
                $s['kullanici_id'] = (int)$s['kullanici_id'];
                $s['personel_aktif'] = (bool)$s['personel_aktif'];
                $s['net_miktar'] = (float)$s['net_miktar'];
                return $s;
            }, $satirlar);
            return [
                'acik_zimmet' => $liste,
                'pasif_personelde_zimmet' => count(array_filter($liste, static fn($s) => !$s['personel_aktif'])),
            ];
        }

        if (($arg['islem'] ?? '') !== '') {
            $w .= ' AND sh.stok_hareket_tipi = ?';
            $p[] = $arg['islem'] === 'teslim' ? 1 : 0;
        }
        if ($bas = self::tarihCoz($arg['baslangic'] ?? null)) {
            $w .= ' AND sh.stok_hareket_tarihi >= ?';
            $p[] = substr($bas, 0, 10);
        }
        if ($bit = self::tarihCoz($arg['bitis'] ?? null)) {
            $w .= ' AND sh.stok_hareket_tarihi < DATEADD(DAY, 1, CAST(? AS DATE))';
            $p[] = substr($bit, 0, 10);
        }
        $toplam = (int)($c->db()->fetchOne("SELECT COUNT(*) AS n {$from} WHERE {$w}", $p)['n'] ?? 0);
        $limit = self::limit($arg, 100, 500);
        $satirlar = $c->db()->fetchAll(
            "SELECT TOP ({$limit}) sh.stok_hareket_id AS hareket_id, CONVERT(VARCHAR(10), sh.stok_hareket_tarihi, 23) AS tarih,
                    CASE WHEN sh.stok_hareket_tipi = 1 THEN 'teslim' ELSE 'iade' END AS islem,
                    uh.urun_hizmet_adi AS urun, kt.kategori_adi AS kategori, sh.stok_hareket_seri_no AS seri_no,
                    sh.stok_hareket_miktar AS miktar, sh.stok_hareket_personel_id AS kullanici_id,
                    pr.kullanici_ad + ' ' + pr.kullanici_soyad AS personel, sh.stok_hareket_fatura_no AS belge_no,
                    sh.stok_hareket_aciklama AS aciklama
             {$from} WHERE {$w}
             ORDER BY sh.stok_hareket_tarihi DESC, sh.stok_hareket_id DESC",
            $p
        );
        return [
            'toplam_adet' => $toplam,
            'donen_adet'  => count($satirlar),
            'eksik'       => $toplam > count($satirlar),
            'hareketler'  => array_map(static fn($s) => ['hareket_id' => (int)$s['hareket_id']] + PortalMcpYardimci::sayilar($s, ['miktar']), $satirlar),
        ];
    }
}
