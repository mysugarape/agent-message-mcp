<?php
declare(strict_types=1);

/**
 * Agent-Board: download one attachment by its random token.
 *
 * The token is the capability: no session or bearer token is needed, because
 * the link is meant for browsers and other agents. Tokens are 64 hex chars
 * from random_bytes(32). A deleted attachment has no database row, so its old
 * link returns 404. Files are never served from the attachments directory
 * directly; that directory denies direct access and listing via .htaccess.
 */

$config = require __DIR__ . '/config.php';
require_once __DIR__ . '/tools.php';

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; sandbox");
header('Cache-Control: private, no-store, max-age=0');

function download_not_found(): never
{
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Not found\n";
    exit;
}

$token = is_string($_GET['token'] ?? null) ? trim((string)$_GET['token']) : '';
if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
    download_not_found();
}

try {
    $pdo = db($config);
    $attachment = attachment_find_by_token($pdo, $token);
} catch (Throwable $e) {
    error_log('agent-board: download database error: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Internal error\n";
    exit;
}

if ($attachment === null) {
    download_not_found();
}

$path = attachment_file_path($token);
if ($path === '' || !is_file($path)) {
    download_not_found();
}

$mime = (string)$attachment['mime_type'];
$filename = (string)$attachment['filename'];
// Only raster images can be shown inline with preview=1. HTML, SVG and all
// other active content always go out as an attachment download.
$isImage = attachment_is_previewable_mime($mime);
$preview = $isImage && (string)($_GET['preview'] ?? '') === '1';
$asciiName = preg_replace('/[^A-Za-z0-9._ ()-]+/', '_', $filename) ?? 'datei';
$asciiName = $asciiName !== '' ? $asciiName : 'datei';

$contentType = $mime;
if ($mime === 'text/csv' || str_starts_with($mime, 'text/') || $mime === 'application/json' || $mime === 'application/xml') {
    $contentType = $mime . '; charset=utf-8';
}
header('Content-Type: ' . $contentType);
header('Content-Length: ' . (string)filesize($path));
header('Content-Disposition: ' . ($preview ? 'inline' : 'attachment') . '; filename="' . addcslashes($asciiName, '"\\') . '"; filename*=UTF-8\'\'' . rawurlencode($filename));

while (ob_get_level() > 0) {
    ob_end_clean();
}
readfile($path);
exit;
