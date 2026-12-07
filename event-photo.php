<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use App\Services\LoggingService;

$log = class_exists(LoggingService::class);
if ($log) LoggingService::info('events', 'website.photo.request.start', [], 1);
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
$variant = $_GET['variant'] ?? 'medium';
if (!$id || !in_array($variant, ['thumbnail', 'medium', 'large'], true)) {
    if ($log) LoggingService::warning('events', 'website.photo.request.invalid');
    http_response_code(404);
    return;
}

try {
    $source = " FROM attachments a JOIN events e ON e.id=a.entity_id";
    $visible = " WHERE a.id=:id AND a.entity_type IN ('event_photo','event_banner') AND a.mime_type IN ('image/jpeg','image/png','image/webp')
        AND e.deleted_at IS NULL AND e.status='active' AND e.publish_to_website=1 AND (a.entity_type='event_banner' OR e.publish_photos=1)";
    $stmt = db()->prepare("SELECT a.file_name,a.mime_type,UNIX_TIMESTAMP(a.created_at) source_modified,
        v.id variant_id,v.mime_type variant_mime,v.sha256,UNIX_TIMESTAMP(v.created_at) variant_modified" . $source .
        " LEFT JOIN attachment_image_variants v ON v.attachment_id=a.id AND v.variant=:variant" . $visible);
    $stmt->execute(['id' => $id, 'variant' => $variant]);
    $photo = $stmt->fetch();
    if (!$photo) {
        if ($log) LoggingService::info('events', 'website.photo.request.unavailable', [], 1);
        http_response_code(404);
        return;
    }

    $hasVariant = $photo['variant_id'] !== null;
    $modified = (int) ($hasVariant ? $photo['variant_modified'] : $photo['source_modified']);
    $etag = $hasVariant && $photo['sha256'] ? '"' . $photo['sha256'] . '"' : null;
    $ifNoneMatch = trim($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');
    $ifModifiedSince = strtotime($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '');
    $matches = static fn (string $value): bool => $ifNoneMatch === '*'
        || in_array($value, array_map(static fn (string $tag): string => preg_replace('/^W\//', '', trim($tag)), explode(',', $ifNoneMatch)), true);

    $notModified = $ifNoneMatch !== ''
        ? $etag !== null && $matches($etag)
        : $modified > 0 && $ifModifiedSince !== false && $ifModifiedSince >= $modified;
    if (!$notModified) {
        if ($log) LoggingService::info('events', $hasVariant ? 'website.photo.variant.read' : 'website.photo.original.read', [], 8);
        if ($hasVariant) {
            $stmt = db()->prepare('SELECT v.file_blob' . $source .
                ' JOIN attachment_image_variants v ON v.attachment_id=a.id AND v.id=:variant_id' . $visible);
            $stmt->execute(['id' => $id, 'variant_id' => $photo['variant_id']]);
        } else {
            $stmt = db()->prepare('SELECT a.file_blob' . $source . $visible);
            $stmt->execute(['id' => $id]);
        }
        $content = $stmt->fetchColumn();
        if (is_resource($content)) $content = stream_get_contents($content);
        if (!is_string($content) || $content === '') {
            if ($log) LoggingService::warning('events', 'website.photo.content.unavailable');
            http_response_code(404);
            return;
        }
        $etag ??= '"' . hash('sha256', $content) . '"';
        $notModified = $ifNoneMatch !== '' && $matches($etag);
    }

    header('Cache-Control: public, max-age=86400, stale-while-revalidate=604800');
    if ($etag !== null) header('ETag: ' . $etag);
    if ($modified > 0) header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $modified) . ' GMT');
    if ($notModified) {
        if ($log) LoggingService::info('events', 'website.photo.not_modified', [], 1);
        http_response_code(304);
        return;
    }

    header('Content-Type: ' . ($hasVariant ? $photo['variant_mime'] : $photo['mime_type']));
    header('Content-Length: ' . strlen($content));
    header('Content-Disposition: inline; filename="' . rawurlencode(basename($photo['file_name'])) . '"');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    echo $content;
    if ($log) LoggingService::info('events', 'website.photo.request.complete', [], 1);
} catch (Throwable $error) {
    if ($log) LoggingService::caught('events', 'website.photo.request.failed', __LINE__, 'error', $error);
    http_response_code(404);
}
