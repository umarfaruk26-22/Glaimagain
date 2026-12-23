<?php
/**
 * GLAIMAGAIN - Lightweight Stateless Bootstrap for API v1
 * Avoids starting PHP sessions and avoids running storefront auto-seeders.
 */

// Capture request start time for duration logging
define('API_START_TIME', microtime(true));

// Ensure clean JSON output (never leak HTML notices/warnings into JSON)
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);

// Set consistent IST timezone (matches storefront & admin timestamps)
date_default_timezone_set('Asia/Kolkata');

// Database config constants (mirrors config/config.php without session/side effects)
if (!defined('DB_HOST')) define('DB_HOST', getenv('DB_HOST') ?: '127.0.0.1');
if (!defined('DB_PORT')) define('DB_PORT', getenv('DB_PORT') ?: '3306');
if (!defined('DB_NAME')) define('DB_NAME', getenv('DB_NAME') ?: 'glaimagain_db');
if (!defined('DB_USER')) define('DB_USER', getenv('DB_USER') ?: 'root');
if (!defined('DB_PASS')) define('DB_PASS', getenv('DB_PASS') ?: '');

// Absolute filesystem root
if (!defined('API_ROOT_PATH')) {
    define('API_ROOT_PATH', dirname(__DIR__, 2) . DIRECTORY_SEPARATOR);
}

// Dynamic SITE_BASE_URL detection (supports HTTPS, proxies, Cloudflare, root domain & subfolders)
if (!defined('API_SITE_BASE_URL')) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? 80) == 443)
        || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
        || (!empty($_SERVER['HTTP_CF_VISITOR']) && strpos($_SERVER['HTTP_CF_VISITOR'], 'https') !== false);
    $protocol = $isHttps ? 'https://' : 'http://';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';

    $rootNorm = rtrim(str_replace('\\', '/', API_ROOT_PATH), '/');
    $docRootNorm = rtrim(str_replace('\\', '/', $_SERVER['DOCUMENT_ROOT'] ?? ''), '/');

    if ($docRootNorm !== '' && strpos($rootNorm, $docRootNorm) === 0) {
        $subDir = substr($rootNorm, strlen($docRootNorm));
        define('API_SITE_BASE_URL', $protocol . $host . rtrim($subDir, '/') . '/');
    } else {
        $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
        $pos = strpos($scriptName, '/api/v1/');
        $subDir = ($pos !== false) ? substr($scriptName, 0, $pos) : '';
        define('API_SITE_BASE_URL', $protocol . $host . rtrim($subDir, '/') . '/');
    }
}

// Store constants
if (!defined('APP_NAME')) define('APP_NAME', 'GLAIMAGAIN');
if (!defined('SITE_CURRENCY')) define('SITE_CURRENCY', '₹');
if (!defined('API_RATE_LIMIT_PER_MIN')) define('API_RATE_LIMIT_PER_MIN', 120);

require_once API_ROOT_PATH . 'config/database.php';
require_once API_ROOT_PATH . 'includes/api-key-helpers.php';

// Standard API Security & CORS Headers
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: X-API-Key, Authorization, Content-Type, Accept');
header('Access-Control-Max-Age: 86400');

// Handle CORS preflight immediately
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/**
 * Send JSON response and terminate execution
 */
function apiJson(array $payload, int $statusCode = 200): void {
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Send standardized error JSON response
 */
function apiError(string $message, int $statusCode = 400, string $code = 'ERROR'): void {
    apiJson([
        'success' => false,
        'error'   => [
            'code'    => $code,
            'message' => $message,
        ],
    ], $statusCode);
}

/**
 * Enforce HTTP GET method
 */
function apiRequireGet(): void {
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($method !== 'GET') {
        header('Allow: GET, OPTIONS');
        apiError("Method {$method} not allowed. This API is read-only (GET only).", 405, 'METHOD_NOT_ALLOWED');
    }
}

/**
 * Get PDO connection and guarantee API tables exist
 */
function apiGetDb(): PDO {
    static $ready = false;
    try {
        $pdo = Database::getConnection();
    } catch (Throwable $e) {
        error_log('API DB Error: ' . $e->getMessage());
        apiError('Database service temporarily unavailable.', 503, 'DB_UNAVAILABLE');
    }

    if (!$ready) {
        ensureApiKeysTables($pdo);
        $ready = true;
    }

    return $pdo;
}

/**
 * Retrieve a setting value safely from `settings` table
 */
function apiGetSetting(PDO $pdo, string $key, ?string $default = null): ?string {
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        try {
            $stmt = $pdo->query("SELECT `setting_key`, `setting_value` FROM `settings`");
            while ($row = $stmt->fetch()) {
                $cache[$row['setting_key']] = $row['setting_value'];
            }
        } catch (Throwable $e) {
            // Non-fatal fallback
        }
    }
    return $cache[$key] ?? $default;
}

/**
 * Resolve stored image path into absolute public URL (or null if empty)
 */
function apiResolveImageUrl(?string $imagePath): ?string {
    if (empty($imagePath)) {
        return null;
    }
    if (filter_var($imagePath, FILTER_VALIDATE_URL)) {
        return $imagePath;
    }
    $clean = ltrim(str_replace('\\', '/', $imagePath), '/');
    return API_SITE_BASE_URL . $clean;
}

/**
 * Resolve relative image path to verified local file inside assets/ (prevents path traversal)
 */
function apiResolveLocalAssetPath(?string $imagePath): ?string {
    if (empty($imagePath) || filter_var($imagePath, FILTER_VALIDATE_URL)) {
        return null;
    }
    $clean = ltrim(str_replace(['\\', "\0"], ['/', ''], $imagePath), '/');
    $assetsRoot = realpath(API_ROOT_PATH . 'assets');
    if ($assetsRoot === false) {
        return null;
    }
    $full = realpath(API_ROOT_PATH . $clean);
    if ($full === false || !is_file($full)) {
        return null;
    }
    // Strict directory confinement inside assets/
    $assetsPrefix = rtrim($assetsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if (strpos($full, $assetsPrefix) !== 0) {
        return null;
    }
    return $full;
}

/**
 * Safely log an API call into `api_logs`
 */
function apiLogRequest(
    PDO $pdo,
    ?int $apiKeyId,
    string $endpoint,
    array $filters = [],
    int $recordsCount = 0,
    int $httpStatus = 200
): void {
    try {
        $durationMs = (int)round((microtime(true) - API_START_TIME) * 1000);
        $ip = substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45);
        $ua = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255);
        $method = substr(strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'), 0, 10);
        $filtersJson = !empty($filters) ? json_encode($filters, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;

        $stmt = $pdo->prepare("
            INSERT INTO `api_logs` (`api_key_id`, `endpoint`, `method`, `filters_json`, `records_count`, `http_status`, `ip_address`, `user_agent`, `duration_ms`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$apiKeyId, $endpoint, $method, $filtersJson, $recordsCount, $httpStatus, $ip, $ua, $durationMs]);
    } catch (Throwable $e) {
        error_log('API log write failed: ' . $e->getMessage());
    }
}

/**
 * Validate YYYY-MM-DD strict date format
 */
function apiValidateDate(?string $dateStr): ?string {
    if ($dateStr === null || trim($dateStr) === '') {
        return null;
    }
    $dateStr = trim($dateStr);
    $dt = DateTime::createFromFormat('Y-m-d', $dateStr);
    if (!$dt || $dt->format('Y-m-d') !== $dateStr) {
        return null;
    }
    return $dateStr;
}
