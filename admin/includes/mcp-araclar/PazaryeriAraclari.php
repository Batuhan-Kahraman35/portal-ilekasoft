<?php
/**
 * Pazaryeri ve kargo araçları (salt okuma)
 *   siparis_ara     → pazaryeri-siparisler.php   kapsam: kanal listesi (firma_gor → kanal firması)
 *   siparis_detay   → pazaryeri-siparisler.php
 *   iade_ara        → pazaryeri-iadeler.php
 *   pazaryeri_log   → pazaryeri-loglar.php       gizli anahtarlar maskelenir (PazaryeriApi::GIZLI_ANAHTARLAR)
 *   kargo_takip     → kargo-takip.php
 *
 * Müşteri kişisel verisi dönmez: TCKN, telefon, e-posta, adresler, ham API verisi. Yalnız müşteri adı ve il/ilçe.
 */

final class PortalMcpPazaryeri
{
    /** pazaryeri-siparisler.php kapsamKanallari() ile aynı: pazaryeri kanalları, pasif firma hariç, firma_gor kısıtı */
    public static function kanallar(McpCagri $c, ?array $yetki = null, int $pazaryeriId = 0, int $firmaId = 0): array
    {
        [$kisit, $p] = PortalMcpYardimci::firmaKosulu($c, 'k.EntegrasyonKanallari_Firmalar_id', $yetki);
        $w = '(k.EntegrasyonKanallari_Firmalar_id IS NULL OR f.firma_durum = 1)' . $kisit;
        if ($pazaryeriId) {
            $w .= ' AND p.Pazaryerleri_id = ?';
            $p[] = $pazaryeriId;
        }
        if ($firmaId) {
            $w .= ' AND k.EntegrasyonKanallari_Firmalar_id = ?';
            $p[] = $firmaId;
        }
        return array_map('intval', array_column($c->db()->fetchAll(
            "SELECT k.EntegrasyonKanallari_id AS id
             FROM dbo.EntegrasyonKanallari k
             INNER JOIN dbo.Entegrasyonlar e ON e.Entegrasyonlar_id = k.EntegrasyonKanallari_Entegrasyonlar_id
             INNER JOIN dbo.tanim_Pazaryerleri p ON p.Pazaryerleri_EntegrasyonKod = e.Entegrasyonlar_Kod
             LEFT JOIN dbo.Firmalar f ON f.firma_id = k.EntegrasyonKanallari_Firmalar_id
             WHERE {$w}",
            $p
        ), 'id'));
    }

    public static function inListe(array $idler): string
    {
        return $idler ? implode(',', array_map('intval', $idler)) : '-1';
    }

    /** Pazaryeri adı/kodu veya ID → Pazaryerleri_id */
    public static function pazaryeriId(McpCagri $c, $deger): int
    {
        if ($deger === null || $deger === '') {
            return 0;
        }
        if (is_int($deger) || ctype_digit((string)$deger)) {
            return (int)$deger;
        }
        $r = $c->db()->fetchOne(
            "SELECT TOP 1 Pazaryerleri_id FROM tanim_Pazaryerleri WHERE Pazaryerleri_Kod = ? OR Pazaryerleri_Ad LIKE ?",
            [trim((string)$deger), '%' . trim((string)$deger) . '%']
        );
        if (!$r) {
            throw new McpAracHata("Pazaryeri bulunamadi: {$deger}");
        }
        return (int)$r['Pazaryerleri_id'];
    }

    /** pazaryeri-loglar.php pzMaskele() ile aynı ikinci maskeleme */
    public static function maskele(?string $metin): ?string
    {
        if ($metin === null || $metin === '') {
            return $metin;
        }
        require_once __DIR__ . '/../PazaryeriApi.php';
        $gizli = PazaryeriApi::GIZLI_ANAHTARLAR;
        $grup = implode('|', array_map(static fn($a) => preg_quote($a, '/'), $gizli));
        $metin = preg_replace('/("(?:' . $grup . ')"\s*:\s*)"[^"]*"/i', '$1"***"', $metin);
        $metin = preg_replace('/(<(?:\w+:)?(?:' . $grup . ')>)[^<]*(<\/)/i', '$1***$2', $metin);
        return preg_replace('/\b((?:' . $grup . ')=)[^&"\s]+/i', '$1***', $metin);
    }
}

class McpSiparisAra extends McpArac
{
    public function ad(): string
    {
        return 'siparis_ara';
    }

