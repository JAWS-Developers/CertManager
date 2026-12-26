<?php

/**
 * GET ?id=<service id> – download the public certificate of a service, to
 * install it as trusted on a computer.
 *
 * No login on purpose, so that the link works on any computer: the server
 * already shows this certificate to everyone who connects. The private key and
 * any other service detail must never be part of the response.
 */

define('PUBLIC_ENDPOINT', true);
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/Services.php';
require_once __DIR__ . '/../lib/CertManager.php';

$id      = $_GET['id'] ?? '';
$service = is_string($id) ? (new Services(SERVICES_FILE))->getById($id) : null;
$pem     = null;

if ($service) {
    try {
        // The installed certificate is the one clients actually see
        $pem = (new CertManager())->readInstalled(...installPaths($service))['cert'];
    } catch (RuntimeException) {
        $pem = $service['certificate'] ?? null; // self-signed, not installed yet
    }
}

// Only the first certificate: the chain, if any, is already trusted
if (!$pem || !openssl_x509_export($pem, $certificate)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Certificate not available. It has to be installed first.';
    exit;
}

$name = preg_replace('/[^a-z0-9.-]+/i', '_', $service['domains'][0] ?? 'certificate');
header('Content-Type: application/x-x509-ca-cert');
header("Content-Disposition: attachment; filename=\"{$name}.crt\"");
header('Cache-Control: no-store');
echo $certificate;
