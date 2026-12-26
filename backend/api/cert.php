<?php

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/Services.php';
require_once __DIR__ . '/../lib/ZeroSSL.php';
require_once __DIR__ . '/../lib/CertManager.php';
require_once __DIR__ . '/../lib/CommandRunner.php';
require_once __DIR__ . '/../lib/ImapMailbox.php';
require_once __DIR__ . '/../lib/VerificationEmails.php';

$serviceStore = new Services(SERVICES_FILE);
$certManager  = new CertManager();

$method = $_SERVER['REQUEST_METHOD'];
$input  = json_decode(file_get_contents('php://input'), true) ?? [];

// Load ZeroSSL API key from settings
function getZeroSSL(): ZeroSSL
{
    $settingsRaw = file_get_contents(SETTINGS_FILE);
    $settings    = json_decode($settingsRaw ?? '{}', true) ?? [];
    $apiKey      = $settings['zerossl_api_key'] ?? '';
    if (empty($apiKey)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'ZeroSSL API key is not configured. Go to Settings to add it.']);
        exit;
    }
    return new ZeroSSL($apiKey);
}

switch ($method) {
    case 'GET':
        handleGet();
        break;
    case 'POST':
        handlePost($input);
        break;
    default:
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
}

// ---------------------------------------------------------------------------

function handleGet(): void
{
    global $serviceStore;
    $action    = $_GET['action'] ?? 'status';
    $serviceId = $_GET['service_id'] ?? null;

    if ($action === 'status' || $action === 'restart_status') {
        if (!$serviceId) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'service_id is required']);
            return;
        }
        $service = $serviceStore->getById($serviceId);
        if (!$service) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Service not found']);
            return;
        }
        if ($action === 'restart_status') {
            echo json_encode(['success' => true, 'restart' => currentRestart($service)]);
            return;
        }
        if (isSelfSigned($service)) {
            $serviceStore->update($serviceId, ['cert_status' => selfSignedStatus($service)]);
            echo json_encode(['success' => true, 'service' => $serviceStore->getById($serviceId)]);
            return;
        }
        if (empty($service['cert_id'])) {
            echo json_encode(['success' => true, 'cert_status' => 'none', 'service' => $service]);
            return;
        }

        $zerossl = getZeroSSL();
        $cert    = $zerossl->getCertificate($service['cert_id']);
        if (!empty($cert['id'])) {
            $serviceStore->update($serviceId, [
                'cert_status' => mapZeroSSLStatus($cert['status'] ?? ''),
                'cert_expiry' => $cert['expires'] ?? null,
            ]);
        }
        echo json_encode(['success' => true, 'cert' => $cert, 'service' => $serviceStore->getById($serviceId)]);
        return;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Unknown action']);
}

// ---------------------------------------------------------------------------

function handlePost(array $input): void
{
    global $serviceStore, $certManager;

    $action    = $input['action'] ?? '';
    $serviceId = $input['service_id'] ?? null;

    if (!$serviceId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'service_id is required']);
        return;
    }

    $service = $serviceStore->getById($serviceId);
    if (!$service) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Service not found']);
        return;
    }

    switch ($action) {
        case 'request':
            actionRequest($service, $certManager);
            break;
        case 'verify':
            actionVerify($service, $certManager);
            break;
        case 'install':
            actionInstall($service, $certManager);
            break;
        case 'restart':
            actionRestart($service, $certManager, (string) ($input['restart_id'] ?? ''));
            break;
        case 'renew':
            actionRenew($service, $certManager);
            break;
        case 'read_inbox':
            actionReadInbox($service);
            break;
        case 'resend_verification':
            actionResendVerification($service);
            break;
        default:
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Unknown action']);
    }
}

// ---------------------------------------------------------------------------
// Actions
// ---------------------------------------------------------------------------