    public function sema(): array
    {
        return ['ozellik' => [
            'ifade'     => ['type' => 'string', 'description' => 'Siparis no, paket no, musteri adi veya kargo takip no'],
            'pazaryeri' => ['type' => 'string', 'description' => 'Trendyol, Hepsiburada, N11 ... veya ID'],
            'firma_id'  => ['type' => 'integer'],
            'durum'     => ['type' => 'string', 'description' => 'Normalize durum kodu (yeni, hazirlaniyor, kargoda, teslim, iptal, iade ...)'],
            'fatura'    => ['type' => 'string', 'enum' => ['var', 'yok'], 'description' => 'Siparise bagli fatura var/yok'],
            'odeme'     => ['type' => 'string', 'enum' => ['odendi', 'odenmedi'], 'description' => 'Pazaryeri odeme durumu'],
            'baslangic' => ['type' => 'string', 'description' => 'Siparis tarihi. Verilmezse son 30 gun'],
            'bitis'     => ['type' => 'string'],
            'limit'     => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'description' => 'Varsayilan 50'],
        ]];
    }

    public function calistir(array $arg, McpCagri $c): array
    {
        $kanallar = PortalMcpPazaryeri::kanallar($c, null, PortalMcpPazaryeri::pazaryeriId($c, $arg['pazaryeri'] ?? null), (int)($arg['firma_id'] ?? 0));
        $bas = substr(self::tarihCoz($arg['baslangic'] ?? null) ?? date('Y-m-d', strtotime('-30 days')), 0, 10);
        $bit = self::tarihCoz($arg['bitis'] ?? null);

        $w = 's.PazaryeriSiparisleri_EntegrasyonKanallari_id IN (' . PortalMcpPazaryeri::inListe($kanallar) . ')
              AND s.PazaryeriSiparisleri_Durum = 1 AND s.PazaryeriSiparisleri_SiparisTarihi >= ?';
        $p = [$bas];
        if ($bit) {
            $w .= ' AND s.PazaryeriSiparisleri_SiparisTarihi < DATEADD(DAY, 1, CAST(? AS DATE))';
            $p[] = substr($bit, 0, 10);
        }
        if (($ifade = trim((string)($arg['ifade'] ?? ''))) !== '') {
            $w .= ' AND (s.PazaryeriSiparisleri_SiparisNo LIKE ? OR s.PazaryeriSiparisleri_PaketNo LIKE ? OR s.PazaryeriSiparisleri_MusteriAdi LIKE ? OR s.PazaryeriSiparisleri_KargoTakipNo LIKE ?)';
            array_push($p, "%{$ifade}%", "%{$ifade}%", "%{$ifade}%", "%{$ifade}%");
        }
        if (!empty($arg['durum'])) {
            $w .= ' AND s.PazaryeriSiparisleri_DurumKod = ?';
            $p[] = strtolower(trim((string)$arg['durum']));
        }
        if (($arg['fatura'] ?? '') === 'var') {
            $w .= ' AND s.PazaryeriSiparisleri_Faturalar_id IS NOT NULL';
        } elseif (($arg['fatura'] ?? '') === 'yok') {
            $w .= ' AND s.PazaryeriSiparisleri_Faturalar_id IS NULL';
        }
        if (($arg['odeme'] ?? '') === 'odendi') {
            $w .= " AND s.PazaryeriSiparisleri_OdemeDurumu = 'odendi'";
        } elseif (($arg['odeme'] ?? '') === 'odenmedi') {
            $w .= " AND ISNULL(s.PazaryeriSiparisleri_OdemeDurumu, '') <> 'odendi'";
        }
        $from = "FROM dbo.PazaryeriSiparisleri s WHERE {$w}";

        // Özet: JOIN'siz, tüm eşleşenler; ciro iptal/iade hariç
        $ozet = array_map(static function ($o) {
            $o['adet'] = (int)$o['adet'];
            return PortalMcpYardimci::sayilar($o, ['tutar']);
        }, $c->db()->fetchAll(
            "SELECT ISNULL(s.PazaryeriSiparisleri_DurumKod, 'diger') AS durum, COUNT(*) AS adet,
                    SUM(ISNULL(s.PazaryeriSiparisleri_ToplamTutar, 0)) AS tutar
             {$from} GROUP BY ISNULL(s.PazaryeriSiparisleri_DurumKod, 'diger') ORDER BY COUNT(*) DESC",
            $p
        ));
        $toplam = array_sum(array_column($ozet, 'adet'));
        $ciro = round(array_sum(array_map(static fn($o) => in_array($o['durum'], ['iptal', 'iade'], true) ? 0 : $o['tutar'], $ozet)), 2);

        $limit = self::limit($arg, 50, 500);
        $satirlar = $c->db()->fetchAll(
            "WITH sayfa AS (
                 SELECT TOP ({$limit}) s.PazaryeriSiparisleri_id AS id, s.PazaryeriSiparisleri_SiparisTarihi AS t
                 {$from} ORDER BY s.PazaryeriSiparisleri_SiparisTarihi DESC, s.PazaryeriSiparisleri_id DESC
             )
             SELECT s.PazaryeriSiparisleri_id AS siparis_id, CONVERT(VARCHAR(19), s.PazaryeriSiparisleri_SiparisTarihi, 120) AS tarih,
                    p.Pazaryerleri_Ad AS pazaryeri, k.EntegrasyonKanallari_Ad AS kanal, f.firma_adi AS firma,
                    s.PazaryeriSiparisleri_SiparisNo AS siparis_no, s.PazaryeriSiparisleri_PaketNo AS paket_no,
                    s.PazaryeriSiparisleri_DurumKod AS durum, s.PazaryeriSiparisleri_MusteriAdi AS musteri,
                    s.PazaryeriSiparisleri_Il AS il, s.PazaryeriSiparisleri_ToplamTutar AS tutar, s.PazaryeriSiparisleri_ParaBirimi AS para_birimi,
                    s.PazaryeriSiparisleri_KargoFirmasi AS kargo, s.PazaryeriSiparisleri_KargoTakipNo AS takip_no,
                    CONVERT(VARCHAR(19), s.PazaryeriSiparisleri_TerminTarihi, 120) AS termin,
                    fa.Faturalar_FaturaNo AS fatura_no, CAST(ISNULL(fa.Faturalar_IptalDurumu, 0) AS INT) AS fatura_iptal,
                    CONVERT(VARCHAR(19), s.PazaryeriSiparisleri_FaturaBildirimTarihi, 120) AS fatura_bildirim,
                    s.PazaryeriSiparisleri_OdemeDurumu AS odeme_durumu
             FROM sayfa x
             INNER JOIN dbo.PazaryeriSiparisleri s ON s.PazaryeriSiparisleri_id = x.id
             LEFT JOIN dbo.EntegrasyonKanallari k ON k.EntegrasyonKanallari_id = s.PazaryeriSiparisleri_EntegrasyonKanallari_id
             LEFT JOIN dbo.tanim_Pazaryerleri p ON p.Pazaryerleri_id = s.PazaryeriSiparisleri_Pazaryerleri_id
             LEFT JOIN dbo.Firmalar f ON f.firma_id = k.EntegrasyonKanallari_Firmalar_id
             LEFT JOIN dbo.Faturalar fa ON fa.Faturalar_id = s.PazaryeriSiparisleri_Faturalar_id
             ORDER BY x.t DESC, x.id DESC",
            $p
        );
        $siparisler = array_map(static function ($s) {
            $s = PortalMcpYardimci::sayilar($s, ['tutar']);
            $s['siparis_id'] = (int)$s['siparis_id'];
            $s['fatura_iptal'] = (bool)$s['fatura_iptal'];
            return $s;
        }, $satirlar);

        return [
            'aralik'      => ['baslangic' => $bas, 'bitis' => $bit ? substr($bit, 0, 10) : date('Y-m-d')],
            'toplam_adet' => $toplam,
            'ciro'        => $ciro,
            'donen_adet'  => count($siparisler),
            'eksik'       => $toplam > count($siparisler),
            'durum_ozeti' => $ozet,
            'siparisler'  => $siparisler,
        ];
    }
}

