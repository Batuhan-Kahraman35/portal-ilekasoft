<?php
/**
 * Domain Name API Alan Adları Senkronizasyonu (Cron Job)
 *
 * Entegrasyonlar_Ad='Domain Name API' kanalındaki alan adlarını çeker; Abonelikler tablosunda
 * bitiş tarihini ve 1 yıllık yenileme fiyatını (USD) günceller, başka caride duran aboneliği
 * kanala bağlı cariye taşır, portalde olmayan alan adını yeni abonelik olarak ekler.
 *
 * Kullanım:
 * - Test modu: https://portal.ornekfirma.com/admin/cron/dna-domains.php?test
 * - Cron modu: https://portal.ornekfirma.com/admin/cron/dna-domains.php
 * - Tek alan adı: include eden kod önceden $dnaTekDomain = 'ornek.com' tanımlar
 *   (abonelik-takibi satır sorgusu). Bu modda yeni kayıt eklenmez.
 *
 * Sonuç include eden kapsamda $stats ve $output değişkenlerinde kalır.
 */

error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

if (function_exists('mb_internal_encoding')) {
    mb_internal_encoding('UTF-8');
}

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../includes/DomainNameApiClient.php';

$isTestMode   = isset($_GET['test']);
$isWebRequest = (php_sapi_name() !== 'cli') && !defined('CRON_DISPATCH');
$tekDomain    = isset($dnaTekDomain) ? mb_strtolower(trim((string) $dnaTekDomain), 'UTF-8') : '';

$logDir = __DIR__ . '/logs';
if (!is_dir($logDir)) {
    mkdir($logDir, 0755, true);
}
$logFile = $logDir . '/dna-domains-' . date('Y-m') . '.log';
$output  = [];
$stats   = ['basarili' => 0, 'basarisiz' => 0, 'degisiklik_yok' => 0, 'yeni_eklenen' => 0, 'cari_tasinan' => 0];

// Closure: aynı istekte cloudflare-domains.php ile birlikte include edilse de fonksiyon çakışmaz
$dnaLog = function (string $mesaj, string $tip = 'INFO') use (&$output, $logFile, $isWebRequest): void {
    $zaman = date('Y-m-d H:i:s');
    $satir = "[$zaman] [$tip] $mesaj";
    file_put_contents($logFile, $satir . PHP_EOL, FILE_APPEND | LOCK_EX);
    $output[] = ['type' => $tip, 'message' => $mesaj, 'time' => $zaman];
    if (!$isWebRequest) {
        echo $satir . PHP_EOL;
    }
};

$dnaLog('=== Domain Name API Senkronizasyonu Başladı ===');
$dnaLog('Mod: ' . ($isTestMode ? 'TEST (güncelleme yapılmayacak)' : 'CRON (güncelleme yapılacak)')
    . ($tekDomain !== '' ? " / Tek alan adı: $tekDomain" : ''));