function actionRequest(array $service, CertManager $certManager): void
{
    global $serviceStore;

    $domains = $service['domains'] ?? [];
    if (empty($domains)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'No domains configured for this service']);
        return;
    }

    if (isSelfSigned($service)) {
        actionGenerateSelfSigned($service, $certManager);
        return;
    }

    try {
        // 1. Generate private key + CSR
        $privateKey = $certManager->generatePrivateKey();
        $csr        = $certManager->generateCSR($privateKey, $domains);

        // 2. Create certificate request on ZeroSSL
        $zerossl = getZeroSSL();
        $cert    = $zerossl->createCertificate($domains, $csr, 90);

        if (!empty($cert['error'])) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => $cert['error']['type'] ?? 'ZeroSSL error', 'details' => $cert]);
            return;
        }

        $certId            = $cert['id'] ?? null;
        $validationDetails = $cert['validation'] ?? [];

        if (!$certId) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'No certificate ID returned by ZeroSSL', 'raw' => $cert]);
            return;
        }

        // 3. Store the private key and cert info
        $serviceStore->update($service['id'], [
            'cert_id'        => $certId,
            'cert_status'    => 'pending_validation',
            'private_key'    => $privateKey,
            'certificate'    => null,
            'validation'     => $validationDetails,
            // ZeroSSL matches verification emails to domains by position, so keep
            // the list as requested even if the service is edited afterwards
            'cert_domains'   => $domains,
            'cert_expiry'    => null,
        ]);

        // 4. Handle verification method
        $verificationMethod = $service['verification_method'] ?? 'http';

        if ($verificationMethod === 'http') {
            $result = handleHttpValidation($service, $certId, $validationDetails, $certManager, $zerossl);
            echo json_encode($result);
        } else {
            // EMAIL verification — one address per domain, each on its own domain
            $emails    = VerificationEmails::resolve($domains, $service, $validationDetails);
            $challenge = $zerossl->initiateVerification($certId, 'EMAIL', $emails);

            // Check whether ZeroSSL reported an error
            if (!empty($challenge['error'])) {
                $errMsg = is_array($challenge['error'])
                    ? ($challenge['error']['type'] ?? json_encode($challenge['error']))
                    : (string) $challenge['error'];
                echo json_encode([
                    'success'     => false,
                    'error'       => "ZeroSSL challenge error: {$errMsg}",
                    'cert_id'     => $certId,
                    'cert_status' => 'pending_validation',
                    'details'     => $challenge,
                ]);
                return;
            }

            echo json_encode([
                'success'     => true,
                'message'     => "Verification email sent to " . implode(', ', array_unique($emails)) . ". Click \"Auto-Verify from Inbox\" once it arrives.",
                'cert_id'     => $certId,
                'cert_status' => 'pending_validation',
                'challenge'   => $challenge,
            ]);
        }
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
}

/**
 * Where the certificate of a service is written: the configured path(s) or, when
 * there is none, two files in the application's own data directory.
 *
 * @return array{0: string, 1: string} Certificate and key path; the same path twice
 *                                     when both go into a single file.
 */
function installPaths(array $service): array
{
    $certPath = $service['cert_path'] ?? '';
    if ($certPath === '') {
        $dir = CERTS_DIR . $service['id'];
        return ["{$dir}/cert.pem", "{$dir}/key.pem"];
    }
    return [$certPath, !empty($service['split_files']) ? ($service['key_path'] ?? '') : $certPath];
}

function isSelfSigned(array $service): bool
{
    return ($service['cert_type'] ?? 'zerossl') === 'selfsigned';
}

function selfSignedStatus(array $service): string
{
    if (empty($service['certificate'])) {
        return 'none';
    }
    $secondsLeft = strtotime($service['cert_expiry']) - time();
    return $secondsLeft <= 0 ? 'expired' : ($secondsLeft < 30 * 86400 ? 'expiring_soon' : 'issued');
}

