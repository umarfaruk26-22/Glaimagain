<?php
/**
 * GLAIMAGAIN - Admin External Catalog Sync & Desktop Export (Buller Leather API v1 Client)
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/admin-auth.php';
require_once __DIR__ . '/../../includes/buller-api-client.php';

requireAdminLogin();
$pdo = getDb();
$syncStatus = BullerApiClient::getMaskedStatus($pdo);
$csrfToken = getCsrfToken();
$actionUrl = BASE_URL . 'admin/external-sync/action.php';
$downloadUrl = BASE_URL . 'admin/external-sync/download.php';

$adminHeaderHeading = 'External Sync & Export';
$adminTitle = 'External Sync & Export | GLAIMAGAIN Admin';
require_once __DIR__ . '/../../includes/admin-header.php';
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4 gap-3">
    <div>
        <h5 class="fw-bold text-emerald mb-1"><i class="fas fa-cloud-download-alt text-gold me-2"></i>Buller Leather Catalog Sync &amp; Desktop Download</h5>
        <p class="text-muted small mb-0">Paste your read-only <strong>Buller Leather</strong> API key to filter products, select exact details &amp; country pricing, and download directly to your desktop.</p>
    </div>
    <span id="connStatusPill" class="badge bg-secondary px-3 py-2">
        <i class="fas fa-circle me-1" style="font-size: 8px;"></i> Not Connected
    </span>
</div>

<div id="syncAlertBox" class="d-none mb-4"></div>

<!-- STEP 1: API CONNECTION CARD -->
<div class="admin-card p-4 mb-4" style="border-top: 4px solid #B99036;">
    <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2 mb-3 pb-2 border-bottom">
        <h6 class="fw-bold text-emerald mb-0">
            <span class="badge me-2" style="background:#013C26;color:#B99036;">1</span>
            Connect to Buller Leather API
        </h6>
        <div class="d-flex align-items-center gap-2">
            <?php if (!empty($syncStatus['has_saved'])): ?>
                <span id="savedKeyBadge" class="badge bg-light text-dark border font-monospace">
                    <i class="fas fa-lock text-success me-1"></i>Saved: <?= e($syncStatus['key_prefix']) ?>••••
                </span>
            <?php endif; ?>
            <button type="button" id="disconnectBtn" class="btn btn-outline-danger btn-sm d-none">
                <i class="fas fa-unlink me-1"></i> Disconnect &amp; Clear Key
            </button>
        </div>
    </div>

    <form id="connectForm" class="row g-3 align-items-end">
        <div class="col-lg-5">
            <label class="form-label small fw-bold mb-1">Buller Leather Base URL <span class="text-gold">*</span></label>
            <input type="text" id="apiBaseUrl" class="form-control font-monospace" value="<?= e($syncStatus['base_url']) ?>" placeholder="https://bullerleather.com" required>
            <small class="text-muted" style="font-size: 11px;">Website URL or <code>/api/v1</code> prefix — both work automatically.</small>
        </div>
        <div class="col-lg-5">
            <label class="form-label small fw-bold mb-1">API Key <?= !empty($syncStatus['has_saved']) ? '(leave blank to use saved key)' : '<span class="text-gold">*</span>' ?></label>
            <div class="input-group">
                <input type="password" id="apiKeyInput" class="form-control font-monospace" placeholder="<?= !empty($syncStatus['has_saved']) ? 'Using saved encrypted key — paste to replace' : 'bl_live_...' ?>" autocomplete="off">
                <button type="button" class="btn btn-outline-secondary" id="toggleKeyBtn" title="Show/Hide Key">
                    <i class="fas fa-eye"></i>
                </button>
            </div>
            <div class="form-check mt-1">
                <input class="form-check-input" type="checkbox" id="saveEncryptedCheck" checked>
                <label class="form-check-label small text-muted" for="saveEncryptedCheck" style="font-size: 11px;">
                    Save key encrypted (AES-256-GCM) for future sessions
                </label>
            </div>
        </div>
        <div class="col-lg-2 d-grid">
            <button type="submit" id="connectBtn" class="btn btn-admin-gold py-2">
                <i class="fas fa-bolt me-1"></i> CONNECT
            </button>
            <div class="d-none d-lg-block" style="height: 22px;"></div>
        </div>
    </form>

    <div id="connectedSummary" class="d-none mt-3 pt-3 border-top">
        <div class="row g-2 small">
            <div class="col-md-3 col-6">
                <div class="p-2 bg-light rounded border">
                    <div class="text-muted" style="font-size: 10px;">SOURCE STORE</div>
                    <div class="fw-bold text-emerald" id="sumStoreName">—</div>
                </div>
            </div>
            <div class="col-md-3 col-6">
                <div class="p-2 bg-light rounded border">
                    <div class="text-muted" style="font-size: 10px;">PRODUCTS</div>
                    <div class="fw-bold text-emerald" id="sumCounts">—</div>
                </div>
            </div>
            <div class="col-md-3 col-6">
                <div class="p-2 bg-light rounded border">
                    <div class="text-muted" style="font-size: 10px;">COUNTRIES / DATE RANGE</div>
                    <div class="fw-bold text-emerald" id="sumCountriesDate">—</div>
                </div>
            </div>
            <div class="col-md-3 col-6">
                <div class="p-2 bg-light rounded border">
                    <div class="text-muted" style="font-size: 10px;">KEY SCOPES</div>
                    <div id="sumScopes" class="d-flex flex-wrap gap-1 mt-1"></div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- STEP 2: SELECTION INTERFACE -->
<div id="workspaceSection" class="d-none">
    <div class="row g-4 mb-4">
        <!-- Left: Filters -->
        <div class="col-lg-7">
            <div class="admin-card p-4 h-100">
                <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
                    <h6 class="fw-bold text-emerald mb-0">
                        <span class="badge me-2" style="background:#013C26;color:#B99036;">2</span>
                        Filter Products to Export
                    </h6>
                    <button type="button" id="resetFiltersBtn" class="btn btn-link btn-sm text-muted text-decoration-none p-0">
                        <i class="fas fa-undo me-1"></i> Reset
                    </button>
                </div>

                <!-- Date Filter -->
                <div class="p-3 bg-light rounded border mb-3">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                        <span class="small fw-bold text-emerald"><i class="fas fa-calendar-alt text-gold me-1"></i> Date Filter</span>
                        <div class="btn-group btn-group-sm" role="group">
                            <input type="radio" class="btn-check" name="date_mode" id="dateModeUpTo" value="up_to" checked>
                            <label class="btn btn-outline-dark" for="dateModeUpTo">Up to Date</label>
                            <input type="radio" class="btn-check" name="date_mode" id="dateModeRange" value="range">
                            <label class="btn btn-outline-dark" for="dateModeRange">Date Range</label>
                        </div>
                    </div>
                    <div class="row g-2 align-items-end">
                        <div class="col-sm-3">
                            <label class="form-label small text-muted mb-1">Field</label>
                            <select id="dateField" class="form-select form-select-sm">
                                <option value="created_at">Created</option>
                                <option value="updated_at">Updated</option>
                            </select>
                        </div>
                        <div class="col-sm-3">
                            <label class="form-label small text-muted mb-1">Timezone</label>
                            <select id="dateTimezone" class="form-select form-select-sm">
                                <option value="Asia/Kolkata" selected>IST (India)</option>
                                <option value="UTC">UTC</option>
                            </select>
                        </div>
                        <div class="col-sm-6" id="upToDateWrap">
                            <label class="form-label small text-muted mb-1">Products up to date (blank = all)</label>
                            <input type="date" id="upToDate" class="form-control form-control-sm">
                        </div>
                        <div class="col-sm-3 d-none" id="dateFromWrap">
                            <label class="form-label small text-muted mb-1">From</label>
                            <input type="date" id="dateFrom" class="form-control form-control-sm">
                        </div>
                        <div class="col-sm-3 d-none" id="dateToWrap">
                            <label class="form-label small text-muted mb-1">To</label>
                            <input type="date" id="dateTo" class="form-control form-control-sm">
                        </div>
                    </div>
                </div>

                <!-- Country, Status, Search, Sort, Price -->
                <div class="row g-2 mb-3">
                    <div class="col-md-4">
                        <label class="form-label small fw-bold mb-1">Market / Country Pricing</label>
                        <select id="filterCountry" class="form-select form-select-sm">
                            <option value="ALL">All Countries Matrix</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-bold mb-1">Search (Title / SKU / Leather)</label>
                        <input type="text" id="filterSearch" class="form-control form-control-sm" placeholder="e.g. Jacket, BL-...">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-bold mb-1">Status</label>
                        <select id="filterStatus" class="form-select form-select-sm">
                            <option value="all">All Statuses</option>
                            <option value="published">Published Only</option>
                            <option value="draft">Draft Only</option>
                            <option value="archived">Archived Only</option>
                        </select>
                    </div>
                    <div class="col-md-3 col-6">
                        <label class="form-label small fw-bold mb-1">Min Price</label>
                        <input type="number" step="1" min="0" id="filterMinPrice" class="form-control form-control-sm" placeholder="Any">
                    </div>
                    <div class="col-md-3 col-6">
                        <label class="form-label small fw-bold mb-1">Max Price</label>
                        <input type="number" step="1" min="0" id="filterMaxPrice" class="form-control form-control-sm" placeholder="Any">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-bold mb-1">Sort By</label>
                        <select id="filterSort" class="form-select form-select-sm">
                            <option value="newest">Newest First</option>
                            <option value="oldest">Oldest First</option>
                            <option value="updated_desc">Recently Updated</option>
                            <option value="title_asc">Title: A → Z</option>
                            <option value="title_desc">Title: Z → A</option>
                        </select>
                    </div>
                    <div class="col-12 d-flex flex-wrap gap-3 pt-1">
                        <label class="form-check form-check-inline mb-0 small"><input class="form-check-input" type="checkbox" id="filterInStock"> In Stock Only</label>
                        <label class="form-check form-check-inline mb-0 small"><input class="form-check-input" type="checkbox" id="filterFeatured"> Featured</label>
                        <label class="form-check form-check-inline mb-0 small"><input class="form-check-input" type="checkbox" id="filterBestseller"> Bestseller</label>
                        <label class="form-check form-check-inline mb-0 small"><input class="form-check-input" type="checkbox" id="filterNewArrival"> New Arrival</label>
                        <label class="form-check form-check-inline mb-0 small"><input class="form-check-input" type="checkbox" id="filterPersonalized"> Has Personalization</label>
                    </div>
                </div>

                <!-- Categories -->
                <div class="mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label class="form-label small fw-bold mb-0">Categories</label>
                        <span class="small"><a href="#" id="catAll" class="me-2 text-decoration-none">All</a><a href="#" id="catNone" class="text-muted text-decoration-none">Clear</a></span>
                    </div>
                    <div id="categoriesList" class="d-flex flex-wrap gap-2 p-2 bg-light rounded border" style="max-height: 100px; overflow-y: auto;"></div>
                </div>

                <!-- Leather Types, Colors, Sizes -->
                <div class="row g-2 mb-3">
                    <div class="col-md-4">
                        <label class="form-label small fw-bold mb-1">Leather Type</label>
                        <div id="leatherList" class="d-flex flex-wrap gap-1 p-2 bg-light rounded border" style="max-height: 85px; overflow-y: auto;"></div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-bold mb-1">Colors</label>
                        <div id="colorsList" class="d-flex flex-wrap gap-1 p-2 bg-light rounded border" style="max-height: 85px; overflow-y: auto;"></div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-bold mb-1">Sizes</label>
                        <div id="sizesList" class="d-flex flex-wrap gap-1 p-2 bg-light rounded border" style="max-height: 85px; overflow-y: auto;"></div>
                    </div>
                </div>

                <div class="d-grid">
                    <button type="button" id="fetchPreviewBtn" class="btn btn-admin-primary py-2">
                        <i class="fas fa-search me-1"></i> Fetch Matching Products &amp; Preview
                    </button>
                </div>
            </div>
        </div>

        <!-- Right: Field Selection -->
        <div class="col-lg-5">
            <div class="admin-card p-4 h-100 d-flex flex-column">
                <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
                    <h6 class="fw-bold text-emerald mb-0"><i class="fas fa-tasks text-gold me-2"></i>Details to Include</h6>
                    <div class="btn-group btn-group-sm">
                        <button type="button" class="btn btn-outline-secondary" id="fieldsAll">All</button>
                        <button type="button" class="btn btn-outline-secondary" id="fieldsDefault">Default</button>
                        <button type="button" class="btn btn-outline-secondary" id="fieldsNone">None</button>
                    </div>
                </div>

                <div id="fieldsContainer" class="flex-grow-1 overflow-auto pe-1" style="max-height: 410px;"></div>

                <div class="mt-3 pt-3 border-top">
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" id="downloadImagesCheck" checked>
                        <label class="form-check-label small fw-bold" for="downloadImagesCheck">
                            <i class="fas fa-images text-gold me-1"></i> Download actual image files into ZIP
                        </label>
                    </div>
                    <div class="form-check form-switch mb-0">
                        <input class="form-check-input" type="checkbox" id="stripHtmlCheck" checked>
                        <label class="form-check-label small fw-bold" for="stripHtmlCheck">
                            <i class="fas fa-file-alt text-gold me-1"></i> Convert HTML descriptions to plain text
                        </label>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- PREVIEW TABLE -->
    <div class="admin-card mb-4">
        <div class="p-3 border-bottom d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2">
            <div class="d-flex align-items-center gap-2">
                <h6 class="fw-bold text-emerald mb-0"><i class="fas fa-table text-gold me-2"></i>Matching Products Preview</h6>
                <span id="previewCountBadge" class="badge" style="background:#013C26;color:#B99036;">0 matched</span>
            </div>
            <div class="d-flex gap-3 small">
                <label class="form-check form-check-inline mb-0"><input class="form-check-input" type="radio" name="selection_mode" id="modeAll" value="all" checked> Export ALL matching</label>
                <label class="form-check form-check-inline mb-0"><input class="form-check-input" type="radio" name="selection_mode" id="modeSelected" value="selected"> Only checked (<span id="checkedCountText">0</span>)</label>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table admin-table align-middle mb-0 small">
                <thead>
                    <tr>
                        <th style="width: 36px;"><input type="checkbox" class="form-check-input" id="selectPageCb"></th>
                        <th style="width: 60px;">Photo</th>
                        <th>Product &amp; SKU</th>
                        <th>Category / Leather</th>
                        <th>Pricing</th>
                        <th>Colors / Sizes</th>
                        <th>Status</th>
                        <th>Created</th>
                    </tr>
                </thead>
                <tbody id="previewTableBody">
                    <tr><td colspan="8" class="text-center py-5 text-muted">Click <strong>Fetch Matching Products &amp; Preview</strong> to inspect items before downloading.</td></tr>
                </tbody>
            </table>
        </div>
        <div class="p-3 border-top d-flex justify-content-between align-items-center bg-light">
            <span class="small text-muted" id="paginationInfo">Page 0 of 0</span>
            <div class="btn-group btn-group-sm">
                <button type="button" class="btn btn-outline-dark" id="prevPageBtn" disabled>&laquo; Prev</button>
                <button type="button" class="btn btn-outline-dark" id="nextPageBtn" disabled>Next &raquo;</button>
            </div>
        </div>
    </div>

    <!-- STEP 3: DOWNLOAD BAR -->
    <div class="rounded-3 p-4 text-white shadow-lg border border-2" style="background: linear-gradient(135deg, #013C26 0%, #025235 100%); border-color: #B99036 !important;">
        <div class="row g-3 align-items-center">
            <div class="col-lg-5">
                <div class="d-flex align-items-center gap-2 mb-1">
                    <span class="badge" style="background:#B99036;color:#013C26;">3</span>
                    <h6 class="fw-bold mb-0 text-uppercase" style="color:#B99036;">Download to Local Desktop</h6>
                </div>
                <div class="small opacity-75" id="exportSummaryLine">Ready to export matching Buller Leather products.</div>
            </div>
            <div class="col-lg-4 d-flex flex-wrap gap-2">
                <input type="radio" class="btn-check" name="export_format" id="fmtZip" value="zip" checked>
                <label class="btn btn-outline-warning btn-sm" for="fmtZip"><i class="fas fa-file-archive me-1"></i>ZIP (CSV+JSON+Images)</label>
                <input type="radio" class="btn-check" name="export_format" id="fmtCsv" value="csv">
                <label class="btn btn-outline-warning btn-sm" for="fmtCsv"><i class="fas fa-file-csv me-1"></i>CSV (Excel)</label>
                <input type="radio" class="btn-check" name="export_format" id="fmtJson" value="json">
                <label class="btn btn-outline-warning btn-sm" for="fmtJson"><i class="fas fa-file-code me-1"></i>JSON</label>
            </div>
            <div class="col-lg-3 d-grid">
                <button type="button" id="downloadBtn" class="btn btn-admin-gold py-2 fw-bold">
                    <i class="fas fa-download me-1"></i> GET &amp; DOWNLOAD
                </button>
            </div>
        </div>
    </div>
</div>

<form id="hiddenDownloadForm" method="POST" action="<?= e($downloadUrl) ?>" class="d-none"></form>

<?php
$csrfJson = json_encode($csrfToken);
$actionJson = json_encode($actionUrl);
$hasSavedJson = json_encode(!empty($syncStatus['has_saved']));

$adminExtraScripts = <<<HTML
<script>
(() => {
    const CSRF = {$csrfJson};
    const ACTION_URL = {$actionJson};
    let hasSaved = {$hasSavedJson};

    const state = {
        connected: false,
        scopes: [],
        totalMatched: 0,
        page: 1,
        totalPages: 0,
        selectedIds: new Set(),
        currentPageIds: [],
    };
    const \$ = (id) => document.getElementById(id);
    const esc = (s) => { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; };

    function showAlert(type, msg) {
        const box = \$('syncAlertBox');
        box.className = 'alert alert-' + type + ' alert-dismissible fade show small mb-4';
        box.innerHTML = esc(msg) + '<button type="button" class="btn-close" onclick="document.getElementById(\\'syncAlertBox\\').classList.add(\\'d-none\\')"></button>';
    }

    async function postAction(payload) {
        const res = await fetch(ACTION_URL, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
            body: JSON.stringify({ ...payload, csrf_token: CSRF }),
        });
        return res.json().catch(() => ({ success: false, message: 'HTTP ' + res.status }));
    }

    function renderChips(id, items, cls) {
        const el = \$(id);
        el.innerHTML = items.length ? items.map(v =>
            '<label class="badge bg-white text-dark border d-inline-flex align-items-center gap-1 py-1 px-2" style="cursor:pointer;font-weight:500;">' +
            '<input type="checkbox" class="form-check-input m-0 ' + cls + '" value="' + esc(v) + '">' + esc(v) + '</label>'
        ).join('') : '<span class="small text-muted">—</span>';
    }

    function renderCategories(cats) {
        const el = \$('categoriesList');
        el.innerHTML = cats.length ? cats.map(c =>
            '<label class="badge bg-white text-dark border d-inline-flex align-items-center gap-1 py-1 px-2" style="cursor:pointer;font-weight:500;">' +
            '<input type="checkbox" class="form-check-input m-0 cat-filter" value="' + Number(c.id) + '">' +
            esc(c.name) + ' <span class="text-muted">(' + Number(c.product_count ?? 0) + ')</span></label>'
        ).join('') : '<span class="small text-muted">None</span>';
    }

    function renderCountriesSelect(countries) {
        const sel = \$('filterCountry');
        sel.innerHTML = '<option value="ALL">All Countries Matrix</option>' + (countries || []).map(co =>
            '<option value="' + esc(co.code) + '">' + esc(co.code + ' — ' + co.name + ' (' + co.currency_code + ')') + '</option>'
        ).join('');
    }

    function renderFields(fields) {
        const groups = { basic: 'Basic Info', specs: 'Leather & Specs', description: 'Descriptions & Care', pricing: 'Multi-Country Pricing', flags: 'Flags', media: 'Images', extras: 'Reviews' };
        const grouped = {};
        (fields || []).forEach(f => { const g = f.group || 'other'; (grouped[g] = grouped[g] || []).push(f); });
        let html = '';
        Object.keys(grouped).forEach(g => {
            html += '<div class="mb-3"><div class="text-uppercase fw-bold text-muted mb-1" style="font-size:10px;">' + esc(groups[g] || g) + '</div><div class="row g-1">';
            grouped[g].forEach(f => {
                html += '<div class="col-6"><label class="d-flex align-items-center gap-2 p-1 small" style="cursor:pointer;">' +
                    '<input type="checkbox" class="form-check-input m-0 export-field-cb" value="' + esc(f.key) + '" data-default="' + (f.default ? '1' : '0') + '" ' + (f.default ? 'checked' : '') + '>' +
                    '<span>' + esc(f.label) + '</span></label></div>';
            });
            html += '</div></div>';
        });
        \$('fieldsContainer').innerHTML = html || '<span class="small text-muted">No fields available.</span>';
        \$('fieldsContainer').querySelectorAll('.export-field-cb').forEach(cb => cb.addEventListener('change', updateSummary));
    }

    const checkedVals = (sel) => Array.from(document.querySelectorAll(sel + ':checked')).map(e => e.value);

    function getFilters() {
        return {
            date_mode: document.querySelector('input[name="date_mode"]:checked')?.value || 'up_to',
            date_field: \$('dateField').value,
            timezone: \$('dateTimezone').value,
            up_to_date: \$('upToDate').value,
            date_from: \$('dateFrom').value,
            date_to: \$('dateTo').value,
            country: \$('filterCountry').value,
            search: \$('filterSearch').value.trim(),
            status: \$('filterStatus').value,
            sort: \$('filterSort').value,
            min_price: \$('filterMinPrice').value,
            max_price: \$('filterMaxPrice').value,
            in_stock_only: \$('filterInStock').checked ? '1' : '0',
            is_featured: \$('filterFeatured').checked ? '1' : '0',
            is_bestseller: \$('filterBestseller').checked ? '1' : '0',
            is_new_arrival: \$('filterNewArrival').checked ? '1' : '0',
            has_personalization: \$('filterPersonalized').checked ? '1' : '0',
            category_ids: checkedVals('.cat-filter'),
            leather_types: checkedVals('.leather-filter'),
            colors: checkedVals('.color-filter'),
            sizes: checkedVals('.size-filter'),
        };
    }

    function updateSummary() {
        const fc = checkedVals('.export-field-cb').length;
        const mode = document.querySelector('input[name="selection_mode"]:checked')?.value || 'all';
        const fmt = document.querySelector('input[name="export_format"]:checked')?.value || 'zip';
        const pc = mode === 'selected' ? state.selectedIds.size : state.totalMatched;
        const imgOn = fmt === 'zip' && \$('downloadImagesCheck').checked && checkedVals('.export-field-cb').includes('images');
        \$('checkedCountText').textContent = state.selectedIds.size;
        \$('exportSummaryLine').textContent = pc + ' product(s) • ' + fc + ' field(s) • ' + fmt.toUpperCase() + (imgOn ? ' • Images included' : '');
    }

    function setConnected(ok, data = null) {
        state.connected = ok;
        const pill = \$('connStatusPill');
        if (ok) {
            hasSaved = true;
            pill.className = 'badge bg-success px-3 py-2';
            pill.innerHTML = '<i class="fas fa-check-circle me-1"></i> Connected';
            \$('workspaceSection').classList.remove('d-none');
            \$('connectedSummary').classList.remove('d-none');
            \$('disconnectBtn').classList.remove('d-none');
            const p = data.ping || {};
            state.scopes = p.scopes || [];
            \$('sumStoreName').textContent = p.store_name || 'Buller Leather';
            \$('sumCounts').textContent = (p.counts?.published ?? 0) + ' published / ' + (p.total_products ?? 0) + ' total';
            const cc = (p.countries || []).map(c => c.code).join(', ');
            const dr = p.date_range || {};
            \$('sumCountriesDate').textContent = (cc || 'ALL') + ' • ' + (dr.min_date || '—') + '→' + (dr.max_date || '—');
            \$('sumScopes').innerHTML = state.scopes.map(s => '<span class="badge bg-dark text-warning" style="font-size:10px;">' + esc(s.replace('read:', '')) + '</span>').join('');
            renderCategories(data.categories || []);
            renderCountriesSelect(data.meta?.countries || p.countries || []);
            renderChips('leatherList', data.meta?.leather_types || [], 'leather-filter');
            renderChips('colorsList', data.meta?.colors || [], 'color-filter');
            renderChips('sizesList', data.meta?.sizes || [], 'size-filter');
            renderFields(data.meta?.exportable_fields || []);
            const hasImg = state.scopes.includes('read:images');
            \$('downloadImagesCheck').disabled = !hasImg;
            if (!hasImg) \$('downloadImagesCheck').checked = false;
            \$('apiBaseUrl').value = data.base_url || \$('apiBaseUrl').value;
            \$('apiKeyInput').value = '';
            \$('apiKeyInput').placeholder = 'Connected (' + data.key_prefix + '••••) — paste to replace';
            updateSummary();
        } else {
            pill.className = 'badge bg-secondary px-3 py-2';
            pill.innerHTML = '<i class="fas fa-circle me-1" style="font-size:8px;"></i> Not Connected';
            \$('workspaceSection').classList.add('d-none');
            \$('connectedSummary').classList.add('d-none');
            \$('disconnectBtn').classList.add('d-none');
        }
    }

    async function doConnect(useSaved = false) {
        const btn = \$('connectBtn');
        const orig = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> ...';
        try {
            const data = await postAction({
                action: 'connect',
                base_url: \$('apiBaseUrl').value.trim(),
                api_key: \$('apiKeyInput').value.trim(),
                use_saved: useSaved ? 1 : 0,
                save_encrypted: \$('saveEncryptedCheck').checked ? 1 : 0,
            });
            if (!data.success) {
                if (!useSaved) showAlert('danger', data.message || 'Connection failed.');
                setConnected(false);
                return;
            }
            setConnected(true, data);
            showAlert('success', 'Connected to ' + (data.ping?.store_name || 'Buller Leather') + ' (' + (data.ping?.total_products ?? 0) + ' products).');
            await fetchPreview(1);
        } finally {
            btn.disabled = false;
            btn.innerHTML = orig;
        }
    }

    async function fetchPreview(page = 1) {
        if (!state.connected) return;
        const btn = \$('fetchPreviewBtn');
        const orig = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Loading...';
        try {
            const data = await postAction({ action: 'preview', ...getFilters(), page, per_page: 20 });
            if (!data.success) {
                showAlert('danger', data.message || 'Failed to load preview.');
                return;
            }
            const meta = data.meta || {};
            const products = data.products || [];
            state.page = meta.page || 1;
            state.totalPages = meta.total_pages || 0;
            state.totalMatched = meta.total || 0;
            state.currentPageIds = products.map(p => Number(p.id));
            \$('previewCountBadge').textContent = state.totalMatched + ' matched';
            \$('paginationInfo').textContent = state.totalPages > 0 ? 'Page ' + state.page + ' of ' + state.totalPages + ' (' + state.totalMatched + ' total)' : 'No products found';
            \$('prevPageBtn').disabled = state.page <= 1;
            \$('nextPageBtn').disabled = state.page >= state.totalPages;

            if (!products.length) {
                \$('previewTableBody').innerHTML = '<tr><td colspan="8" class="text-center py-5 text-muted">No products match your selected filters.</td></tr>';
                updateSummary();
                return;
            }
            \$('previewTableBody').innerHTML = products.map(p => {
                const id = Number(p.id);
                const img = (p.images && p.images[0] && p.images[0].url) ? p.images[0].url : '';
                const colors = Array.isArray(p.color) ? p.color.join(', ') : (p.color || '—');
                const sizes = Array.isArray(p.sizes) ? p.sizes.join(', ') : (p.sizes || '—');
                const priceLines = (p.pricing || []).slice(0, 4).map(pr =>
                    '<div><strong>' + esc(pr.country_code) + ':</strong> ' + esc((pr.currency_symbol || '') + pr.effective_price) + ' <span class="text-muted">(' + Number(pr.stock_quantity || 0) + ')</span></div>'
                ).join('') || '—';
                const checked = state.selectedIds.has(id) ? 'checked' : '';
                const stBadge = p.status === 'published' ? 'bg-success' : (p.status === 'draft' ? 'bg-warning text-dark' : 'bg-secondary');
                return '<tr>' +
                    '<td><input type="checkbox" class="form-check-input row-cb" value="' + id + '" ' + checked + '></td>' +
                    '<td>' + (img ? '<img src="' + esc(img) + '" style="width:44px;height:44px;object-fit:cover;border-radius:6px;" onerror="this.style.display=\\'none\\'">' : '—') + '</td>' +
                    '<td><div class="fw-bold text-dark">' + esc(p.title) + '</div><code class="text-muted" style="font-size:11px;">' + esc(p.sku) + '</code></td>' +
                    '<td><div>' + esc(p.category_name || '—') + '</div><div class="text-muted" style="font-size:11px;">' + esc(p.leather_type || '') + '</div></td>' +
                    '<td class="text-nowrap" style="font-size:11px;">' + priceLines + '</td>' +
                    '<td style="max-width:170px;font-size:11px;"><div class="text-truncate" title="' + esc(colors) + '"><strong>C:</strong> ' + esc(colors) + '</div><div class="text-truncate text-muted" title="' + esc(sizes) + '"><strong>S:</strong> ' + esc(sizes) + '</div></td>' +
                    '<td><span class="badge ' + stBadge + '">' + esc(p.status) + '</span></td>' +
                    '<td class="text-nowrap text-muted">' + esc((p.created_at || '').substring(0, 10)) + '</td>' +
                '</tr>';
            }).join('');

            document.querySelectorAll('.row-cb').forEach(cb => cb.addEventListener('change', () => {
                const pid = Number(cb.value);
                if (cb.checked) state.selectedIds.add(pid); else state.selectedIds.delete(pid);
                if (state.selectedIds.size > 0) \$('modeSelected').checked = true;
                updateSummary();
            }));
            updateSummary();
        } finally {
            btn.disabled = false;
            btn.innerHTML = orig;
        }
    }

    \$('toggleKeyBtn').addEventListener('click', () => {
        const i = \$('apiKeyInput');
        i.type = i.type === 'password' ? 'text' : 'password';
    });
    \$('connectForm').addEventListener('submit', (e) => { e.preventDefault(); doConnect(\$('apiKeyInput').value.trim() === '' && hasSaved); });
    \$('disconnectBtn').addEventListener('click', async () => {
        if (!confirm('Disconnect and delete saved API key?')) return;
        const d = await postAction({ action: 'disconnect' });
        if (d.success) {
            hasSaved = false;
            state.selectedIds.clear();
            setConnected(false);
            const b = \$('savedKeyBadge'); if (b) b.remove();
            \$('apiKeyInput').value = '';
            \$('apiKeyInput').placeholder = 'bl_live_...';
            showAlert('info', d.message);
        }
    });
    document.querySelectorAll('input[name="date_mode"]').forEach(r => r.addEventListener('change', () => {
        const isRange = document.querySelector('input[name="date_mode"]:checked')?.value === 'range';
        \$('upToDateWrap').classList.toggle('d-none', isRange);
        \$('dateFromWrap').classList.toggle('d-none', !isRange);
        \$('dateToWrap').classList.toggle('d-none', !isRange);
    }));
    \$('catAll').addEventListener('click', (e) => { e.preventDefault(); document.querySelectorAll('.cat-filter').forEach(c => c.checked = true); });
    \$('catNone').addEventListener('click', (e) => { e.preventDefault(); document.querySelectorAll('.cat-filter').forEach(c => c.checked = false); });
    \$('fieldsAll').addEventListener('click', () => { document.querySelectorAll('.export-field-cb').forEach(c => c.checked = true); updateSummary(); });
    \$('fieldsDefault').addEventListener('click', () => { document.querySelectorAll('.export-field-cb').forEach(c => c.checked = c.dataset.default === '1'); updateSummary(); });
    \$('fieldsNone').addEventListener('click', () => { document.querySelectorAll('.export-field-cb').forEach(c => c.checked = false); updateSummary(); });
    \$('fetchPreviewBtn').addEventListener('click', () => fetchPreview(1));
    \$('prevPageBtn').addEventListener('click', () => { if (state.page > 1) fetchPreview(state.page - 1); });
    \$('nextPageBtn').addEventListener('click', () => { if (state.page < state.totalPages) fetchPreview(state.page + 1); });
    \$('selectPageCb').addEventListener('change', (e) => {
        document.querySelectorAll('.row-cb').forEach(cb => {
            cb.checked = e.target.checked;
            const pid = Number(cb.value);
            if (e.target.checked) state.selectedIds.add(pid); else state.selectedIds.delete(pid);
        });
        if (state.selectedIds.size > 0) \$('modeSelected').checked = true;
        updateSummary();
    });
    \$('resetFiltersBtn').addEventListener('click', () => {
        \$('dateModeUpTo').checked = true;
        \$('upToDateWrap').classList.remove('d-none');
        \$('dateFromWrap').classList.add('d-none');
        \$('dateToWrap').classList.add('d-none');
        ['upToDate', 'dateFrom', 'dateTo', 'filterSearch', 'filterMinPrice', 'filterMaxPrice'].forEach(id => \$(id).value = '');
        \$('filterCountry').value = 'ALL';
        \$('filterStatus').value = 'all';
        \$('filterSort').value = 'newest';
        ['filterInStock', 'filterFeatured', 'filterBestseller', 'filterNewArrival', 'filterPersonalized'].forEach(id => \$(id).checked = false);
        document.querySelectorAll('.cat-filter, .leather-filter, .color-filter, .size-filter').forEach(c => c.checked = false);
        state.selectedIds.clear();
        \$('modeAll').checked = true;
        fetchPreview(1);
    });
    document.querySelectorAll('input[name="selection_mode"], input[name="export_format"], #downloadImagesCheck').forEach(e => e.addEventListener('change', updateSummary));

    \$('downloadBtn').addEventListener('click', () => {
        const fields = checkedVals('.export-field-cb');
        if (!fields.length) return showAlert('danger', 'Select at least one detail field.');
        const mode = document.querySelector('input[name="selection_mode"]:checked')?.value || 'all';
        if (mode === 'selected' && state.selectedIds.size === 0) return showAlert('danger', 'Check at least one product or choose Export ALL matching.');
        if (mode === 'all' && state.totalMatched === 0) return showAlert('danger', 'No products match your filters.');

        const form = \$('hiddenDownloadForm');
        form.innerHTML = '';
        const add = (n, v) => { const i = document.createElement('input'); i.type = 'hidden'; i.name = n; i.value = v; form.appendChild(i); };
        add('csrf_token', CSRF);
        add('format', document.querySelector('input[name="export_format"]:checked')?.value || 'zip');
        add('selection_mode', mode);
        add('download_images', \$('downloadImagesCheck').checked ? '1' : '0');
        add('strip_html', \$('stripHtmlCheck').checked ? '1' : '0');
        const flt = getFilters();
        Object.keys(flt).forEach(k => {
            if (Array.isArray(flt[k])) flt[k].forEach(val => add(k + '[]', val));
            else add(k, flt[k]);
        });
        fields.forEach(f => add('fields[]', f));
        if (mode === 'selected') add('selected_ids', Array.from(state.selectedIds).join(','));

        const btn = \$('downloadBtn');
        const orig = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Preparing...';
        form.submit();
        showAlert('info', 'Preparing your Buller Leather export package — download will start shortly.');
        setTimeout(() => { btn.disabled = false; btn.innerHTML = orig; }, 3500);
    });

    if (hasSaved) doConnect(true);
})();
</script>
HTML;
require_once __DIR__ . '/../../includes/admin-footer.php';
?>
