<?php

// Copy to config.local.php (ignored by git) and fill in the values of the
// authentik provider. OIDC_* environment variables take precedence.
return [
    'oidc' => [
        'issuer'        => 'https://authentik.example.com/application/o/certmanager/',
        'client_id'     => '',
        'client_secret' => '',
        // Must match the redirect URI registered in authentik exactly
        'redirect_uri'  => 'https://certmanager.example.com/api/auth.php',
    ],
];
