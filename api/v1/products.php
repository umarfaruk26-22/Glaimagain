<?php
/**
 * GLAIMAGAIN - API v1: Filtered, Paginated & Field-Projected Products
 * GET /api/v1/products
 */

require_once __DIR__ . '/_auth.php';
apiRequireGet();

$pdo = apiGetDb();
$keyRecord = apiAuthenticate($pdo, 'products', 'read:products');

// -------------------------------------------------------------------------
// 1. Parse & Sanitize Query Parameters
// -------------------------------------------------------------------------
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = (int)($_GET['per_page'] ?? 50);
if ($perPage < 1) $perPage = 50;
if ($perPage > 200) $perPage = 200;
$offset = ($page - 1) * $perPage;

$dateFieldParam = trim($_GET['date_field'] ?? 'created_at');
$dateFieldMap = [
    'created_at' => 'p.`created_at`',
    'updated_at' => 'p.`updated_at`',
];
$dateCol = $dateFieldMap[$dateFieldParam] ?? $dateFieldMap['created_at'];
$dateFieldUsed = isset($dateFieldMap[$dateFieldParam]) ? $dateFieldParam : 'created_at';

$upToDate = apiValidateDate($_GET['up_to_date'] ?? null);
$dateFrom = apiValidateDate($_GET['date_from'] ?? null);
$dateTo = apiValidateDate($_GET['date_to'] ?? null);

// Validate non-empty malformed date parameters
if (!empty($_GET['up_to_date']) && $upToDate === null) {
    apiError('Invalid up_to_date format. Use YYYY-MM-DD.', 400, 'INVALID_DATE');
}
if (!empty($_GET['date_from']) && $dateFrom === null) {
    apiError('Invalid date_from format. Use YYYY-MM-DD.', 400, 'INVALID_DATE');
}
if (!empty($_GET['date_to']) && $dateTo === null) {
    apiError('Invalid date_to format. Use YYYY-MM-DD.', 400, 'INVALID_DATE');
}

// Effective upper date bound (if both date_to and up_to_date are provided, use the stricter earlier bound)
$effectiveDateTo = $dateTo;
if ($upToDate !== null) {
    $effectiveDateTo = ($effectiveDateTo === null || $upToDate < $effectiveDateTo) ? $upToDate : $effectiveDateTo;
}

$statusParam = strtolower(trim($_GET['status'] ?? 'active'));
if (!in_array($statusParam, ['active', 'inactive', 'all'], true)) {
    $statusParam = 'active';
}

$search = trim((string)($_GET['search'] ?? ''));
$inStockOnly = in_array(strtolower((string)($_GET['in_stock_only'] ?? '0')), ['1', 'true', 'yes'], true);
$stripHtml = in_array(strtolower((string)($_GET['strip_html'] ?? '0')), ['1', 'true', 'yes'], true);

$minPrice = (isset($_GET['min_price']) && $_GET['min_price'] !== '') ? (float)$_GET['min_price'] : null;
$maxPrice = (isset($_GET['max_price']) && $_GET['max_price'] !== '') ? (float)$_GET['max_price'] : null;

$categoryIds = array_values(array_filter(array_map('intval', apiParseCsvParam($_GET['category_ids'] ?? ($_GET['category_id'] ?? null))), static fn($id) => $id > 0));
$categorySlugs = apiParseCsvParam($_GET['category_slugs'] ?? ($_GET['category_slug'] ?? null));
$selectedIds = array_values(array_filter(array_map('intval', apiParseCsvParam($_GET['ids'] ?? null)), static fn($id) => $id > 0));
$sizesFilter = apiParseCsvParam($_GET['sizes'] ?? null);
$colorsFilter = apiParseCsvParam($_GET['colors'] ?? null);

$includeImagesReq = !isset($_GET['include_images']) || in_array(strtolower((string)$_GET['include_images']), ['1', 'true', 'yes'], true);
$includeVariantsReq = !isset($_GET['include_variants']) || in_array(strtolower((string)$_GET['include_variants']), ['1', 'true', 'yes'], true);
$includeReviewsReq = isset($_GET['include_reviews']) && in_array(strtolower((string)$_GET['include_reviews']), ['1', 'true', 'yes'], true);

