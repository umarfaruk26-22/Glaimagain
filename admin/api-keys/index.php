<?php
/**
 * GLAIMAGAIN - Admin API Keys & External Sync Management
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/admin-auth.php';
require_once __DIR__ . '/../../includes/api-key-helpers.php';

requireAdminLogin();
$pdo = getDb();
ensureApiKeysTables($pdo);

$currentAdmin = getCurrentAdmin();
$availableScopes = apiAvailableScopes();
$baseUrlNoSlash = rtrim(BASE_URL, '/');
$apiBaseUrl = $baseUrlNoSlash . '/api/v1';

// Handle POST Actions (Create, Revoke, Reactivate, Delete, Clear Logs)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfToken();
    $action = trim($_POST['action'] ?? '');

    if ($action === 'create') {
        $name = trim($_POST['name'] ?? '');
        $expiryPreset = trim($_POST['expiry_preset'] ?? 'never');
        $customExpiry = trim($_POST['custom_expiry'] ?? '');
        $allowedIpsRaw = trim($_POST['allowed_ips'] ?? '');
        $selectedScopes = $_POST['scopes'] ?? [];
        if (!is_array($selectedScopes)) {
            $selectedScopes = [];
        }
        $validScopes = array_values(array_intersect($selectedScopes, array_keys($availableScopes)));

        if ($name === '') {
            setFlashMessage('danger', 'Please provide a descriptive label for the API key (e.g. "Buller Leather Sync").');
        } elseif (empty($validScopes)) {
            setFlashMessage('danger', 'Please select at least one permission scope.');
        } else {
            // Compute expiry datetime
            $expiresAt = null;
            if ($expiryPreset === 'custom' && $customExpiry !== '') {
                $dt = DateTime::createFromFormat('Y-m-d', $customExpiry);
                if ($dt && $dt->format('Y-m-d') === $customExpiry) {
                    $expiresAt = $customExpiry . ' 23:59:59';
                } else {
                    setFlashMessage('danger', 'Invalid custom expiry date format.');
                    header('Location: ' . BASE_URL . 'admin/api-keys/');
                    exit;
                }
            } elseif (in_array($expiryPreset, ['30', '90', '180', '365'], true)) {
                $expiresAt = date('Y-m-d 23:59:59', strtotime('+' . (int)$expiryPreset . ' days'));
            }

            // Sanitize IP list if provided
            $cleanIps = null;
            if ($allowedIpsRaw !== '') {
                $ips = array_filter(array_map('trim', explode(',', $allowedIpsRaw)));
                $validIps = [];
                foreach ($ips as $ip) {
                    if (filter_var($ip, FILTER_VALIDATE_IP)) {
                        $validIps[] = $ip;
                    }
                }
                if (count($validIps) !== count($ips)) {
                    setFlashMessage('danger', 'One or more IP addresses in the whitelist are invalid.');
                    header('Location: ' . BASE_URL . 'admin/api-keys/');
                    exit;
                }
                $cleanIps = !empty($validIps) ? implode(',', array_unique($validIps)) : null;
            }

            $keyPair = apiGenerateKeyPair();
            $stmt = $pdo->prepare("
                INSERT INTO `api_keys` (`name`, `key_prefix`, `key_hash`, `scopes`, `allowed_ips`, `status`, `expires_at`, `created_by`)
                VALUES (?, ?, ?, ?, ?, 'active', ?, ?)
            ");
            $stmt->execute([
                $name,
                $keyPair['prefix'],
                $keyPair['hash'],
                json_encode($validScopes),
                $cleanIps,
                $expiresAt,
                $currentAdmin['id'] ?? null,
            ]);

            // Store raw key in session flash for ONE-TIME reveal on next render
            $_SESSION['newly_generated_api_key'] = [
                'name'       => $name,
                'raw_key'    => $keyPair['raw_key'],
                'prefix'     => $keyPair['prefix'],
                'scopes'     => $validScopes,
                'expires_at' => $expiresAt,
            ];

            setFlashMessage('success', "API key '{$name}' generated successfully. Copy it now — it will not be shown again!");
            header('Location: ' . BASE_URL . 'admin/api-keys/');
            exit;
        }
    } elseif ($action === 'revoke') {
        $keyId = (int)($_POST['key_id'] ?? 0);
        if ($keyId > 0) {
            $pdo->prepare("UPDATE `api_keys` SET `status` = 'revoked' WHERE `id` = ?")->execute([$keyId]);
            setFlashMessage('warning', 'API key revoked. External websites using this key can no longer connect.');
        }
        header('Location: ' . BASE_URL . 'admin/api-keys/');
        exit;
    } elseif ($action === 'activate') {
        $keyId = (int)($_POST['key_id'] ?? 0);
        if ($keyId > 0) {
            $pdo->prepare("UPDATE `api_keys` SET `status` = 'active' WHERE `id` = ?")->execute([$keyId]);
            setFlashMessage('success', 'API key reactivated.');
        }
        header('Location: ' . BASE_URL . 'admin/api-keys/');
        exit;
    } elseif ($action === 'delete') {
        $keyId = (int)($_POST['key_id'] ?? 0);
        if ($keyId > 0) {
            $pdo->prepare("DELETE FROM `api_keys` WHERE `id` = ?")->execute([$keyId]);
            setFlashMessage('info', 'API key permanently deleted.');
        }
        header('Location: ' . BASE_URL . 'admin/api-keys/');
        exit;
    } elseif ($action === 'clear_logs') {
        $pdo->exec("DELETE FROM `api_logs`");
        setFlashMessage('info', 'API activity logs cleared.');
        header('Location: ' . BASE_URL . 'admin/api-keys/');
        exit;
    }
}

// Retrieve one-time revealed key (immediately unset so reload hides it)
$newKeyReveal = $_SESSION['newly_generated_api_key'] ?? null;
unset($_SESSION['newly_generated_api_key']);

// Fetch all keys
$keys = $pdo->query("
    SELECT k.*, a.username AS created_by_name
    FROM `api_keys` k
    LEFT JOIN `admins` a ON k.created_by = a.id
    ORDER BY k.id DESC
")->fetchAll();

// Optional log filter by key
$logKeyFilter = (int)($_GET['log_key_id'] ?? 0);
if ($logKeyFilter > 0) {
    $logStmt = $pdo->prepare("
        SELECT l.*, k.name AS key_name, k.key_prefix
        FROM `api_logs` l
        LEFT JOIN `api_keys` k ON l.api_key_id = k.id
        WHERE l.api_key_id = ?
        ORDER BY l.id DESC
        LIMIT 50
    ");
    $logStmt->execute([$logKeyFilter]);
    $logs = $logStmt->fetchAll();
} else {
    $logs = $pdo->query("
        SELECT l.*, k.name AS key_name, k.key_prefix
        FROM `api_logs` l
        LEFT JOIN `api_keys` k ON l.api_key_id = k.id
        ORDER BY l.id DESC
        LIMIT 50
    ")->fetchAll();
}

// Quick summary stats
$activeKeyCount = 0;
$totalApiRequests = 0;
foreach ($keys as $k) {
    $isExpired = !empty($k['expires_at']) && strtotime($k['expires_at']) <= time();
    if ($k['status'] === 'active' && !$isExpired) {
        $activeKeyCount++;
    }
    $totalApiRequests += (int)$k['total_requests'];
}
$productCount = (int)$pdo->query("SELECT COUNT(*) FROM `products`")->fetchColumn();
$hasColorColumn = apiHasProductImageColorColumn($pdo);

$adminHeaderHeading = 'API Keys & External Sync';
$adminTitle = 'API Keys | GLAIMAGAIN Admin';
require_once __DIR__ . '/../../includes/admin-header.php';
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4 gap-3">
    <div>
        <h5 class="fw-bold text-emerald mb-1"><i class="fas fa-key text-gold me-2"></i>External Catalog API Management</h5>
        <p class="text-muted small mb-0">Generate read-only API keys to connect external sites (like Buller Leather) for filtered product &amp; image export.</p>
    </div>
    <button type="button" class="btn btn-admin-gold btn-sm px-4 py-2 d-flex align-items-center gap-2" data-bs-toggle="modal" data-bs-target="#generateKeyModal">
        <i class="fas fa-plus"></i> GENERATE NEW API KEY
    </button>
</div>

<?php if ($newKeyReveal): ?>
    <!-- One-Time Raw API Key Reveal Card -->
    <div class="admin-card p-4 mb-4 border border-2" style="border-color: #B99036 !important; background: #FFFCF4;">
        <div class="d-flex align-items-start gap-3">
            <div class="rounded-circle d-flex align-items-center justify-content-center flex-shrink-0" style="width: 44px; height: 44px; background: #013C26; color: #B99036;">
                <i class="fas fa-shield-alt fs-5"></i>
            </div>
            <div class="flex-grow-1">
                <h6 class="fw-bold text-emerald mb-1">Save Your New API Key: <?= e($newKeyReveal['name']) ?></h6>
                <p class="small text-danger mb-2">
                    <i class="fas fa-exclamation-triangle me-1"></i>
                    <strong>Copy this key right now!</strong> For security, only a SHA-256 hash is stored in the database — once you refresh or leave this page, this raw key can never be viewed again.
                </p>
                <div class="input-group mb-2">
                    <input type="text" id="newApiKeyValue" class="form-control font-monospace fw-bold bg-white" value="<?= e($newKeyReveal['raw_key']) ?>" readonly>
                    <button type="button" class="btn btn-admin-primary px-4" onclick="copyTextValue('newApiKeyValue', this)">
                        <i class="fas fa-copy me-1"></i> Copy Key
                    </button>
                </div>
                <div class="small text-muted">
                    <strong>Scopes:</strong> <?= e(implode(', ', $newKeyReveal['scopes'])) ?>
                    &nbsp;&bull;&nbsp;
                    <strong>Expires:</strong> <?= $newKeyReveal['expires_at'] ? e(date('d M Y, h:i A', strtotime($newKeyReveal['expires_at']))) . ' IST' : 'Never' ?>
                </div>
            </div>
        </div>
    </div>
<?php endif; ?>

<!-- Summary KPI Row -->
<div class="row g-3 mb-4">
    <div class="col-md-3 col-6">
        <div class="admin-card p-3 h-100">
            <div class="text-muted small text-uppercase mb-1">Active API Keys</div>
            <div class="fs-4 fw-bold text-emerald"><?= $activeKeyCount ?></div>
        </div>
    </div>
    <div class="col-md-3 col-6">
        <div class="admin-card p-3 h-100">
            <div class="text-muted small text-uppercase mb-1">Total API Requests</div>
            <div class="fs-4 fw-bold text-emerald"><?= number_format($totalApiRequests) ?></div>
        </div>
    </div>
    <div class="col-md-3 col-6">
        <div class="admin-card p-3 h-100">
            <div class="text-muted small text-uppercase mb-1">Exportable Products</div>
            <div class="fs-4 fw-bold text-emerald"><?= $productCount ?></div>
        </div>
    </div>
    <div class="col-md-3 col-6">
        <div class="admin-card p-3 h-100">
            <div class="text-muted small text-uppercase mb-1">API Version &amp; TZ</div>
            <div class="fs-6 fw-bold text-emerald mt-1">v<?= e(GLAIMAGAIN_API_VERSION) ?> <span class="badge bg-light text-dark border ms-1">IST</span></div>
        </div>
    </div>
</div>

<!-- Connection Info Box -->
<div class="admin-card p-4 mb-4">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2 mb-3">
        <h6 class="fw-bold text-emerald text-uppercase mb-0"><i class="fas fa-plug text-gold me-2"></i>Connection Details (Paste in Buller Leather)</h6>
        <button class="btn btn-outline-secondary btn-sm" type="button" data-bs-toggle="collapse" data-bs-target="#apiDocsCollapse">
            <i class="fas fa-code me-1"></i> View Endpoints &amp; Test Command
        </button>
    </div>

    <div class="row g-3 align-items-end">
        <div class="col-lg-6">
            <label class="form-label small fw-bold text-muted mb-1">GLAIMAGAIN Website / Base URL</label>
            <div class="input-group input-group-sm">
                <input type="text" id="siteBaseUrlVal" class="form-control font-monospace bg-light" value="<?= e($baseUrlNoSlash) ?>" readonly>
                <button type="button" class="btn btn-outline-dark" onclick="copyTextValue('siteBaseUrlVal', this)">
                    <i class="fas fa-copy me-1"></i> Copy
                </button>
            </div>
        </div>
        <div class="col-lg-6">
            <label class="form-label small fw-bold text-muted mb-1">API v1 Endpoint Prefix</label>
            <div class="input-group input-group-sm">
                <input type="text" id="apiBaseUrlVal" class="form-control font-monospace bg-light" value="<?= e($apiBaseUrl) ?>" readonly>
                <button type="button" class="btn btn-outline-dark" onclick="copyTextValue('apiBaseUrlVal', this)">
                    <i class="fas fa-copy me-1"></i> Copy
                </button>
            </div>
        </div>
    </div>

    <div class="collapse mt-3 pt-3 border-top" id="apiDocsCollapse">
        <div class="row g-3 small">
            <div class="col-lg-7">
                <div class="fw-bold text-emerald mb-2">Available Read-Only Endpoints (Header: <code>X-API-Key: &lt;your-key&gt;</code>)</div>
                <ul class="list-unstyled mb-0 font-monospace" style="font-size: 12px;">
                    <li class="mb-1"><span class="badge bg-success me-1">GET</span> <?= e($apiBaseUrl) ?>/ping <span class="text-muted font-sans-serif">&mdash; verify key &amp; store stats</span></li>
                    <li class="mb-1"><span class="badge bg-success me-1">GET</span> <?= e($apiBaseUrl) ?>/meta <span class="text-muted font-sans-serif">&mdash; sizes, colors, price/date range, field list</span></li>
                    <li class="mb-1"><span class="badge bg-success me-1">GET</span> <?= e($apiBaseUrl) ?>/categories <span class="text-muted font-sans-serif">&mdash; category list with counts</span></li>
                    <li class="mb-1"><span class="badge bg-success me-1">GET</span> <?= e($apiBaseUrl) ?>/products <span class="text-muted font-sans-serif">&mdash; filtered, paginated, field-projected products</span></li>
                    <li><span class="badge bg-success me-1">GET</span> <?= e($apiBaseUrl) ?>/image?id=12 <span class="text-muted font-sans-serif">&mdash; authenticated image file stream</span></li>
                </ul>
            </div>
            <div class="col-lg-5">
                <div class="fw-bold text-emerald mb-2">Quick cURL Test</div>
                <pre class="bg-dark text-light p-2 rounded mb-0" style="font-size: 11px; white-space: pre-wrap;">curl -H "X-API-Key: YOUR_KEY" "<?= e($apiBaseUrl) ?>/ping"</pre>
                <?php if (!$hasColorColumn): ?>
                    <div class="text-muted mt-2" style="font-size: 11px;">
                        <i class="fas fa-info-circle text-gold me-1"></i> Note: <code>product_images.color</code> column is not present in this DB, so image color tags safely return <code>null</code>.
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- API Keys Table -->
<div class="admin-card mb-4">
    <div class="p-3 border-bottom d-flex justify-content-between align-items-center">
        <h6 class="fw-bold text-emerald mb-0">Generated API Keys (<?= count($keys) ?>)</h6>
    </div>
    <div class="table-responsive">
        <table class="table admin-table align-middle mb-0">
            <thead>
                <tr>
                    <th>Label &amp; Prefix</th>
                    <th>Permissions</th>
                    <th>Status</th>
                    <th>Expiry</th>
                    <th>Last Used</th>
                    <th>Calls</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($keys)): ?>
                    <tr>
                        <td colspan="7" class="text-center py-5 text-muted">
                            <i class="fas fa-key fa-2x mb-2 opacity-25 d-block"></i>
                            No API keys generated yet. Click <strong>GENERATE NEW API KEY</strong> to connect Buller Leather.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($keys as $k):
                        $scopes = json_decode((string)$k['scopes'], true) ?: [];
                        $isExpired = !empty($k['expires_at']) && strtotime($k['expires_at']) <= time();
                    ?>
                        <tr>
                            <td>
                                <div class="fw-bold text-dark"><?= e($k['name']) ?></div>
                                <code class="small text-muted"><?= e($k['key_prefix']) ?>••••••••</code>
                                <?php if (!empty($k['allowed_ips'])): ?>
                                    <div class="small text-muted"><i class="fas fa-network-wired me-1"></i>IP: <?= e($k['allowed_ips']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="d-flex flex-wrap gap-1">
                                    <?php foreach ($scopes as $sc): ?>
                                        <span class="badge bg-light text-dark border" style="font-size: 11px;"><?= e(str_replace('read:', '', $sc)) ?></span>
                                    <?php endforeach; ?>
                                </div>
                            </td>
                            <td>
                                <?php if ($k['status'] === 'revoked'): ?>
                                    <span class="badge bg-danger">Revoked</span>
                                <?php elseif ($isExpired): ?>
                                    <span class="badge bg-warning text-dark">Expired</span>
                                <?php else: ?>
                                    <span class="badge bg-success">Active</span>
                                <?php endif; ?>
                            </td>
                            <td class="small text-muted">
                                <?= $k['expires_at'] ? e(date('d M Y', strtotime($k['expires_at']))) : 'Never' ?>
                            </td>
                            <td class="small">
                                <?php if (!empty($k['last_used_at'])): ?>
                                    <div><?= e(date('d M Y, h:i A', strtotime($k['last_used_at']))) ?></div>
                                    <div class="text-muted" style="font-size: 11px;"><?= e($k['last_used_ip'] ?: '-') ?></div>
                                <?php else: ?>
                                    <span class="text-muted">Never used</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <a href="<?= BASE_URL ?>admin/api-keys/?log_key_id=<?= (int)$k['id'] ?>#apiLogsSection" class="text-decoration-none fw-bold text-emerald">
                                    <?= number_format((int)$k['total_requests']) ?>
                                </a>
                            </td>
                            <td class="text-end">
                                <div class="d-inline-flex gap-1">
                                    <?php if ($k['status'] === 'active'): ?>
                                        <form method="POST" action="<?= BASE_URL ?>admin/api-keys/" class="d-inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="revoke">
                                            <input type="hidden" name="key_id" value="<?= (int)$k['id'] ?>">
                                            <button type="submit" class="btn btn-outline-warning btn-sm" title="Revoke Key" data-key-name="<?= e($k['name']) ?>" onclick="return confirm('Revoke API key ' + JSON.stringify(this.dataset.keyName) + '? Connected websites will lose access immediately.');">
                                                <i class="fas fa-ban"></i>
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <form method="POST" action="<?= BASE_URL ?>admin/api-keys/" class="d-inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="activate">
                                            <input type="hidden" name="key_id" value="<?= (int)$k['id'] ?>">
                                            <button type="submit" class="btn btn-outline-success btn-sm" title="Reactivate Key">
                                                <i class="fas fa-check"></i>
                                            </button>
                                        </form>
                                    <?php endif; ?>

                                    <form method="POST" action="<?= BASE_URL ?>admin/api-keys/" class="d-inline">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="key_id" value="<?= (int)$k['id'] ?>">
                                        <button type="submit" class="btn btn-outline-danger btn-sm" title="Delete Permanently" data-key-name="<?= e($k['name']) ?>" onclick="return confirm('Permanently delete API key ' + JSON.stringify(this.dataset.keyName) + '?');">
                                            <i class="fas fa-trash-alt"></i>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Recent API Activity Logs -->
<div class="admin-card" id="apiLogsSection">
    <div class="p-3 border-bottom d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2">
        <div class="d-flex align-items-center gap-2">
            <h6 class="fw-bold text-emerald mb-0">Recent API Activity Logs (Last 50)</h6>
            <?php if ($logKeyFilter > 0): ?>
                <a href="<?= BASE_URL ?>admin/api-keys/#apiLogsSection" class="badge bg-secondary text-decoration-none">Clear Filter &times;</a>
            <?php endif; ?>
        </div>
        <?php if (!empty($logs)): ?>
            <form method="POST" action="<?= BASE_URL ?>admin/api-keys/" class="d-inline">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="clear_logs">
                <button type="submit" class="btn btn-outline-secondary btn-sm" onclick="return confirm('Clear all API request logs?');">
                    <i class="fas fa-broom me-1"></i> Clear Logs
                </button>
            </form>
        <?php endif; ?>
    </div>
    <div class="table-responsive">
        <table class="table admin-table align-middle mb-0 small">
            <thead>
                <tr>
                    <th>Time (IST)</th>
                    <th>API Key</th>
                    <th>Endpoint</th>
                    <th>Status</th>
                    <th>Records</th>
                    <th>Latency</th>
                    <th>IP</th>
                    <th>Filters / Note</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($logs)): ?>
                    <tr><td colspan="8" class="text-center py-4 text-muted">No API requests logged yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($logs as $log):
                        $st = (int)$log['http_status'];
                        $stClass = $st >= 500 ? 'danger' : ($st >= 400 ? 'warning text-dark' : 'success');
                    ?>
                        <tr>
                            <td class="text-nowrap text-muted"><?= e(date('d M, H:i:s', strtotime($log['created_at']))) ?></td>
                            <td>
                                <?php if (!empty($log['key_name'])): ?>
                                    <span class="fw-semibold"><?= e($log['key_name']) ?></span>
                                    <code class="d-block text-muted" style="font-size: 10px;"><?= e($log['key_prefix']) ?></code>
                                <?php else: ?>
                                    <span class="text-muted">Unauthenticated</span>
                                <?php endif; ?>
                            </td>
                            <td><code><?= e($log['method']) ?> /<?= e($log['endpoint']) ?></code></td>
                            <td><span class="badge bg-<?= $stClass ?>"><?= $st ?></span></td>
                            <td><?= (int)$log['records_count'] ?></td>
                            <td class="text-muted"><?= (int)$log['duration_ms'] ?> ms</td>
                            <td class="text-muted font-monospace" style="font-size: 11px;"><?= e($log['ip_address'] ?: '-') ?></td>
                            <td class="text-muted" style="max-width: 260px;">
                                <?php if (!empty($log['filters_json'])): ?>
                                    <code class="d-inline-block text-truncate w-100" style="font-size: 10px;" title="<?= e($log['filters_json']) ?>"><?= e($log['filters_json']) ?></code>
                                <?php else: ?>
                                    &mdash;
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Generate API Key Modal -->
<div class="modal fade" id="generateKeyModal" tabindex="-1" aria-labelledby="generateKeyModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <form method="POST" action="<?= BASE_URL ?>admin/api-keys/" class="modal-content">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="create">
            <div class="modal-header" style="background: #013C26; color: #FFFFFF;">
                <h5 class="modal-title fw-bold" id="generateKeyModalLabel"><i class="fas fa-key text-gold me-2"></i>Generate New Read-Only API Key</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="row g-3">
                    <div class="col-md-7">
                        <label class="form-label fw-bold small">Key Label / Website Name <span class="text-danger">*</span></label>
                        <input type="text" name="name" class="form-control" placeholder="e.g. Buller Leather Export Sync" required maxlength="120">
                    </div>
                    <div class="col-md-5">
                        <label class="form-label fw-bold small">Expiration</label>
                        <select name="expiry_preset" id="expiryPresetSelect" class="form-select" onchange="document.getElementById('customExpiryWrap').classList.toggle('d-none', this.value !== 'custom');">
                            <option value="never">Never Expire</option>
                            <option value="30">30 Days</option>
                            <option value="90" selected>90 Days (Recommended)</option>
                            <option value="180">180 Days</option>
                            <option value="365">1 Year</option>
                            <option value="custom">Custom Date...</option>
                        </select>
                    </div>
                    <div class="col-12 d-none" id="customExpiryWrap">
                        <label class="form-label fw-bold small">Custom Expiry Date</label>
                        <input type="date" name="custom_expiry" class="form-control" min="<?= date('Y-m-d') ?>">
                    </div>
                    <div class="col-12">
                        <label class="form-label fw-bold small mb-2">Permission Scopes (Read-Only) <span class="text-danger">*</span></label>
                        <div class="row g-2">
                            <?php foreach ($availableScopes as $scopeKey => $meta): ?>
                                <div class="col-md-6">
                                    <label class="border rounded p-2 d-flex align-items-start gap-2 h-100" style="cursor: pointer;">
                                        <input type="checkbox" name="scopes[]" value="<?= e($scopeKey) ?>" class="form-check-input mt-1" checked>
                                        <span>
                                            <strong class="d-block small text-emerald"><?= e($meta['label']) ?> <code class="text-muted fw-normal" style="font-size: 10px;"><?= e($scopeKey) ?></code></strong>
                                            <small class="text-muted d-block" style="font-size: 11px;"><?= e($meta['description']) ?></small>
                                        </span>
                                    </label>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="col-12">
                        <label class="form-label fw-bold small">Allowed IP Addresses (Optional Whitelist)</label>
                        <input type="text" name="allowed_ips" class="form-control font-monospace" placeholder="Leave blank to allow any IP, or e.g. 203.0.113.10, 127.0.0.1">
                        <small class="text-muted">Comma-separated IPv4/IPv6 addresses. Leave blank if Buller Leather server IP is dynamic.</small>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-admin-gold px-4">
                    <i class="fas fa-key me-1"></i> Generate API Key
                </button>
            </div>
        </form>
    </div>
</div>

<?php
$adminExtraScripts = <<<'HTML'
<script>
function copyTextValue(inputId, btn) {
    const el = document.getElementById(inputId);
    if (!el) return;
    el.select();
    el.setSelectionRange(0, 99999);
    const done = () => {
        const orig = btn.innerHTML;
        btn.innerHTML = '<i class="fas fa-check me-1"></i> Copied!';
        btn.classList.add('btn-success');
        setTimeout(() => {
            btn.innerHTML = orig;
            btn.classList.remove('btn-success');
        }, 1800);
    };
    if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(el.value).then(done).catch(() => {
            document.execCommand('copy');
            done();
        });
    } else {
        document.execCommand('copy');
        done();
    }
}
</script>
HTML;
require_once __DIR__ . '/../../includes/admin-footer.php';
?>
