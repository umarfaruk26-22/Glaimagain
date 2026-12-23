<?php
/**
 * GLAIMAGAIN - Admin External Sync Streaming Download Handler
 * Builds ZIP / CSV / JSON package from Buller Leather API v1 and streams to desktop.
 */

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/admin-auth.php';
require_once __DIR__ . '/../../includes/buller-api-client.php';

requireAdminLogin();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    setFlashMessage('danger', 'Invalid export request method.');
    header('Location: ' . BASE_URL . 'admin/external-sync/');
    exit;
}

requireCsrfToken();

$pdo = getDb();
$creds = BullerApiClient::getActiveCredentials($pdo);
if (!$creds) {
    setFlashMessage('danger', 'Please connect to Buller Leather with your API key before downloading.');
    header('Location: ' . BASE_URL . 'admin/external-sync/');
    exit;
}

@set_time_limit(180);

$format = in_array(($_POST['format'] ?? 'zip'), ['zip', 'csv', 'json'], true) ? $_POST['format'] : 'zip';
$allowedFields = [
    'id', 'sku', 'title', 'slug', 'category_id', 'category_name', 'category_slug',
    'status', 'created_at', 'updated_at', 'leather_type', 'hardware_finish', 'color',
    'sizes', 'dimensions', 'has_personalization', 'personalization_config',
    'short_description', 'detailed_description', 'care_instructions',
    'pricing', 'is_featured', 'is_bestseller', 'is_new_arrival', 'images', 'reviews',
];

$postedFields = isset($_POST['fields']) && is_array($_POST['fields']) ? $_POST['fields'] : [];
$selectedFields = array_values(array_intersect($postedFields, $allowedFields));
if (empty($selectedFields)) {
    setFlashMessage('danger', 'Please select at least one product detail field to export.');
    header('Location: ' . BASE_URL . 'admin/external-sync/');
    exit;
}

$filters = BullerApiClient::buildApiFiltersFromInput($_POST);
$selectionMode = ($_POST['selection_mode'] ?? 'all') === 'selected' ? 'selected' : 'all';
if ($selectionMode === 'selected' && empty($filters['ids'])) {
    setFlashMessage('danger', 'Please check at least one product or switch to "Export ALL matching filter".');
    header('Location: ' . BASE_URL . 'admin/external-sync/');
    exit;
}

$stripHtml = !empty($_POST['strip_html']);
$downloadImages = !empty($_POST['download_images']);

$queryParams = array_merge($filters, [
    'fields'          => implode(',', $selectedFields),
    'include_images'  => in_array('images', $selectedFields, true) ? '1' : '0',
    'include_pricing' => in_array('pricing', $selectedFields, true) ? '1' : '0',
    'include_reviews' => in_array('reviews', $selectedFields, true) ? '1' : '0',
    'strip_html'      => $stripHtml ? '1' : '0',
]);

$fetch = BullerApiClient::fetchAllProducts($creds['base_url'], $creds['api_key'], $queryParams);
if (!$fetch['ok']) {
    setFlashMessage('danger', 'Export failed: ' . ($fetch['error'] ?? 'Unknown error'));
    header('Location: ' . BASE_URL . 'admin/external-sync/');
    exit;
}

if (empty($fetch['products'])) {
    setFlashMessage('warning', 'No products matched your selected filters.');
    header('Location: ' . BASE_URL . 'admin/external-sync/');
    exit;
}

$res = BullerApiClient::streamExport(
    $format,
    $creds['base_url'],
    $creds['api_key'],
    $fetch['products'],
    $selectedFields,
    [
        'download_images' => $downloadImages,
        'strip_html'      => $stripHtml,
        'filters'         => $filters,
    ]
);

if (!$res['ok']) {
    setFlashMessage('danger', $res['error'] ?? 'Failed to build export package.');
    header('Location: ' . BASE_URL . 'admin/external-sync/');
    exit;
}
