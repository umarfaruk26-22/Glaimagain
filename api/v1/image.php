<?php
/**
 * GLAIMAGAIN - API v1: Authenticated Product Image Stream
 * GET /api/v1/image?id={image_id}
 */

require_once __DIR__ . '/_auth.php';
apiRequireGet();

$pdo = apiGetDb();
$keyRecord = apiAuthenticate($pdo, 'image', 'read:images');

$imageId = (int)($_GET['id'] ?? 0);
if ($imageId <= 0) {
    apiError('Valid image id query parameter is required.', 400, 'INVALID_IMAGE_ID');
}

try {
    $stmt = $pdo->prepare("SELECT `id`, `product_id`, `image_path` FROM `product_images` WHERE `id` = ? LIMIT 1");
    $stmt->execute([$imageId]);
    $row = $stmt->fetch();

    if (!$row) {
        apiLogRequest($pdo, (int)$keyRecord['id'], 'image', ['id' => $imageId], 0, 404);
        apiError('Image record not found.', 404, 'NOT_FOUND');
    }

    $localPath = apiResolveLocalAssetPath($row['image_path'] ?? '');
    if ($localPath === null) {
        apiLogRequest($pdo, (int)$keyRecord['id'], 'image', ['id' => $imageId, 'reason' => 'file_missing'], 0, 404);
        apiError('Image file does not exist on server.', 404, 'FILE_NOT_FOUND');
    }

    $ext = strtolower(pathinfo($localPath, PATHINFO_EXTENSION));
    $mimeMap = [
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'webp' => 'image/webp',
        'gif'  => 'image/gif',
        'svg'  => 'image/svg+xml',
    ];
    $mime = $mimeMap[$ext] ?? 'application/octet-stream';
    $filename = basename($localPath);

    apiLogRequest($pdo, (int)$keyRecord['id'], 'image', ['id' => $imageId], 1, 200);

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($localPath));
    header('Content-Disposition: inline; filename="' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename) . '"');
    header('Cache-Control: private, max-age=300');
    readfile($localPath);
    exit;
} catch (Throwable $e) {
    error_log('API image error: ' . $e->getMessage());
    apiLogRequest($pdo, (int)$keyRecord['id'], 'image', ['id' => $imageId], 0, 500);
    apiError('Unable to stream image.', 500, 'INTERNAL_ERROR');
}
