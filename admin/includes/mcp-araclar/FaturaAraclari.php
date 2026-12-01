<?php
/**
 * Fatura araçları (salt okuma)
 *   fatura_ara    → giden-faturalar.php (gelen faturalar için gelen-faturalar.php yetkisi ayrıca kontrol edilir)
 *   fatura_detay  → giden-faturalar.php (aynı kural)
 *
 * Panelle aynı kapsam: yalnız ÖRNEK HOLDİNG entegrasyon kanallarının faturaları, Faturalar_Durum = 1.
 * Sayfada firma_gor açıksa kanalın firmasıyla kısıtlanır.
 */

final class PortalMcpFatura
{
    public const ENTEGRASYON = 'ÖRNEK HOLDİNG';
    public const SAYFA = ['GIDEN' => 'giden-faturalar.php', 'GELEN' => 'gelen-faturalar.php'];

    /**
     * Kullanıcının görebildiği yönler ve her yön için WHERE parçası
     * @return array [yon => [sql, params]]
     */
    public static function yonKosullari(McpCagri $c, ?string $istenen = null): array
    {
        $sonuc = [];
        foreach (self::SAYFA as $yon => $sayfa) {
            if ($istenen !== null && $istenen !== $yon) {
                continue;
            }
            $y = PortalMcpYardimci::sayfaYetkisi($c, $sayfa);
            if (empty($y['has_access']) || empty($y['can_view'])) {
                continue;
            }
            [$kisitSql, $kp] = PortalMcpYardimci::firmaKosulu($c, 'k.EntegrasyonKanallari_Firmalar_id', $y);
            $sonuc[$yon] = ["(f.Faturalar_Yon = ?{$kisitSql})", array_merge([$yon], $kp)];
        }
        if (!$sonuc) {
            throw new McpAracHata($istenen ? "{$istenen} faturalari gorme yetkiniz yok." : 'Fatura gorme yetkiniz yok.');
        }
        return $sonuc;
    }

    /** Yön koşullarını OR ile birleştirir + entegrasyon kapsamı */
    public static function kapsam(McpCagri $c, ?string $yon = null): array
    {
        $kosullar = self::yonKosullari($c, $yon);
        $sql = "f.Faturalar_Durum = 1 AND e.Entegrasyonlar_Ad = ? AND ("
            . implode(' OR ', array_column($kosullar, 0)) . ')';
        $p = [self::ENTEGRASYON];
        foreach ($kosullar as $k) {
            $p = array_merge($p, $k[1]);
        }
        return [$sql, $p];
    }

    public const FROM = "FROM Faturalar f
        INNER JOIN EntegrasyonKanallari k ON k.EntegrasyonKanallari_id = f.Faturalar_EntegrasyonKanallari_id
        INNER JOIN Entegrasyonlar e ON e.Entegrasyonlar_id = k.EntegrasyonKanallari_Entegrasyonlar_id
        LEFT JOIN Firmalar fi ON fi.firma_id = k.EntegrasyonKanallari_Firmalar_id
        LEFT JOIN Cari c ON c.cari_id = f.Faturalar_Cari_id";
}

class McpFaturaAra extends McpArac
{
    public function ad(): string
    {
        return 'fatura_ara';
    }