/** Self-signed certificates need no CA and no verification: they are ready at once. */
function actionGenerateSelfSigned(array $service, CertManager $certManager): void
{
    global $serviceStore;

    try {
        $days = max(1, min(3650, (int) ($service['validity_days'] ?? 365)));
        $new  = $certManager->generateSelfSigned($service['domains'], $days);
        $serviceStore->update($service['id'], [
            'cert_id'     => null,
            'cert_status' => 'issued',
            'cert_expiry' => $new['expires'],
            'certificate' => $new['certificate'],
            'private_key' => $new['private_key'],
            'validation'  => null,
        ]);
        echo json_encode([
            'success'     => true,
            'message'     => "Self-signed certificate created (valid {$days} days). It still has to be installed.",
            'cert_status' => 'issued',
            'cert_expiry' => $new['expires'],
        ]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
}

function actionVerify(array $service, CertManager $certManager): void
{
    global $serviceStore;

    $certId = $service['cert_id'] ?? null;
    if (!$certId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'No certificate request found for this service. Request a certificate first.']);
        return;
    }

    try {
        $zerossl           = getZeroSSL();
        $verificationMethod = $service['verification_method'] ?? 'http';
        $zsMethod          = ($verificationMethod === 'http') ? 'HTTP_CSR_HASH' : 'EMAIL';

        // Re-trigger validation if needed
        $challenge = $zerossl->verifyDomain($certId, $zsMethod);

        // Poll status
        $cert = $zerossl->getCertificate($certId);
        $status = mapZeroSSLStatus($cert['status'] ?? '');

        $serviceStore->update($service['id'], [
            'cert_status' => $status,
            'cert_expiry' => $cert['expires'] ?? null,
        ]);

        echo json_encode([
            'success'     => true,
            'cert_status' => $status,
            'cert'        => $cert,
            'challenge'   => $challenge,
        ]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
}

function actionInstall(array $service, CertManager $certManager): void
{
    global $serviceStore;

    $certId     = $service['cert_id'] ?? null;
    $privateKey = $service['private_key'] ?? null;

    $selfSigned = isSelfSigned($service);
    if ($selfSigned ? empty($service['certificate']) : !$certId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'No certificate found. Request or generate one first.']);
        return;
    }
    if (!$privateKey) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Private key not found. Please request a new certificate.']);
        return;
    }

    try {
        if ($selfSigned) {
            $certPem     = $service['certificate'];
            $caBundlePem = '';
            $expires     = $service['cert_expiry'];
            $newStatus   = selfSignedStatus($service);
        } else {
            $zerossl = getZeroSSL();

            // 1. Check that cert is issued
            $cert   = $zerossl->getCertificate($certId);
            $status = $cert['status'] ?? '';
            if ($status !== 'issued') {
                http_response_code(400);
                echo json_encode([
                    'success' => false,
                    'error'   => "Certificate is not issued yet (status: {$status}). Verify domain ownership first.",
                ]);
                return;
            }

            // 2. Download certificate
            $download = $zerossl->downloadCertificate($certId);
            if (empty($download['certificate.crt'])) {
                http_response_code(500);
                echo json_encode(['success' => false, 'error' => 'Failed to download certificate', 'raw' => $download]);
                return;
            }

            $certPem     = $download['certificate.crt'];
            $caBundlePem = $download['ca_bundle.crt'] ?? '';
            $expires     = $cert['expires'] ?? null;
            $newStatus   = 'issued';
        }

        // 3. Write files to disk
        [$certPath, $keyPath] = installPaths($service);
        if ($keyPath === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'key_path must be configured when split files mode is enabled']);
            return;
        }
        if ($keyPath === $certPath) {
            $certManager->installCertificate($certPem, $caBundlePem, $privateKey, $certPath);
        } else {
            $certManager->installCertificateSplit($certPem, $caBundlePem, $privateKey, $certPath, $keyPath);
        }

        // 4. Clean up HTTP validation file if present
        $webrootPath = $service['webroot_path'] ?? '';
        $validation  = $service['validation'] ?? [];
        $filename    = extractValidationFilename($validation, $service['domains'][0] ?? '');
        if ($webrootPath && $filename) {
            $certManager->removeValidationFile($webrootPath, $filename);
        }

        // 5. Update service record
        $serviceStore->update($service['id'], [
            'cert_status' => $newStatus,
            'cert_expiry' => $expires,
        ]);

        echo json_encode([
            'success'          => true,
            'message'          => 'Certificate installed successfully',
            'cert_expiry'      => $expires,
            // The client runs the restart as a separate request: when the command
            // restarts the web server serving this app, that connection is cut.
            'restart_required' => trim($service['restart_command'] ?? '') !== '',
        ]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
}

/**
 * Run the service's restart command.
 *
 * The state is saved before and after the command: if the response is lost
 * because the web server itself was restarted, the client reads the outcome
 * through GET ?action=restart_status, using $restartId to recognise its run.
 */
