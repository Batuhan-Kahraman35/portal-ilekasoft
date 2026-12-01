<?php
/**
 * MCP OAuth yetkilendirme ekranı (authorization_endpoint)
 * Giriş yoksa panel girişine gider, giriş sonrası buraya döner (giris_sonrasi_url).
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/PortalMcpBaglam.php';

McpYetkiEkrani::calistir(new PortalMcpBaglam(), 'requireAuth', static fn() => (int)($_SESSION['user_id'] ?? 0));