class McpSiparisDetay extends McpArac
{
    public function ad(): string
    {
        return 'siparis_detay';
    }

    public function sema(): array
    {
        return ['ozellik' => [
            'siparis_id' => ['type' => 'integer', 'description' => 'siparis_ara > siparis_id'],
            'siparis_no' => ['type' => 'string', 'description' => 'siparis_id yerine pazaryeri siparis numarasi'],
        ]];
    }

    public function calistir(array $arg, McpCagri $c): array
    {
        $kanallar = PortalMcpPazaryeri::kanallar($c);
        $w = 's.PazaryeriSiparisleri_EntegrasyonKanallari_id IN (' . PortalMcpPazaryeri::inListe($kanallar) . ') AND s.PazaryeriSiparisleri_Durum = 1';
        if (!empty($arg['siparis_id'])) {
            $w .= ' AND s.PazaryeriSiparisleri_id = ?';
            $p = [(int)$arg['siparis_id']];
        } elseif (!empty($arg['siparis_no'])) {
            $w .= ' AND (s.PazaryeriSiparisleri_SiparisNo = ? OR s.PazaryeriSiparisleri_PaketNo = ?)';
            $p = [trim((string)$arg['siparis_no']), trim((string)$arg['siparis_no'])];
        } else {
            throw new McpAracHata('siparis_id veya siparis_no verin.');
        }

        $siparisler = $c->db()->fetchAll(
            "SELECT TOP 10 s.PazaryeriSiparisleri_id AS siparis_id, p.Pazaryerleri_Ad AS pazaryeri, k.EntegrasyonKanallari_Ad AS kanal,
                    f.firma_adi AS firma, s.PazaryeriSiparisleri_SiparisNo AS siparis_no, s.PazaryeriSiparisleri_PaketNo AS paket_no,
                    s.PazaryeriSiparisleri_DurumKod AS durum, s.PazaryeriSiparisleri_HamDurum AS pazaryeri_durumu,
                    CONVERT(VARCHAR(19), s.PazaryeriSiparisleri_SiparisTarihi, 120) AS tarih,
                    CONVERT(VARCHAR(19), s.PazaryeriSiparisleri_TerminTarihi, 120) AS termin,
                    s.PazaryeriSiparisleri_MusteriAdi AS musteri, s.PazaryeriSiparisleri_Il AS il, s.PazaryeriSiparisleri_Ilce AS ilce,
                    CASE WHEN LEN(LTRIM(RTRIM(ISNULL(s.PazaryeriSiparisleri_VergiNo, '')))) = 10 THEN 'kurumsal' ELSE 'bireysel' END AS alici_tipi,
                    s.PazaryeriSiparisleri_ToplamTutar AS tutar, s.PazaryeriSiparisleri_ParaBirimi AS para_birimi,
                    s.PazaryeriSiparisleri_KargoFirmasi AS kargo, s.PazaryeriSiparisleri_KargoTakipNo AS takip_no, s.PazaryeriSiparisleri_Desi AS desi,
                    s.PazaryeriSiparisleri_OdemeDurumu AS odeme_durumu, CONVERT(VARCHAR(10), s.PazaryeriSiparisleri_OdemeTarihi, 23) AS odeme_tarihi,
                    s.PazaryeriSiparisleri_OdenenTutar AS odenen_tutar,
                    fa.Faturalar_id AS fatura_id, fa.Faturalar_FaturaNo AS fatura_no, fa.Faturalar_Tur AS fatura_tur,
                    fa.Faturalar_KesimDurumu AS fatura_kesim, CAST(ISNULL(fa.Faturalar_IptalDurumu, 0) AS INT) AS fatura_iptal,
                    CONVERT(VARCHAR(19), s.PazaryeriSiparisleri_FaturaBildirimTarihi, 120) AS fatura_bildirim,
                    s.PazaryeriSiparisleri_FaturaBildirimHata AS fatura_bildirim_hata
             FROM dbo.PazaryeriSiparisleri s
             LEFT JOIN dbo.EntegrasyonKanallari k ON k.EntegrasyonKanallari_id = s.PazaryeriSiparisleri_EntegrasyonKanallari_id
             LEFT JOIN dbo.tanim_Pazaryerleri p ON p.Pazaryerleri_id = s.PazaryeriSiparisleri_Pazaryerleri_id
             LEFT JOIN dbo.Firmalar f ON f.firma_id = k.EntegrasyonKanallari_Firmalar_id
             LEFT JOIN dbo.Faturalar fa ON fa.Faturalar_id = s.PazaryeriSiparisleri_Faturalar_id
             WHERE {$w}
             ORDER BY s.PazaryeriSiparisleri_id DESC",
            $p
        );
        if (!$siparisler) {
            throw new McpAracHata('Siparis bulunamadi veya gorme yetkiniz yok.');
        }

        foreach ($siparisler as &$s) {
            $s = PortalMcpYardimci::sayilar($s, ['tutar', 'desi', 'odenen_tutar']);
            $s['fatura_iptal'] = (bool)$s['fatura_iptal'];
            $s['kalemler'] = array_map(
                static fn($k) => PortalMcpYardimci::sayilar($k, ['birim_fiyat', 'toplam', 'indirim', 'kdv_oran', 'komisyon_oran', 'komisyon']),
                $c->db()->fetchAll(
                    "SELECT kl.PazaryeriSiparisKalemleri_UrunAdi AS urun, kl.PazaryeriSiparisKalemleri_Barkod AS barkod,
                            kl.PazaryeriSiparisKalemleri_StokKodu AS stok_kodu, kl.PazaryeriSiparisKalemleri_Miktar AS miktar,
                            kl.PazaryeriSiparisKalemleri_BirimFiyat AS birim_fiyat, kl.PazaryeriSiparisKalemleri_ToplamTutar AS toplam,
                            kl.PazaryeriSiparisKalemleri_IndirimTutar AS indirim, kl.PazaryeriSiparisKalemleri_KdvOran AS kdv_oran,
                            kl.PazaryeriSiparisKalemleri_KomisyonOran AS komisyon_oran, kl.PazaryeriSiparisKalemleri_KomisyonTutar AS komisyon,
                            kl.PazaryeriSiparisKalemleri_HamDurum AS durum, u.urun_hizmet_adi AS eslesen_urun
                     FROM dbo.PazaryeriSiparisKalemleri kl
                     LEFT JOIN dbo.Urun_Hizmet u ON u.urun_hizmet_id = kl.PazaryeriSiparisKalemleri_Urun_Hizmet_id
                     WHERE kl.PazaryeriSiparisKalemleri_PazaryeriSiparisleri_id = ? AND kl.PazaryeriSiparisKalemleri_Durum = 1
                     ORDER BY kl.PazaryeriSiparisKalemleri_id",
                    [(int)$s['siparis_id']]
                )
            );
        }
        unset($s);

        return count($siparisler) === 1 ? $siparisler[0] : ['eslesen' => count($siparisler), 'siparisler' => $siparisler];
    }