    public function sema(): array
    {
        return ['ozellik' => [
            'yon'       => ['type' => 'string', 'enum' => ['GIDEN', 'GELEN'], 'description' => 'Verilmezse yetkili oldugunuz iki yon'],
            'ifade'     => ['type' => 'string', 'description' => 'Fatura no, cari unvan, VKN/TCKN veya ETTN icinde arama'],
            'tur'       => ['type' => 'string', 'enum' => ['EFATURA', 'EARSIV']],
            'baslangic' => ['type' => 'string', 'description' => 'Fatura tarihi alt siniri (YYYY-MM-DD veya GG.AA.YYYY)'],
            'bitis'     => ['type' => 'string', 'description' => 'Fatura tarihi ust siniri (dahil)'],
            'iptal'     => ['type' => 'string', 'enum' => ['GECERLI', 'IPTAL'], 'description' => 'Verilmezse ikisi de'],
            'gib_durum' => ['type' => 'string', 'description' => 'GIB durum metni (tam eslesme)'],
            'cari_id'   => ['type' => 'integer'],
            'min_tutar' => ['type' => 'number', 'description' => 'Odenecek tutar alt siniri'],
            'max_tutar' => ['type' => 'number', 'description' => 'Odenecek tutar ust siniri'],
            'limit'     => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'description' => 'Varsayilan 50'],
        ]];
    }

    public function calistir(array $arg, McpCagri $c): array
    {
        [$w, $p] = PortalMcpFatura::kapsam($c, $arg['yon'] ?? null);

        if (($ifade = trim((string)($arg['ifade'] ?? ''))) !== '') {
            $w .= " AND (f.Faturalar_FaturaNo LIKE ? OR f.Faturalar_CariUnvan LIKE ? OR f.Faturalar_CariVKN LIKE ? OR f.Faturalar_ETTN LIKE ?)";
            array_push($p, "%{$ifade}%", "%{$ifade}%", "%{$ifade}%", "%{$ifade}%");
        }
        if (!empty($arg['tur'])) {
            $w .= " AND f.Faturalar_Tur = ?";
            $p[] = $arg['tur'];
        }
        if ($bas = self::tarihCoz($arg['baslangic'] ?? null)) {
            $w .= " AND f.Faturalar_Tarih >= ?";
            $p[] = substr($bas, 0, 10);
        }
        if ($bit = self::tarihCoz($arg['bitis'] ?? null)) {
            $w .= " AND f.Faturalar_Tarih <= ?";
            $p[] = substr($bit, 0, 10);
        }
        if (($arg['iptal'] ?? '') === 'IPTAL') {
            $w .= " AND f.Faturalar_IptalDurumu = 1";
        } elseif (($arg['iptal'] ?? '') === 'GECERLI') {
            $w .= " AND ISNULL(f.Faturalar_IptalDurumu, 0) = 0";
        }
        if (!empty($arg['gib_durum'])) {
            $w .= " AND f.Faturalar_GibDurum = ?";
            $p[] = (string)$arg['gib_durum'];
        }
        if (!empty($arg['cari_id'])) {
            $w .= " AND f.Faturalar_Cari_id = ?";
            $p[] = (int)$arg['cari_id'];
        }
        if (isset($arg['min_tutar'])) {
            $w .= " AND f.Faturalar_OdenecekTutar >= ?";
            $p[] = (float)$arg['min_tutar'];
        }
        if (isset($arg['max_tutar'])) {
            $w .= " AND f.Faturalar_OdenecekTutar <= ?";
            $p[] = (float)$arg['max_tutar'];
        }

        // Özet: tüm eşleşenler, iptaller tutara katılmaz
        $ozet = $c->db()->fetchAll(
            "SELECT f.Faturalar_Yon AS yon, ISNULL(f.Faturalar_ParaBirimi, 'TRY') AS para_birimi, COUNT(*) AS adet,
                    SUM(CASE WHEN f.Faturalar_IptalDurumu = 1 THEN 1 ELSE 0 END) AS iptal_adet,
                    SUM(CASE WHEN ISNULL(f.Faturalar_IptalDurumu, 0) = 0 THEN f.Faturalar_OdenecekTutar ELSE 0 END) AS toplam_tutar,
                    SUM(CASE WHEN ISNULL(f.Faturalar_IptalDurumu, 0) = 0 THEN f.Faturalar_VergiTutari ELSE 0 END) AS toplam_vergi
             " . PortalMcpFatura::FROM . " WHERE {$w}
             GROUP BY f.Faturalar_Yon, ISNULL(f.Faturalar_ParaBirimi, 'TRY')",
            $p
        );
        $toplamAdet = 0;
        foreach ($ozet as &$o) {
            $o = PortalMcpYardimci::sayilar($o, ['toplam_tutar', 'toplam_vergi']);
            $o['adet'] = (int)$o['adet'];
            $o['iptal_adet'] = (int)$o['iptal_adet'];
            $toplamAdet += $o['adet'];
        }
        unset($o);

        $limit = self::limit($arg, 50, 500);
        $satirlar = $c->db()->fetchAll(
            "SELECT TOP ({$limit}) f.Faturalar_id AS fatura_id, f.Faturalar_Yon AS yon, f.Faturalar_Tur AS tur,
                    f.Faturalar_FaturaNo AS fatura_no, CONVERT(VARCHAR(10), f.Faturalar_Tarih, 23) AS tarih,
                    f.Faturalar_CariUnvan AS cari_unvan, f.Faturalar_CariVKN AS cari_vkn, f.Faturalar_Cari_id AS cari_id,
                    f.Faturalar_OdenecekTutar AS tutar, f.Faturalar_VergiTutari AS vergi, ISNULL(f.Faturalar_ParaBirimi, 'TRY') AS para_birimi,
                    f.Faturalar_GibDurum AS gib_durum, CAST(ISNULL(f.Faturalar_IptalDurumu, 0) AS INT) AS iptal,
                    fi.firma_adi AS firma, k.EntegrasyonKanallari_Ad AS kanal, f.Faturalar_ETTN AS ettn
             " . PortalMcpFatura::FROM . " WHERE {$w}
             ORDER BY f.Faturalar_Tarih DESC, f.Faturalar_id DESC",
            $p
        );
        $faturalar = array_map(static function ($s) {
            $s = PortalMcpYardimci::sayilar($s, ['tutar', 'vergi']);
            $s['cari_vkn'] = PortalMcpYardimci::vknTc($s['cari_vkn']);
            $s['iptal'] = (bool)$s['iptal'];
            return $s;
        }, $satirlar);

        return [
            'toplam_adet' => $toplamAdet,
            'donen_adet'  => count($faturalar),
            'eksik'       => $toplamAdet > count($faturalar),
            'ozet'        => $ozet,
            'faturalar'   => $faturalar,
        ];
    }
}

