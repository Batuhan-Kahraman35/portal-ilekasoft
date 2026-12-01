-- mcp-modul kurulum (MSSQL)
-- Projenin veritabanında çalıştırılır; tekrar çalıştırılabilir (var olan tablo/indeks atlanır).
-- Mcp_Araclar kayıtları projeye özeldir, projenin kendi SQL'iyle eklenir.

-- 1) OAuth istemcileri (claude.ai dinamik kaydı)
IF OBJECT_ID(N'dbo.Mcp_Istemciler', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.Mcp_Istemciler (
        Mcp_Istemciler_id                   INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_Mcp_Istemciler PRIMARY KEY,
        Mcp_Istemciler_ClientId             VARCHAR(64)     NOT NULL,
        Mcp_Istemciler_Ad                   NVARCHAR(200)   NULL,
        Mcp_Istemciler_YonlendirmeAdresleri NVARCHAR(2000)  NOT NULL,
        Mcp_Istemciler_KayitIp              VARCHAR(50)     NULL,
        OlusturanKullanici                  INT             NULL,
        OlusturmaTarihi                     DATETIME        NOT NULL,
        GuncelleyenKullanici                INT             NULL,
        GuncellemeTarihi                    DATETIME        NULL,
        Durum                               BIT             NOT NULL CONSTRAINT DF_Mcp_Istemciler_Durum DEFAULT 1
    );
    CREATE UNIQUE INDEX UX_Mcp_Istemciler_ClientId ON dbo.Mcp_Istemciler (Mcp_Istemciler_ClientId);
END;

-- 2) Tek kullanımlık yetki kodları (5 dk)
IF OBJECT_ID(N'dbo.Mcp_YetkiKodlari', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.Mcp_YetkiKodlari (
        Mcp_YetkiKodlari_id                 INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_Mcp_YetkiKodlari PRIMARY KEY,
        Mcp_YetkiKodlari_KodHash            CHAR(64)        NOT NULL,
        Mcp_YetkiKodlari_Istemci_id         INT             NOT NULL,
        Mcp_YetkiKodlari_kullanici_id       INT             NOT NULL,
        Mcp_YetkiKodlari_YonlendirmeAdresi  NVARCHAR(500)   NOT NULL,
        Mcp_YetkiKodlari_KodMeydanOkuma     VARCHAR(128)    NOT NULL,
        Mcp_YetkiKodlari_Kapsam             NVARCHAR(200)   NULL,
        Mcp_YetkiKodlari_Kaynak             NVARCHAR(500)   NULL,
        Mcp_YetkiKodlari_SonGecerlilik      DATETIME        NOT NULL,
        Mcp_YetkiKodlari_KullanimTarihi     DATETIME        NULL,
        OlusturanKullanici                  INT             NULL,
        OlusturmaTarihi                     DATETIME        NOT NULL,
        GuncelleyenKullanici                INT             NULL,
        GuncellemeTarihi                    DATETIME        NULL,
        Durum                               BIT             NOT NULL CONSTRAINT DF_Mcp_YetkiKodlari_Durum DEFAULT 1
    );
    CREATE UNIQUE INDEX UX_Mcp_YetkiKodlari_KodHash ON dbo.Mcp_YetkiKodlari (Mcp_YetkiKodlari_KodHash);
END;

-- 3) Erişim / yenileme token'ları (yalnız SHA-256 özeti)
IF OBJECT_ID(N'dbo.Mcp_Tokenlar', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.Mcp_Tokenlar (
        Mcp_Tokenlar_id                     INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_Mcp_Tokenlar PRIMARY KEY,
        Mcp_Tokenlar_Istemci_id             INT             NOT NULL,
        Mcp_Tokenlar_kullanici_id           INT             NOT NULL,
        Mcp_Tokenlar_ErisimHash             CHAR(64)        NOT NULL,
        Mcp_Tokenlar_ErisimBitis            DATETIME        NOT NULL,
        Mcp_Tokenlar_YenilemeHash           CHAR(64)        NOT NULL,
        Mcp_Tokenlar_YenilemeBitis          DATETIME        NOT NULL,
        Mcp_Tokenlar_Kapsam                 NVARCHAR(200)   NULL,
        Mcp_Tokenlar_SonKullanim            DATETIME        NULL,
        Mcp_Tokenlar_SonIp                  VARCHAR(50)     NULL,
        Mcp_Tokenlar_IptalTarihi            DATETIME        NULL,
        OlusturanKullanici                  INT             NULL,
        OlusturmaTarihi                     DATETIME        NOT NULL,
        GuncelleyenKullanici                INT             NULL,
        GuncellemeTarihi                    DATETIME        NULL,
        Durum                               BIT             NOT NULL CONSTRAINT DF_Mcp_Tokenlar_Durum DEFAULT 1
    );
    CREATE UNIQUE INDEX UX_Mcp_Tokenlar_ErisimHash   ON dbo.Mcp_Tokenlar (Mcp_Tokenlar_ErisimHash);
    CREATE UNIQUE INDEX UX_Mcp_Tokenlar_YenilemeHash ON dbo.Mcp_Tokenlar (Mcp_Tokenlar_YenilemeHash);
    CREATE INDEX IX_Mcp_Tokenlar_kullanici_id        ON dbo.Mcp_Tokenlar (Mcp_Tokenlar_kullanici_id);
END;

-- 4) Araç tanımları (ad, başlık, açıklama, bağlı sayfa, gereken panel yetkisi)
--    Mcp_Araclar_Yetki: gor | ekle | duzenle | sil
--    Yazma araçları koddaki sınıf türünden (McpYazmaAraci) belirlenir; tablo bunu değiştiremez.
IF OBJECT_ID(N'dbo.Mcp_Araclar', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.Mcp_Araclar (
        Mcp_Araclar_id                      INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_Mcp_Araclar PRIMARY KEY,
        Mcp_Araclar_Ad                      VARCHAR(64)     NOT NULL,
        Mcp_Araclar_Baslik                  NVARCHAR(150)   NOT NULL,
        Mcp_Araclar_Aciklama                NVARCHAR(2000)  NOT NULL,
        Mcp_Araclar_sayfa_id                INT             NOT NULL,
        Mcp_Araclar_Yetki                   VARCHAR(20)     NOT NULL CONSTRAINT DF_Mcp_Araclar_Yetki DEFAULT 'gor',
        Mcp_Araclar_Sira                    INT             NOT NULL CONSTRAINT DF_Mcp_Araclar_Sira DEFAULT 0,
        OlusturanKullanici                  INT             NULL,
        OlusturmaTarihi                     DATETIME        NOT NULL,
        GuncelleyenKullanici                INT             NULL,
        GuncellemeTarihi                    DATETIME        NULL,
        Durum                               BIT             NOT NULL CONSTRAINT DF_Mcp_Araclar_Durum DEFAULT 1,
        CONSTRAINT CK_Mcp_Araclar_Yetki CHECK (Mcp_Araclar_Yetki IN ('gor', 'ekle', 'duzenle', 'sil'))
    );
    CREATE UNIQUE INDEX UX_Mcp_Araclar_Ad ON dbo.Mcp_Araclar (Mcp_Araclar_Ad);
END;

-- 5) Yazma izni (personel bazlı, tek anahtar). Kayıt yoksa veya Durum=0 ise yazma araçları görünmez.
IF OBJECT_ID(N'dbo.Mcp_YazmaIzinleri', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.Mcp_YazmaIzinleri (
        Mcp_YazmaIzinleri_id                INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_Mcp_YazmaIzinleri PRIMARY KEY,
        Mcp_YazmaIzinleri_kullanici_id      INT             NOT NULL,
        OlusturanKullanici                  INT             NULL,
        OlusturmaTarihi                     DATETIME        NOT NULL,
        GuncelleyenKullanici                INT             NULL,
        GuncellemeTarihi                    DATETIME        NULL,
        Durum                               BIT             NOT NULL CONSTRAINT DF_Mcp_YazmaIzinleri_Durum DEFAULT 1
    );
    CREATE UNIQUE INDEX UX_Mcp_YazmaIzinleri_kullanici_id ON dbo.Mcp_YazmaIzinleri (Mcp_YazmaIzinleri_kullanici_id);
END;

-- 6) Önizleme onay kodları (10 dk, tek kullanımlık, parametre özetine bağlı)
IF OBJECT_ID(N'dbo.Mcp_Onizlemeler', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.Mcp_Onizlemeler (
        Mcp_Onizlemeler_id                  INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_Mcp_Onizlemeler PRIMARY KEY,
        Mcp_Onizlemeler_kullanici_id        INT             NOT NULL,
        Mcp_Onizlemeler_Token_id            INT             NULL,
        Mcp_Onizlemeler_Arac                VARCHAR(64)     NOT NULL,
        Mcp_Onizlemeler_ParametreOzet       CHAR(64)        NOT NULL,
        Mcp_Onizlemeler_KodHash             CHAR(64)        NOT NULL,
        Mcp_Onizlemeler_SonGecerlilik       DATETIME        NOT NULL,
        Mcp_Onizlemeler_KullanimTarihi      DATETIME        NULL,
        OlusturanKullanici                  INT             NULL,
        OlusturmaTarihi                     DATETIME        NOT NULL,
        GuncelleyenKullanici                INT             NULL,
        GuncellemeTarihi                    DATETIME        NULL,
        Durum                               BIT             NOT NULL CONSTRAINT DF_Mcp_Onizlemeler_Durum DEFAULT 1
    );
    CREATE UNIQUE INDEX UX_Mcp_Onizlemeler_KodHash ON dbo.Mcp_Onizlemeler (Mcp_Onizlemeler_KodHash);
END;

-- 7) İşlem logu (her araç çağrısı)
IF OBJECT_ID(N'dbo.Mcp_IslemLog', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.Mcp_IslemLog (
        Mcp_IslemLog_id                     INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_Mcp_IslemLog PRIMARY KEY,
        Mcp_IslemLog_kullanici_id           INT             NOT NULL,
        Mcp_IslemLog_Token_id               INT             NULL,
        Mcp_IslemLog_Arac                   VARCHAR(64)     NOT NULL,
        Mcp_IslemLog_KayitRef               NVARCHAR(100)   NULL,
        Mcp_IslemLog_Onizleme               BIT             NOT NULL CONSTRAINT DF_Mcp_IslemLog_Onizleme DEFAULT 0,
        Mcp_IslemLog_Basarili               BIT             NOT NULL,
        Mcp_IslemLog_Parametreler           NVARCHAR(MAX)   NULL,
        Mcp_IslemLog_Hata                   NVARCHAR(1000)  NULL,
        Mcp_IslemLog_SureMs                 INT             NULL,
        Mcp_IslemLog_Ip                     VARCHAR(50)     NULL,
        OlusturanKullanici                  INT             NULL,
        OlusturmaTarihi                     DATETIME        NOT NULL,
        GuncelleyenKullanici                INT             NULL,
        GuncellemeTarihi                    DATETIME        NULL,
        Durum                               BIT             NOT NULL CONSTRAINT DF_Mcp_IslemLog_Durum DEFAULT 1
    );
    CREATE INDEX IX_Mcp_IslemLog_OlusturmaTarihi ON dbo.Mcp_IslemLog (OlusturmaTarihi DESC) INCLUDE (Mcp_IslemLog_id);
    CREATE INDEX IX_Mcp_IslemLog_kullanici_id    ON dbo.Mcp_IslemLog (Mcp_IslemLog_kullanici_id);
END;
