<?php
/**
 * GLAIMAGAIN - API v1: Ping / Key Verification
 * GET /api/v1/ping
 */

require_once __DIR__ . '/_auth.php';
apiRequireGet();

$pdo = apiGetDb();
$keyRecord = apiAuthenticate($pdo, 'ping');

try {
    $stats = $pdo->query("
        SELECT
            COUNT(*) AS total_products,
            SUM(CASE WHEN `status` = 'active' THEN 1 ELSE 0 END) AS active_products,
            SUM(CASE WHEN `status` = 'inactive' THEN 1 ELSE 0 END) AS inactive_products,
            MIN(DATE(`created_at`)) AS min_date,
            MAX(DATE(`created_at`)) AS max_date,
            MAX(`updated_at`) AS last_updated_at
        FROM `products`
    ")->fetch() ?: [];

    $catCount = (int)$pdo->query("SELECT COUNT(*) FROM `categories`")->fetchColumn();

    apiLogRequest($pdo, (int)$keyRecord['id'], 'ping', [], 1, 200);

    apiJson([
        'success'         => true,
        'store_name'      => apiGetSetting($pdo, 'site_name', APP_NAME),
        'tagline'         => apiGetSetting($pdo, 'site_tagline', 'FASHION BEYOND TODAY'),
        'timezone'        => date_default_timezone_get(),
        'server_time'     => date('Y-m-d H:i:s'),
        'currency_code'   => 'INR',
        'currency_symbol' => SITE_CURRENCY,
        'api_version'     => GLAIMAGAIN_API_VERSION,
        'key_label'       => $keyRecord['name'],
        'key_prefix'      => $keyRecord['key_prefix'],
        'scopes'          => $keyRecord['scopes'],
        'total_products'  => (int)($stats['total_products'] ?? 0),
        'counts'          => [
            'all'        => (int)($stats['total_products'] ?? 0),
            'active'     => (int)($stats['active_products'] ?? 0),
            'inactive'   => (int)($stats['inactive_products'] ?? 0),
            'categories' => $catCount,
        ],
        'date_range'      => [
            'min_date'        => $stats['min_date'] ?? null,
            'max_date'        => $stats['max_date'] ?? null,
            'last_updated_at' => $stats['last_updated_at'] ?? null,
        ],
    ]);
} catch (Throwable $e) {
    error_log('API ping error: ' . $e->getMessage());
    apiLogRequest($pdo, (int)$keyRecord['id'], 'ping', [], 0, 500);
    apiError('Unable to retrieve store metadata.', 500, 'INTERNAL_ERROR');
}
