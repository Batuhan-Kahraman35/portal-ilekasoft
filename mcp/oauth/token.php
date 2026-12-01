<?php
/** OAuth token uç noktası: authorization_code (PKCE S256) ve refresh_token */
require_once __DIR__ . '/../../admin/includes/PortalMcpBaglam.php';
McpSunucu::token(new PortalMcpBaglam());