function actionRestart(array $service, CertManager $certManager, string $restartId): void
{
    global $serviceStore;

    // Keep going (and record the outcome) even if the connection drops
    ignore_user_abort(true);

    $serviceStore->update($service['id'], [
        'last_restart' => ['id' => $restartId, 'state' => 'running', 'worker' => processTag(getmypid())],
    ]);

    try {
        $material = $certManager->readInstalled(...installPaths($service));
        $material['domain'] = $service['domains'][0] ?? '';

        $result = (new CommandRunner(KNOWN_HOSTS_FILE))->run($service['restart_command'] ?? '', $material, [
            'host'     => trim($service['restart_ssh_host'] ?? ''),
            'user'     => trim($service['restart_ssh_user'] ?? ''),
            'password' => $service['restart_ssh_password'] ?? '',
            'sudo'     => !empty($service['restart_ssh_sudo']),
        ]);
    } catch (Throwable $e) {
        $result = ['output' => $e->getMessage(), 'exit_code' => 1];
    }

    $restart = [
        'id'        => $restartId,
        'state'     => 'finished',
        'output'    => $result['output'],
        'exit_code' => $result['exit_code'],
    ];
    $serviceStore->update($service['id'], ['last_restart' => $restart]);

    echo json_encode(['success' => true, 'restart' => $restart], JSON_INVALID_UTF8_SUBSTITUTE);
}

/** Identifies a process even if its PID is reused later; null where /proc is missing. */
function processTag(int $pid): ?string
{
    $stat = @file_get_contents("/proc/{$pid}/stat");
    if (!$stat) {
        return null;
    }
    // The fields after the parenthesised name start at number 3; 22 is the start time
    $fields = explode(' ', substr($stat, strrpos($stat, ')') + 2));
    return "{$pid}:{$fields[19]}";
}

/** The last run, marked as interrupted if the process that was handling it is gone. */
function currentRestart(array $service): ?array
{
    $restart = $service['last_restart'] ?? null;
    $worker  = $restart['worker'] ?? null;
    if (($restart['state'] ?? '') === 'running' && $worker !== null
        && processTag((int) $worker) !== $worker) {
        $restart['state'] = 'interrupted';
    }
    return $restart;
}

function actionRenew(array $service, CertManager $certManager): void
{
    global $serviceStore;

    // Cancel old cert if still pending
    $oldCertId = $service['cert_id'] ?? null;
    if ($oldCertId) {
        try {
            $zerossl = getZeroSSL();
            $oldCert = $zerossl->getCertificate($oldCertId);
            if (in_array($oldCert['status'] ?? '', ['draft', 'pending_validation'], true)) {
                $zerossl->cancelCertificate($oldCertId);
            }
        } catch (Throwable) {
            // Best effort – continue even if cancel fails
        }
    }

    // Clear old cert data and request a fresh certificate
    $serviceStore->update($service['id'], [
        'cert_id'     => null,
        'cert_status' => 'none',
        'private_key' => null,
        'certificate' => null,
        'validation'  => null,
    ]);

    // Reload updated service and request a new one
    $updatedService = $serviceStore->getById($service['id']);
    actionRequest($updatedService, $certManager);
}

// ---------------------------------------------------------------------------

