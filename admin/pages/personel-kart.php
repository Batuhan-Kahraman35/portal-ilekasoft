<?php
/**
 * Admin Panel - Personel Kartı (salt okunur 360° görünüm)
 */

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/PageAuth.php';
require_once __DIR__ . '/../includes/SmsSender.php';
requireAuth();

$user = Auth::user();
$db = Database::getInstance();

// Sayfa yetki kontrolü - Ana sayfanın yetkilerini kullan
$parentPageFile = 'personel-yonetimi.php';
$pagePermissions = PageAuth::checkPagePermissions(
    $user['kullanici_id'],
    $user['departman_id'],
    $parentPageFile
);

if (!$pagePermissions['has_access']) {
    PageAuth::accessDenied($pagePermissions['error'] ?? 'Bu sayfaya erişim yetkiniz bulunmamaktadır.');
}

// Maaş yalnız personel düzenleme yetkisi olanlara (yetkili grup) görünür
$maasGorur = !empty($pagePermissions['is_admin']) || !empty($pagePermissions['can_edit']);

// Banka ödemeleri: maaş yetkisi + banka hareketleri sayfasına erişim gerekir
$bankaPermissions = PageAuth::checkPagePermissions($user['kullanici_id'], $user['departman_id'], 'banka-hesap-hareketleri.php');
$bankaGorur = $maasGorur && !empty($bankaPermissions['has_access']);

