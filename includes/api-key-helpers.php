<?php
/**
 * GLAIMAGAIN - Shared API Key & Schema Helpers
 * Used by both Admin API Keys UI and API v1 endpoints.
 */

if (!defined('GLAIMAGAIN_API_VERSION')) {
    define('GLAIMAGAIN_API_VERSION', '1.0.0');
}

/**
 * Available read-only API permission scopes
 */
function apiAvailableScopes(): array {
    return [
        'read:products' => [
            'label' => 'Products',
            'description' => 'Read product titles, SKUs, descriptions, prices, stock, sizes, colors, and flags.'
        ],
        'read:categories' => [
            'label' => 'Categories',
            'description' => 'Read category list, slugs, images, and product counts.'
        ],
        'read:variants' => [
            'label' => 'Variants Matrix',
            'description' => 'Read size × color variant SKUs, stock, and additional prices.'
        ],
        'read:images' => [
            'label' => 'Images',
            'description' => 'Read product image URLs, color tags, and stream image files.'
        ],
        'read:reviews' => [
            'label' => 'Reviews',
            'description' => 'Read approved customer reviews (rating, title, comment, date).'
        ],
    ];
}

/**
 * Exportable product fields catalog (single source of truth for whitelist & /meta)
 */
function apiExportableFields(): array {
    return [
        ['key' => 'id',                   'label' => 'Product ID',           'group' => 'basic',       'default' => true],
        ['key' => 'sku',                  'label' => 'SKU',                  'group' => 'basic',       'default' => true],
        ['key' => 'name',                 'label' => 'Product Name',         'group' => 'basic',       'default' => true],
        ['key' => 'slug',                 'label' => 'URL Slug',             'group' => 'basic',       'default' => true],
        ['key' => 'category_id',          'label' => 'Category ID',          'group' => 'basic',       'default' => true],
        ['key' => 'category_name',        'label' => 'Category Name',        'group' => 'basic',       'default' => true],
        ['key' => 'category_slug',        'label' => 'Category Slug',        'group' => 'basic',       'default' => false],
        ['key' => 'status',               'label' => 'Status',               'group' => 'basic',       'default' => true],
        ['key' => 'created_at',           'label' => 'Created Date (IST)',   'group' => 'basic',       'default' => true],
        ['key' => 'updated_at',           'label' => 'Updated Date (IST)',   'group' => 'basic',       'default' => true],
        ['key' => 'short_description',    'label' => 'Short Description',    'group' => 'description', 'default' => true],
        ['key' => 'detailed_description', 'label' => 'Detailed Description', 'group' => 'description', 'default' => true],
        ['key' => 'original_price',       'label' => 'Original Price (MRP)', 'group' => 'pricing',     'default' => true],
        ['key' => 'selling_price',        'label' => 'Selling Price',        'group' => 'pricing',     'default' => true],
        ['key' => 'discount_percent',     'label' => 'Discount (%)',         'group' => 'pricing',     'default' => true],
        ['key' => 'stock',                'label' => 'Total Stock',          'group' => 'pricing',     'default' => true],
        ['key' => 'sizes',                'label' => 'Sizes',                'group' => 'attributes',  'default' => true],
        ['key' => 'colors',               'label' => 'Colors',               'group' => 'attributes',  'default' => true],
        ['key' => 'variants',             'label' => 'Variant Matrix',       'group' => 'attributes',  'default' => true],
        ['key' => 'is_featured',          'label' => 'Featured Flag',        'group' => 'flags',       'default' => true],
        ['key' => 'is_new_arrival',       'label' => 'New Arrival Flag',     'group' => 'flags',       'default' => true],
        ['key' => 'is_best_seller',       'label' => 'Best Seller Flag',     'group' => 'flags',       'default' => true],
        ['key' => 'views_count',          'label' => 'Views Count',          'group' => 'flags',       'default' => false],
        ['key' => 'images',               'label' => 'Images',               'group' => 'media',       'default' => true],
        ['key' => 'reviews',              'label' => 'Approved Reviews',     'group' => 'extras',      'default' => false],
    ];
}

