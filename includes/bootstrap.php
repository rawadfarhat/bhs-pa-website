<?php

declare(strict_types=1);

$configFile = dirname(__DIR__) . '/config.php';
if (!is_file($configFile)) {
    http_response_code(503);
    exit('Website configuration is not available.');
}

$config = require $configFile;

function config(string $path, mixed $default = null): mixed
{
    global $config;
    $value = $config;
    foreach (explode('.', $path) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }
    return $value;
}

function db(): PDO
{
    static $pdo;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        config('db.host'),
        config('db.port', 3306),
        config('db.database'),
        config('db.charset', 'utf8mb4')
    );
    $pdo = new PDO($dsn, (string) config('db.username'), (string) config('db.password'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path = ''): string
{
    // Public page links use clean routes; file and form endpoints keep their URLs.
    $path = preg_replace('~^(community|event|events|pa-members|subscribe|terms|privacy|festival-of-peace-2026)\.(?:php|html)(?=[?#]|$)~', '$1', $path);
    $path = preg_replace('~^index\.(?:php|html)(?=[?#]|$)~', '', $path);
    $configuredBasePath = trim((string) config('app.base_path', ''));

    if ($configuredBasePath !== '') {
        $basePath = '/' . trim($configuredBasePath, '/');
    } else {
        // Keep links working whether the site is hosted at the domain root or
        // from a subdirectory such as /bhs-pa-website/ in local development.
        $scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        $basePath = rtrim(str_replace('\\', '/', dirname($scriptName)), '/.');
    }

    return ($basePath === '' ? '' : $basePath) . '/' . ltrim($path, '/');
}

function paMembers(bool $mainOnly = false): array
{
    $sql = "SELECT p.user_id,p.first_name,p.last_name,p.pa_title,p.biography_html,
                   p.main_listing,p.display_order,p.profile_picture_attachment_id
            FROM pa_member_profiles p
            INNER JOIN users u ON u.id=p.user_id
            WHERE u.is_pa_member=1 AND u.deleted_at IS NULL";
    if ($mainOnly) {
        $sql .= ' AND p.main_listing=1';
    }
    $sql .= ' ORDER BY p.display_order IS NULL,p.display_order,p.first_name,p.last_name,p.user_id';
    try {
        return db()->query($sql)->fetchAll();
    } catch (Throwable $error) {
        error_log('Public PA member query failed: ' . $error->getMessage());
        return [];
    }
}

function renderMemberCards(array $members): void
{
    if ($members === []) {
        echo '<p class="empty-state">Member profiles are being updated. Please check back soon.</p>';
        return;
    }
    foreach ($members as $member) {
        $name = trim(($member['first_name'] ?? '') . ' ' . ($member['last_name'] ?? ''));
        $photo = !empty($member['profile_picture_attachment_id'])
            ? url('member-photo.php?id=' . (int) $member['profile_picture_attachment_id'])
            : url('assets/images/pa-logo.png');
        echo '<article class="member-card">';
        echo '<img class="member-photo" src="' . e($photo) . '" alt="Portrait of ' . e($name) . '" loading="lazy">';
        echo '<div class="member-copy"><h3>' . e($name) . '</h3>';
        if (!empty($member['pa_title'])) {
            echo '<p class="member-title">' . e($member['pa_title']) . '</p>';
        }
        echo '<div class="member-bio">' . ($member['biography_html'] ?? '') . '</div></div></article>';
    }
}

function publicEvents(): array
{
    static $events;
    if (is_array($events)) return $events;
    try {
        $events = db()->query("SELECT id,name,event_date,description FROM events WHERE deleted_at IS NULL AND status='active' AND publish_to_website=1 ORDER BY event_date DESC,id DESC")->fetchAll();
    } catch (Throwable $error) {
        error_log('Public event query failed: ' . $error->getMessage());
        $events = [];
    }
    return $events;
}

/** Filter published events by their calendar date, including all of today. */
function upcomingEvents(array $events, ?DateTimeImmutable $today = null): array
{
    $today ??= new DateTimeImmutable('today', new DateTimeZone('Asia/Beirut'));
    $date = $today->format('Y-m-d');
    $events = array_values(array_filter($events, static function (array $event) use ($date): bool {
        $eventDate = substr((string) ($event['event_date'] ?? ''), 0, 10);
        return $eventDate !== '' && $eventDate >= $date;
    }));
    usort($events, static fn(array $a, array $b): int =>
        strcmp((string) $a['event_date'], (string) $b['event_date']) ?: (int) $a['id'] <=> (int) $b['id']
    );
    return $events;
}

function publicEvent(int $id): ?array
{
    $logger = class_exists(App\Services\LoggingService::class);
    if ($logger) App\Services\LoggingService::info('events', 'website.event.read.start', [], 3);
    try {
        $stmt = db()->prepare("SELECT id,name,event_date,description,description_placement,events_page_content_html,publish_photos,data_collection_config FROM events WHERE id=:id AND deleted_at IS NULL AND status='active' AND publish_to_website=1 LIMIT 1");
        $stmt->execute(['id' => $id]);
        $event = $stmt->fetch() ?: null;
        if ($logger) App\Services\LoggingService::info('events', 'website.event.read.complete', ['found' => $event !== null], 3);
        return $event;
    } catch (Throwable $error) {
        if ($logger) App\Services\LoggingService::caught('events', 'website.event.read.failed', __LINE__, 'error', $error);
        return null;
    }
}

const EVENT_GALLERY_PAGE_SIZE = 8;
const PUBLIC_EVENT_GALLERY_PHOTOS = "a.entity_type='event_photo' AND a.entity_id=:event_id
    AND a.mime_type IN ('image/jpeg','image/png','image/webp') AND e.deleted_at IS NULL
    AND e.status='active' AND e.publish_to_website=1 AND e.publish_photos=1";

function publicEventPhotoCount(int $eventId): int
{
    if (class_exists(App\Services\LoggingService::class)) App\Services\LoggingService::info('events', 'website.gallery.count', [], 8);
    $stmt = db()->prepare('SELECT COUNT(*) FROM attachments a JOIN events e ON e.id=a.entity_id WHERE ' . PUBLIC_EVENT_GALLERY_PHOTOS);
    $stmt->execute(['event_id' => $eventId]);
    return (int) $stmt->fetchColumn();
}

function publicEventPhotos(int $eventId, int $offset = 0): array
{
    $log = class_exists(App\Services\LoggingService::class);
    if ($log) App\Services\LoggingService::info('events', 'website.gallery.page.start', [], 3);
    $stmt = db()->prepare("SELECT a.id,t.sha256 AS thumbnail_version FROM attachments a JOIN events e ON e.id=a.entity_id
        LEFT JOIN attachment_image_variants t ON t.attachment_id=a.id AND t.variant='thumbnail'
        WHERE " . PUBLIC_EVENT_GALLERY_PHOTOS . ' ORDER BY a.id ASC LIMIT ' . EVENT_GALLERY_PAGE_SIZE . ' OFFSET :offset');
    $stmt->bindValue('event_id', $eventId, PDO::PARAM_INT);
    $stmt->bindValue('offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $photos = $stmt->fetchAll();
    if ($log) App\Services\LoggingService::info('events', 'website.gallery.page.complete', ['count' => count($photos)], 3);
    return $photos;
}

function publicEventAttachments(int $eventId): array
{
    try {
        $stmt = db()->prepare("SELECT a.id,a.file_name,a.mime_type
            FROM attachments a INNER JOIN events e ON e.id=a.entity_id
            WHERE a.entity_type='event_attachment' AND a.entity_id=:event_id
              AND e.deleted_at IS NULL AND e.status='active' AND e.publish_to_website=1
            ORDER BY a.id ASC");
        $stmt->execute(['event_id' => $eventId]);
        return $stmt->fetchAll();
    } catch (Throwable $error) {
        error_log('Public event attachment query failed: ' . $error->getMessage());
        return [];
    }
}

/** Replace only text nodes, never attributes or executable markup. */
function replaceEventText(string $html, string $pattern, callable $render): string
{
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8" ?><div id="replacement-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $root = $doc->getElementById('replacement-root');
    if (!$root) return '';
    $xpath = new DOMXPath($doc);
    foreach (iterator_to_array($xpath->query('.//text()', $root)) as $node) {
        $text = $node->nodeValue;
        if (!preg_match($pattern, $text)) continue;
        $replaced = preg_replace_callback($pattern, $render, htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        $fragmentDoc = new DOMDocument();
        $fragmentDoc->loadHTML('<?xml encoding="utf-8" ?><div id="fragment-root">' . $replaced . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        $fragmentRoot = $fragmentDoc->getElementById('fragment-root');
        if ($fragmentRoot) foreach (iterator_to_array($fragmentRoot->childNodes) as $child) $node->parentNode->insertBefore($doc->importNode($child, true), $node);
        $node->parentNode->removeChild($node);
    }
    $output = '';
    foreach ($root->childNodes as $child) $output .= $doc->saveHTML($child);
    return $output;
}
function replaceEventAttachmentPlaceholders(string $html, array $attachments): string
{
    foreach ($attachments as $attachment) {
        $name = (string) ($attachment['file_name'] ?? '');
        if ($name === '') continue;
        $safeName = str_replace(['{', '}'], '', $name);
        $filePatterns = array_unique([preg_quote($safeName, '/'), preg_quote(e($safeName), '/')]);
        $pattern = '/\{attachment:\s*(?:' . implode('|', $filePatterns) . ')\s*((?:;[^{}]*)?)\}/iu';
        $html = replaceEventText($html, $pattern, static function (array $match) use ($attachment, $name): string {
            $options = [];
            foreach (explode(';', html_entity_decode($match[1] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8')) as $option) {
                $parts = explode(':', $option, 2);
                if (count($parts) === 2) $options[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            $label = ($options['name'] ?? '') ?: $name;
            $source = e(url('event-attachment.php?id=' . (int) $attachment['id']));
            $link = '<a href="' . $source . '&amp;download=1">' . e($label) . '</a>';
            if (($options['display'] ?? '') !== 'embed') return $link;
            $mime = strtolower((string) ($attachment['mime_type'] ?? ''));
            $preview = '';
            if (in_array($mime, ['image/jpeg','image/png','image/webp','image/gif'], true)) $preview = '<img src="' . $source . '" alt="' . e($label) . '" loading="lazy">';
            elseif (in_array($mime, ['video/mp4','video/webm','video/ogg'], true)) $preview = '<video src="' . $source . '" controls preload="metadata" aria-label="' . e($label) . '"></video>';
            elseif ($mime === 'application/pdf') $preview = '<iframe src="' . $source . '" title="' . e($label) . '" loading="lazy"></iframe>';
            return $preview === '' ? $link : '<span class="event-attachment-embed">' . $preview . $link . '</span>';
        });
    }
    return $html;
}

function renderEventGallery(array $event, array $photos, ?int $count = null): string
{
    $log = class_exists(App\Services\LoggingService::class);
    if ($log) App\Services\LoggingService::info('events', 'website.gallery.render.start', [], 3);
    if ($photos === []) {
        if ($log) App\Services\LoggingService::info('events', 'website.gallery.render.empty', [], 8);
        return '';
    }
    $count ??= count($photos);
    $initial = json_encode($photos, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
    ob_start();
    ?>
    <section class="event-gallery-block" aria-label="<?= e($event['name']) ?> photo gallery" data-event-gallery
        data-event-name="<?= e($event['name']) ?>" data-total="<?= $count ?>" data-page-size="<?= EVENT_GALLERY_PAGE_SIZE ?>"
        data-page-url="<?= e(url('event-gallery.php?id=' . (int) ($event['id'] ?? 0))) ?>" data-photo-url="<?= e(url('event-photo.php')) ?>">
        <script type="application/json" data-gallery-initial><?= $initial ?></script>
        <div class="event-gallery-heading"><h2>Photo gallery</h2></div>
        <div class="event-thumbnail-strip" aria-label="Event photo thumbnails"></div>
        <div class="event-gallery-actions">
            <button class="event-gallery-action" type="button" data-gallery-more hidden><span aria-hidden="true">↓</span> Load more photos</button>
            <span data-gallery-status role="status"></span>
        </div>
        <dialog class="event-gallery-dialog" aria-label="<?= e($event['name']) ?> expanded photo gallery">
            <div class="event-gallery-dialog-shell">
                <button class="event-gallery-close" type="button" data-gallery-close aria-label="Close photo gallery">×</button>
                <button class="event-gallery-nav event-gallery-previous" type="button" data-gallery-previous aria-label="Previous photo">‹</button>
                <figure>
                    <div class="event-gallery-photo"><img alt=""></div>
                    <figcaption aria-live="polite"></figcaption>
                    <a class="event-gallery-action" data-gallery-large target="_blank" rel="noopener" hidden><span aria-hidden="true">↗</span> View large<span class="sr-only"> (opens in a new tab)</span></a>
                </figure>
                <button class="event-gallery-nav event-gallery-next" type="button" data-gallery-next aria-label="Next photo">›</button>
                <div class="event-gallery-dialog-thumbs" aria-label="Choose a photo"></div>
            </div>
        </dialog>
    </section>
    <?php
    $html = (string) ob_get_clean();
    if ($log) App\Services\LoggingService::info('events', 'website.gallery.render.complete', [], 3);
    return $html;
}

/** @return array{html:string,styles:string,gallery_placed:bool} */
function renderPublicEventContent(?string $html, array $attachments, string $galleryHtml): array
{
    $content = replaceEventAttachmentPlaceholders(safeEventHtml($html, $styles), $attachments);
    $galleryPlaced = false;
    if ($galleryHtml !== '') {
        $content = preg_replace('/<p>\s*\{image_gallery\}\s*<\/p>|\{image_gallery\}/i', '__EVENT_IMAGE_GALLERY__', $content) ?? $content;
        if (str_contains($content, '__EVENT_IMAGE_GALLERY__')) {
            $content = preg_replace('/__EVENT_IMAGE_GALLERY__/', $galleryHtml, $content, 1) ?? $content;
            $content = str_replace('__EVENT_IMAGE_GALLERY__', '', $content);
            $galleryPlaced = true;
        }
    } else {
        $content = preg_replace('/<p>\s*\{image_gallery\}\s*<\/p>|\{image_gallery\}/i', '', $content) ?? $content;
    }
    return ['html' => $content, 'styles' => $styles, 'gallery_placed' => $galleryPlaced];
}

require_once __DIR__ . '/event-content-styles.php';

function safeEventHtml(?string $html, ?string &$styles = null): string
{
    $log = class_exists(App\Services\LoggingService::class);
    if ($log) App\Services\LoggingService::info('events', 'website.content.sanitize.start', [], 3);
    $styles = '';
    $html = trim((string) $html);
    if ($html === '') return '';
    $document = new DOMDocument();
    $previousErrors = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_HTML_NODEFDTD | LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previousErrors);
    $root = $document->getElementsByTagName('body')->item(0);
    if (!$root instanceof DOMElement) {
        if ($log) App\Services\LoggingService::warning('events', 'website.content.sanitize.unavailable');
        return '';
    }
    $allowed = [
        'a','abbr','address','article','aside','b','blockquote','br','caption','cite','code','col','colgroup',
        'dd','del','details','dfn','div','dl','dt','em','figcaption','figure','h1','h2','h3','h4','h5','h6',
        'header','hr','i','img','ins','kbd','li','mark','ol','p','pre','q','s','samp','section','small',
        'span','strong','sub','summary','sup','table','tbody','td','tfoot','th','thead','tr','u','ul','var','wbr',
    ];
    foreach ($document->getElementsByTagName('style') as $stylesheet) {
        if ($log) App\Services\LoggingService::info('events', 'website.content.sanitize.stylesheet', [], 10);
        if (in_array(strtolower($stylesheet->getAttribute('type')), ['', 'text/css'], true)) {
            $styles .= eventContentStylesheet($stylesheet->textContent);
        }
    }
    if ($root->hasAttribute('style')) {
        $bodyStyle = eventContentDeclarations($root->getAttribute('style'));
        if ($bodyStyle !== '') $styles .= '#' . EVENT_CONTENT_SCOPE . '{' . $bodyStyle . '}';
    }
    foreach (array_reverse(iterator_to_array($root->getElementsByTagName('*'))) as $node) {
        if ($log) App\Services\LoggingService::info('events', 'website.content.sanitize.element', [], 10);
        $tag = strtolower($node->tagName);
        if (!in_array($tag, $allowed, true)) {
            $node->parentNode->removeChild($node);
            continue;
        }
        foreach (iterator_to_array($node->attributes) as $attribute) {
            if ($log) App\Services\LoggingService::info('events', 'website.content.sanitize.attribute', [], 10);
            $name = strtolower($attribute->name);
            $value = $attribute->value;
            if ($name === 'class') {
                $classes = [];
                foreach (preg_split('/\s+/', trim($value)) as $class) {
                    if ($log) App\Services\LoggingService::info('events', 'website.content.sanitize.class', [], 10);
                    if (preg_match('/^[a-z_][a-z0-9_-]*$/iD', $class)) $classes[] = eventContentClass($class);
                }
                if ($classes) {
                    $node->setAttribute('class', implode(' ', array_unique($classes)));
                    continue;
                }
            }
            if ($name === 'style' && ($style = eventContentDeclarations($value)) !== '') {
                $node->setAttribute('style', $style);
                continue;
            }
            if ($name === 'id' && preg_match('/^[a-z_][a-z0-9_-]*$/iD', $value)) {
                $node->setAttribute('id', 'event-custom-id-' . $value);
                continue;
            }
            if (($tag === 'a' && $name === 'href') || ($tag === 'img' && $name === 'src')) {
                $url = trim($value);
                $scheme = parse_url($url, PHP_URL_SCHEME);
                if ($tag === 'a' && strtolower((string) $scheme) === 'tel') {
                    if (preg_match('/\Atel:\+[1-9][0-9]{1,14}\z/i', $url)) {
                        if ($log) App\Services\LoggingService::info('events', 'website.content.sanitize.phone_link_allowed', [], 10);
                        $node->setAttribute('href', $url);
                        continue;
                    }
                    if ($log) App\Services\LoggingService::warning('events', 'website.content.sanitize.phone_link_rejected');
                }
                $schemes = $tag === 'a' ? ['http', 'https', 'mailto'] : ['http', 'https'];
                if ($url !== '' && !preg_match('/[\x00-\x1F\x7F\\\\]/', $url) && !str_starts_with($url, '//')
                    && ($scheme === null || in_array(strtolower((string) $scheme), $schemes, true))) {
                    if ($tag === 'a' && preg_match('/^#[a-z_][a-z0-9_-]*$/iD', $url)) $url = '#event-custom-id-' . substr($url, 1);
                    $node->setAttribute($name, $url);
                    continue;
                }
            }
            if ($name === 'title' || ($tag === 'img' && $name === 'alt') || ($tag === 'details' && $name === 'open')) continue;
            if (in_array($tag, ['th','td','col','colgroup','img','ol'], true)
                && in_array($name, ['colspan','rowspan','span','width','height','start'], true) && preg_match('/^\d{1,4}$/D', $value)) continue;
            if ($tag === 'th' && $name === 'scope' && in_array($value, ['row','col','rowgroup','colgroup'], true)) continue;
            $node->removeAttribute($attribute->name);
        }
        if ($tag === 'a') $node->setAttribute('rel', 'noopener noreferrer');
        if ($tag === 'img') {
            $node->setAttribute('loading', 'lazy');
            $node->setAttribute('referrerpolicy', 'no-referrer');
        }
    }
    $output = '';
    foreach ($root->childNodes as $child) $output .= $document->saveHTML($child);
    if ($log) App\Services\LoggingService::info('events', 'website.content.sanitize.complete', [], 3);
    return $output;
}

require_once __DIR__ . '/community-client.php';
require_once __DIR__ . '/event-presentation.php';
