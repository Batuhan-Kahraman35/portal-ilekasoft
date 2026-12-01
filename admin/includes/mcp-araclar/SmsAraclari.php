<?php
/**
 * SMS gönderimi (YAZMA aracı) → sms-gonder.php, gereken yetki: ekle
 *
 * Akış (modül tarafından zorlanır): onay_kodu olmadan çağrı → yalnız önizleme (ağ çağrısı yok, hiçbir şey gönderilmez)
 * → aynı parametreler + onay_kodu → gönderim. Yazma izni (Mcp_YazmaIzinleri) yoksa araç hiç görünmez.
 *
 * Gönderim ve log sms-gonder.php smsGonder() ile aynıdır: ornek_sms_send_bulk + EntegrasyonLoglari (numara başına satır,
 * IslemTipi SMS_MANUEL / SMS_TICARI, Kaynak = gönderen personel + "(Claude)").
 */

class McpSmsGonder extends McpYazmaAraci
{
    private const MESAJ_UST_SINIR = 500;   // panel formuyla aynı
    private const NUMARA_UST_SINIR = 1000;

    public function ad(): string
    {
        return 'sms_gonder';
    }

    public function sema(): array
    {
        return [
            'ozellik' => [
                'mesaj'          => ['type' => 'string', 'maxLength' => self::MESAJ_UST_SINIR],
                'numaralar'      => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Telefon numaralari (05xx..., 5xx..., +90...)'],
                'kullanici_idler' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Personel ID listesi; kayitli cep telefonlarina gonderilir (personel_ara > kullanici_id)'],
                'kanal_id'       => ['type' => 'integer', 'description' => 'SMS saglayici kanali. Verilmezse varsayilan kanal'],
                'ticari'         => ['type' => 'boolean', 'description' => 'Ticari ileti (IYS). Varsayilan false = bilgilendirme'],
            ],
            'zorunlu' => ['mesaj'],
        ];
    }

    private static function yukle(): void
    {
        require_once __DIR__ . '/../SmsSender.php';
    }

    /** Önizleme ve uygulamanın ortak doğrulaması: kanal, mesaj, alıcılar */
    private function hazirla(array $arg, McpCagri $c): array
    {
        self::yukle();
        $mesaj = trim((string)($arg['mesaj'] ?? ''));
        if ($mesaj === '') {
            throw new McpAracHata('mesaj bos olamaz.');
        }
        if (mb_strlen($mesaj, 'UTF-8') > self::MESAJ_UST_SINIR) {
            throw new McpAracHata('Mesaj en fazla ' . self::MESAJ_UST_SINIR . ' karakter olabilir.');
        }

        $kanal = ornek_sms_kanal($c->db(), (int)($arg['kanal_id'] ?? 0));
        if (!$kanal) {
            throw new McpAracHata('Aktif SMS kanali bulunamadi.');
        }

        // Alıcılar: serbest numaralar + personel telefonları (personel, sayfanın firma kısıtıyla sınırlı)
        $hamlar = array_map('strval', (array)($arg['numaralar'] ?? []));
        $personel = [];
        $bulunamayan = [];
        $idler = array_values(array_unique(array_map('intval', (array)($arg['kullanici_idler'] ?? []))));
        if ($idler) {
            [$kisit, $kp] = PortalMcpYardimci::firmaKosulu($c, 'kullanici_firma_id');
            $yer = implode(',', array_fill(0, count($idler), '?'));
            $satirlar = $c->db()->fetchAll(
                "SELECT kullanici_id, kullanici_ad + ' ' + kullanici_soyad AS ad_soyad, kullanici_telefon AS telefon
                 FROM kullanicilar WHERE kullanici_id IN ({$yer}) AND kullanici_durum = 1{$kisit}",
                array_merge($idler, $kp)
            );
            $bulunan = [];
            foreach ($satirlar as $s) {
                $bulunan[(int)$s['kullanici_id']] = true;
                $no = trim((string)$s['telefon']) === '' ? null : ornek_sms_numara_temizle((string)$s['telefon']);
                if ($no === null) {
                    $bulunamayan[] = ['kullanici_id' => (int)$s['kullanici_id'], 'ad_soyad' => $s['ad_soyad'],
                                      'neden' => trim((string)$s['telefon']) === '' ? 'telefon kayitli degil' : 'kayitli telefon gecersiz'];
                    continue;
                }
                $hamlar[] = $no;
                $personel[] = ['kullanici_id' => (int)$s['kullanici_id'], 'ad_soyad' => $s['ad_soyad'], 'numara' => $no];
            }
            foreach ($idler as $id) {
                if (!isset($bulunan[$id])) {
                    $bulunamayan[] = ['kullanici_id' => $id, 'neden' => 'aktif personel degil veya yetki kapsami disinda'];
                }
            }
        }

        $gecerli = [];
        $gecersiz = [];
        foreach ($hamlar as $ham) {
            $no = ornek_sms_numara_temizle($ham);
            $no === null ? $gecersiz[] = $ham : $gecerli[$no] = true;
        }
        $gecerli = array_map('strval', array_keys($gecerli));   // sayısal anahtarlar int'e dönmesin
        if (!$gecerli) {
            throw new McpAracHata('Gecerli telefon numarasi yok.' . ($gecersiz ? ' Gecersiz: ' . implode(', ', $gecersiz) : ''));
        }
        if (count($gecerli) > self::NUMARA_UST_SINIR) {
            throw new McpAracHata('Tek seferde en fazla ' . self::NUMARA_UST_SINIR . ' numaraya gonderilebilir.');
        }

        return compact('mesaj', 'kanal', 'gecerli', 'gecersiz', 'personel', 'bulunamayan') + [
            'ticari' => !empty($arg['ticari']),
            'tekrar' => count($hamlar) - count($gecersiz) - count($gecerli),
        ];
    }

