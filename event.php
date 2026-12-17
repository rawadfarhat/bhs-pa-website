<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/event-collection.php';
eventCollectionSession();
header('Content-Type: text/html; charset=UTF-8');
$eventId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;
$event = publicEvent($eventId);
if ($event === null) { http_response_code(404); $pageTitle = 'Event not found | BHS Parents Association'; $activePage = ''; require __DIR__ . '/includes/header.php'; echo '<section class="section"><div class="shell narrow"><h1>Event not found</h1><p>This event is unavailable or is no longer published.</p></div></section>'; require __DIR__ . '/includes/footer.php'; exit; }
$bannerStmt = db()->prepare("SELECT id FROM attachments WHERE entity_type='event_banner' AND entity_id=? AND mime_type IN ('image/jpeg','image/png','image/webp') ORDER BY id DESC LIMIT 1");
$bannerStmt->execute([$eventId]);
$bannerId = (int) ($bannerStmt->fetchColumn() ?: 0);
$introduction = renderEventIntroduction($event, $bannerId);
$photos = [];
$photoCount = 0;
if (!empty($event['publish_photos'])) {
    try {
        $photoCount = publicEventPhotoCount($eventId);
        $photos = $photoCount > 0 ? publicEventPhotos($eventId) : [];
    } catch (Throwable $error) {
        if (class_exists(App\Services\LoggingService::class)) App\Services\LoggingService::caught('events', 'website.gallery.initial_failed', __LINE__, 'error', $error);
    }
}
$attachments = publicEventAttachments($eventId);
$galleryHtml = renderEventGallery($event, $photos, $photoCount);
$renderedContent = renderPublicEventContent($event['events_page_content_html'] ?? '', $attachments, $galleryHtml);
$collection = App\Services\EventDataCollectionService::configuration($event['data_collection_config'] ?? null);
$content = replaceEventFormPlaceholder($renderedContent['html'], $collection);
if (preg_match('/\{count\}|\{sum\s*;\s*field\s*:\s*number_0[123]\s*\}|\{progress\s*;/iu', $content)) {
    try {
        if (class_exists(App\Services\LoggingService::class)) App\Services\LoggingService::info('event-data-collection', 'website.event.totals.start', [], 3);
        $content = renderEventCollectionTotals($content, App\Services\EventDataCollectionService::totals(db(), $eventId));
        if (class_exists(App\Services\LoggingService::class)) App\Services\LoggingService::info('event-data-collection', 'website.event.totals.complete', [], 3);
    } catch (Throwable $error) {
        if (class_exists(App\Services\LoggingService::class)) App\Services\LoggingService::caught('event-data-collection', 'website.event.totals_unavailable', __LINE__, 'error', $error);
        // Keep the event and its form usable when totals are unavailable.
        $content = renderEventCollectionTotals($content, ['count' => '�', 'number_01' => '�', 'number_02' => '�', 'number_03' => '�']);
    }
}
$galleryPlaced = $renderedContent['gallery_placed'];
$pageTitle = $event['name'] . ' | BHS Parents Association';
$activePage = 'events';
require __DIR__ . '/includes/header.php';
?>
<?= $introduction['banner'] ?>
<?php if ($introduction['body'] !== '' || $content !== ''): ?>
<section class="section"><div class="shell narrow prose">
  <?= $introduction['body'] ?>
  <?php if ($content !== ''): ?>
    <?php if ($renderedContent['styles'] !== ''): ?><style><?= $renderedContent['styles'] ?></style><?php endif; ?>
    <div id="<?= e(EVENT_CONTENT_SCOPE) ?>"><?= $content ?></div>
  <?php endif; ?>
</div></section>
<?php endif; ?>
<?php if ($galleryHtml !== '' && !$galleryPlaced): ?><section class="section section-tint"><div class="shell"><?= $galleryHtml ?></div></section><?php endif; ?>
<?php if ($collection['enabled']): ?><?= renderEventCollectionForm($event, $collection) ?><script src="<?= e(url('assets/event-collection.js?v=8')) ?>" defer></script><?php endif; ?>
<?php if ($galleryHtml !== ''): ?><script src="<?= e(url('assets/event-gallery.js?v=3')) ?>" defer></script><?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