// Enforce field whitelist projection
$allFieldKeys = array_column(apiExportableFields(), 'key');
$requestedFieldsRaw = apiParseCsvParam($_GET['fields'] ?? null);
if (!empty($requestedFieldsRaw)) {
    $selectedFields = array_values(array_intersect($requestedFieldsRaw, $allFieldKeys));
    if (empty($selectedFields)) {
        apiError('None of the requested fields are valid.', 400, 'INVALID_FIELDS');
    }
    // Sync include_* toggles with requested fields if fields explicitly provided
    if (!in_array('images', $selectedFields, true)) $includeImagesReq = false;
    if (!in_array('variants', $selectedFields, true)) $includeVariantsReq = false;
    if (!in_array('reviews', $selectedFields, true)) $includeReviewsReq = false;
} else {
    $selectedFields = array_values(array_filter($allFieldKeys, static function ($k) use ($includeImagesReq, $includeVariantsReq, $includeReviewsReq) {
        if ($k === 'images' && !$includeImagesReq) return false;
        if ($k === 'variants' && !$includeVariantsReq) return false;
        if ($k === 'reviews' && !$includeReviewsReq) return false;
        return true;
    }));
}

// Check scopes for nested relations
$omittedScopes = [];
$includeImages = $includeImagesReq;
if ($includeImages && !apiKeyHasScope($keyRecord, 'read:images')) {
    $includeImages = false;
    $omittedScopes[] = 'read:images';
}
$includeVariants = $includeVariantsReq;
if ($includeVariants && !apiKeyHasScope($keyRecord, 'read:variants')) {
    $includeVariants = false;
    $omittedScopes[] = 'read:variants';
}
$includeReviews = $includeReviewsReq;
if ($includeReviews && !apiKeyHasScope($keyRecord, 'read:reviews')) {
    $includeReviews = false;
    $omittedScopes[] = 'read:reviews';
}

// Sort whitelist
$sortParam = strtolower(trim($_GET['sort'] ?? 'newest'));
$sortMap = [
    'newest'       => 'p.`created_at` DESC, p.`id` DESC',
    'oldest'       => 'p.`created_at` ASC, p.`id` ASC',
    'updated_desc' => 'p.`updated_at` DESC, p.`id` DESC',
    'updated_asc'  => 'p.`updated_at` ASC, p.`id` ASC',
    'price_asc'    => 'p.`selling_price` ASC, p.`id` DESC',
    'price_desc'   => 'p.`selling_price` DESC, p.`id` DESC',
    'name_asc'     => 'p.`name` ASC, p.`id` DESC',
    'name_desc'    => 'p.`name` DESC, p.`id` DESC',
    'stock_desc'   => 'p.`stock` DESC, p.`id` DESC',
    'stock_asc'    => 'p.`stock` ASC, p.`id` DESC',
];
$orderBy = $sortMap[$sortParam] ?? $sortMap['newest'];

// -------------------------------------------------------------------------
// 2. Build Safe Parameterized WHERE Clauses
// -------------------------------------------------------------------------
$where = ['1=1'];
$params = [];

if ($statusParam !== 'all') {
    $where[] = 'p.`status` = ?';
    $params[] = $statusParam;
}

if ($dateFrom !== null) {
    $where[] = "{$dateCol} >= ?";
    $params[] = $dateFrom . ' 00:00:00';
}

if ($effectiveDateTo !== null) {
    $where[] = "{$dateCol} <= ?";
    $params[] = $effectiveDateTo . ' 23:59:59';
}

if (!empty($selectedIds)) {
    $ph = implode(',', array_fill(0, count($selectedIds), '?'));
    $where[] = "p.`id` IN ({$ph})";
    $params = array_merge($params, $selectedIds);
}

if (!empty($categoryIds)) {
    $ph = implode(',', array_fill(0, count($categoryIds), '?'));
    $where[] = "p.`category_id` IN ({$ph})";
    $params = array_merge($params, $categoryIds);
}

if (!empty($categorySlugs)) {
    $ph = implode(',', array_fill(0, count($categorySlugs), '?'));
    $where[] = "c.`slug` IN ({$ph})";
    $params = array_merge($params, $categorySlugs);
}

if ($search !== '') {
    $like = '%' . $search . '%';
    $where[] = '(p.`name` LIKE ? OR p.`sku` LIKE ? OR p.`slug` LIKE ? OR p.`short_description` LIKE ?)';
    array_push($params, $like, $like, $like, $like);
}

if ($inStockOnly) {
    $where[] = 'p.`stock` > 0';
}

if ($minPrice !== null) {
    $where[] = 'p.`selling_price` >= ?';
    $params[] = $minPrice;
}

if ($maxPrice !== null) {
    $where[] = 'p.`selling_price` <= ?';
    $params[] = $maxPrice;
}

foreach (['is_featured', 'is_new_arrival', 'is_best_seller'] as $flag) {
    if (isset($_GET[$flag]) && $_GET[$flag] !== '') {
        $val = in_array(strtolower((string)$_GET[$flag]), ['1', 'true', 'yes'], true) ? 1 : 0;
        $where[] = "p.`{$flag}` = ?";
        $params[] = $val;
    }
}