/**
 * Ensure api_keys and api_logs tables exist (idempotent auto-migration)
 */
function ensureApiKeysTables(PDO $pdo): void {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `api_keys` (
            `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(120) NOT NULL,
            `key_prefix` VARCHAR(24) NOT NULL,
            `key_hash` CHAR(64) NOT NULL UNIQUE,
            `scopes` JSON NOT NULL,
            `allowed_ips` VARCHAR(500) DEFAULT NULL,
            `status` ENUM('active', 'revoked') NOT NULL DEFAULT 'active',
            `expires_at` DATETIME DEFAULT NULL,
            `last_used_at` DATETIME DEFAULT NULL,
            `last_used_ip` VARCHAR(45) DEFAULT NULL,
            `total_requests` INT UNSIGNED NOT NULL DEFAULT 0,
            `created_by` INT UNSIGNED DEFAULT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX `idx_api_keys_status` (`status`),
            INDEX `idx_api_keys_prefix` (`key_prefix`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `api_logs` (
            `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `api_key_id` INT UNSIGNED DEFAULT NULL,
            `endpoint` VARCHAR(100) NOT NULL,
            `method` VARCHAR(10) NOT NULL DEFAULT 'GET',
            `filters_json` TEXT DEFAULT NULL,
            `records_count` INT UNSIGNED NOT NULL DEFAULT 0,
            `http_status` SMALLINT UNSIGNED NOT NULL DEFAULT 200,
            `ip_address` VARCHAR(45) DEFAULT NULL,
            `user_agent` VARCHAR(255) DEFAULT NULL,
            `duration_ms` INT UNSIGNED NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_api_logs_key_time` (`api_key_id`, `created_at`),
            INDEX `idx_api_logs_created` (`created_at`),
            CONSTRAINT `fk_api_logs_key` FOREIGN KEY (`api_key_id`) REFERENCES `api_keys`(`id`) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

/**
 * Generate a cryptographically secure raw API key, its display prefix, and SHA-256 hash
 */
function apiGenerateKeyPair(): array {
    $rawKey = 'gla_live_' . bin2hex(random_bytes(32)); // 73 chars total
    $prefix = substr($rawKey, 0, 15); // e.g. gla_live_a1b2c3
    $hash = hash('sha256', $rawKey);

    return [
        'raw_key' => $rawKey,
        'prefix'  => $prefix,
        'hash'    => $hash,
    ];
}

/**
 * Check if `product_images` has the optional `color` column
 */
function apiHasProductImageColorColumn(PDO $pdo): bool {
    static $hasColor = null;
    if ($hasColor !== null) {
        return $hasColor;
    }

    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `product_images` LIKE 'color'");
        $hasColor = (bool)$stmt->fetch();
    } catch (Throwable $e) {
        $hasColor = false;
    }

    return $hasColor;
}

/**
 * Normalize CSV list query parameter into unique non-empty trimmed strings
 */
function apiParseCsvParam(?string $value): array {
    if ($value === null || trim($value) === '') {
        return [];
    }
    $parts = array_map('trim', explode(',', $value));
    $parts = array_filter($parts, static fn($v) => $v !== '');
    return array_values(array_unique($parts));
}

/**
 * Convert HTML product description into clean, Excel-friendly plain text
 */
function apiHtmlToPlainText(?string $html): string {
    if ($html === null || $html === '') {
        return '';
    }

    $text = $html;
    $text = preg_replace('/<\s*br\s*\/?>/i', "\n", $text);
    $text = preg_replace('/<\s*\/p\s*>/i', "\n\n", $text);
    $text = preg_replace('/<\s*li\s*>/i', '• ', $text);
    $text = preg_replace('/<\s*\/li\s*>/i', "\n", $text);
    $text = strip_tags($text);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace("/[ \t]+/", ' ', $text);
    $text = preg_replace("/\n{3,}/", "\n\n", $text);

    return trim($text);
}
