<?php

define('DATA_DIR', __DIR__ . '/data/');
define('SERVICES_FILE', DATA_DIR . 'services.json');
define('SETTINGS_FILE', DATA_DIR . 'settings.json');
define('CERTS_DIR', DATA_DIR . 'certs/');
define('KNOWN_HOSTS_FILE', DATA_DIR . 'known_hosts');
define('ZEROSSL_API_BASE', 'https://api.zerossl.com');

// CORS headers for development
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}


// ---------------------------------------------------------------------------
// Authentication — every endpoint that includes this file requires a login,
// unless it defines PUBLIC_ENDPOINT first (only api/auth.php does).
// ---------------------------------------------------------------------------

require_once __DIR__ . '/lib/OidcAuth.php';

function oidcAuth(): OidcAuth
{
    static $auth = null;
    if ($auth === null) {
        $localFile = __DIR__ . '/config.local.php';
        $local     = is_file($localFile) ? require $localFile : [];
        $auth      = new OidcAuth($local['oidc'] ?? []);
    }
    return $auth;
}

function refuseMisconfiguredAuth(OidcAuth $auth): never
{
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error'   => 'OIDC login is not fully configured. Missing: ' . implode(', ', $auth->missingSettings()),
    ]);
    exit;
}

if (!defined('PUBLIC_ENDPOINT') && oidcAuth()->isEnabled()) {
    if (oidcAuth()->missingSettings()) {
        refuseMisconfiguredAuth(oidcAuth());
    }
    if (oidcAuth()->currentUser() === null) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Login required']);
        exit;
    }
}
