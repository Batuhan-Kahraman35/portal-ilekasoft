<?php
/**
 * Portal MCP araçları için ortak yardımcılar
 */

final class PortalMcpYardimci
{
    /**
     * Sayfanın firma_gor kısıtı → [' AND kolon = ?', [firma_id]] / [' AND 1 = 0', []] / ['', []]
     * Panel sayfalarıyla aynı kural: PageAuth::firmaKisiti (şubenin firması, yoksa kullanıcının firması).
     */
    public static function firmaKosulu(McpCagri $c, string $kolon, ?array $yetki = null): array
    {
        $kisit = PageAuth::firmaKisiti($yetki ?? $c->yetki, $c->kullaniciId());
        return PageAuth::firmaKisitSql($kisit, $kolon);
    }

    /** Başka bir panel sayfasının yetkisi (ör. fatura_ara için gelen-faturalar.php) */
    public static function sayfaYetkisi(McpCagri $c, string $sayfa): array
    {
        return $c->baglam->sayfaYetkisi($c->kullanici, $sayfa);
    }

    /** 11 haneli TC kimlik no maskelenir, 10 haneli VKN olduğu gibi kalır */
    public static function vknTc(?string $deger): ?string
    {
        $d = trim((string)$deger);
        return strlen($d) === 11 && ctype_digit($d) ? McpArac::tcMaskele($d) : ($d !== '' ? $d : null);
    }

    /** Tutar/sayı alanlarını float'a çevirir (sqlsrv decimal'i metin döner) */
    public static function sayilar(array $satir, array $alanlar): array
    {
        foreach ($alanlar as $a) {
            if (array_key_exists($a, $satir) && $satir[$a] !== null && $satir[$a] !== '') {
                $satir[$a] = round((float)$satir[$a], 2);
            }
        }
        return $satir;
    }

    public static function panelLinki(McpCagri $c, string $yol): string
    {
        return $c->baglam->tabanUrl() . '/admin/' . ltrim($yol, '/');
    }
}