    public function kayitRef(array $arg, array $sonuc): ?string
    {
        return isset($sonuc['siparis_id']) ? 'siparis:' . $sonuc['siparis_id'] : null;
    }
}

class McpIadeAra extends McpArac
{
    public function ad(): string
    {
        return 'iade_ara';
    }

    public function sema(): array
    {
        return ['ozellik' => [
            'ifade'     => ['type' => 'string', 'description' => 'Siparis no, paket no, musteri adi veya iade sebebi'],
            'pazaryeri' => ['type' => 'string'],
            'durum'     => ['type' => 'string', 'description' => 'acik, onaylandi, reddedildi ...'],
            'baslangic' => ['type' => 'string', 'description' => 'Iade tarihi. Verilmezse son 30 gun'],
            'bitis'     => ['type' => 'string'],
            'limit'     => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'description' => 'Varsayilan 50'],
        ]];
    }

    public function calistir(array $arg, McpCagri $c): array
    {
        $kanallar = PortalMcpPazaryeri::kanallar($c, null, PortalMcpPazaryeri::pazaryeriId($c, $arg['pazaryeri'] ?? null));
        $bas = substr(self::tarihCoz($arg['baslangic'] ?? null) ?? date('Y-m-d', strtotime('-30 days')), 0, 10);
        $bit = self::tarihCoz($arg['bitis'] ?? null);
        $w = 'i.PazaryeriIadeler_EntegrasyonKanallari_id IN (' . PortalMcpPazaryeri::inListe($kanallar) . ')
              AND i.PazaryeriIadeler_Durum = 1 AND i.PazaryeriIadeler_IadeTarihi >= ?';
        $p = [$bas];
        if ($bit) {
            $w .= ' AND i.PazaryeriIadeler_IadeTarihi < DATEADD(DAY, 1, CAST(? AS DATE))';
            $p[] = substr($bit, 0, 10);
        }
        if (($ifade = trim((string)($arg['ifade'] ?? ''))) !== '') {
            $w .= ' AND (i.PazaryeriIadeler_SiparisNo LIKE ? OR i.PazaryeriIadeler_PaketNo LIKE ? OR i.PazaryeriIadeler_MusteriAdi LIKE ? OR i.PazaryeriIadeler_Sebep LIKE ?)';
            array_push($p, "%{$ifade}%", "%{$ifade}%", "%{$ifade}%", "%{$ifade}%");
        }
        if (!empty($arg['durum'])) {
            $w .= ' AND i.PazaryeriIadeler_DurumKod = ?';
            $p[] = strtolower(trim((string)$arg['durum']));
        }
        $from = "FROM dbo.PazaryeriIadeler i WHERE {$w}";
        $ozet = array_map(static fn($o) => ['adet' => (int)$o['adet']] + PortalMcpYardimci::sayilar($o, ['tutar']), $c->db()->fetchAll(
            "SELECT ISNULL(i.PazaryeriIadeler_DurumKod, 'diger') AS durum, COUNT(*) AS adet, SUM(ISNULL(i.PazaryeriIadeler_Tutar, 0)) AS tutar
             {$from} GROUP BY ISNULL(i.PazaryeriIadeler_DurumKod, 'diger')",
            $p
        ));
        $limit = self::limit($arg, 50, 500);
        $iadeler = array_map(static fn($s) => PortalMcpYardimci::sayilar($s, ['tutar']), $c->db()->fetchAll(
            "SELECT TOP ({$limit}) i.PazaryeriIadeler_id AS iade_id, CONVERT(VARCHAR(19), i.PazaryeriIadeler_IadeTarihi, 120) AS tarih,
                    p.Pazaryerleri_Ad AS pazaryeri, k.EntegrasyonKanallari_Ad AS kanal,
                    i.PazaryeriIadeler_SiparisNo AS siparis_no, i.PazaryeriIadeler_PaketNo AS paket_no,
                    i.PazaryeriIadeler_DurumKod AS durum, i.PazaryeriIadeler_Sebep AS sebep, LEFT(i.PazaryeriIadeler_Aciklama, 300) AS aciklama,
                    i.PazaryeriIadeler_MusteriAdi AS musteri, i.PazaryeriIadeler_Tutar AS tutar, i.PazaryeriIadeler_Urunler AS urunler
             FROM dbo.PazaryeriIadeler i
             LEFT JOIN dbo.EntegrasyonKanallari k ON k.EntegrasyonKanallari_id = i.PazaryeriIadeler_EntegrasyonKanallari_id
             LEFT JOIN dbo.tanim_Pazaryerleri p ON p.Pazaryerleri_id = i.PazaryeriIadeler_Pazaryerleri_id
             WHERE {$w}
             ORDER BY i.PazaryeriIadeler_IadeTarihi DESC, i.PazaryeriIadeler_id DESC",
            $p
        ));
        foreach ($iadeler as &$i) {
            $u = json_decode((string)$i['urunler'], true);
            $i['urunler'] = is_array($u) ? $u : null;
        }
        unset($i);
        $toplam = array_sum(array_column($ozet, 'adet'));

        return [
            'aralik'      => ['baslangic' => $bas, 'bitis' => $bit ? substr($bit, 0, 10) : date('Y-m-d')],
            'toplam_adet' => $toplam,
            'donen_adet'  => count($iadeler),
            'eksik'       => $toplam > count($iadeler),
            'durum_ozeti' => $ozet,
            'iadeler'     => $iadeler,
        ];
    }
}