class McpFaturaDetay extends McpArac
{
    public function ad(): string
    {
        return 'fatura_detay';
    }

    public function sema(): array
    {
        return ['ozellik' => [
            'fatura_id' => ['type' => 'integer', 'description' => 'fatura_ara > fatura_id'],
            'fatura_no' => ['type' => 'string', 'description' => 'fatura_id yerine fatura numarasi'],
            'ettn'      => ['type' => 'string', 'description' => 'fatura_id yerine ETTN'],
            'pdf'       => ['type' => 'boolean', 'description' => 'true: fatura goruntusu PDF olarak da doner (OrnekHolding servisinden)'],
        ]];
    }

    public function calistir(array $arg, McpCagri $c): array
    {
        [$w, $p] = PortalMcpFatura::kapsam($c);
        if (!empty($arg['fatura_id'])) {
            $w .= " AND f.Faturalar_id = ?";
            $p[] = (int)$arg['fatura_id'];
        } elseif (!empty($arg['ettn'])) {
            $w .= " AND f.Faturalar_ETTN = ?";
            $p[] = trim((string)$arg['ettn']);
        } elseif (!empty($arg['fatura_no'])) {
            $w .= " AND f.Faturalar_FaturaNo = ?";
            $p[] = trim((string)$arg['fatura_no']);
        } else {
            throw new McpAracHata('fatura_id, fatura_no veya ettn verin.');
        }

        $f = $c->db()->fetchOne(
            "SELECT TOP 1 f.Faturalar_id AS fatura_id, f.Faturalar_Yon AS yon, f.Faturalar_Tur AS tur, f.Faturalar_Senaryo AS senaryo,
                    f.Faturalar_FaturaTipi AS fatura_tipi, f.Faturalar_FaturaNo AS fatura_no, f.Faturalar_ETTN AS ettn,
                    CONVERT(VARCHAR(10), f.Faturalar_Tarih, 23) AS tarih,
                    f.Faturalar_CariUnvan AS cari_unvan, f.Faturalar_CariVKN AS cari_vkn, f.Faturalar_CariVergiDairesi AS cari_vergi_dairesi,
                    f.Faturalar_Cari_id AS cari_id, c.cari_adi AS cari_kart,
                    f.Faturalar_MalHizmetTutari AS mal_hizmet_tutari, f.Faturalar_IndirimTutari AS indirim,
                    f.Faturalar_VergiTutari AS vergi, f.Faturalar_OdenecekTutar AS odenecek_tutar,
                    ISNULL(f.Faturalar_ParaBirimi, 'TRY') AS para_birimi, f.Faturalar_DolarKur AS dolar_kur, f.Faturalar_EuroKur AS euro_kur,
                    f.Faturalar_GibDurum AS gib_durum, f.Faturalar_GibDurumKodu AS gib_durum_kodu, f.Faturalar_DurumAciklama AS durum_aciklama,
                    CAST(ISNULL(f.Faturalar_IptalDurumu, 0) AS INT) AS iptal, f.Faturalar_YanitAciklama AS yanit_aciklama,
                    f.Faturalar_Notlar AS notlar, fi.firma_adi AS firma, k.EntegrasyonKanallari_Ad AS kanal,
                    f.Faturalar_EntegrasyonKanallari_id AS kanal_id
             " . PortalMcpFatura::FROM . " WHERE {$w}
             ORDER BY f.Faturalar_id DESC",
            $p
        );
        if (!$f) {
            throw new McpAracHata('Fatura bulunamadi veya gorme yetkiniz yok.');
        }
        $f = PortalMcpYardimci::sayilar(self::satir($f), ['mal_hizmet_tutari', 'indirim', 'vergi', 'odenecek_tutar', 'dolar_kur', 'euro_kur']);
        $f['cari_vkn'] = PortalMcpYardimci::vknTc($f['cari_vkn']);
        $f['iptal'] = (bool)$f['iptal'];

        $kalemler = array_map(
            static fn($k) => PortalMcpYardimci::sayilar($k, ['miktar', 'birim_fiyat', 'indirim_orani', 'indirim_tutari', 'kdv_orani', 'kdv_tutari', 'toplam']),
            $c->db()->fetchAll(
                "SELECT FaturaKalemleri_SiraNo AS sira, FaturaKalemleri_UrunAdi AS urun, FaturaKalemleri_Aciklama AS aciklama,
                        FaturaKalemleri_Miktar AS miktar, FaturaKalemleri_Birim AS birim, FaturaKalemleri_BirimFiyati AS birim_fiyat,
                        FaturaKalemleri_IndirimOrani AS indirim_orani, FaturaKalemleri_IndirimTutari AS indirim_tutari,
                        FaturaKalemleri_KdvOrani AS kdv_orani, FaturaKalemleri_KdvTutari AS kdv_tutari, FaturaKalemleri_ToplamTutar AS toplam
                 FROM FaturaKalemleri
                 WHERE FaturaKalemleri_Faturalar_id = ? AND ISNULL(FaturaKalemleri_Durum, 1) = 1
                 ORDER BY FaturaKalemleri_SiraNo",
                [(int)$f['fatura_id']]
            )
        );

        $kanalId = (int)$f['kanal_id'];
        unset($f['kanal_id']);
        $sayfa = $f['yon'] === 'GELEN' ? 'gelen-faturalar' : 'giden-faturalar';
        $sonuc = $f + [
            'kalemler'  => $kalemler,
            'pdf_linki' => PortalMcpYardimci::panelLinki($c, "pages/{$sayfa}.php?action=pdf&id={$f['fatura_id']}"),
        ];

        if (empty($arg['pdf'])) {
            return $sonuc;
        }
        return ['__icerik' => [
            ['type' => 'text', 'text' => json_encode($sonuc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)],
            $this->pdf($c, $f, $kanalId),
        ]];
    }