try {
    $db     = Database::getInstance();
    $client = new DomainNameApiClient();

    // 1. Kanala bağlı cari
    $cari = $db->fetchOne("SELECT TOP 1 cari_id, cari_adi FROM Cari WHERE cari_entegrasyon_kanali_id = ?", [$client->kanalId()]);
    if (!$cari) {
        throw new Exception("Kanal [{$client->kanalAdi()}] için cari bulunamadı! Cari tablosunda entegrasyon kanalı eşleşmesi yapılmalı.");
    }
    $dnaCariId  = (int) $cari['cari_id'];
    $dnaCariAdi = $cari['cari_adi'];
    $dnaLog("Cari: [{$dnaCariId}] {$dnaCariAdi}");

    // 2. Alan adı ürünleri ve abonelikleri
    $urunIds = array_map('intval', array_column($db->fetchAll("
        SELECT urun_hizmet_id FROM Urun_Hizmet
        WHERE urun_hizmet_adi LIKE N'%ALAN ADI%' OR urun_hizmet_adi LIKE N'%Alan Adı%' OR urun_hizmet_adi LIKE '%Domain%'
    "), 'urun_hizmet_id'));

    if (empty($urunIds)) {
        throw new Exception('ALAN ADI tipinde ürün bulunamadı!');
    }
    $urunIn = implode(',', $urunIds);

    // Yeni kayıtta kullanılacak ürün: alan adı aboneliklerinde en çok kullanılan
    $varsayilanUrun = $db->fetchOne("
        SELECT TOP 1 abonelik_urun_hizmet_id AS id FROM Abonelikler
        WHERE abonelik_urun_hizmet_id IN ($urunIn)
        GROUP BY abonelik_urun_hizmet_id ORDER BY COUNT(*) DESC
    ");
    $varsayilanUrunId = (int) ($varsayilanUrun['id'] ?? $urunIds[0]);

    $abonelikler = [];
    foreach ($db->fetchAll("
        SELECT a.abonelik_id, a.abonelik_bilgi, a.abonelik_cari_id, a.abonelik_dolar_tutar, c.cari_adi,
               CONVERT(VARCHAR(10), a.abonelik_son_odeme_tarihi, 23) AS mevcut_tarih
        FROM Abonelikler a
        LEFT JOIN Cari c ON a.abonelik_cari_id = c.cari_id
        WHERE a.abonelik_urun_hizmet_id IN ($urunIn)
          AND a.abonelik_durum = 1
          AND a.abonelik_bilgi IS NOT NULL AND a.abonelik_bilgi <> ''
    ") as $row) {
        $abonelikler[mb_strtolower(trim($row['abonelik_bilgi']), 'UTF-8')] = $row;
    }
    $dnaLog(count($abonelikler) . ' adet alan adı aboneliği bulundu.');

    // 3. API'den alan adları
    $dnaLog("Kanal [{$client->kanalAdi()}] Domain Name API'ye bağlanılıyor...");

    if ($tekDomain !== '') {
        $bilgi = $client->alanAdiBilgisi($tekDomain);
        if ($bilgi === null) {
            throw new Exception("$tekDomain bu Domain Name API hesabında bulunamadı.");
        }
        $apiDomainler = [$bilgi['domain'] => $bilgi];
    } else {
        $apiDomainler = $client->alanAdlariniListele();
    }
    $dnaLog(count($apiDomainler) . ' adet alan adı API üzerinden çekildi.');

    $fiyatlar = [];
    try {
        $fiyatlar = $client->yenilemeFiyatlari();
        $dnaLog(count($fiyatlar) . ' TLD için yenileme fiyatı alındı.');
    } catch (RuntimeException $e) {
        $dnaLog('Fiyat listesi alınamadı, yalnız tarih güncellenecek: ' . $e->getMessage(), 'WARNING');
    }

    // 4. Eşleştirme, güncelleme, yeni kayıt
    foreach ($apiDomainler as $domain => $d) {
        $yeniTarih = $d['bitis'];
        if (!$yeniTarih) {
            $dnaLog("$domain - bitiş tarihi boş geldi, atlandı.", 'WARNING');
            $stats['basarisiz']++;
            continue;
        }

        $fiyat = DomainNameApiClient::fiyatBul($domain, $fiyatlar);
        if ($fiyat && $fiyat['para_birimi'] !== 'USD') {
            $dnaLog("$domain - fiyat {$fiyat['para_birimi']} cinsinden, dolar tutarı güncellenmedi.", 'WARNING');
            $fiyat = null;
        }
        $yeniFiyat = $fiyat['fiyat'] ?? null;

        if (isset($abonelikler[$domain])) {
            $ab    = $abonelikler[$domain];
            $abId  = (int) $ab['abonelik_id'];

            $tarihDegisti = ($ab['mevcut_tarih'] !== $yeniTarih);
            $fiyatDegisti = ($yeniFiyat !== null && abs((float) $ab['abonelik_dolar_tutar'] - $yeniFiyat) > 0.0001);
            $cariTasinacak = ((int) $ab['abonelik_cari_id'] !== $dnaCariId);
            $mevcutCariAdi = $ab['cari_adi'] ?: 'ID:' . $ab['abonelik_cari_id'];

            if (!$tarihDegisti && !$fiyatDegisti && !$cariTasinacak) {
                $stats['degisiklik_yok']++;
                continue;
            }

            $degisimler = [];
            if ($tarihDegisti)  $degisimler[] = "Tarih: {$ab['mevcut_tarih']} → $yeniTarih";
            if ($fiyatDegisti)  $degisimler[] = 'Fiyat: ' . (float) $ab['abonelik_dolar_tutar'] . " → $yeniFiyat USD";
            if ($cariTasinacak) $degisimler[] = "Cari: $mevcutCariAdi → $dnaCariAdi";
            $ozet = implode(', ', $degisimler);

            if ($isTestMode) {
                $dnaLog("ID:$abId - $domain - [TEST] $ozet");
            } else {
                $alanlar = ['abonelik_son_odeme_tarihi = ?', 'abonelik_guncelleme_tarihi = GETDATE()'];
                $params  = [$yeniTarih];
                if ($fiyatDegisti) {
                    $alanlar[] = 'abonelik_dolar_tutar = ?';
                    $params[]  = $yeniFiyat;
                }
                if ($cariTasinacak) {
                    $alanlar[] = 'abonelik_cari_id = ?';
                    $params[]  = $dnaCariId;
                }
                $params[] = $abId;

                if (!$db->execute('UPDATE Abonelikler SET ' . implode(', ', $alanlar) . ' WHERE abonelik_id = ?', $params)) {
                    $dnaLog("ID:$abId - $domain - Güncelleme hatası: " . print_r(sqlsrv_errors(), true), 'ERROR');
                    $stats['basarisiz']++;
                    continue;
                }
                $dnaLog("ID:$abId - $domain - Güncellendi: $ozet", 'SUCCESS');
            }

            if ($cariTasinacak) $stats['cari_tasinan']++;
            $stats['basarili']++;
            continue;
        }

        // Portalde olmayan alan adı (tek alan adı modunda eklenmez)
        if ($tekDomain !== '') {
            $dnaLog("$domain portalde aktif alan adı aboneliği olarak bulunamadı.", 'WARNING');
            continue;
        }

        if ($isTestMode) {
            $dnaLog("YENİ EKLENECEK - $domain - Bitiş: $yeniTarih, Fiyat: " . ($yeniFiyat ?? '-') . ' USD');
            $stats['yeni_eklenen']++;
            continue;
        }

        $eklendi = $db->execute("
            INSERT INTO Abonelikler (
                abonelik_urun_hizmet_id, abonelik_cari_id, abonelik_odeme_sekli,
                abonelik_dolar_tutar, abonelik_periyot, abonelik_bilgi,
                abonelik_son_odeme_tarihi, abonelik_durum,
                abonelik_renk, abonelik_sira_no, abonelik_olusturan_kullanici_id
            ) VALUES (?, ?, 1, ?, 365, ?, ?, 1, '#0d6efd', 1, 1)
        ", [$varsayilanUrunId, $dnaCariId, $yeniFiyat ?? 0, $domain, $yeniTarih]);

        if ($eklendi) {
            $dnaLog("YENİ EKLENDİ - $domain - Bitiş: $yeniTarih, Fiyat: " . ($yeniFiyat ?? '-') . ' USD', 'SUCCESS');
            $stats['yeni_eklenen']++;
        } else {
            $dnaLog("Ekleme hatası ($domain): " . print_r(sqlsrv_errors(), true), 'ERROR');
            $stats['basarisiz']++;
        }
    }

    // Bilgi: API'de otomatik yenilemesi kapalı olanlar
    $kapali = array_keys(array_filter($apiDomainler, fn($x) => !$x['otomatik_yenileme']));
    if ($kapali) {
        $dnaLog('Otomatik yenileme kapalı: ' . implode(', ', $kapali), 'WARNING');
    }

    $dnaLog('=== İşlem Tamamlandı ===');
    $dnaLog("Başarılı: {$stats['basarili']}, Başarısız: {$stats['basarisiz']}, Değişiklik Yok: {$stats['degisiklik_yok']}, Yeni Eklenen: {$stats['yeni_eklenen']}, Cari Taşınan: {$stats['cari_tasinan']}");

} catch (Throwable $e) {
    $dnaLog('Kritik hata: ' . $e->getMessage(), 'ERROR');
    $stats['basarisiz']++;
}

if (isset($_POST['ajax']) || isset($_GET['ajax'])) {
    header('Content-Type: application/json; charset=utf-8');
    $kritik = (bool) array_filter($output, fn($l) => $l['type'] === 'ERROR');
    echo json_encode([
        'success' => !$kritik,
        'stats'   => $stats,
        'logs'    => $output,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($isWebRequest) {
    header('Content-Type: text/html; charset=utf-8');
    ?>
    <!DOCTYPE html>
    <html lang="tr">
    <head>
        <meta charset="UTF-8">
        <title>Domain Name API Senkronizasyonu <?= $isTestMode ? '(TEST)' : '(CRON)' ?></title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
        <style>
            .log-SUCCESS { color: #198754; }
            .log-ERROR { color: #dc3545; }
            .log-WARNING { color: #b58100; }
            .log-INFO { color: #0d6efd; }
        </style>
    </head>
    <body class="bg-light">
        <div class="container py-4">
            <h2>
                Domain Name API Senkronizasyonu
                <span class="badge <?= $isTestMode ? 'bg-warning' : 'bg-success' ?>"><?= $isTestMode ? 'TEST MODU' : 'CRON MODU' ?></span>
            </h2>
            <?php if ($isTestMode): ?>
                <div class="alert alert-warning">
                    <strong>Test Modu:</strong> Veritabanı güncellemesi yapılmıyor, sadece simülasyon.
                </div>
            <?php endif; ?>
            <div class="card">
                <div class="card-header">Log Çıktısı</div>
                <div class="card-body">
                    <pre style="max-height: 600px; overflow-y: auto; font-size: 13px;"><?php
                        foreach ($output as $log) {
                            echo '<span class="log-' . $log['type'] . '">[' . $log['time'] . '] [' . $log['type'] . '] '
                                . htmlspecialchars($log['message'], ENT_QUOTES, 'UTF-8') . "</span>\n";
                        }
                    ?></pre>
                </div>
            </div>
            <div class="mt-3">
                <a href="?test" class="btn btn-warning">Test Modu</a>
                <a href="?" class="btn btn-success">Cron Modu (Gerçek)</a>
                <a href="/admin/pages/abonelik-takibi.php" class="btn btn-secondary">Abonelik Takibi</a>
            </div>
        </div>
    </body>
    </html>
    <?php
}
