<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

function websiteEventAssert(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
$upcoming = upcomingEvents([
    ['id' => 4, 'event_date' => '2026-10-12'],
    ['id' => 1, 'event_date' => '2026-10-09'],
    ['id' => 3, 'event_date' => null],
    ['id' => 2, 'event_date' => '2026-10-10'],
    ['id' => 5, 'event_date' => '2026-10-11'],
    ['id' => 6, 'event_date' => ''],
], new DateTimeImmutable('2026-10-10 23:59:59', new DateTimeZone('Asia/Beirut')));
websiteEventAssert(array_column($upcoming, 'id') === [2, 5, 4], 'Upcoming events must include today through the end of the day, exclude past and undated events, and sort nearest first.');
websiteEventAssert(upcomingEvents([], new DateTimeImmutable('2026-10-10')) === [], 'No published events should produce no upcoming events.');
$header = file_get_contents(__DIR__ . '/../includes/header.php');
$detail = file_get_contents(__DIR__ . '/../event.php');
$endpoint = file_get_contents(__DIR__ . '/../event-photo.php');
$attachmentEndpoint = file_get_contents(__DIR__ . '/../event-attachment.php');
$galleryScript = file_get_contents(__DIR__ . '/../assets/event-gallery.js');
$bootstrap = file_get_contents(__DIR__ . '/../includes/bootstrap.php');
websiteEventAssert(str_contains($header, '$publishedEvents !== []'), 'Events menu should be hidden when there are no published events.');
websiteEventAssert(str_contains($header, 'nav-submenu') && str_contains($header, 'event.php?id='), 'Published events need a navigation submenu.');
websiteEventAssert(str_contains($bootstrap, "status='active'") && str_contains($bootstrap, 'publish_to_website=1'), 'Public event queries must enforce visibility.');
websiteEventAssert(str_contains($detail, 'renderPublicEventContent') && str_contains($detail, 'renderEventGallery'), 'The image gallery placeholder must be replaced at its content position.');
websiteEventAssert(str_contains($endpoint, "publish_photos=1") && str_contains($endpoint, "publish_to_website=1") && str_contains($endpoint, "status='active'"), 'Photo delivery must enforce public event authorization.');
websiteEventAssert(str_contains($endpoint, "['thumbnail', 'medium', 'large']") && str_contains($endpoint, 'HTTP_IF_NONE_MATCH') && str_contains($endpoint, 'http_response_code(304)'), 'Photo delivery needs a fixed variant allowlist and conditional caching.');
websiteEventAssert(str_contains($endpoint, 'SELECT v.file_blob') && str_contains($endpoint, 'SELECT a.file_blob') && !str_contains($endpoint, 'a.file_blob,'), 'Photo delivery must read only the selected variant or its original fallback.');
websiteEventAssert(str_contains($attachmentEndpoint, "entity_type='event_attachment'") && str_contains($attachmentEndpoint, 'publish_to_website=1'), 'Attachment delivery must be scoped to public event attachments.');
$gallery = renderEventGallery(['id' => 6, 'name' => 'Autumn Fair'], [['id' => 11], ['id' => 12]], 70);
websiteEventAssert(str_contains($gallery, 'event-thumbnail-strip') && str_contains($gallery, 'data-total="70"') && str_contains($gallery, 'data-gallery-more') && !str_contains($gallery, 'src='), 'The initial gallery must expose paged metadata without starting image downloads from HTML.');
websiteEventAssert(str_contains($galleryScript, 'active < maxDownloads') && str_contains($galleryScript, 'const maxDownloads = 3'), 'The photo strip and viewer must share a three-download queue.');
websiteEventAssert(str_contains($gallery, 'event-gallery-dialog') && str_contains($gallery, 'data-gallery-previous') && str_contains($gallery, 'data-gallery-next'), 'The expanded gallery needs previous and next carousel controls.');
websiteEventAssert(str_contains($galleryScript, 'ArrowLeft') && str_contains($galleryScript, 'ArrowRight') && str_contains($galleryScript, 'showModal()'), 'The carousel must support keyboard navigation and a modal viewer.');
$attachmentContent = replaceEventAttachmentPlaceholders('<p>{attachment:Agenda.pdf}</p>', [['id' => 42, 'file_name' => 'Agenda.pdf']]);
websiteEventAssert(str_contains($attachmentContent, 'event-attachment.php?id=42') && !str_contains($attachmentContent, '{attachment:'), 'Attachment placeholders must become public attachment links.');
$renamedAttachment = replaceEventAttachmentPlaceholders('<p>{attachment:Agenda.pdf;name: File 01}</p>', [['id' => 42, 'file_name' => 'Agenda.pdf']]);
websiteEventAssert(str_contains($renamedAttachment, '>File 01</a>') && !str_contains($renamedAttachment, '>Agenda.pdf</a>'), 'Attachment placeholders should support optional custom display text.');
$emptyAttachmentName = replaceEventAttachmentPlaceholders('<p>{attachment:Agenda.pdf;name: }</p>', [['id' => 42, 'file_name' => 'Agenda.pdf']]);
websiteEventAssert(str_contains($emptyAttachmentName, '>Agenda.pdf</a>'), 'Empty attachment display text should fall back to the filename.');
$escapedAttachmentName = replaceEventAttachmentPlaceholders('<p>{attachment:Agenda.pdf;name:&lt;Agenda &amp; Notes&gt;}</p>', [['id' => 42, 'file_name' => 'Agenda.pdf']]);
websiteEventAssert(str_contains($escapedAttachmentName, '&lt;Agenda &amp; Notes&gt;') && !str_contains($escapedAttachmentName, '<Agenda'), 'Custom attachment display text must remain HTML-safe.');
$renderedContent = renderPublicEventContent('<p>Before</p><p>{image_gallery}</p><p>{attachment:Agenda.pdf}</p>', [['id' => 42, 'file_name' => 'Agenda.pdf']], '<section id="rendered-gallery"></section>');
websiteEventAssert($renderedContent['gallery_placed'], 'The gallery placeholder must be detected.');
websiteEventAssert(str_contains($renderedContent['html'], 'rendered-gallery'), 'The gallery must render at the placeholder.');
websiteEventAssert(str_contains($renderedContent['html'], 'event-attachment.php?id=42'), 'The attachment must render at its placeholder.');
websiteEventAssert(!str_contains($renderedContent['html'], '{image_gallery}'), 'Rendered event content must not retain the gallery placeholder.');
$safeHtml = safeEventHtml('<p onclick="bad()">Welcome <strong>families</strong><script>alert(1)</script><a href="javascript:bad()">link</a></p>');
websiteEventAssert(str_contains($safeHtml, '<strong>families</strong>') && !str_contains($safeHtml, 'onclick') && !str_contains($safeHtml, '<script') && !str_contains($safeHtml, 'javascript:'), 'Published event HTML must be sanitized.');

$festive = renderPublicEventContent('<h2>&#127876; &#10052;&#65039; 🎅</h2><a href="tel:+96170337730">&#128222;</a> &lt;script&gt;?', [], '')['html'];
websiteEventAssert(str_contains($festive, '🎄 ❄️ 🎅') && str_contains($festive, '📞') && str_contains($festive, 'href="tel:+96170337730"'),
    'Event HTML must render numeric references, emoji sequences and raw UTF-8 with telephone links.');
websiteEventAssert(str_contains($festive, '&lt;script&gt;?'), 'Escaped text and literal question marks must survive without becoming markup.');

$phoneLinks = renderPublicEventContent(<<<'HTML'
<a href="tel:+96181003766">+961 81 003 766</a>
<a href="tel:+96181003766;ext=1">Extension</a>
<a href="tel:+96181003766%0A">Encoded newline</a>
<img src="tel:+96181003766" alt="Image">
<a href="mailto:weserve@bhs-pa.com">Sponsor</a>
HTML, [], '')['html'];
websiteEventAssert(substr_count($phoneLinks, 'tel:') === 1 && str_contains($phoneLinks, 'href="tel:+96181003766"'),
    'Only a canonical international telephone link on an anchor should survive.');
websiteEventAssert(str_contains($phoneLinks, 'href="mailto:weserve@bhs-pa.com"'), 'Existing email links must still work.');

$styled = renderPublicEventContent(<<<'HTML'
<style>
@import "https://example.test/unsafe.css";
:root { --cell-color: grey; }
body .tickets td:first-child, #summary { background: var(--cell-color); color: #fff; }
@media (max-width: 600px) { .tickets td { padding: 4px; } }
@font-face { font-family: Fake; src: url(https://example.test/font); }
+ footer { display: none; }
.tickets td { background-image: u\72l(https://example.test/image); position: fixed; }
</style>
<table class="tickets" style="border-collapse:collapse;width:100%;margin:calc(8px * var(--app-component-scale, 1)) 0">
<caption>Tickets</caption><tbody><tr><td colspan="2" style="background-color: grey; border:1px solid var(--theme-border);padding:calc(6px * var(--app-component-scale, 1));">Column</td></tr></tbody>
</table><p id="summary">Summary</p><a href="#summary">See summary</a>
<p>{event_form;label:Register}</p>
<script id="event-content">bad()</script><img id="event-content" src="javascript:bad()" onerror="bad()">
HTML, [], '');
websiteEventAssert(str_contains($styled['html'], 'background-color: grey') && str_contains($styled['html'], 'border: 1px solid var(--theme-border)')
    && str_contains($styled['html'], 'margin: calc(8px * var(--app-component-scale, 1)) 0') && str_contains($styled['html'], 'colspan="2"'),
    'Published tables retain authored backgrounds, borders, dimensions and cell spans.');
websiteEventAssert(str_contains($styled['html'], 'class="event-custom-tickets"') && str_contains($styled['html'], 'href="#event-custom-id-summary"')
    && str_contains($styled['html'], '{event_form;label:Register}') && !str_contains($styled['html'], '<style'),
    'Custom classes and anchors are isolated and stylesheet text stays separate from placeholders.');
websiteEventAssert(str_contains($styled['styles'], '#event-authored-content{--event-custom-cell-color: grey}')
    && str_contains($styled['styles'], '#event-authored-content .event-custom-tickets td:first-child, #event-authored-content #event-custom-id-summary')
    && str_contains($styled['styles'], 'background: var(--event-custom-cell-color)')
    && str_contains($styled['styles'], '@media (max-width: 600px){#event-authored-content .event-custom-tickets td{padding: 4px}}'),
    'Stylesheets keep scoped selectors, custom variables and responsive rules.');
websiteEventAssert(!preg_match('/@import|@font-face|position|example\.test|\+ footer/', $styled['styles'])
    && !preg_match('/<script|javascript:|onerror=/', $styled['html']), 'Active markup, external CSS loads and selectors outside the event are rejected.');
$fullDocument = renderPublicEventContent('<!doctype html><html><head><title>Private title</title><style>body .hero {color: blue}</style></head>'
    . '<body style="background: grey"><section class="hero"><h2>Event heading</h2></section></body></html>', [], '');
websiteEventAssert($fullDocument['html'] === '<section class="event-custom-hero"><h2>Event heading</h2></section>'
    && str_contains($fullDocument['styles'], '#event-authored-content .event-custom-hero{color: blue}')
    && str_contains($fullDocument['styles'], '#event-authored-content{background: grey}'),
    'Complete documents contribute the body markup and scoped head and body styles.');
fwrite(STDOUT, "public event website checks passed\n");

$introEvent = ['name' => '<Autumn Fair>', 'event_date' => '2026-10-29', 'description' => '<script>private</script>'];
foreach (['banner', 'body', 'hidden'] as $placement) {
    $intro = renderEventIntroduction($introEvent + ['description_placement' => $placement], 12);
    websiteEventAssert(str_contains($intro['banner'], 'event-photo.php?id=12'), 'All placements retain the banner image.');
    websiteEventAssert(str_contains($intro['banner'], 'linear-gradient') === ($placement === 'banner'), 'Only banner text needs an overlay.');
    websiteEventAssert(str_contains($intro['banner'], '<h1>') === ($placement === 'banner'), 'Banner heading placement.');
    websiteEventAssert(str_contains($intro['body'], '<h1>') === ($placement === 'body'), 'Body heading placement.');
    websiteEventAssert(!str_contains(implode('', $intro), '<script>'), 'Introduction text is always escaped.');
    if ($placement === 'hidden') websiteEventAssert(!str_contains(implode('', $intro), 'Autumn') && !str_contains(implode('', $intro), 'October'), 'Hidden omits date, title and description.');
    $withoutPhoto = renderEventIntroduction($introEvent + ['description_placement' => $placement], 0);
    websiteEventAssert(($withoutPhoto['banner'] !== '') === ($placement === 'banner'), 'No empty photo block when the banner has no text or photo.');
}
websiteEventAssert(renderEventIntroduction($introEvent, 12) === renderEventIntroduction($introEvent + ['description_placement' => 'banner'], 12), 'Missing placement retains existing layout.');
websiteEventAssert(strpos($detail, "\$introduction['body'] ?>") < strpos($detail, '<?= $content ?>'), 'Body introduction precedes event HTML.');
fwrite(STDOUT, "event introduction placement checks passed\n");