    /** Örnek Holding'den fatura görüntüsü (panelin ?action=pdf akışıyla aynı) */
    private function pdf(McpCagri $c, array $f, int $kanalId): array
    {
        if (empty($f['ettn'])) {
            throw new McpAracHata('Faturanin ETTN bilgisi yok, PDF alinamaz.');
        }
        require_once __DIR__ . '/../OrnekHoldingApi.php';
        $kanal = null;
        foreach (OrnekHoldingApi::aktifKanallar($c->db()) as $k) {
            if ((int)$k['EntegrasyonKanallari_id'] === $kanalId) {
                $kanal = $k;
                break;
            }
        }
        if (!$kanal) {
            throw new McpAracHata('Faturanin firma kanali aktif degil, PDF alinamaz.');
        }
        $api = new OrnekHoldingApi($kanal, $c->kullaniciId());
        $r = $f['tur'] === 'EARSIV'
            ? $api->earsivPdf($f['ettn'])
            : $api->faturaPdf($f['ettn'], $f['yon'] === 'GIDEN' ? 'OUT' : 'IN');
        if (empty($r['success']) || empty($r['pdf'])) {
            throw new McpAracHata('PDF alinamadi: ' . ($r['message'] ?? 'bilinmeyen hata'));
        }
        $ad = preg_replace('/[^A-Za-z0-9_\-.]/', '_', $f['fatura_no'] ?: $f['ettn']) . '.pdf';
        return ['type' => 'resource', 'resource' => [
            'uri'      => 'fatura://' . $ad,
            'mimeType' => 'application/pdf',
            'blob'     => base64_encode($r['pdf']),
        ]];
    }

    public function kayitRef(array $arg, array $sonuc): ?string
    {
        return isset($sonuc['fatura_id']) ? 'fatura:' . $sonuc['fatura_id'] : null;
    }
}