    /** GSM 7-bit dışı (Türkçe ğ, ş, ı ...) karakter varsa SMS başına 70/67, yoksa 160/153 karakter */
    private static function smsBoyu(string $mesaj): int
    {
        $uzunluk = mb_strlen($mesaj, 'UTF-8');
        $unicode = (bool)preg_match('/[^\x0A\x0D\x20-\x7E£¥èéùìòÇØøÅåÄÖÑÜ§¿äöñüà€]/u', $mesaj);
        [$tek, $parca] = $unicode ? [70, 67] : [160, 153];
        return $uzunluk <= $tek ? 1 : (int)ceil($uzunluk / $parca);
    }

    public function onizle(array $arg, McpCagri $c): array
    {
        $h = $this->hazirla($arg, $c);
        $boy = self::smsBoyu($h['mesaj']);
        $paket = $h['kanal']['toplu_destek'] ? (int)ceil(count($h['gecerli']) / max(1, (int)$h['kanal']['toplu_limit'])) : count($h['gecerli']);

        return [
            'yapilacak'      => count($h['gecerli']) . ' numaraya SMS gonderilecek',
            'kanal'          => ['id' => (int)$h['kanal']['id'], 'ad' => $h['kanal']['ad'], 'baslik' => $h['kanal']['sender']],
            'ileti_turu'     => $h['ticari'] ? 'TICARI (IYS onayi gerekir)' : 'BILGILENDIRME',
            'mesaj'          => $h['mesaj'],
            'karakter'       => mb_strlen($h['mesaj'], 'UTF-8'),
            'sms_boyu'       => $boy,
            'tahmini_kredi'  => $boy * count($h['gecerli']),
            'alici_sayisi'   => count($h['gecerli']),
            'alicilar'       => $h['gecerli'],
            'personel'       => $h['personel'],
            'gecersiz'       => $h['gecersiz'],
            'tekrar_elenen'  => $h['tekrar'],
            'bulunamayan_personel' => $h['bulunamayan'],
            'istek_sayisi'   => $paket,
        ];
    }

    public function uygula(array $arg, McpCagri $c): array
    {
        $h = $this->hazirla($arg, $c);
        $kaynak = $c->adSoyad() . ' (Claude)';
        if (count($h['gecerli']) > 20) {
            set_time_limit(0);
            ignore_user_abort(true);
        }

        $sonuc = ornek_sms_send_bulk($h['gecerli'], $h['mesaj'], $h['kanal'], 'Portal - ' . $kaynak, $h['ticari']);

        // sms-gonder.php smsGonder() ile aynı log
        $simdi = date('Y-m-d H:i:s');
        $satirlar = [];
        $hatalar = [];
        foreach ($sonuc['numara_sonuc'] as $no => $r) {
            $satirlar[] = [
                'kanal_id'     => $h['kanal']['id'],
                'islem_tipi'   => $h['ticari'] ? 'SMS_TICARI' : 'SMS_MANUEL',
                'istek'        => $h['mesaj'],
                'cevap'        => $r['response'] !== '' ? $r['response'] : 'Yanit yok',
                'durum'        => $r['success'],
                'hata'         => $r['success'] ? null : $r['error'],
                'hedef'        => $no,
                'kullanici_id' => null,
                'ip'           => $_SERVER['REMOTE_ADDR'] ?? null,
                'kaynak'       => $kaynak,
                'olusturan'    => $c->kullaniciId(),
                'tarih'        => $simdi,
            ];
            if (!$r['success']) {
                $hatalar[] = ['numara' => $no, 'hata' => mb_substr((string)$r['error'], 0, 200, 'UTF-8')];
            }
        }
        ornek_entegrasyon_log_toplu($c->db(), $satirlar);

        return [
            'gonderildi' => $sonuc['basarili'] > 0,
            'kanal'      => $h['kanal']['ad'],
            'toplam'     => $sonuc['toplam'],
            'basarili'   => $sonuc['basarili'],
            'basarisiz'  => $sonuc['basarisiz'],
            'gecersiz'   => $sonuc['gecersiz'],
            'hatalar'    => $hatalar,
            'log'        => 'EntegrasyonLoglari (SMS Log Kayitlari sayfasi), kaynak: ' . $kaynak,
        ];
    }

    public function kayitRef(array $arg, array $sonuc): ?string
    {
        return isset($sonuc['toplam']) ? 'sms:' . $sonuc['toplam'] . '_numara' : null;
    }
}