// Banka sayfasıyla aynı firma kısıtı: firma_gor açıksa yalnız şubenin firmasının hesapları
$bankaFirmaKisitSql = '';
$bankaFirmaKisitParams = [];
if ($bankaGorur && empty($bankaPermissions['is_admin']) && !empty($bankaPermissions['can_view_firma'])) {
    $bankaFirma = $db->fetchOne("
        SELECT s.sube_firma_id
        FROM kullanicilar k
        LEFT JOIN Subeler s ON k.kullanici_sube_id = s.sube_id
        WHERE k.kullanici_id = ?
    ", [$user['kullanici_id']]);
    if (!empty($bankaFirma['sube_firma_id'])) {
        $bankaFirmaKisitSql = " AND bh.bankaHesap_firma_id = ?";
        $bankaFirmaKisitParams[] = (int)$bankaFirma['sube_firma_id'];
    } else {
        $bankaFirmaKisitSql = " AND 1 = 0";
    }
}

$kullaniciId = intval($_GET['id'] ?? $_POST['id'] ?? 0);
if ($kullaniciId <= 0) {
    header('Location: /admin/personel-yonetimi');
    exit;
}

// Firma kısıtı: kısıtlı kullanıcı yalnız kendi firmasının personelini görür
$kisitFirmaId = PageAuth::firmaKisiti($pagePermissions, $user['kullanici_id']);
if (!PageAuth::personelFirmadaMi($kisitFirmaId, $kullaniciId)) {
    PageAuth::accessDenied('Bu personeli görüntüleme yetkiniz bulunmamaktadır.');
}

/**
 * Seçilen ay (YYYY-MM) için başlangıç ve bitiş tarihini döner. 'tumu' tüm kayıtlar, geçersizse bu ay.
 */
function kartAyAraligi(?string $ay): array
{
    if ($ay === 'tumu') {
        return ['1900-01-01', '9999-12-30'];
    }
    if (!preg_match('/^\d{4}-\d{2}$/', (string)$ay)) {
        $ay = date('Y-m');
    }
    $bas = $ay . '-01';
    $bit = date('Y-m-t', strtotime($bas));
    return [$bas, $bit];
}

// AJAX İşlemleri
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json; charset=utf-8');

    try {
        $action = $_POST['action'];

        // InfoBox özetleri
        if ($action === 'ozet') {
            $yilBas = date('Y') . '-01-01';
            $yilBit = date('Y') . '-12-31';

            $yillikIzin = $db->fetchOne("
                SELECT COUNT(*) AS gun
                FROM Personel_Puantaj pp
                INNER JOIN tanim_izin_durumlari d ON pp.puantaj_izin_durum_id = d.izin_durum_id
                WHERE pp.puantaj_kullanici_id = ?
                  AND pp.puantaj_aktif = 1
                  AND pp.puantaj_tarih BETWEEN ? AND ?
                  AND UPPER(d.izin_durum_kod) = 'YILLIK_IZIN'
            ", [$kullaniciId, $yilBas, $yilBit]);

            // Kalan yıllık izin (hak ediş kademeleri: tanim_izin_hak_kademeleri)
            $izin = $db->fetchOne("
                SELECT izin_hak_edilen, izin_kullanilan, izin_planlanan, izin_duzeltme, izin_kalan,
                       CONVERT(VARCHAR(10), izin_sonraki_hak_tarihi, 120) AS izin_sonraki_hak_tarihi,
                       izin_sonraki_hak_gun
                FROM dbo.fn_Personel_YillikIzin(?, CAST(GETDATE() AS DATE))
            ", [$kullaniciId]);

            $bugunPdks = $db->fetchOne("
                SELECT TOP 1 tip, CONVERT(VARCHAR(5), zaman, 108) AS saat
                FROM Personel_GirisCikis
                WHERE kullanici_id = ?
                  AND zaman >= CAST(GETDATE() AS DATE)
                  AND zaman < DATEADD(DAY, 1, CAST(GETDATE() AS DATE))
                ORDER BY zaman DESC
            ", [$kullaniciId]);

            $zimmet = $db->fetchOne("
                SELECT COUNT(*) AS sayi FROM (
                    SELECT sh.urun_hizmet_id
                    FROM Stok_Hareket sh
                    WHERE sh.stok_hareket_belge_tipi = 'ZIMMET'
                      AND sh.stok_hareket_durum = 1
                      AND sh.stok_hareket_personel_id = ?
                    GROUP BY sh.urun_hizmet_id, ISNULL(sh.stok_hareket_seri_no, '')
                    HAVING SUM(CASE WHEN sh.stok_hareket_tipi = 1 THEN sh.stok_hareket_miktar ELSE -sh.stok_hareket_miktar END) > 0
                ) z
            ", [$kullaniciId]);

            echo json_encode([
                'success' => true,
                'yillik_izin' => (int)($yillikIzin['gun'] ?? 0),
                'izin' => $izin ?: null,
                'bugun_pdks' => $bugunPdks ?: null,
                'aktif_zimmet' => (int)($zimmet['sayi'] ?? 0),
            ]);
            exit;
        }

        // Puantaj / izin kayıtları (seçilen ay)
        if ($action === 'puantaj') {
            [$bas, $bit] = kartAyAraligi($_POST['ay'] ?? null);

            $kayitlar = $db->fetchAll("
                SELECT
                    CONVERT(VARCHAR(10), pp.puantaj_tarih, 120) AS tarih,
                    d.izin_durum_adi,
                    d.izin_durum_renk,
                    olusturan.kullanici_ad + ' ' + olusturan.kullanici_soyad AS olusturan_adi,
                    CONVERT(VARCHAR(16), pp.puantaj_olusturma_tarihi, 120) AS olusturma_tarihi
                FROM Personel_Puantaj pp
                LEFT JOIN tanim_izin_durumlari d ON pp.puantaj_izin_durum_id = d.izin_durum_id
                LEFT JOIN kullanicilar olusturan ON pp.puantaj_olusturan_kullanici_id = olusturan.kullanici_id
                WHERE pp.puantaj_kullanici_id = ?
                  AND pp.puantaj_aktif = 1
                  AND pp.puantaj_tarih BETWEEN ? AND ?
                ORDER BY pp.puantaj_tarih DESC
            ", [$kullaniciId, $bas, $bit]);

            $ozet = $db->fetchAll("
                SELECT d.izin_durum_adi, d.izin_durum_renk, COUNT(*) AS sayi
                FROM Personel_Puantaj pp
                INNER JOIN tanim_izin_durumlari d ON pp.puantaj_izin_durum_id = d.izin_durum_id
                WHERE pp.puantaj_kullanici_id = ?
                  AND pp.puantaj_aktif = 1
                  AND pp.puantaj_tarih BETWEEN ? AND ?
                GROUP BY d.izin_durum_adi, d.izin_durum_renk, d.izin_durum_sira_no
                ORDER BY d.izin_durum_sira_no
            ", [$kullaniciId, $bas, $bit]);

            echo json_encode(['success' => true, 'data' => $kayitlar, 'ozet' => $ozet]);
            exit;
        }

        // PDKS giriş-çıkış hareketleri (seçilen ay)
        if ($action === 'pdks') {
            [$bas, $bit] = kartAyAraligi($_POST['ay'] ?? null);

            $kayitlar = $db->fetchAll("
                SELECT
                    CONVERT(VARCHAR(19), g.zaman, 120) AS zaman,
                    g.tip,
                    s.sube_adi,
                    g.cihaz_modeli,
                    g.enlem,
                    g.boylam,
                    g.otomatik
                FROM Personel_GirisCikis g
                LEFT JOIN Subeler s ON g.sube_id = s.sube_id
                WHERE g.kullanici_id = ?
                  AND g.zaman >= ?
                  AND g.zaman < DATEADD(DAY, 1, CAST(? AS DATE))
                ORDER BY g.zaman DESC
            ", [$kullaniciId, $bas, $bit]);

            echo json_encode(['success' => true, 'data' => $kayitlar]);
            exit;
        }

        // Personelin telefonuna giden SMS'ler (seçilen ay)
        // Log'daki kullanıcı ID'si tutarsız (alıcı / gönderen / boş), eşleşme telefonla yapılır
        if ($action === 'sms') {
            [$bas, $bit] = kartAyAraligi($_POST['ay'] ?? null);

            $telKayit = $db->fetchOne("SELECT kullanici_telefon FROM kullanicilar WHERE kullanici_id = ?", [$kullaniciId]);
            $tel = ltrim(preg_replace('/\D/', '', (string)($telKayit['kullanici_telefon'] ?? '')), '0');
            if (strlen($tel) > 10 && str_starts_with($tel, '90')) {
                $tel = ltrim(substr($tel, 2), '0');
            }
            if (strlen($tel) > 10) {
                $tel = substr($tel, -10);
            }

            if (strlen($tel) !== 10) {
                echo json_encode(['success' => true, 'data' => [], 'uyari' => 'Personelin geçerli bir telefon numarası yok.']);
                exit;
            }

            $kayitlar = $db->fetchAll("
                SELECT
                    CONVERT(VARCHAR(19), l.EntegrasyonLoglari_OlusturmaTarihi, 120) AS tarih,
                    l.EntegrasyonLoglari_IslemTipi AS tip,
                    l.EntegrasyonLoglari_Istek AS mesaj,
                    l.EntegrasyonLoglari_BasariliMi AS basarili,
                    l.EntegrasyonLoglari_HataMesaji AS hata,
                    k.EntegrasyonKanallari_Ad AS kanal_adi
                FROM EntegrasyonLoglari l
                INNER JOIN EntegrasyonKanallari k ON l.EntegrasyonLoglari_EntegrasyonKanallari_id = k.EntegrasyonKanallari_id
                WHERE k.EntegrasyonKanallari_Entegrasyonlar_id = ?
                  AND l.EntegrasyonLoglari_Hedef IN (?, ?, ?)
                  AND l.EntegrasyonLoglari_OlusturmaTarihi >= ?
                  AND l.EntegrasyonLoglari_OlusturmaTarihi < DATEADD(DAY, 1, CAST(? AS DATE))
                ORDER BY l.EntegrasyonLoglari_OlusturmaTarihi DESC
            ", [ornek_sms_entegrasyon_id($db), $tel, '90' . $tel, '0' . $tel, $bas, $bit]);

            // Zimmet onay linklerindeki token gizlenir (sayfayı gören personel yerine onay veremesin)
            foreach ($kayitlar as &$k) {
                $k['mesaj'] = preg_replace('/([?&]t=)[^\s&"]+/', '$1********', (string)$k['mesaj']);
            }
            unset($k);

            echo json_encode(['success' => true, 'data' => $kayitlar]);
            exit;
        }

        // Personele yapılan banka ödemeleri (çıkış hareketleri, seçilen ay)
        // Hareketlerde personel ID yok: IBAN → TC → unvan → açıklamada ad soyad sırasıyla eşleştirilir
        if ($action === 'banka') {
            if (!$bankaGorur) {
                throw new Exception('Banka ödemelerini görüntüleme yetkiniz yok.');
            }
            [$bas, $bit] = kartAyAraligi($_POST['ay'] ?? null);

            $p = $db->fetchOne("
                SELECT kullanici_ad, kullanici_soyad, kullanici_tc_kimlik_no, kullanici_iban, kullanici_iban_2, kullanici_iban_3
                FROM kullanicilar WHERE kullanici_id = ?
            ", [$kullaniciId]);

            // Eşleşmeyecek değer: boş/eksik alanlar hiçbir hareketle eşleşmesin
            $yok = '#YOK#';
            $ibanlar = [];
            foreach (['kullanici_iban', 'kullanici_iban_2', 'kullanici_iban_3'] as $kolon) {
                $i = strtoupper(preg_replace('/\s+/', '', (string)($p[$kolon] ?? '')));
                $ibanlar[] = strlen($i) >= 20 ? $i : $yok;
            }
            $tc = preg_replace('/\D/', '', (string)($p['kullanici_tc_kimlik_no'] ?? ''));
            $tc = strlen($tc) === 11 ? $tc : $yok;
            $adSoyadEs = trim(preg_replace('/\s+/', ' ', ($p['kullanici_ad'] ?? '') . ' ' . ($p['kullanici_soyad'] ?? '')));
            if (trim((string)($p['kullanici_soyad'] ?? '')) === '' || mb_strlen($adSoyadEs) < 5) {
                $adSoyadEs = $yok;
            }

            $kayitlar = $db->fetchAll("
                SELECT
                    CONVERT(VARCHAR(19), h.banka_HesapHareketleriDateTime, 120) AS tarih,
                    ABS(h.banka_HesapHareketleriAmount) AS tutar,
                    h.banka_HesapHareketleriCurrencyType AS para_birimi,
                    h.banka_HesapHareketleriName AS alici,
                    h.banka_HesapHareketleriDescription AS aciklama,
                    b.banka_adi,
                    bh.bankaHesap_no AS hesap_no,
                    f.firma_adi,
                    e.neden
                FROM banka_HesapHareketleri h
                LEFT JOIN banka_Hesap bh ON h.banka_HesapId = bh.bankaHesap_id
                LEFT JOIN bankalar b ON bh.bankaHesap_banka_id = b.banka_id
                LEFT JOIN Firmalar f ON bh.bankaHesap_firma_id = f.firma_id
                CROSS APPLY (
                    SELECT CASE
                        WHEN REPLACE(UPPER(h.banka_HesapHareketleriIBAN), ' ', '') IN (?, ?, ?) THEN 'IBAN'
                        WHEN LTRIM(RTRIM(h.VknOrTc)) = ? THEN 'TC'
                        WHEN LTRIM(RTRIM(h.banka_HesapHareketleriName)) COLLATE Turkish_CI_AI = ? THEN 'Unvan'
                        WHEN h.banka_HesapHareketleriDescription COLLATE Turkish_CI_AI LIKE '%' + ? + '%' THEN 'Açıklama'
                    END AS neden
                ) e
                WHERE h.banka_HesapHareketleriBorcAlacak = 'B'
                  AND e.neden IS NOT NULL
                  AND h.banka_HesapHareketleriDateTime >= ?
                  AND h.banka_HesapHareketleriDateTime < DATEADD(DAY, 1, CAST(? AS DATE))
                  $bankaFirmaKisitSql
                  AND NOT EXISTS (
                      SELECT 1 FROM banka_HareketGizleme g
                      WHERE g.Durum = 1
                        AND h.banka_HesapHareketleriName LIKE REPLACE(g.banka_HareketGizleme_Desen, '*', '%')
                        AND h.banka_HesapHareketleriDateTime >= g.banka_HareketGizleme_Baslangic
                        AND (g.banka_HareketGizleme_Bitis IS NULL
                             OR h.banka_HesapHareketleriDateTime < DATEADD(DAY, 1, g.banka_HareketGizleme_Bitis))
                  )
                ORDER BY h.banka_HesapHareketleriDateTime DESC
            ", array_merge($ibanlar, [$tc, $adSoyadEs, $adSoyadEs, $bas, $bit], $bankaFirmaKisitParams));

            echo json_encode(['success' => true, 'data' => $kayitlar]);
            exit;
        }

        // Zimmetler (ürün + seri no bazında net miktar)
        if ($action === 'zimmet') {
            $kayitlar = $db->fetchAll("
                SELECT
                    uh.urun_hizmet_adi,
                    uh.urun_hizmet_kodu,
                    kat.kategori_adi,
                    ISNULL(sh.stok_hareket_seri_no, '') AS seri_no,
                    SUM(CASE WHEN sh.stok_hareket_tipi = 1 THEN sh.stok_hareket_miktar ELSE -sh.stok_hareket_miktar END) AS net_miktar,
                    CONVERT(VARCHAR(19), MAX(sh.stok_hareket_tarihi), 120) AS son_tarih
                FROM Stok_Hareket sh
                INNER JOIN Urun_Hizmet uh ON sh.urun_hizmet_id = uh.urun_hizmet_id
                LEFT JOIN Kategoriler kat ON uh.urun_hizmet_kategori_id = kat.kategori_id
                WHERE sh.stok_hareket_belge_tipi = 'ZIMMET'
                  AND sh.stok_hareket_durum = 1
                  AND sh.stok_hareket_personel_id = ?
                GROUP BY uh.urun_hizmet_adi, uh.urun_hizmet_kodu, kat.kategori_adi, ISNULL(sh.stok_hareket_seri_no, '')
                ORDER BY MAX(sh.stok_hareket_tarihi) DESC
            ", [$kullaniciId]);

            echo json_encode(['success' => true, 'data' => $kayitlar]);
            exit;
        }

        throw new Exception('Geçersiz işlem');

    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        exit;
    }
}

// Personel bilgileri
$personel = $db->fetchOne("
    SELECT
        k.*,
        CONVERT(VARCHAR(10), k.kullanici_dogum_tarihi, 120) AS dogum_tarihi,
        CONVERT(VARCHAR(10), k.kullanici_ise_giris_tarihi, 120) AS ise_giris_tarihi,
        CONVERT(VARCHAR(10), k.kullanici_ise_cikis_tarihi, 120) AS ise_cikis_tarihi,
        CONVERT(VARCHAR(16), k.kullanici_son_giris_tarihi, 120) AS son_giris_tarihi,
        f.firma_adi,
        s.sube_adi,
        d.departman_adi,
        d.departman_personel,
        cd.departman_adi AS calisma_departman_adi,
        b.birim_adi,
        sh.SehirAdi AS sehir_adi,
        pd.donem_adi,
        ust.kullanici_ad + ' ' + ust.kullanici_soyad AS ust_adi,
        bk1.banka_adi AS banka_adi_1,
        bk2.banka_adi AS banka_adi_2,
        bk3.banka_adi AS banka_adi_3
    FROM kullanicilar k
    LEFT JOIN Firmalar f ON k.kullanici_firma_id = f.firma_id
    LEFT JOIN Subeler s ON k.kullanici_sube_id = s.sube_id
    LEFT JOIN Departmanlar d ON k.kullanici_departman_id = d.departman_id
    LEFT JOIN Departmanlar cd ON k.kullanici_calisma_departman_id = cd.departman_id
    LEFT JOIN Departman_Birim b ON k.kullanici_birim_id = b.birim_id
    LEFT JOIN Sehirler sh ON k.kullanici_sehir_id = sh.SehirId
    LEFT JOIN tanim_personel_puantaj_donem pd ON k.kullanici_puantaj_donem_id = pd.donem_id
    LEFT JOIN kullanicilar ust ON k.kullanici_ust_id = ust.kullanici_id
    LEFT JOIN bankalar bk1 ON k.kullanici_banka_id = bk1.banka_id
    LEFT JOIN bankalar bk2 ON k.kullanici_banka_id_2 = bk2.banka_id
    LEFT JOIN bankalar bk3 ON k.kullanici_banka_id_3 = bk3.banka_id
    WHERE k.kullanici_id = ?
", [$kullaniciId]);

if (!$personel) {
    header('Location: /admin/personel-yonetimi?error=notfound');
    exit;
}

/** TC: ilk 3 ve son 2 hane görünür */
function maskeTc(?string $tc): string
{
    $tc = preg_replace('/\D/', '', (string)$tc);
    if ($tc === '') return '';
    return strlen($tc) > 5 ? substr($tc, 0, 3) . str_repeat('*', strlen($tc) - 5) . substr($tc, -2) : str_repeat('*', strlen($tc));
}

/** IBAN: ilk 4 ve son 4 karakter görünür */
function maskeIban(?string $iban): string
{
    $iban = strtoupper(preg_replace('/\s+/', '', (string)$iban));
    if ($iban === '') return '';
    return strlen($iban) > 8 ? substr($iban, 0, 4) . ' **** **** **** ' . substr($iban, -4) : str_repeat('*', strlen($iban));
}

/** Telefon: son 4 hane görünür */
function maskeTelefon(?string $tel): string
{
    $tel = preg_replace('/\D/', '', (string)$tel);
    if ($tel === '') return '';
    return strlen($tel) > 4 ? str_repeat('*', strlen($tel) - 4) . substr($tel, -4) : $tel;
}

function trTarih(?string $tarih): string
{
    return $tarih ? date('d.m.Y', strtotime($tarih)) : '';
}

// Kıdem: işe giriş → (çıkış veya bugün)
$kidemMetin = '-';
if (!empty($personel['ise_giris_tarihi'])) {
    $giris = new DateTime($personel['ise_giris_tarihi']);
    $son = !empty($personel['ise_cikis_tarihi']) ? new DateTime($personel['ise_cikis_tarihi']) : new DateTime('today');
    $fark = $giris->diff($son);
    $parcalar = [];
    if ($fark->y > 0) $parcalar[] = $fark->y . ' yıl';
    if ($fark->m > 0) $parcalar[] = $fark->m . ' ay';
    if (!$parcalar) $parcalar[] = $fark->days . ' gün';
    $kidemMetin = implode(' ', $parcalar);
}

// Ay filtresi seçenekleri: işe giriş ayından (en fazla 24 ay geriye) bu aya kadar
$ayAdlari = [1 => 'Ocak', 'Şubat', 'Mart', 'Nisan', 'Mayıs', 'Haziran', 'Temmuz', 'Ağustos', 'Eylül', 'Ekim', 'Kasım', 'Aralık'];
$aySecenekleri = [];
$ayImlec = new DateTime('first day of this month');
$ayAlt = new DateTime('first day of -23 months');
if (!empty($personel['ise_giris_tarihi'])) {
    $girisAy = new DateTime(date('Y-m-01', strtotime($personel['ise_giris_tarihi'])));
    if ($girisAy > $ayAlt) $ayAlt = $girisAy;
}
while ($ayImlec >= $ayAlt) {
    $aySecenekleri[$ayImlec->format('Y-m')] = $ayAdlari[(int)$ayImlec->format('n')] . ' ' . $ayImlec->format('Y');
    $ayImlec->modify('-1 month');
}
if (!$aySecenekleri) {
    $aySecenekleri[date('Y-m')] = $ayAdlari[(int)date('n')] . ' ' . date('Y');
}

$adSoyad = trim(($personel['kullanici_ad'] ?? '') . ' ' . ($personel['kullanici_soyad'] ?? ''));
$basHarfler = mb_strtoupper(mb_substr($personel['kullanici_ad'] ?? '', 0, 1) . mb_substr($personel['kullanici_soyad'] ?? '', 0, 1));
$pageTitle = 'Personel Kartı';

// Menü bilgisi (Ana sayfa)
$pageInfo = $db->fetchOne("
    SELECT m.menuler_menu_adi AS menu_adi
    FROM tanim_sayfalar s
    LEFT JOIN tanim_menuler m ON s.sayfalar_menu_id = m.menuler_id
    WHERE s.sayfalar_sayfa_url LIKE ? AND s.sayfalar_durum = 1
", ['%personel-yonetimi.php']);
$menuAdi = $pageInfo['menu_adi'] ?? null;

$siteAyarlari = $db->fetchOne("SELECT TOP 1 site_ayarlari_site_title FROM dbo.tanim_site_ayarlari ORDER BY site_ayarlari_id DESC");
$siteTitle = $siteAyarlari['site_ayarlari_site_title'] ?? 'Örnek Soft Portal';

// Banka/IBAN satırları (boş olanlar atlanır)
$ibanlar = [];
foreach (['' => 'banka_adi_1', '_2' => 'banka_adi_2', '_3' => 'banka_adi_3'] as $ek => $bankaKolon) {
    if (!empty($personel['kullanici_iban' . $ek])) {
        $ibanlar[] = ['banka' => $personel[$bankaKolon] ?? '', 'iban' => maskeIban($personel['kullanici_iban' . $ek])];
    }
}

/** Genel bilgiler satırı */
function bilgiSatir(string $etiket, ?string $deger): void
{
    $deger = trim((string)$deger);
    echo '<tr><th class="text-muted fw-normal" style="width:40%">' . htmlspecialchars($etiket) . '</th><td>'
        . ($deger !== '' ? htmlspecialchars($deger) : '<span class="text-muted">-</span>') . '</td></tr>';
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle) ?> - <?= htmlspecialchars($siteTitle) ?></title>

    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fontsource/source-sans-3@5.0.12/index.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.1/font/bootstrap-icons.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="/admin/assets/css/adminlte.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.7/css/dataTables.bootstrap5.min.css">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    <link rel="stylesheet" href="/admin/assets/css/custom.css">
    <style>
        .kart-avatar { width: 72px; height: 72px; border-radius: 50%; font-size: 1.6rem; font-weight: 600; display: flex; align-items: center; justify-content: center; }
    </style>
</head>
<body class="layout-fixed sidebar-expand-lg sidebar-open bg-body-tertiary">
    <div class="app-wrapper">
        <?php include __DIR__ . '/../includes/header.php'; ?>
        <?php include __DIR__ . '/../includes/sidebar.php'; ?>

        <main class="app-main">
            <!-- Sayfa Başlığı -->
            <div class="app-content-header">
                <div class="container-fluid">
                    <div class="row">
                        <div class="col-sm-6">
                            <h3 class="mb-0"><?= htmlspecialchars($pageTitle) ?></h3>
                        </div>
                        <div class="col-sm-6">
                            <ol class="breadcrumb float-sm-end">
                                <?php if ($menuAdi): ?>
                                <li class="breadcrumb-item"><?= htmlspecialchars($menuAdi) ?></li>
                                <?php endif; ?>
                                <li class="breadcrumb-item"><a href="/admin/personel-yonetimi">Personel Yönetimi</a></li>
                                <li class="breadcrumb-item active"><?= htmlspecialchars($pageTitle) ?></li>
                            </ol>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Sayfa İçeriği -->
            <div class="app-content">
                <div class="container-fluid">

                    <!-- Üst Bilgi -->
                    <div class="card card-primary card-outline mb-3">
                        <div class="card-body d-flex flex-wrap align-items-center gap-3">
                            <div class="kart-avatar text-bg-primary shadow-sm"><?= htmlspecialchars($basHarfler ?: '?') ?></div>
                            <div class="flex-grow-1">
                                <h4 class="mb-1">
                                    <?= htmlspecialchars($adSoyad ?: '-') ?>
                                    <?php if ($personel['kullanici_durum']): ?>
                                        <span class="badge text-bg-success align-middle fs-6">Aktif</span>
                                    <?php else: ?>
                                        <span class="badge text-bg-secondary align-middle fs-6">Pasif</span>
                                    <?php endif; ?>
                                    <?php if (isset($personel['departman_personel']) && (int)$personel['departman_personel'] === 0): ?>
                                        <span class="badge bg-warning text-dark align-middle fs-6"><i class="bi bi-person-vcard"></i> Taşeron</span>
                                    <?php endif; ?>
                                </h4>
                                <div class="text-muted">
                                    <?= htmlspecialchars(implode(' · ', array_filter([
                                        $personel['firma_adi'] ?? '',
                                        $personel['calisma_departman_adi'] ?: ($personel['departman_adi'] ?? ''),
                                        $personel['birim_adi'] ?? '',
                                        $personel['sube_adi'] ?? '',
                                    ]))) ?>
                                </div>
                                <?php if (!empty($personel['ise_giris_tarihi'])): ?>
                                <small class="text-muted">
                                    <i class="bi bi-calendar-check"></i> İşe giriş: <?= trTarih($personel['ise_giris_tarihi']) ?>
                                    <?php if (!empty($personel['ise_cikis_tarihi'])): ?>
                                        · <i class="bi bi-calendar-x"></i> Çıkış: <?= trTarih($personel['ise_cikis_tarihi']) ?>
                                    <?php endif; ?>
                                </small>
                                <?php endif; ?>
                            </div>
                            <div>
                                <?php if ($pagePermissions['can_edit']): ?>
                                <a href="/admin/personel-form?id=<?= $kullaniciId ?>" class="btn btn-warning">
                                    <i class="bi bi-pencil"></i> Düzenle
                                </a>
                                <?php endif; ?>
                                <a href="/admin/personel-yonetimi" class="btn btn-secondary">
                                    <i class="bi bi-arrow-left"></i> Listeye Dön
                                </a>
                            </div>
                        </div>
                    </div>

                    <!-- InfoBox -->
                    <div class="row">
                        <div class="col-12 col-sm-6 col-md-3">
                            <div class="info-box">
                                <span class="info-box-icon text-bg-primary shadow-sm"><i class="bi bi-hourglass-split"></i></span>
                                <div class="info-box-content">
                                    <span class="info-box-text">Kıdem</span>
                                    <span class="info-box-number"><?= htmlspecialchars($kidemMetin) ?></span>
                                </div>
                            </div>
                        </div>
                        <div class="col-12 col-sm-6 col-md-3">
                            <div class="info-box">
                                <span class="info-box-icon text-bg-success shadow-sm"><i class="bi bi-sun"></i></span>
                                <div class="info-box-content">
                                    <span class="info-box-text">Kalan Yıllık İzin</span>
                                    <span class="info-box-number" id="stat-kalan">-</span>
                                    <small class="text-muted"><?= date('Y') ?> kullanılan: <span id="stat-yillik">-</span></small>
                                </div>
                            </div>
                        </div>
                        <div class="col-12 col-sm-6 col-md-3">
                            <div class="info-box">
                                <span class="info-box-icon text-bg-info shadow-sm"><i class="bi bi-fingerprint"></i></span>
                                <div class="info-box-content">
                                    <span class="info-box-text">Bugünkü PDKS</span>
                                    <span class="info-box-number" id="stat-pdks">-</span>
                                </div>
                            </div>
                        </div>
                        <div class="col-12 col-sm-6 col-md-3">
                            <div class="info-box">
                                <span class="info-box-icon text-bg-warning shadow-sm"><i class="bi bi-box-seam"></i></span>
                                <div class="info-box-content">
                                    <span class="info-box-text">Aktif Zimmet</span>
                                    <span class="info-box-number" id="stat-zimmet">-</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Filtre -->
                    <div class="card mb-3">
                        <div class="card-header" role="button" data-bs-toggle="collapse" data-bs-target="#filtrePanel" aria-expanded="true">
                            <h3 class="card-title"><i class="bi bi-funnel"></i> Filtre</h3>
                            <div class="card-tools"><i class="bi bi-chevron-down"></i></div>
                        </div>
                        <div class="collapse show" id="filtrePanel">
                            <div class="card-body">
                                <div class="row g-3 align-items-end">
                                    <div class="col-md-3">
                                        <label for="filtre_ay" class="form-label">Dönem</label>
                                        <select id="filtre_ay" class="form-select">
                                            <option value="tumu">Tümü</option>
                                            <?php foreach ($aySecenekleri as $deger => $etiket): ?>
                                                <option value="<?= $deger ?>"<?= $deger === date('Y-m') ? ' selected' : '' ?>><?= htmlspecialchars($etiket) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-4">
                                        <label for="filtre_ara" class="form-label">Tabloda Ara</label>
                                        <input type="text" id="filtre_ara" class="form-control" placeholder="Durum, şube, ürün...">
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Sekmeler -->
                    <div class="card">
                        <div class="card-header p-0 border-bottom-0">
                            <ul class="nav nav-tabs" role="tablist">
                                <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tab-genel" type="button"><i class="bi bi-person-lines-fill"></i> Genel Bilgiler</button></li>
                                <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-puantaj" type="button"><i class="bi bi-calendar3"></i> Puantaj / İzin</button></li>
                                <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-pdks" type="button"><i class="bi bi-fingerprint"></i> PDKS</button></li>
                                <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-zimmet" type="button"><i class="bi bi-box-seam"></i> Zimmetler</button></li>
                                <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-sms" type="button"><i class="bi bi-chat-dots"></i> SMS'ler</button></li>
                                <?php if ($bankaGorur): ?>
                                <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-banka" type="button"><i class="bi bi-bank"></i> Banka Ödemeleri</button></li>
                                <?php endif; ?>
                            </ul>
                        </div>
                        <div class="card-body">
                            <div class="tab-content">

                                <!-- Genel Bilgiler -->
                                <div class="tab-pane fade show active" id="tab-genel">
                                    <div class="row">
                                        <div class="col-lg-6">
                                            <h5 class="border-bottom pb-2 mb-3 text-primary"><i class="bi bi-person-fill"></i> Kişisel Bilgiler</h5>
                                            <table class="table table-sm">
                                                <?php
                                                bilgiSatir('TC Kimlik No', maskeTc($personel['kullanici_tc_kimlik_no'] ?? ''));
                                                bilgiSatir('Doğum Tarihi', trTarih($personel['dogum_tarihi'] ?? null));
                                                bilgiSatir('Telefon', maskeTelefon($personel['kullanici_telefon'] ?? ''));
                                                bilgiSatir('E-posta', $personel['kullanici_email'] ?? '');
                                                bilgiSatir('Şehir', $personel['sehir_adi'] ?? '');
                                                ?>
                                            </table>
                                        </div>
                                        <div class="col-lg-6">
                                            <h5 class="border-bottom pb-2 mb-3 text-primary"><i class="bi bi-briefcase-fill"></i> İş Bilgileri</h5>
                                            <table class="table table-sm">
                                                <?php
                                                bilgiSatir('Firma', $personel['firma_adi'] ?? '');
                                                bilgiSatir('Şube', $personel['sube_adi'] ?? '');
                                                bilgiSatir('Çalıştığı Departman', $personel['calisma_departman_adi'] ?? '');
                                                bilgiSatir('Birim', $personel['birim_adi'] ?? '');
                                                bilgiSatir('Üst Yönetici', $personel['ust_adi'] ?? '');
                                                bilgiSatir('Puantaj Dönemi', $personel['donem_adi'] ?? '');
                                                bilgiSatir('BES', $personel['kullanici_bes_durumu'] ? 'Var' : 'Yok');
                                                if ($maasGorur) {
                                                    bilgiSatir('Maaş', $personel['kullanici_maas'] !== null ? number_format((float)$personel['kullanici_maas'], 2, ',', '.') . ' TL' : '');
                                                }
                                                bilgiSatir('Son Giriş', !empty($personel['son_giris_tarihi']) ? date('d.m.Y H:i', strtotime($personel['son_giris_tarihi'])) : '');
                                                ?>
                                            </table>
                                        </div>
                                        <div class="col-lg-6">
                                            <h5 class="border-bottom pb-2 mb-3 text-primary"><i class="bi bi-bank"></i> Banka Bilgileri</h5>
                                            <?php if ($ibanlar): ?>
                                            <table class="table table-sm">
                                                <?php foreach ($ibanlar as $ib): bilgiSatir($ib['banka'] ?: 'Banka', $ib['iban']); endforeach; ?>
                                            </table>
                                            <?php else: ?>
                                                <p class="text-muted">Kayıtlı IBAN yok.</p>
                                            <?php endif; ?>
                                        </div>
                                        <div class="col-lg-6">
                                            <h5 class="border-bottom pb-2 mb-3 text-primary"><i class="bi bi-sun"></i> Yıllık İzin Durumu</h5>
                                            <div id="izinUyari" class="alert alert-warning d-none"></div>
                                            <table class="table table-sm" id="izinTablo">
                                                <tr><th class="text-muted fw-normal" style="width:40%">Hak Edilen</th><td id="izin-hak">-</td></tr>
                                                <tr><th class="text-muted fw-normal">Kullanılan</th><td id="izin-kullanilan">-</td></tr>
                                                <tr><th class="text-muted fw-normal">Planlanan (ileri tarihli)</th><td id="izin-planlanan">-</td></tr>
                                                <tr><th class="text-muted fw-normal">Düzeltme</th><td id="izin-duzeltme">-</td></tr>
                                                <tr><th class="text-muted fw-normal">Kalan</th><td id="izin-kalan" class="fw-bold">-</td></tr>
                                                <tr><th class="text-muted fw-normal">Sonraki Hak Ediş</th><td id="izin-sonraki">-</td></tr>
                                            </table>
                                            <?php if (empty($personel['dogum_tarihi'])): ?>
                                                <small class="text-muted"><i class="bi bi-info-circle"></i> Doğum tarihi girilmediği için yaşa bağlı izin kuralları uygulanmadı.</small>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>

                                <!-- Puantaj / İzin -->
                                <div class="tab-pane fade" id="tab-puantaj">
                                    <div id="puantajOzet" class="mb-3"></div>
                                    <table id="tblPuantaj" class="table table-striped table-hover w-100">
                                        <thead>
                                            <tr><th>Tarih</th><th>Gün</th><th>Durum</th><th>Giren</th><th>Giriş Zamanı</th></tr>
                                        </thead>
                                    </table>
                                </div>

                                <!-- PDKS -->
                                <div class="tab-pane fade" id="tab-pdks">
                                    <table id="tblPdks" class="table table-striped table-hover w-100">
                                        <thead>
                                            <tr><th>Zaman</th><th>Hareket</th><th>Şube</th><th>Cihaz</th><th>Konum</th></tr>
                                        </thead>
                                    </table>
                                </div>

                                <!-- Zimmetler -->
                                <div class="tab-pane fade" id="tab-zimmet">
                                    <table id="tblZimmet" class="table table-striped table-hover w-100">
                                        <thead>
                                            <tr><th>Ürün</th><th>Kod</th><th>Kategori</th><th>Seri No</th><th>Miktar</th><th>Durum</th><th>Son Hareket</th></tr>
                                        </thead>
                                    </table>
                                </div>

                                <!-- SMS'ler -->
                                <div class="tab-pane fade" id="tab-sms">
                                    <div id="smsUyari" class="alert alert-warning d-none"></div>
                                    <table id="tblSms" class="table table-striped table-hover w-100">
                                        <thead>
                                            <tr><th>Tarih</th><th>Tip</th><th>Mesaj</th><th>Durum</th><th>Kanal</th></tr>
                                        </thead>
                                    </table>
                                </div>

                                <?php if ($bankaGorur): ?>
                                <!-- Banka Ödemeleri -->
                                <div class="tab-pane fade" id="tab-banka">
                                    <div id="bankaOzet" class="mb-2"></div>
                                    <p class="text-muted small mb-3">
                                        <i class="bi bi-info-circle"></i>
                                        Hareketler IBAN, TC, alıcı unvanı veya açıklamadaki ad soyad ile eşleştirilir.
                                        "Açıklama" eşleşmeleri şirket adına yapılan işlemleri (ör. nakit çekim talimatı) de içerebilir.
                                    </p>
                                    <table id="tblBanka" class="table table-striped table-hover w-100">
                                        <thead>
                                            <tr><th>Tarih</th><th>Tutar</th><th>Alıcı</th><th>Açıklama</th><th>Banka / Hesap</th><th>Firma</th><th>Eşleşme</th></tr>
                                        </thead>
                                    </table>
                                </div>
                                <?php endif; ?>

                            </div>
                        </div>
                    </div>

                </div>
            </div>
        </main>

        <?php include __DIR__ . '/../includes/footer.php'; ?>
    </div>

    <?php include __DIR__ . '/../includes/scripts.php'; ?>
    <script src="https://cdn.datatables.net/1.13.7/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.7/js/dataTables.bootstrap5.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.all.min.js"></script>
    <script src="/admin/assets/js/custom.js"></script>

    <script>
        const kullaniciId = <?= $kullaniciId ?>;
        const gunAdlari = ['Pazar', 'Pazartesi', 'Salı', 'Çarşamba', 'Perşembe', 'Cuma', 'Cumartesi'];
        const pdksTipleri = {
            giris: ['Giriş', 'success'],
            cikis: ['Çıkış', 'danger'],
            mola_giris: ['Mola Başlangıç', 'warning'],
            mola_cikis: ['Mola Bitiş', 'info']
        };

        function esc(s) {
            return $('<div>').text(s == null ? '' : String(s)).html();
        }
        function trTarih(s) {
            if (!s) return '-';
            const p = s.substring(0, 10).split('-');
            return `${p[2]}.${p[1]}.${p[0]}` + (s.length > 10 ? ' ' + s.substring(11, 16) : '');
        }
        function istek(action, ekstra = {}) {
            return $.post(window.location.pathname + window.location.search, { action, id: kullaniciId, ...ekstra })
                .then(r => {
                    if (!r.success) { showToast(r.message || 'İşlem başarısız', 'error'); return $.Deferred().reject(); }
                    return r;
                }, () => { showToast('Sunucuya ulaşılamadı', 'error'); });
        }

        const dtOrtak = {
            language: { url: '//cdn.datatables.net/plug-ins/1.13.7/i18n/tr.json' },
            dom: 'lrtip',
            scrollX: true,
            pageLength: 25,
            data: []
        };

        const tblPuantaj = $('#tblPuantaj').DataTable({
            ...dtOrtak,
            order: [[0, 'desc']],
            columns: [
                { data: 'tarih', render: (d, t) => t === 'display' ? trTarih(d) : d },
                { data: 'tarih', render: d => gunAdlari[new Date(d + 'T00:00:00').getDay()] },
                { data: 'izin_durum_adi', render: (d, t, r) => t === 'display'
                    ? `<span class="badge" style="background:${esc(r.izin_durum_renk || '#6c757d')}">${esc(d || '-')}</span>`
                    : (d || '') },
                { data: 'olusturan_adi', defaultContent: '-', render: d => esc(d || '-') },
                { data: 'olusturma_tarihi', render: (d, t) => t === 'display' ? trTarih(d) : d }
            ]
        });

        const tblPdks = $('#tblPdks').DataTable({
            ...dtOrtak,
            order: [[0, 'desc']],
            columns: [
                { data: 'zaman', render: (d, t) => t === 'display' ? trTarih(d) : d },
                { data: 'tip', render: (d, t, r) => {
                    const [ad, renk] = pdksTipleri[d] || [d, 'secondary'];
                    return `<span class="badge text-bg-${renk}">${esc(ad)}</span>` + (r.otomatik == 1 ? ' <span class="badge text-bg-light" title="Otomatik kayıt">Otomatik</span>' : '');
                } },
                { data: 'sube_adi', render: d => esc(d || '-') },
                { data: 'cihaz_modeli', render: d => esc(d || '-') },
                { data: null, orderable: false, render: r => (r.enlem && r.boylam)
                    ? `<a href="https://maps.google.com/?q=${encodeURIComponent(r.enlem)},${encodeURIComponent(r.boylam)}" target="_blank" rel="noopener"><i class="bi bi-geo-alt"></i> Harita</a>`
                    : '<span class="text-muted">-</span>' }
            ]
        });

        const tblZimmet = $('#tblZimmet').DataTable({
            ...dtOrtak,
            order: [[6, 'desc']],
            columns: [
                { data: 'urun_hizmet_adi', render: d => esc(d) },
                { data: 'urun_hizmet_kodu', render: d => esc(d || '-') },
                { data: 'kategori_adi', render: d => esc(d || '-') },
                { data: 'seri_no', render: d => esc(d || '-') },
                { data: 'net_miktar', render: d => parseFloat(d).toLocaleString('tr-TR') },
                { data: 'net_miktar', render: d => parseFloat(d) > 0 ? '<span class="badge text-bg-danger">Zimmette</span>' : '<span class="badge text-bg-secondary">İade edildi</span>' },
                { data: 'son_tarih', render: (d, t) => t === 'display' ? trTarih(d) : d }
            ]
        });

        const tblSms = $('#tblSms').DataTable({
            ...dtOrtak,
            order: [[0, 'desc']],
            columns: [
                { data: 'tarih', render: (d, t) => t === 'display' ? trTarih(d) : d },
                { data: 'tip', render: d => `<span class="badge text-bg-light">${esc(d || '-')}</span>` },
                { data: 'mesaj', render: (d, t) => {
                    if (t !== 'display') return d;
                    const m = d || '';
                    if (m.length <= 90) return `<span style="white-space:pre-line">${esc(m)}</span>`;
                    return `<span class="sms-kisa">${esc(m.substring(0, 90))}… <a href="#" class="sms-ac">devamı</a></span>`
                        + `<span class="sms-tam d-none" style="white-space:pre-line">${esc(m)}</span>`;
                } },
                { data: 'basarili', render: (d, t, r) => d == 1
                    ? '<span class="badge text-bg-success">Gönderildi</span>'
                    : `<span class="badge text-bg-danger" title="${esc(r.hata || '')}">Hatalı</span>` },
                { data: 'kanal_adi', render: d => esc(d || '-') }
            ]
        });

        const bankaGorur = <?= $bankaGorur ? 'true' : 'false' ?>;
        const eslesmeRenk = { 'IBAN': 'success', 'TC': 'primary', 'Unvan': 'info', 'Açıklama': 'warning' };
        const paraBicim = (v, pb) => parseFloat(v).toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' ' + (pb === 'TRY' || !pb ? 'TL' : pb);
        let bankaEslesmeFiltre = '';

        const tblBanka = bankaGorur ? $('#tblBanka').DataTable({
            ...dtOrtak,
            order: [[0, 'desc']],
            columns: [
                { data: 'tarih', render: (d, t) => t === 'display' ? trTarih(d) : d },
                { data: 'tutar', className: 'text-end text-nowrap', render: (d, t, r) => t === 'display' ? paraBicim(d, r.para_birimi) : parseFloat(d) },
                { data: 'alici', render: d => esc(d || '-') },
                { data: 'aciklama', render: (d, t) => {
                    if (t !== 'display') return d || '';
                    const m = d || '';
                    return m.length <= 70 ? esc(m) : `<span title="${esc(m)}">${esc(m.substring(0, 70))}…</span>`;
                } },
                { data: null, render: r => esc([r.banka_adi, r.hesap_no].filter(x => x).join(' / ') || '-') },
                { data: 'firma_adi', render: d => esc(d || '-') },
                { data: 'neden', render: (d, t) => t === 'display'
                    ? `<span class="badge text-bg-${eslesmeRenk[d] || 'secondary'}">${esc(d)}</span>`
                    : d }
            ]
        }) : null;

        function bankaEslesmeUygula(neden) {
            bankaEslesmeFiltre = neden;
            const desen = neden ? '^' + $.fn.dataTable.util.escapeRegex(neden) + '$' : '';
            tblBanka.column(6).search(desen, true, false).draw();
            $('#bankaOzet .banka-eslesme').each(function() {
                const secili = $(this).data('neden') === neden;
                $(this).toggleClass('opacity-50', !!neden && !secili)
                       .toggleClass('border border-2 border-dark', secili);
            });
        }

        function loadBanka() {
            if (!bankaGorur) return;
            istek('banka', { ay: $('#filtre_ay').val() }).then(r => {
                tblBanka.clear().rows.add(r.data);

                // Eşleşme türüne göre adet ve TL toplamı (döviz hareketleri toplama katılmaz)
                const ozet = {};
                let genelToplam = 0;
                r.data.forEach(x => {
                    ozet[x.neden] = ozet[x.neden] || { sayi: 0, toplam: 0 };
                    ozet[x.neden].sayi++;
                    if (x.para_birimi === 'TRY' || !x.para_birimi) {
                        ozet[x.neden].toplam += parseFloat(x.tutar);
                        genelToplam += parseFloat(x.tutar);
                    }
                });
                const turler = Object.keys(eslesmeRenk).filter(k => ozet[k]);
                $('#bankaOzet').html(turler.length
                    ? `<span class="me-2 fw-semibold">Toplam: ${paraBicim(genelToplam, 'TRY')}</span>`
                      + turler.map(k => `<span class="badge text-bg-${eslesmeRenk[k]} me-1 mb-1 fs-6 banka-eslesme" role="button" title="Filtrelemek için tıklayın"
                            data-neden="${esc(k)}">${esc(k)}: ${ozet[k].sayi} · ${paraBicim(ozet[k].toplam, 'TRY')}</span>`).join('')
                    : '<span class="text-muted">Bu dönemde eşleşen banka ödemesi yok.</span>');

                bankaEslesmeUygula(ozet[bankaEslesmeFiltre] ? bankaEslesmeFiltre : '');
            });
        }

        function loadSms() {
            istek('sms', { ay: $('#filtre_ay').val() }).then(r => {
                $('#smsUyari').toggleClass('d-none', !r.uyari).text(r.uyari || '');
                tblSms.clear().rows.add(r.data).draw();
            });
        }

        function loadStats() {
            istek('ozet').then(r => {
                $('#stat-yillik').text(r.yillik_izin + ' gün');

                const gun = v => (v === null || v === undefined) ? '-' : parseFloat(v).toLocaleString('tr-TR') + ' gün';
                const iz = r.izin;
                if (!iz || iz.izin_kalan === null) {
                    $('#stat-kalan').text('-');
                    $('#izinUyari').removeClass('d-none').text('İşe giriş tarihi girilmediği için kalan izin hesaplanamadı.');
                    $('#izinTablo').addClass('d-none');
                } else {
                    $('#stat-kalan').text(gun(iz.izin_kalan)).toggleClass('text-danger', parseFloat(iz.izin_kalan) < 0);
                    $('#izin-hak').text(gun(iz.izin_hak_edilen));
                    $('#izin-kullanilan').text(gun(iz.izin_kullanilan));
                    $('#izin-planlanan').text(gun(iz.izin_planlanan));
                    $('#izin-duzeltme').text(gun(iz.izin_duzeltme));
                    $('#izin-kalan').text(gun(iz.izin_kalan)).toggleClass('text-danger', parseFloat(iz.izin_kalan) < 0);
                    $('#izin-sonraki').text(iz.izin_sonraki_hak_tarihi
                        ? trTarih(iz.izin_sonraki_hak_tarihi) + ' · +' + gun(iz.izin_sonraki_hak_gun)
                        : '-');
                }
                if (r.bugun_pdks) {
                    const [ad] = pdksTipleri[r.bugun_pdks.tip] || [r.bugun_pdks.tip];
                    $('#stat-pdks').text(ad + ' · ' + r.bugun_pdks.saat);
                } else {
                    $('#stat-pdks').text('Kayıt yok');
                }
                $('#stat-zimmet').text(r.aktif_zimmet);
            });
        }

        // Özet rozetinden seçilen durum (boş: filtre yok)
        let puantajDurumFiltre = '';

        function puantajDurumUygula(durum) {
            puantajDurumFiltre = durum;
            const desen = durum ? '^' + $.fn.dataTable.util.escapeRegex(durum) + '$' : '';
            tblPuantaj.column(2).search(desen, true, false).draw();
            $('#puantajOzet .puantaj-durum').each(function() {
                const secili = $(this).data('durum') === durum;
                $(this).toggleClass('opacity-50', !!durum && !secili)
                       .toggleClass('border border-2 border-dark', secili);
            });
        }

        function loadPuantaj() {
            istek('puantaj', { ay: $('#filtre_ay').val() }).then(r => {
                tblPuantaj.clear().rows.add(r.data);
                $('#puantajOzet').html(r.ozet.length
                    ? r.ozet.map(o => `<span class="badge me-1 mb-1 fs-6 puantaj-durum" role="button" title="Filtrelemek için tıklayın"
                            data-durum="${esc(o.izin_durum_adi)}" style="background:${esc(o.izin_durum_renk || '#6c757d')}">${esc(o.izin_durum_adi)}: ${o.sayi}</span>`).join('')
                    : '<span class="text-muted">Bu dönemde puantaj kaydı yok.</span>');
                // Dönem değişince seçili durum yeni dönemde varsa korunur
                const varMi = r.ozet.some(o => o.izin_durum_adi === puantajDurumFiltre);
                puantajDurumUygula(varMi ? puantajDurumFiltre : '');
            });
        }

        function loadPdks() {
            istek('pdks', { ay: $('#filtre_ay').val() }).then(r => tblPdks.clear().rows.add(r.data).draw());
        }

        function loadZimmet() {
            istek('zimmet').then(r => tblZimmet.clear().rows.add(r.data).draw());
        }

        $(document).ready(function() {
            initSelect2('#filtre_ay', { allowClear: false });

            loadPuantaj();
            loadPdks();
            loadZimmet();
            loadSms();
            loadBanka();
            loadStats();

            $('#filtre_ay').on('change', function() {
                loadPuantaj();
                loadPdks();
                loadSms();
                loadBanka();
            });

            $('#filtre_ara').on('keyup', debounce(function() {
                const q = $('#filtre_ara').val();
                [tblPuantaj, tblPdks, tblZimmet, tblSms, tblBanka].filter(t => t).forEach(t => t.search(q).draw());
            }));

            // Eşleşme rozetine tıklama: türü filtrele, tekrar tıklama filtreyi kaldırır
            $('#bankaOzet').on('click', '.banka-eslesme', function() {
                const neden = String($(this).data('neden'));
                bankaEslesmeUygula(neden === bankaEslesmeFiltre ? '' : neden);
            });

            // Özet rozetine tıklama: durumu filtrele, aynı rozete tekrar tıklama filtreyi kaldırır
            $('#puantajOzet').on('click', '.puantaj-durum', function() {
                const durum = String($(this).data('durum'));
                puantajDurumUygula(durum === puantajDurumFiltre ? '' : durum);
            });

            $('#tblSms').on('click', '.sms-ac', function(e) {
                e.preventDefault();
                const td = $(this).closest('td');
                td.find('.sms-kisa').addClass('d-none');
                td.find('.sms-tam').removeClass('d-none');
            });

            // Gizli sekmede kurulan tabloların kolon genişliklerini düzelt
            $('button[data-bs-toggle="tab"]').on('shown.bs.tab', function() {
                $.fn.dataTable.tables({ visible: true, api: true }).columns.adjust();
            });
        });
    </script>
</body>
</html>
