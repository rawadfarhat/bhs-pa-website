<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use App\Services\LoggingService;

$log = class_exists(LoggingService::class);
if ($log) LoggingService::info('events', 'website.gallery.request.start', [], 1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$eventId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
$offset = filter_input(INPUT_GET, 'offset', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);
if (!$eventId || $offset === null || $offset === false || $offset % EVENT_GALLERY_PAGE_SIZE !== 0) {
    if ($log) LoggingService::warning('events', 'website.gallery.request.invalid');
    http_response_code(400);
    echo '{}';
    return;
}

try {
    $photos = publicEventPhotos($eventId, $offset);
    if ($photos === []) {
        if ($log) LoggingService::info('events', 'website.gallery.request.unavailable', [], 1);
        http_response_code(404);
        echo '{}';
        return;
    }
    echo json_encode(['photos' => $photos], JSON_THROW_ON_ERROR);
    if ($log) LoggingService::info('events', 'website.gallery.request.complete', [], 1);
} catch (Throwable $error) {
    if ($log) LoggingService::caught('events', 'website.gallery.request.failed', __LINE__, 'error', $error);
    http_response_code(503);
    echo '{}';
}