function actionReadInbox(array $service): void
{
    $settingsRaw = @file_get_contents(SETTINGS_FILE);
    $settings    = json_decode($settingsRaw ?: '{}', true) ?? [];

    $host       = $settings['imap_host']       ?? '';
    $port       = (int) ($settings['imap_port'] ?? 993);
    $encryption = $settings['imap_encryption'] ?? 'ssl';
    $username   = $settings['imap_username']   ?? '';
    $password   = $settings['imap_password']   ?? '';

    if (empty($host) || empty($username) || empty($password)) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error'   => 'IMAP mailbox is not configured. Go to Settings to set up the verification inbox.',
        ]);
        return;
    }

    try {
        $imap   = new ImapMailbox($host, $port, $encryption, $username, $password);
        $emails = $imap->fetchVerificationEmails();

        // Permanently delete the fetched emails so they don't pile up.
        if (!empty($emails)) {
            $uids = array_column($emails, 'uid');
            $imap->deleteEmailsByUid($uids);
        }

        echo json_encode([
            'success' => true,
            'emails'  => $emails,
            'count'   => count($emails),
        ]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
}

// ---------------------------------------------------------------------------

function actionResendVerification(array $service): void
{
    $certId = $service['cert_id'] ?? null;
    if (!$certId) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error'   => 'No certificate request found for this service. Request a certificate first.',
        ]);
        return;
    }

    $domains = $service['cert_domains'] ?? $service['domains'] ?? [];

    try {
        $zerossl   = getZeroSSL();
        $emails    = VerificationEmails::resolve($domains, $service, $service['validation'] ?? []);
        $challenge = $zerossl->initiateVerification($certId, 'EMAIL', $emails);

        if (!empty($challenge['error'])) {
            $errMsg = is_array($challenge['error'])
                ? ($challenge['error']['type'] ?? json_encode($challenge['error']))
                : (string) $challenge['error'];
            echo json_encode([
                'success' => false,
                'error'   => "ZeroSSL challenge error: {$errMsg}",
                'details' => $challenge,
            ]);
            return;
        }

        echo json_encode([
            'success' => true,
            'message' => 'Verification email resent to ' . implode(', ', array_unique($emails)) . '.',
        ]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
}

// ---------------------------------------------------------------------------

function handleHttpValidation(
    array $service,
    string $certId,
    array $validationDetails,
    CertManager $certManager,
    ZeroSSL $zerossl
): array {
    global $serviceStore;

    // Initiate HTTP_CSR_HASH challenge
    $challenge = $zerossl->initiateVerification($certId, 'HTTP_CSR_HASH');

    // Extract file info from validation details
    $domain   = $service['domains'][0] ?? '';
    $domainValidation = $validationDetails['other_methods'][$domain] ?? $validationDetails['other_methods'][array_key_first($validationDetails['other_methods'] ?? [])] ?? null;

    $filename = null;
    $content  = null;

    if ($domainValidation) {
        $fileUrl = $domainValidation['file_validation_url_http'] ?? $domainValidation['file_validation_url_https'] ?? '';
        $parts   = explode('/', $fileUrl);
        $filename = end($parts);
        $content  = implode("\n", $domainValidation['file_validation_content'] ?? []);
    }

    // Fallback: parse from challenge response
    if (!$filename && !empty($challenge['details'])) {
        foreach ($challenge['details'] as $domainChallenge) {
            if (!empty($domainChallenge['file_validation_url_http'])) {
                $parts   = explode('/', $domainChallenge['file_validation_url_http']);
                $filename = end($parts);
                $content  = implode("\n", $domainChallenge['file_validation_content'] ?? []);
                break;
            }
        }
    }

    $webrootPath = $service['webroot_path'] ?? '';
    if ($webrootPath && $filename && $content) {
        $certManager->createValidationFile($webrootPath, $filename, $content);
        $serviceStore->update($service['id'], [
            'validation_filename' => $filename,
        ]);

        return [
            'success'     => true,
            'message'     => 'Validation file created. Waiting for ZeroSSL to verify it (this may take a few minutes).',
            'cert_id'     => $certId,
            'cert_status' => 'pending_validation',
            'validation_url' => "http://{$domain}/.well-known/pki-validation/{$filename}",
        ];
    }

    return [
        'success'     => true,
        'message'     => 'Certificate request created. Please verify domain ownership manually.',
        'cert_id'     => $certId,
        'cert_status' => 'pending_validation',
        'challenge'   => $challenge,
        'validation'  => $validationDetails,
    ];
}

function mapZeroSSLStatus(string $status): string
{
    return match ($status) {
        'draft', 'pending_validation' => 'pending_validation',
        'issued'                       => 'issued',
        'cancelled', 'revoked'         => 'cancelled',
        'expiring_soon'                => 'expiring_soon',
        default                        => $status ?: 'none',
    };
}

function extractValidationFilename(array $validation, string $domain): ?string
{
    $domainValidation = $validation['other_methods'][$domain] ?? null;
    if (!$domainValidation) {
        return null;
    }
    $fileUrl = $domainValidation['file_validation_url_http'] ?? '';
    if (!$fileUrl) {
        return null;
    }
    $parts = explode('/', $fileUrl);
    return end($parts) ?: null;
}