if (!empty($sizesFilter)) {
    $sizeOr = [];
    foreach ($sizesFilter as $s) {
        $sizeOr[] = "FIND_IN_SET(LOWER(?), LOWER(REPLACE(COALESCE(p.`sizes`, ''), ', ', ','))) > 0";
        $params[] = $s;
        $sizeOr[] = "EXISTS (SELECT 1 FROM `product_variants` pv WHERE pv.`product_id` = p.`id` AND LOWER(TRIM(pv.`size`)) = LOWER(?))";
        $params[] = $s;
    }
    $where[] = '(' . implode(' OR ', $sizeOr) . ')';
}

if (!empty($colorsFilter)) {
    $colorOr = [];
    foreach ($colorsFilter as $c) {
        $colorOr[] = "FIND_IN_SET(LOWER(?), LOWER(REPLACE(COALESCE(p.`colors`, ''), ', ', ','))) > 0";
        $params[] = $c;
        $colorOr[] = "EXISTS (SELECT 1 FROM `product_variants` pv WHERE pv.`product_id` = p.`id` AND LOWER(TRIM(pv.`color`)) = LOWER(?))";
        $params[] = $c;
    }
    $where[] = '(' . implode(' OR ', $colorOr) . ')';
}

$whereSql = implode(' AND ', $where);

$appliedFilters = array_filter([
    'date_field'    => $dateFieldUsed,
    'date_from'     => $dateFrom,
    'date_to'       => $effectiveDateTo,
    'status'        => $statusParam,
    'category_ids'  => $categoryIds ?: null,
    'category_slugs'=> $categorySlugs ?: null,
    'ids_count'     => !empty($selectedIds) ? count($selectedIds) : null,
    'search'        => $search !== '' ? $search : null,
    'in_stock_only' => $inStockOnly ? 1 : null,
    'min_price'     => $minPrice,
    'max_price'     => $maxPrice,
    'sizes'         => $sizesFilter ?: null,
    'colors'        => $colorsFilter ?: null,
    'sort'          => $sortParam,
    'page'          => $page,
    'per_page'      => $perPage,
], static fn($v) => $v !== null);

