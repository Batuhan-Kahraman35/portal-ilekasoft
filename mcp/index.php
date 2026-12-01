<?php
/**
 * MCP uç noktası. claude.ai > Ayarlar > Bağlayıcılar > Özel bağlayıcı ekle: https://portal.ornekfirma.com/mcp
 */
require_once __DIR__ . '/../admin/includes/PortalMcpBaglam.php';
McpSunucu::mcp(new PortalMcpBaglam());