class McpPazaryeriLog extends McpArac
{
    public function ad(): string
    {
        return 'pazaryeri_log';
    }

    public function sema(): array
    {
        return ['ozellik' => [
            'saat'      => ['type' => 'integer', 'minimum' => 1, 'maximum' => 168, 'description' => 'Geriye donuk saat (varsayilan 24)'],
            'pazaryeri' => ['type' => 'string'],
            'sadece_hata' => ['type' => 'boolean', 'description' => 'Varsayilan true'],
            'ifade'     => ['type' => 'string', 'description' => 'Islem tipi veya hata mesajinda arama'],
            'limit'     => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => 'Varsayilan 30'],
        ]];
    }

    public function calistir(array $arg, McpCagri $c): array
    {
        require_once __DIR__ . '/../PazaryeriApi.php';
        // pazaryeri-loglar.php: pasif kanallar da dahil, pasif firma hariç
        $kanallar = PortalMcpPazaryeri::kanallar($c, null, PortalMcpPazaryeri::pazaryeriId($c, $arg['pazaryeri'] ?? null));
        $saat = max(1, min(168, (int)($arg['saat'] ?? 24)));
        $w = 'l.EntegrasyonLoglari_Kaynak = ? AND l.EntegrasyonLoglari_EntegrasyonKanallari_id IN (' . PortalMcpPazaryeri::inListe($kanallar) . ')
              AND l.EntegrasyonLoglari_OlusturmaTarihi >= DATEADD(HOUR, -?, GETDATE())';
        $p = [PazaryeriApi::LOG_KAYNAK, $saat];

        $ozet = array_map(static function ($o) {
            foreach (['istek', 'hata', 'ort_ms'] as $a) {
                $o[$a] = $o[$a] === null ? null : (int)$o[$a];
            }
            return $o;
        }, $c->db()->fetchAll(
            "SELECT k.EntegrasyonKanallari_Ad AS kanal, l.EntegrasyonLoglari_IslemTipi AS islem, COUNT(*) AS istek,
                    SUM(CASE WHEN l.EntegrasyonLoglari_BasariliMi = 0 THEN 1 ELSE 0 END) AS hata,
                    AVG(l.EntegrasyonLoglari_SureMs) AS ort_ms,
                    CONVERT(VARCHAR(19), MAX(l.EntegrasyonLoglari_OlusturmaTarihi), 120) AS son
             FROM EntegrasyonLoglari l
             LEFT JOIN EntegrasyonKanallari k ON k.EntegrasyonKanallari_id = l.EntegrasyonLoglari_EntegrasyonKanallari_id
             WHERE {$w}
             GROUP BY k.EntegrasyonKanallari_Ad, l.EntegrasyonLoglari_IslemTipi
             ORDER BY SUM(CASE WHEN l.EntegrasyonLoglari_BasariliMi = 0 THEN 1 ELSE 0 END) DESC, COUNT(*) DESC",
            $p
        ));

        if ($arg['sadece_hata'] ?? true) {
            $w .= ' AND l.EntegrasyonLoglari_BasariliMi = 0';
        }
        if (($ifade = trim((string)($arg['ifade'] ?? ''))) !== '') {
            $w .= ' AND (l.EntegrasyonLoglari_IslemTipi LIKE ? OR l.EntegrasyonLoglari_HataMesaji LIKE ?)';
            array_push($p, "%{$ifade}%", "%{$ifade}%");
        }
        $limit = max(1, min(200, (int)($arg['limit'] ?? 30)));
        $kayitlar = array_map(static function ($s) {
            $s['hedef'] = PortalMcpPazaryeri::maskele($s['hedef']);
            $s['hata'] = PortalMcpPazaryeri::maskele($s['hata']);
            $s['basarili'] = (bool)$s['basarili'];
            return $s;
        }, $c->db()->fetchAll(
            "SELECT TOP ({$limit}) CONVERT(VARCHAR(19), l.EntegrasyonLoglari_OlusturmaTarihi, 120) AS tarih,
                    k.EntegrasyonKanallari_Ad AS kanal, l.EntegrasyonLoglari_IslemTipi AS islem, LEFT(l.EntegrasyonLoglari_Hedef, 300) AS hedef,
                    l.EntegrasyonLoglari_HttpKod AS http_kod, l.EntegrasyonLoglari_SureMs AS sure_ms,
                    CAST(l.EntegrasyonLoglari_BasariliMi AS INT) AS basarili,
                    LEFT(COALESCE(l.EntegrasyonLoglari_HataMesaji, l.EntegrasyonLoglari_Cevap, ''), 400) AS hata
             FROM EntegrasyonLoglari l
             LEFT JOIN EntegrasyonKanallari k ON k.EntegrasyonKanallari_id = l.EntegrasyonLoglari_EntegrasyonKanallari_id
             WHERE {$w}
             ORDER BY l.EntegrasyonLoglari_id DESC",
            $p
        ));

        return ['saat' => $saat, 'islem_ozeti' => $ozet, 'kayitlar' => $kayitlar];
    }
}