// -------------------------------------------------------------------------
// 3. Execute Count & Paginated Query + Bulk Fetch Relations (Zero N+1)
// -------------------------------------------------------------------------
try {
    $countStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM `products` p
        INNER JOIN `categories` c ON p.`category_id` = c.`id`
        WHERE {$whereSql}
    ");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();
    $totalPages = $total > 0 ? (int)ceil($total / $perPage) : 0;

    $queryParams = array_merge($params, [$perPage, $offset]);
    $stmt = $pdo->prepare("
        SELECT p.*, c.`name` AS `category_name`, c.`slug` AS `category_slug`
        FROM `products` p
        INNER JOIN `categories` c ON p.`category_id` = c.`id`
        WHERE {$whereSql}
        ORDER BY {$orderBy}
        LIMIT ? OFFSET ?
    ");
    $stmt->execute($queryParams);
    $rows = $stmt->fetchAll();

    $productIds = array_map(static fn($r) => (int)$r['id'], $rows);

    $imagesByProduct = [];
    $variantsByProduct = [];
    $reviewsByProduct = [];

    if (!empty($productIds)) {
        $idPh = implode(',', array_fill(0, count($productIds), '?'));

        if ($includeImages) {
            $hasColorCol = apiHasProductImageColorColumn($pdo);
            $colorSelect = $hasColorCol ? ', `color`' : '';
            $imgStmt = $pdo->prepare("
                SELECT `id`, `product_id`, `image_path`, `is_primary`, `sort_order`{$colorSelect}
                FROM `product_images`
                WHERE `product_id` IN ({$idPh})
                ORDER BY `is_primary` DESC, `sort_order` ASC, `id` ASC
            ");
            $imgStmt->execute($productIds);
            foreach ($imgStmt->fetchAll() as $img) {
                $pid = (int)$img['product_id'];
                $imgId = (int)$img['id'];
                $imagesByProduct[$pid][] = [
                    'id'          => $imgId,
                    'url'         => apiResolveImageUrl($img['image_path']),
                    'stream_url'  => API_SITE_BASE_URL . 'api/v1/image?id=' . $imgId,
                    'image_path'  => $img['image_path'],
                    'color'       => $hasColorCol ? ($img['color'] ?? null) : null,
                    'is_primary'  => (bool)$img['is_primary'],
                    'sort_order'  => (int)$img['sort_order'],
                    'file_exists' => apiResolveLocalAssetPath($img['image_path']) !== null,
                ];
            }
        }

        if ($includeVariants) {
            $varStmt = $pdo->prepare("
                SELECT `id`, `product_id`, `size`, `color`, `sku`, `stock`, `additional_price`, `status`
                FROM `product_variants`
                WHERE `product_id` IN ({$idPh})
                ORDER BY `id` ASC
            ");
            $varStmt->execute($productIds);
            foreach ($varStmt->fetchAll() as $v) {
                $pid = (int)$v['product_id'];
                $variantsByProduct[$pid][] = [
                    'id'               => (int)$v['id'],
                    'size'             => $v['size'],
                    'color'            => $v['color'],
                    'sku'              => $v['sku'],
                    'stock'            => (int)$v['stock'],
                    'additional_price' => (float)$v['additional_price'],
                    'status'           => $v['status'],
                ];
            }
        }

        if ($includeReviews) {
            $revStmt = $pdo->prepare("
                SELECT `id`, `product_id`, `rating`, `title`, `comment`, `created_at`
                FROM `reviews`
                WHERE `product_id` IN ({$idPh}) AND `status` = 'approved'
                ORDER BY `created_at` DESC
            ");
            $revStmt->execute($productIds);
            foreach ($revStmt->fetchAll() as $rev) {
                $pid = (int)$rev['product_id'];
                $reviewsByProduct[$pid][] = [
                    'id'         => (int)$rev['id'],
                    'rating'     => (int)$rev['rating'],
                    'title'      => $rev['title'],
                    'comment'    => $rev['comment'],
                    'created_at' => $rev['created_at'],
                ];
            }
        }
    }

    // ---------------------------------------------------------------------
    // 4. Format & Project Output Rows
    // ---------------------------------------------------------------------
    $fieldFlip = array_flip($selectedFields);
    $products = [];

    foreach ($rows as $row) {
        $pid = (int)$row['id'];
        $origPrice = (float)$row['original_price'];
        $sellPrice = (float)$row['selling_price'];
        $discountPct = ($origPrice > 0 && $sellPrice < $origPrice)
            ? (int)round((($origPrice - $sellPrice) / $origPrice) * 100)
            : 0;

        $detailedDesc = $row['detailed_description'] ?? '';
        if ($stripHtml) {
            $detailedDesc = apiHtmlToPlainText($detailedDesc);
        }

        $fullItem = [
            'id'                   => $pid,
            'sku'                  => $row['sku'],
            'name'                 => $row['name'],
            'slug'                 => $row['slug'],
            'category_id'          => (int)$row['category_id'],
            'category_name'        => $row['category_name'],
            'category_slug'        => $row['category_slug'],
            'short_description'    => $row['short_description'] ?? '',
            'detailed_description' => $detailedDesc,
            'original_price'       => $origPrice,
            'selling_price'        => $sellPrice,
            'discount_percent'     => $discountPct,
            'stock'                => (int)$row['stock'],
            'sizes'                => apiParseCsvParam($row['sizes'] ?? ''),
            'colors'               => apiParseCsvParam($row['colors'] ?? ''),
            'status'               => $row['status'],
            'is_featured'          => (bool)$row['is_featured'],
            'is_new_arrival'       => (bool)$row['is_new_arrival'],
            'is_best_seller'       => (bool)$row['is_best_seller'],
            'views_count'          => (int)$row['views_count'],
            'created_at'           => $row['created_at'],
            'updated_at'           => $row['updated_at'],
        ];

        if ($includeImages) {
            $fullItem['images'] = $imagesByProduct[$pid] ?? [];
        }
        if ($includeVariants) {
            $fullItem['variants'] = $variantsByProduct[$pid] ?? [];
        }
        if ($includeReviews) {
            $fullItem['reviews'] = $reviewsByProduct[$pid] ?? [];
        }

        // Apply strict field projection
        $projected = [];
        foreach ($fullItem as $k => $v) {
            if (isset($fieldFlip[$k])) {
                $projected[$k] = $v;
            }
        }
        $products[] = $projected;
    }

    apiLogRequest($pdo, (int)$keyRecord['id'], 'products', $appliedFilters, count($products), 200);

    $meta = [
        'page'            => $page,
        'per_page'        => $perPage,
        'total'           => $total,
        'total_pages'     => $totalPages,
        'returned'        => count($products),
        'timezone'        => date_default_timezone_get(),
        'currency_code'   => 'INR',
        'currency_symbol' => SITE_CURRENCY,
        'filters'         => $appliedFilters,
    ];
    if (!empty($omittedScopes)) {
        $meta['omitted_due_to_scope'] = $omittedScopes;
    }

    apiJson([
        'success'  => true,
        'meta'     => $meta,
        'products' => $products,
    ]);
} catch (Throwable $e) {
    error_log('API products error: ' . $e->getMessage());
    apiLogRequest($pdo, (int)$keyRecord['id'], 'products', $appliedFilters, 0, 500);
    apiError('Unable to fetch products.', 500, 'INTERNAL_ERROR');
}
