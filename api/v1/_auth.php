<?php
/**
 * GLAIMAGAIN - API v1 Key Authentication, Scope & Rate-Limit Middleware
 */

require_once __DIR__ . '/_bootstrap.php';

/**
 * Extract raw API key from X-API-Key or Authorization: Bearer headers ONLY
 * (Query string keys are intentionally disallowed to prevent URL log leaks.)
 */
function apiExtractKeyFromHeaders(): ?string {
    $candidates = [];

    if (!empty($_SERVER['HTTP_X_API_KEY'])) {
        $candidates[] = trim((string)$_SERVER['HTTP_X_API_KEY']);
    }

    $authHeader = $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? '';

    if (empty($authHeader) && function_exists('getallheaders')) {
        $headers = getallheaders();
        if (is_array($headers)) {
            foreach ($headers as $k => $v) {
                $lk = strtolower((string)$k);
                if ($lk === 'x-api-key' && trim((string)$v) !== '') {
                    $candidates[] = trim((string)$v);
                } elseif ($lk === 'authorization' && trim((string)$v) !== '') {
                    $authHeader = trim((string)$v);
                }
            }
        }
    }

    if (!empty($authHeader) && preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) {
        $candidates[] = trim($m[1]);
    }

    foreach ($candidates as $key) {
        if ($key !== '') {
            return $key;
        }
    }

    return null;
}

/**
 * Check if key row grants a given scope
 */
function apiKeyHasScope(array $keyRecord, string $scope): bool {
    $scopes = $keyRecord['scopes'] ?? [];
    if (!is_array($scopes)) {
        return false;
    }
    return in_array($scope, $scopes, true) || in_array('*', $scopes, true);
}

/**
 * Check if client IP matches optional whitelist (exact IP or comma-separated list)
 */
function apiIpAllowed(?string $allowedIpsRaw, string $clientIp): bool {
    if ($allowedIpsRaw === null || trim($allowedIpsRaw) === '') {
        return true;
    }
    $allowedList = array_filter(array_map('trim', explode(',', $allowedIpsRaw)));
    if (empty($allowedList)) {
        return true;
    }
    return in_array($clientIp, $allowedList, true);
}

/**
 * Authenticate incoming API request and optionally enforce required scope.
 * Returns authenticated API key record array.
 */
function apiAuthenticate(PDO $pdo, string $endpoint, ?string $requiredScope = null): array {
    $rawKey = apiExtractKeyFromHeaders();

    if ($rawKey === null) {
        apiLogRequest($pdo, null, $endpoint, ['reason' => 'missing_key'], 0, 401);
        $hint = !empty($_GET['api_key'])
            ? 'API keys must be sent in the X-API-Key header (or Authorization: Bearer), not in the URL query string.'
            : 'Missing API key. Send it in the X-API-Key header or Authorization: Bearer <key>.';
        apiError($hint, 401, 'MISSING_API_KEY');
    }

    if (strlen($rawKey) < 20 || strlen($rawKey) > 128) {
        apiLogRequest($pdo, null, $endpoint, ['reason' => 'malformed_key'], 0, 401);
        apiError('Invalid API key format.', 401, 'INVALID_API_KEY');
    }

    $incomingHash = hash('sha256', $rawKey);

    $stmt = $pdo->prepare("SELECT * FROM `api_keys` WHERE `key_hash` = ? LIMIT 1");
    $stmt->execute([$incomingHash]);
    $keyRecord = $stmt->fetch();

    if (!$keyRecord || !hash_equals((string)$keyRecord['key_hash'], $incomingHash)) {
        apiLogRequest($pdo, null, $endpoint, ['reason' => 'unknown_key'], 0, 401);
        apiError('Invalid API key.', 401, 'INVALID_API_KEY');
    }

    $keyId = (int)$keyRecord['id'];

    if (($keyRecord['status'] ?? '') !== 'active') {
        apiLogRequest($pdo, $keyId, $endpoint, ['reason' => 'revoked'], 0, 403);
        apiError('This API key has been revoked.', 403, 'API_KEY_REVOKED');
    }

    if (!empty($keyRecord['expires_at'])) {
        $expiresTs = strtotime($keyRecord['expires_at']);
        if ($expiresTs !== false && $expiresTs <= time()) {
            apiLogRequest($pdo, $keyId, $endpoint, ['reason' => 'expired'], 0, 403);
            apiError('This API key has expired. Generate a new key in GLAIMAGAIN Admin.', 403, 'API_KEY_EXPIRED');
        }
    }

    $clientIp = $_SERVER['REMOTE_ADDR'] ?? '';
    if (!apiIpAllowed($keyRecord['allowed_ips'] ?? null, $clientIp)) {
        apiLogRequest($pdo, $keyId, $endpoint, ['reason' => 'ip_blocked', 'ip' => $clientIp], 0, 403);
        apiError('Access denied from this IP address.', 403, 'IP_NOT_ALLOWED');
    }

    // Decode JSON scopes
    $decodedScopes = json_decode((string)($keyRecord['scopes'] ?? '[]'), true);
    $keyRecord['scopes'] = is_array($decodedScopes) ? array_values($decodedScopes) : [];

    // Rate limiting (requests in last 60 seconds)
    $rateLimit = defined('API_RATE_LIMIT_PER_MIN') ? (int)API_RATE_LIMIT_PER_MIN : 120;
    try {
        $rlStmt = $pdo->prepare("SELECT COUNT(*) FROM `api_logs` WHERE `api_key_id` = ? AND `created_at` >= DATE_SUB(NOW(), INTERVAL 1 MINUTE)");
        $rlStmt->execute([$keyId]);
        $recentCount = (int)$rlStmt->fetchColumn();
        if ($recentCount >= $rateLimit) {
            header('Retry-After: 60');
            apiLogRequest($pdo, $keyId, $endpoint, ['reason' => 'rate_limited'], 0, 429);
            apiError("Rate limit exceeded ({$rateLimit} requests/minute). Please slow down and retry.", 429, 'RATE_LIMIT_EXCEEDED');
        }
    } catch (Throwable $e) {
        // Fail open if rate limit query fails
    }

    // Scope enforcement
    if ($requiredScope !== null && !apiKeyHasScope($keyRecord, $requiredScope)) {
        apiLogRequest($pdo, $keyId, $endpoint, ['reason' => 'missing_scope', 'required' => $requiredScope], 0, 403);
        apiError("This API key does not have the required permission scope: {$requiredScope}.", 403, 'INSUFFICIENT_SCOPE');
    }

    // Update usage counters (non-fatal if fails)
    try {
        $upd = $pdo->prepare("UPDATE `api_keys` SET `last_used_at` = NOW(), `last_used_ip` = ?, `total_requests` = `total_requests` + 1 WHERE `id` = ?");
        $upd->execute([substr($clientIp, 0, 45), $keyId]);
    } catch (Throwable $e) {
        // Ignore counter error
    }

    return $keyRecord;
}
