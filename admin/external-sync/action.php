<?php
/**
 * GLAIMAGAIN - Admin External Sync AJAX Proxy Endpoint
 * Handles: connect, disconnect, preview (POST JSON only, Admin Auth + CSRF required)
 */

header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/admin-auth.php';
require_once __DIR__ . '/../../includes/buller-api-client.php';

function extJson(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if (!isAdminLoggedIn() || !getCurrentAdmin()) {
    extJson(['success' => false, 'message' => 'Admin session expired. Please log in again.'], 401);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    extJson(['success' => false, 'message' => 'Method not allowed.'], 405);
}

$input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
$csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($input['csrf_token'] ?? '');
if (!verifyCsrfToken($csrf)) {
    extJson(['success' => false, 'message' => 'CSRF security validation failed. Please refresh the page.'], 403);
}

$pdo = getDb();
$action = trim((string)($input['action'] ?? ''));

if ($action === 'connect') {
    $saved = BullerApiClient::getActiveCredentials($pdo);
    $rawUrl = trim((string)($input['base_url'] ?? ($saved['base_url'] ?? '')));
    $rawKey = trim((string)($input['api_key'] ?? ''));
    $useSaved = ($rawKey === '' && !empty($saved['api_key']) && !empty($input['use_saved']));
    if ($useSaved) {
        $rawKey = $saved['api_key'];
        if ($rawUrl === '') $rawUrl = $saved['base_url'];
    }
    $saveEncrypted = !empty($input['save_encrypted']);

    $urlCheck = BullerApiClient::normalizeBaseUrl($rawUrl);
    if (!$urlCheck['ok']) {
        extJson(['success' => false, 'message' => $urlCheck['error']], 400);
    }
    $baseUrl = $urlCheck['url'];

    if ($rawKey === '') {
        extJson(['success' => false, 'message' => 'Please paste your Buller Leather API key.'], 400);
    }

    $ping = BullerApiClient::ping($baseUrl, $rawKey);
    if (!$ping['ok']) {
        extJson(['success' => false, 'message' => $ping['error'] ?? 'Connection failed.'], $ping['status'] >= 400 ? $ping['status'] : 502);
    }

    $meta = BullerApiClient::meta($baseUrl, $rawKey);
    $cats = BullerApiClient::categories($baseUrl, $rawKey);

    $shouldPersist = $useSaved ? (bool)($saved['persisted'] ?? $saveEncrypted) : $saveEncrypted;
    BullerApiClient::saveCredentials($pdo, $baseUrl, $rawKey, $shouldPersist);

    extJson([
        'success'    => true,
        'base_url'   => $baseUrl,
        'key_prefix' => substr($rawKey, 0, 14),
        'persisted'  => $shouldPersist,
        'ping'       => $ping['data'],
        'meta'       => $meta['ok'] ? $meta['data'] : null,
        'categories' => $cats['ok'] ? ($cats['data']['categories'] ?? []) : [],
    ]);
}

if ($action === 'disconnect') {
    BullerApiClient::clearCredentials($pdo);
    extJson(['success' => true, 'message' => 'Disconnected and saved API key deleted.']);
}

if ($action === 'preview') {
    $creds = BullerApiClient::getActiveCredentials($pdo);
    if (!$creds) {
        extJson(['success' => false, 'message' => 'Not connected. Please paste your Buller Leather API key first.'], 401);
    }

    $filters = BullerApiClient::buildApiFiltersFromInput($input);
    unset($filters['ids']);
    $filters['page'] = max(1, (int)($input['page'] ?? 1));
    $filters['per_page'] = min(100, max(10, (int)($input['per_page'] ?? 20)));
    $filters['include_images'] = '1';
    $filters['include_pricing'] = '1';
    $filters['include_reviews'] = '0';

    $res = BullerApiClient::products($creds['base_url'], $creds['api_key'], $filters);
    if (!$res['ok']) {
        extJson(['success' => false, 'message' => $res['error'] ?? 'Failed to fetch products.'], $res['status'] >= 400 ? $res['status'] : 502);
    }

    extJson([
        'success'  => true,
        'meta'     => $res['data']['meta'] ?? [],
        'products' => $res['data']['products'] ?? [],
    ]);
}

extJson(['success' => false, 'message' => 'Unknown action.'], 400);
