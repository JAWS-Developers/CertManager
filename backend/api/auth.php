<?php

/**
 * Login endpoints. This file itself is the OIDC redirect URI:
 *   GET  ?action=me      – login state for the frontend
 *   GET  ?action=login   – redirect to the identity provider
 *   GET  ?state=…&code=… – redirect back from the identity provider
 *   POST ?action=logout  – close the session
 */

define('PUBLIC_ENDPOINT', true);
require_once __DIR__ . '/../config.php';

$auth   = oidcAuth();
$action = $_GET['action'] ?? (isset($_GET['state']) ? 'callback' : 'me');
$route  = $_SERVER['REQUEST_METHOD'] . ' ' . $action;

if ($auth->isEnabled() && $auth->missingSettings()) {
    refuseMisconfiguredAuth($auth);
}
if (!$auth->isEnabled() && $route !== 'GET me') {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'OIDC login is not configured']);
    exit;
}

header('Cache-Control: no-store');

switch ($route) {
    case 'GET me':
        $user = $auth->isEnabled() ? $auth->currentUser() : null;
        echo json_encode([
            'success'       => true,
            'enabled'       => $auth->isEnabled(),
            'authenticated' => $user !== null,
            'user'          => $user,
        ]);
        break;

    case 'GET login':
        try {
            header('Location: ' . $auth->beginLogin());
        } catch (Throwable $e) {
            error_log('OIDC login failed: ' . $e->getMessage());
            header('Location: /?login_error=provider');
        }
        break;

    case 'GET callback':
        try {
            $auth->completeLogin($_GET);
            header('Location: /');
        } catch (Throwable $e) {
            // Details go to the server log only, the browser gets a generic code
            error_log('OIDC login failed: ' . $e->getMessage());
            header('Location: /?login_error=failed');
        }
        break;

    case 'POST logout':
        echo json_encode(['success' => true, 'logout_url' => $auth->logout()]);
        break;

    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Unknown action']);
}