class McpKargoTakip extends McpArac
{
    public function ad(): string
    {
        return 'kargo_takip';
    }

    public function sema(): array
    {
        return ['ozellik' => [
            'ifade'     => ['type' => 'string', 'description' => 'Takip no, irsaliye no, entegrasyon kodu, alici veya gonderici'],
            'yon'       => ['type' => 'string', 'enum' => ['GIDEN', 'GELEN'], 'description' => 'Varsayilan GIDEN'],
            'teslim'    => ['type' => 'boolean', 'description' => 'true: teslim edilenler, false: yoldakiler'],
            'baslangic' => ['type' => 'string', 'description' => 'Cikis tarihi. Verilmezse son 30 gun'],
            'bitis'     => ['type' => 'string'],
            'limit'     => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'description' => 'Varsayilan 50'],
        ]];
    }

    public function calistir(array $arg, McpCagri $c): array
    {
        $yon = ($arg['yon'] ?? 'GIDEN') === 'GELEN' ? 'GELEN' : 'GIDEN';
        $bas = substr(self::tarihCoz($arg['baslangic'] ?? null) ?? date('Y-m-d', strtotime('-30 days')), 0, 10);
        $bit = self::tarihCoz($arg['bitis'] ?? null);
        // Henüz çıkış tarihi olmayan (Aras'a teslim edilmemiş) portal kayıtları oluşturma tarihiyle süzülür
        $w = "g.kargo_gonderiler_Durum = 1 AND g.kargo_gonderiler_Yon = ?
              AND (g.kargo_gonderiler_CikisTarihi >= ? OR (g.kargo_gonderiler_CikisTarihi IS NULL AND g.kargo_gonderiler_OlusturmaTarihi >= ?))";
        $p = [$yon, $bas, $bas];
        if ($bit) {
            $w .= ' AND ISNULL(g.kargo_gonderiler_CikisTarihi, g.kargo_gonderiler_OlusturmaTarihi) < DATEADD(DAY, 1, CAST(? AS DATE))';
            $p[] = substr($bit, 0, 10);
        }
        if (isset($arg['teslim'])) {
            $w .= ' AND ISNULL(d.kargo_durumlari_TeslimMi, 0) = ?';
            $p[] = $arg['teslim'] ? 1 : 0;
        }
        if (($ifade = trim((string)($arg['ifade'] ?? ''))) !== '') {
            $w .= ' AND (g.kargo_gonderiler_TakipNo LIKE ? OR g.kargo_gonderiler_IrsaliyeNo LIKE ? OR g.kargo_gonderiler_EntegrasyonKodu LIKE ?
                    OR g.kargo_gonderiler_Alici LIKE ? OR g.kargo_gonderiler_Gonderici LIKE ?)';
            array_push($p, "%{$ifade}%", "%{$ifade}%", "%{$ifade}%", "%{$ifade}%", "%{$ifade}%");
        }
        $from = "FROM kargo_gonderiler g
                 LEFT JOIN kargo_durumlari d ON d.kargo_durumlari_Kod = g.kargo_gonderiler_DurumKodu
                 WHERE {$w}";
        $ozet = $c->db()->fetchOne(
            "SELECT COUNT(*) AS toplam, SUM(CASE WHEN ISNULL(d.kargo_durumlari_TeslimMi, 0) = 1 THEN 1 ELSE 0 END) AS teslim,
                    SUM(CASE WHEN g.kargo_gonderiler_TakipNo IS NULL THEN 1 ELSE 0 END) AS takip_no_bekleyen,
                    CONVERT(VARCHAR(19), MAX(g.kargo_gonderiler_SonSenkron), 120) AS son_senkron
             {$from}",
            $p
        );
        $limit = self::limit($arg, 50, 500);
        $gonderiler = array_map(static fn($s) => PortalMcpYardimci::sayilar($s, ['tutar', 'tahsilat', 'desi']), $c->db()->fetchAll(
            "SELECT TOP ({$limit}) g.kargo_gonderiler_id AS gonderi_id, CONVERT(VARCHAR(19), g.kargo_gonderiler_CikisTarihi, 120) AS cikis,
                    g.kargo_gonderiler_TakipNo AS takip_no, g.kargo_gonderiler_EntegrasyonKodu AS entegrasyon_kodu, g.kargo_gonderiler_Kaynak AS kaynak,
                    g.kargo_gonderiler_Gonderici AS gonderici, g.kargo_gonderiler_Alici AS alici, g.kargo_gonderiler_AliciIl AS alici_il,
                    g.kargo_gonderiler_CikisSube AS cikis_sube, g.kargo_gonderiler_VarisSube AS varis_sube,
                    g.kargo_gonderiler_Adet AS adet, g.kargo_gonderiler_Desi AS desi, g.kargo_gonderiler_Tutar AS tutar,
                    g.kargo_gonderiler_OdemeTipi AS odeme_tipi, g.kargo_gonderiler_TahsilatTutari AS tahsilat,
                    ISNULL(d.kargo_durumlari_Ad, g.kargo_gonderiler_DurumMetni) AS durum,
                    CAST(ISNULL(d.kargo_durumlari_TeslimMi, 0) AS INT) AS teslim_edildi,
                    g.kargo_gonderiler_TeslimAlan AS teslim_alan, CONVERT(VARCHAR(19), g.kargo_gonderiler_TeslimTarihi, 120) AS teslim_tarihi
             {$from}
             ORDER BY ISNULL(g.kargo_gonderiler_CikisTarihi, g.kargo_gonderiler_OlusturmaTarihi) DESC, g.kargo_gonderiler_id DESC",
            $p
        ));
        foreach ($gonderiler as &$g) {
            $g['teslim_edildi'] = (bool)$g['teslim_edildi'];
        }
        unset($g);

        return [
            'yon'    => $yon,
            'aralik' => ['baslangic' => $bas, 'bitis' => $bit ? substr($bit, 0, 10) : date('Y-m-d')],
            'ozet'   => [
                'toplam'            => (int)($ozet['toplam'] ?? 0),
                'teslim'            => (int)($ozet['teslim'] ?? 0),
                'yolda'             => (int)($ozet['toplam'] ?? 0) - (int)($ozet['teslim'] ?? 0),
                'takip_no_bekleyen' => (int)($ozet['takip_no_bekleyen'] ?? 0),
                'son_senkron'       => $ozet['son_senkron'] ?? null,
            ],
            'gonderiler' => $gonderiler,
        ];
    }
}
