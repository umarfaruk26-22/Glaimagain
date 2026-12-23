<?php
/**
 * GLAIMAGAIN - API v1: Catalog Filter Metadata
 * GET /api/v1/meta
 */

require_once __DIR__ . '/_auth.php';
apiRequireGet();

$pdo = apiGetDb();
$keyRecord = apiAuthenticate($pdo, 'meta', 'read:products');

try {
    // 1. Counts & Price / Date Range
    $stats = $pdo->query("
        SELECT
            COUNT(*) AS total_all,
            SUM(CASE WHEN `status` = 'active' THEN 1 ELSE 0 END) AS total_active,
            SUM(CASE WHEN `status` = 'inactive' THEN 1 ELSE 0 END) AS total_inactive,
            SUM(CASE WHEN `stock` > 0 THEN 1 ELSE 0 END) AS total_in_stock,
            SUM(CASE WHEN `is_featured` = 1 THEN 1 ELSE 0 END) AS total_featured,
            SUM(CASE WHEN `is_new_arrival` = 1 THEN 1 ELSE 0 END) AS total_new_arrival,
            SUM(CASE WHEN `is_best_seller` = 1 THEN 1 ELSE 0 END) AS total_best_seller,
            MIN(`selling_price`) AS min_price,
            MAX(`selling_price`) AS max_price,
            MIN(DATE(`created_at`)) AS min_date,
            MAX(DATE(`created_at`)) AS max_date
        FROM `products`
    ")->fetch() ?: [];

    // 2. Distinct Sizes & Colors (from products CSV columns + product_variants)
    $sizesSet = [];
    $colorsSet = [];

    $pRows = $pdo->query("SELECT `sizes`, `colors` FROM `products`")->fetchAll();
    foreach ($pRows as $r) {
        foreach (apiParseCsvParam($r['sizes'] ?? '') as $s) {
            $sizesSet[$s] = true;
        }
        foreach (apiParseCsvParam($r['colors'] ?? '') as $c) {
            $colorsSet[$c] = true;
        }
    }

    if (apiKeyHasScope($keyRecord, 'read:variants')) {
        $vRows = $pdo->query("SELECT DISTINCT `size`, `color` FROM `product_variants`")->fetchAll();
        foreach ($vRows as $v) {
            $s = trim((string)($v['size'] ?? ''));
            $c = trim((string)($v['color'] ?? ''));
            if ($s !== '') $sizesSet[$s] = true;
            if ($c !== '') $colorsSet[$c] = true;
        }
    }

    $sizes = array_keys($sizesSet);
    $colors = array_keys($colorsSet);
    natcasesort($sizes);
    natcasesort($colors);

    // 3. Exportable fields filtered by key's scopes
    $exportableFields = [];
    foreach (apiExportableFields() as $field) {
        if ($field['key'] === 'images' && !apiKeyHasScope($keyRecord, 'read:images')) {
            continue;
        }
        if ($field['key'] === 'variants' && !apiKeyHasScope($keyRecord, 'read:variants')) {
            continue;
        }
        if ($field['key'] === 'reviews' && !apiKeyHasScope($keyRecord, 'read:reviews')) {
            continue;
        }
        $exportableFields[] = $field;
    }

    apiLogRequest($pdo, (int)$keyRecord['id'], 'meta', [], 1, 200);

    apiJson([
        'success'           => true,
        'timezone'          => date_default_timezone_get(),
        'sizes'             => array_values($sizes),
        'colors'            => array_values($colors),
        'price_range'       => [
            'min' => isset($stats['min_price']) ? (float)$stats['min_price'] : 0.0,
            'max' => isset($stats['max_price']) ? (float)$stats['max_price'] : 0.0,
        ],
        'date_range'        => [
            'min_date' => $stats['min_date'] ?? null,
            'max_date' => $stats['max_date'] ?? null,
        ],
        'counts'            => [
            'all'         => (int)($stats['total_all'] ?? 0),
            'active'      => (int)($stats['total_active'] ?? 0),
            'inactive'    => (int)($stats['total_inactive'] ?? 0),
            'in_stock'    => (int)($stats['total_in_stock'] ?? 0),
            'featured'    => (int)($stats['total_featured'] ?? 0),
            'new_arrival' => (int)($stats['total_new_arrival'] ?? 0),
            'best_seller' => (int)($stats['total_best_seller'] ?? 0),
        ],
        'exportable_fields' => $exportableFields,
        'image_color_tag'   => apiHasProductImageColorColumn($pdo),
    ]);
} catch (Throwable $e) {
    error_log('API meta error: ' . $e->getMessage());
    apiLogRequest($pdo, (int)$keyRecord['id'], 'meta', [], 0, 500);
    apiError('Unable to fetch catalog filter metadata.', 500, 'INTERNAL_ERROR');
}
