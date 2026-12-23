<?php
/**
 * GLAIMAGAIN - Server-to-Server Client & Desktop Export Builder
 * Connects to Buller Leather Universal Read-Only API v1 (or any compatible catalog API).
 */

class BullerApiClient
{
    public const SETTING_BASE_URL = 'external_sync_base_url';
    public const SETTING_API_KEY_ENC = 'external_sync_api_key_enc';
    public const SETTING_KEY_PREFIX = 'external_sync_key_prefix';
    public const SETTING_GROUP = 'external_sync';
    public const MAX_EXPORT_PRODUCTS = 2000;
    public const MAX_IMAGE_BYTES = 15728640; // 15 MB

    public static function normalizeBaseUrl(string $rawUrl): array
    {
        $url = trim($rawUrl);
        if ($url === '') {
            return ['ok' => false, 'error' => 'Please enter the Buller Leather Base URL (e.g. https://bullerleather.com).'];
        }
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'https://' . $url;
        }
        $parts = parse_url($url);
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            return ['ok' => false, 'error' => 'Invalid URL format. Example: https://bullerleather.com'];
        }
        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return ['ok' => false, 'error' => 'Only http:// and https:// URLs are allowed.'];
        }
        $host = strtolower($parts['host']);
        $isLiveGlaim = (isset($_SERVER['HTTP_HOST']) && str_contains(strtolower($_SERVER['HTTP_HOST']), 'glaimagain.com'));
        if ($isLiveGlaim && in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return ['ok' => false, 'error' => 'Live GLAIMAGAIN cannot connect to localhost. Use https://bullerleather.com instead.'];
        }
        if ($isLiveGlaim && $scheme !== 'https') {
            return ['ok' => false, 'error' => 'Production connections must use https:// for API key security.'];
        }
        if (in_array($host, ['169.254.169.254', '0.0.0.0', 'metadata.google.internal'], true)) {
            return ['ok' => false, 'error' => 'This host is blocked for security reasons.'];
        }

        $path = isset($parts['path']) ? rtrim($parts['path'], '/') : '';
        $path = preg_replace('#/api/v1$#i', '', $path) ?? $path;
        $path = rtrim($path, '/');
        $portPart = isset($parts['port']) ? ':' . (int)$parts['port'] : '';

        return ['ok' => true, 'url' => $scheme . '://' . $parts['host'] . $portPart . $path];
    }

    private static function encryptionKey(): string
    {
        if (defined('GLAIM_SYNC_SECRET') && strlen((string)GLAIM_SYNC_SECRET) >= 16) {
            return hash('sha256', (string)GLAIM_SYNC_SECRET, true);
        }
        $seed = (defined('DB_HOST') ? DB_HOST : '127.0.0.1')
            . '|' . (defined('DB_NAME') ? DB_NAME : 'glaimagain_db')
            . '|' . dirname(__DIR__)
            . '|glaimagain_buller_sync_aes_v1';
        return hash('sha256', $seed, true);
    }

    public static function encryptSecret(string $plain): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', self::encryptionKey(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new RuntimeException('Failed to encrypt API key.');
        }
        return base64_encode($iv . $tag . $cipher);
    }

    public static function decryptSecret(?string $encoded): ?string
    {
        if (empty($encoded)) {
            return null;
        }
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) < 29) {
            return null;
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::encryptionKey(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return $plain === false ? null : $plain;
    }

    public static function saveCredentials(PDO $pdo, string $baseUrl, string $apiKey, bool $persist): void
    {
        $prefix = substr($apiKey, 0, 14);
        $_SESSION['external_sync_creds'] = [
            'base_url'   => $baseUrl,
            'api_key'    => $apiKey,
            'key_prefix' => $prefix,
            'persisted'  => $persist,
        ];

        if ($persist) {
            $enc = self::encryptSecret($apiKey);
            $stmt = $pdo->prepare("
                INSERT INTO `settings` (`setting_key`, `setting_value`, `setting_group`)
                VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`), `setting_group` = VALUES(`setting_group`), `updated_at` = NOW()
            ");
            $stmt->execute([self::SETTING_BASE_URL, $baseUrl, self::SETTING_GROUP]);
            $stmt->execute([self::SETTING_API_KEY_ENC, $enc, self::SETTING_GROUP]);
            $stmt->execute([self::SETTING_KEY_PREFIX, $prefix, self::SETTING_GROUP]);
        }
    }

    public static function getActiveCredentials(PDO $pdo): ?array
    {
        if (!empty($_SESSION['external_sync_creds']['base_url']) && !empty($_SESSION['external_sync_creds']['api_key'])) {
            return $_SESSION['external_sync_creds'];
        }
        try {
            $stmt = $pdo->prepare("SELECT `setting_key`, `setting_value` FROM `settings` WHERE `setting_key` IN (?, ?, ?)");
            $stmt->execute([self::SETTING_BASE_URL, self::SETTING_API_KEY_ENC, self::SETTING_KEY_PREFIX]);
            $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

            $baseUrl = trim((string)($rows[self::SETTING_BASE_URL] ?? ''));
            $apiKey = self::decryptSecret($rows[self::SETTING_API_KEY_ENC] ?? null);
            $prefix = trim((string)($rows[self::SETTING_KEY_PREFIX] ?? ''));

            if ($baseUrl !== '' && !empty($apiKey)) {
                $creds = [
                    'base_url'   => $baseUrl,
                    'api_key'    => $apiKey,
                    'key_prefix' => $prefix !== '' ? $prefix : substr($apiKey, 0, 14),
                    'persisted'  => true,
                ];
                $_SESSION['external_sync_creds'] = $creds;
                return $creds;
            }
        } catch (Throwable $e) {
            error_log('BullerApiClient load credentials error: ' . $e->getMessage());
        }
        return null;
    }

    public static function getMaskedStatus(PDO $pdo): array
    {
        $creds = self::getActiveCredentials($pdo);
        if (!$creds) {
            return [
                'has_saved'  => false,
                'base_url'   => 'https://bullerleather.com',
                'key_prefix' => '',
                'persisted'  => false,
            ];
        }
        return [
            'has_saved'  => true,
            'base_url'   => $creds['base_url'],
            'key_prefix' => $creds['key_prefix'],
            'persisted'  => (bool)($creds['persisted'] ?? false),
        ];
    }

    public static function clearCredentials(PDO $pdo): void
    {
        unset($_SESSION['external_sync_creds']);
        $stmt = $pdo->prepare("DELETE FROM `settings` WHERE `setting_key` IN (?, ?, ?)");
        $stmt->execute([self::SETTING_BASE_URL, self::SETTING_API_KEY_ENC, self::SETTING_KEY_PREFIX]);
    }

    public static function request(string $baseUrl, string $apiKey, string $endpoint, array $query = []): array
    {
        $url = rtrim($baseUrl, '/') . '/api/v1/' . ltrim($endpoint, '/');
        $filtered = [];
        foreach ($query as $k => $v) {
            if ($v !== null && $v !== '') {
                $filtered[$k] = $v;
            }
        }
        if (!empty($filtered)) {
            $url .= '?' . http_build_query($filtered);
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => [
                'Accept: application/json',
                'X-API-Key: ' . $apiKey,
                'User-Agent: GLAIMAGAIN-ExternalSync/1.0',
            ],
        ]);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false) {
            return ['ok' => false, 'status' => 0, 'error' => 'Could not reach API server: ' . ($err ?: 'Connection failed')];
        }
        if ($status >= 300 && $status < 400) {
            return ['ok' => false, 'status' => $status, 'error' => "Unexpected redirect (HTTP {$status}). Check the Base URL."];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return ['ok' => false, 'status' => $status, 'error' => "Invalid non-JSON response (HTTP {$status})."];
        }
        if ($status < 200 || $status >= 300 || empty($decoded['success'])) {
            $msg = $decoded['error']['message'] ?? $decoded['message'] ?? "API request failed (HTTP {$status}).";
            return ['ok' => false, 'status' => $status, 'data' => $decoded, 'error' => $msg];
        }
        return ['ok' => true, 'status' => $status, 'data' => $decoded];
    }

    public static function ping(string $baseUrl, string $apiKey): array
    {
        return self::request($baseUrl, $apiKey, 'ping');
    }

    public static function meta(string $baseUrl, string $apiKey): array
    {
        return self::request($baseUrl, $apiKey, 'meta');
    }

    public static function categories(string $baseUrl, string $apiKey): array
    {
        return self::request($baseUrl, $apiKey, 'categories', ['status' => 'all']);
    }

    public static function products(string $baseUrl, string $apiKey, array $params): array
    {
        return self::request($baseUrl, $apiKey, 'products', $params);
    }

    public static function fetchAllProducts(string $baseUrl, string $apiKey, array $params, int $maxProducts = self::MAX_EXPORT_PRODUCTS): array
    {
        $all = [];
        $page = 1;
        $lastMeta = [];
        do {
            $res = self::products($baseUrl, $apiKey, array_merge($params, ['page' => $page, 'per_page' => 100]));
            if (!$res['ok']) {
                return ['ok' => false, 'products' => [], 'meta' => $lastMeta, 'error' => $res['error'] ?? 'Fetch failed.'];
            }
            $batch = $res['data']['products'] ?? [];
            $lastMeta = $res['data']['meta'] ?? [];
            foreach ($batch as $item) {
                $all[] = $item;
                if (count($all) >= $maxProducts) {
                    break 2;
                }
            }
            $totalPages = (int)($lastMeta['total_pages'] ?? 1);
            $page++;
        } while ($page <= $totalPages && !empty($batch));

        return ['ok' => true, 'products' => $all, 'meta' => $lastMeta];
    }

    public static function buildApiFiltersFromInput(array $input): array
    {
        $filters = [
            'timezone'   => in_array(($input['timezone'] ?? 'Asia/Kolkata'), ['Asia/Kolkata', 'UTC'], true) ? $input['timezone'] : 'Asia/Kolkata',
            'date_field' => in_array(($input['date_field'] ?? 'created_at'), ['created_at', 'updated_at'], true) ? $input['date_field'] : 'created_at',
        ];

        $dateMode = $input['date_mode'] ?? 'up_to';
        if ($dateMode === 'range') {
            if (!empty($input['date_from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$input['date_from'])) {
                $filters['date_from'] = (string)$input['date_from'];
            }
            if (!empty($input['date_to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$input['date_to'])) {
                $filters['date_to'] = (string)$input['date_to'];
            }
        } else {
            if (!empty($input['up_to_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$input['up_to_date'])) {
                $filters['up_to_date'] = (string)$input['up_to_date'];
            }
        }

        $status = strtolower(trim((string)($input['status'] ?? 'all')));
        $filters['status'] = in_array($status, ['published', 'draft', 'archived', 'all'], true) ? $status : 'all';

        $country = strtoupper(trim((string)($input['country'] ?? 'ALL')));
        $filters['country'] = preg_match('/^[A-Z]{2}$/', $country) ? $country : 'ALL';

        foreach (['category_ids', 'leather_types', 'colors', 'sizes'] as $listKey) {
            if (!empty($input[$listKey])) {
                $vals = is_array($input[$listKey]) ? $input[$listKey] : explode(',', (string)$input[$listKey]);
                $vals = array_values(array_filter(array_map('trim', $vals), static fn($v) => $v !== ''));
                if (!empty($vals)) {
                    $filters[$listKey] = implode(',', $vals);
                }
            }
        }

        if (!empty($input['search'])) {
            $filters['search'] = trim((string)$input['search']);
        }
        if (!empty($input['in_stock_only']) && $input['in_stock_only'] !== '0') {
            $filters['in_stock_only'] = '1';
        }
        if (isset($input['min_price']) && $input['min_price'] !== '') {
            $filters['min_price'] = (float)$input['min_price'];
        }
        if (isset($input['max_price']) && $input['max_price'] !== '') {
            $filters['max_price'] = (float)$input['max_price'];
        }
        foreach (['is_featured', 'is_bestseller', 'is_new_arrival', 'has_personalization'] as $flag) {
            if (!empty($input[$flag]) && $input[$flag] !== '0') {
                $filters[$flag] = '1';
            }
        }

        $allowedSorts = ['newest', 'oldest', 'updated_desc', 'updated_asc', 'title_asc', 'title_desc'];
        $sort = strtolower(trim((string)($input['sort'] ?? 'newest')));
        $filters['sort'] = in_array($sort, $allowedSorts, true) ? $sort : 'newest';

        if (($input['selection_mode'] ?? 'all') === 'selected' && !empty($input['selected_ids'])) {
            $sel = is_array($input['selected_ids']) ? $input['selected_ids'] : explode(',', (string)$input['selected_ids']);
            $sel = array_values(array_filter(array_map('intval', $sel), static fn($v) => $v > 0));
            if (!empty($sel)) {
                $filters['ids'] = implode(',', array_unique($sel));
            }
        }

        return $filters;
    }

    public static function isSameOriginUrl(string $candidateUrl, string $baseUrl): bool
    {
        $c = parse_url($candidateUrl);
        $b = parse_url($baseUrl);
        if (!$c || !$b || empty($c['scheme']) || empty($c['host']) || empty($b['scheme']) || empty($b['host'])) {
            return false;
        }
        $cPort = $c['port'] ?? (strtolower($c['scheme']) === 'https' ? 443 : 80);
        $bPort = $b['port'] ?? (strtolower($b['scheme']) === 'https' ? 443 : 80);
        return strtolower($c['scheme']) === strtolower($b['scheme'])
            && strtolower($c['host']) === strtolower($b['host'])
            && (int)$cPort === (int)$bPort;
    }

    private static function downloadProductImage(string $baseUrl, string $apiKey, array $img): array
    {
        $candidates = [];
        if (!empty($img['url']) && self::isSameOriginUrl((string)$img['url'], $baseUrl)) {
            $candidates[] = ['url' => (string)$img['url'], 'auth' => false];
        }
        if (!empty($img['stream_url']) && self::isSameOriginUrl((string)$img['stream_url'], $baseUrl)) {
            $candidates[] = ['url' => (string)$img['stream_url'], 'auth' => true];
        }
        if (empty($candidates)) {
            return ['ok' => false, 'error' => 'Image URL origin mismatch or empty.'];
        }

        $lastErr = 'Download failed.';
        foreach ($candidates as $cand) {
            $headers = ['User-Agent: GLAIMAGAIN-ExternalSync/1.0'];
            if ($cand['auth']) {
                $headers[] = 'X-API-Key: ' . $apiKey;
            }
            $ch = curl_init($cand['url']);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT        => 25,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HTTPHEADER     => $headers,
            ]);
            $bytes = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $ctype = strtolower((string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE));
            $err = curl_error($ch);
            curl_close($ch);

            if ($bytes === false || $status !== 200 || $bytes === '') {
                $lastErr = $err ?: "HTTP {$status}";
                continue;
            }
            if (strlen($bytes) > self::MAX_IMAGE_BYTES) {
                return ['ok' => false, 'error' => 'Image exceeds 15 MB limit.'];
            }
            $ext = strtolower(pathinfo((string)parse_url($cand['url'], PHP_URL_PATH), PATHINFO_EXTENSION));
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'svg'], true)) {
                $ext = str_contains($ctype, 'png') ? 'png'
                    : (str_contains($ctype, 'webp') ? 'webp'
                    : (str_contains($ctype, 'gif') ? 'gif'
                    : (str_contains($ctype, 'svg') ? 'svg' : 'jpg')));
            }
            return ['ok' => true, 'bytes' => $bytes, 'ext' => $ext];
        }
        return ['ok' => false, 'error' => $lastErr];
    }

    private static function safeCsvCell($value)
    {
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }
        if (is_int($value) || is_float($value)) {
            return $value;
        }
        $str = (string)$value;
        if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true) && !is_numeric($str)) {
            return "'" . $str;
        }
        return $str;
    }

    private static function safeSegment(string $text, string $fallback = 'item'): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9._-]+/', '-', trim($text)) ?? '';
        $clean = trim($clean, '-.');
        return $clean !== '' ? substr($clean, 0, 80) : $fallback;
    }

    private static function buildCsvString(array $headers, array $rows): string
    {
        $fp = fopen('php://temp', 'r+');
        fwrite($fp, "\xEF\xBB\xBF");
        fputcsv($fp, $headers);
        foreach ($rows as $row) {
            fputcsv($fp, array_map([self::class, 'safeCsvCell'], $row));
        }
        rewind($fp);
        $content = stream_get_contents($fp);
        fclose($fp);
        return $content === false ? '' : $content;
    }

    public static function streamExport(
        string $format,
        string $baseUrl,
        string $apiKey,
        array $products,
        array $selectedFields,
        array $options = []
    ): array {
        $format = in_array($format, ['zip', 'csv', 'json'], true) ? $format : 'zip';
        $includeImageFiles = ($format === 'zip') && !empty($options['download_images']) && in_array('images', $selectedFields, true);
        $timestamp = date('Y-m-d_His');
        $folderName = 'buller_export_' . $timestamp;

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        if ($format === 'json') {
            $payload = json_encode([
                'exported_at'    => gmdate('Y-m-d\TH:i:s\Z'),
                'source_url'     => $baseUrl,
                'total_products' => count($products),
                'filters'        => $options['filters'] ?? [],
                'products'       => $products,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $folderName . '.json"');
            header('Content-Length: ' . strlen($payload));
            header('Cache-Control: no-store, no-cache, must-revalidate');
            echo $payload;
            exit;
        }

        $localImageMap = [];
        $skippedImages = [];
        $downloadedImages = 0;
        $tmpZip = null;
        $zip = null;

        if ($format === 'zip') {
            if (!class_exists('ZipArchive')) {
                return ['ok' => false, 'error' => 'PHP ZipArchive extension is not enabled. Use CSV or JSON format.'];
            }
            $tmpZip = tempnam(sys_get_temp_dir(), 'bl_exp_');
            if ($tmpZip === false) {
                return ['ok' => false, 'error' => 'Unable to create temporary ZIP file.'];
            }
            register_shutdown_function(static function () use ($tmpZip) {
                if ($tmpZip && file_exists($tmpZip)) {
                    @unlink($tmpZip);
                }
            });

            $zip = new ZipArchive();
            if ($zip->open($tmpZip, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
                return ['ok' => false, 'error' => 'Unable to initialize ZIP archive.'];
            }

            if ($includeImageFiles) {
                foreach ($products as $prod) {
                    $pid = (int)($prod['id'] ?? 0);
                    $skuFolder = self::safeSegment((string)($prod['sku'] ?? ('PROD-' . $pid)), 'PROD-' . $pid);
                    $idx = 1;
                    foreach (($prod['images'] ?? []) as $img) {
                        $dl = self::downloadProductImage($baseUrl, $apiKey, $img);
                        if (!$dl['ok']) {
                            $skippedImages[] = [
                                'sku'   => $prod['sku'] ?? null,
                                'url'   => $img['url'] ?? null,
                                'error' => $dl['error'] ?? 'Unknown',
                            ];
                            continue;
                        }
                        $parts = [sprintf('%02d', $idx)];
                        if (!empty($img['is_primary'])) $parts[] = 'primary';
                        if (!empty($img['color_name'])) $parts[] = self::safeSegment(strtolower((string)$img['color_name']), 'color');
                        $rel = 'images/' . $skuFolder . '/' . implode('_', $parts) . '.' . $dl['ext'];
                        $zip->addFromString($folderName . '/' . $rel, $dl['bytes']);
                        $localImageMap[$pid][] = $rel;
                        $downloadedImages++;
                        $idx++;
                    }
                }
            }
        }

        // Build products.csv
        $csvHeaders = [];
        foreach ($selectedFields as $f) {
            if ($f === 'pricing') {
                $csvHeaders[] = 'pricing_summary';
                $csvHeaders[] = 'total_stock_across_markets';
            } elseif ($f === 'reviews') {
                $csvHeaders[] = 'review_count';
            } elseif ($f === 'images') {
                $csvHeaders[] = 'image_urls';
                if ($includeImageFiles) {
                    $csvHeaders[] = 'local_image_files';
                }
            } else {
                $csvHeaders[] = $f;
            }
        }

        $csvRows = [];
        foreach ($products as $prod) {
            $pid = (int)($prod['id'] ?? 0);
            $row = [];
            foreach ($selectedFields as $f) {
                if ($f === 'pricing') {
                    $summary = [];
                    $totalStock = 0;
                    foreach (($prod['pricing'] ?? []) as $pr) {
                        $sym = $pr['currency_symbol'] ?? ($pr['currency_code'] ?? '');
                        $eff = $pr['effective_price'] ?? $pr['original_price'] ?? '';
                        $summary[] = ($pr['country_code'] ?? '') . ':' . $sym . $eff . '(qty=' . ($pr['stock_quantity'] ?? 0) . ')';
                        $totalStock += (int)($pr['stock_quantity'] ?? 0);
                    }
                    $row[] = implode(' | ', $summary);
                    $row[] = $totalStock;
                } elseif ($f === 'reviews') {
                    $row[] = is_array($prod['reviews'] ?? null) ? count($prod['reviews']) : 0;
                } elseif ($f === 'images') {
                    $urls = [];
                    foreach (($prod['images'] ?? []) as $im) {
                        if (!empty($im['url'])) $urls[] = $im['url'];
                    }
                    $row[] = implode(' | ', $urls);
                    if ($includeImageFiles) {
                        $row[] = implode(' | ', $localImageMap[$pid] ?? []);
                    }
                } elseif ($f === 'color' || $f === 'sizes') {
                    $v = $prod[$f] ?? [];
                    $row[] = is_array($v) ? implode(', ', $v) : (string)$v;
                } elseif ($f === 'personalization_config') {
                    $v = $prod[$f] ?? null;
                    $row[] = is_array($v) ? json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : (string)$v;
                } else {
                    $row[] = $prod[$f] ?? '';
                }
            }
            $csvRows[] = $row;
        }

        $productsCsv = self::buildCsvString($csvHeaders, $csvRows);

        if ($format === 'csv') {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $folderName . '.csv"');
            header('Content-Length: ' . strlen($productsCsv));
            header('Cache-Control: no-store, no-cache, must-revalidate');
            echo $productsCsv;
            exit;
        }

        $zip->addFromString($folderName . '/products.csv', $productsCsv);
        $zip->addFromString($folderName . '/products.json', json_encode([
            'exported_at'    => gmdate('Y-m-d\TH:i:s\Z'),
            'source_url'     => $baseUrl,
            'total_products' => count($products),
            'products'       => $products,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        // Country pricing matrix CSV
        if (in_array('pricing', $selectedFields, true)) {
            $pRows = [];
            foreach ($products as $prod) {
                foreach (($prod['pricing'] ?? []) as $pr) {
                    $pRows[] = [
                        $prod['id'] ?? '',
                        $prod['sku'] ?? '',
                        $prod['title'] ?? '',
                        $pr['country_code'] ?? '',
                        $pr['country_name'] ?? '',
                        $pr['currency_code'] ?? '',
                        $pr['original_price'] ?? 0,
                        $pr['discount_price'] ?? '',
                        $pr['effective_price'] ?? 0,
                        $pr['discount_percent'] ?? 0,
                        $pr['discount_start_date'] ?? '',
                        $pr['discount_end_date'] ?? '',
                        $pr['stock_quantity'] ?? 0,
                        $pr['is_available'] ?? false,
                        $pr['tax_rate_percent'] ?? 0,
                    ];
                }
            }
            if (!empty($pRows)) {
                $zip->addFromString(
                    $folderName . '/pricing.csv',
                    self::buildCsvString(
                        ['product_id', 'sku', 'title', 'country_code', 'country_name', 'currency_code', 'original_price', 'discount_price', 'effective_price', 'discount_percent', 'discount_start_date', 'discount_end_date', 'stock_quantity', 'is_available', 'tax_rate_percent'],
                        $pRows
                    )
                );
            }
        }

        // Approved reviews CSV
        if (in_array('reviews', $selectedFields, true)) {
            $rRows = [];
            foreach ($products as $prod) {
                foreach (($prod['reviews'] ?? []) as $r) {
                    $rRows[] = [
                        $prod['id'] ?? '',
                        $prod['sku'] ?? '',
                        $prod['title'] ?? '',
                        $r['country_code'] ?? '',
                        $r['rating'] ?? '',
                        $r['title'] ?? '',
                        $r['comment'] ?? '',
                        $r['created_at'] ?? '',
                    ];
                }
            }
            if (!empty($rRows)) {
                $zip->addFromString(
                    $folderName . '/reviews.csv',
                    self::buildCsvString(
                        ['product_id', 'sku', 'title', 'country_code', 'rating', 'review_title', 'review_comment', 'created_at'],
                        $rRows
                    )
                );
            }
        }

        $zip->addFromString($folderName . '/manifest.json', json_encode([
            'exported_at_utc'         => gmdate('Y-m-d\TH:i:s\Z'),
            'source_url'              => $baseUrl,
            'format'                  => 'zip',
            'strip_html_descriptions' => !empty($options['strip_html']),
            'selected_fields'         => array_values($selectedFields),
            'filters_used'            => $options['filters'] ?? [],
            'total_products_exported' => count($products),
            'images_requested'        => $includeImageFiles,
            'images_downloaded'       => $downloadedImages,
            'images_skipped_count'    => count($skippedImages),
            'skipped_images'          => $skippedImages,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $zip->close();

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $folderName . '.zip"');
        header('Content-Length: ' . filesize($tmpZip));
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: public');
        readfile($tmpZip);
        @unlink($tmpZip);
        exit;
    }
}
