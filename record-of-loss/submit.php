<?php
declare(strict_types=1);

/**
 * Record of Loss — intake submission handler
 *
 * Place this file next to record_of_loss.html on blueprint-claims.com.
 * The form POSTs JSON here; this script validates, rate-limits, and emails
 * LOR@blueprint-claims.com with photos attached.
 *
 * Required server config:
 *  - PHP 7.4+ with mail() configured (Liquid Web's default Postfix works)
 *  - Writable temp dir for rate-limit files (uses sys_get_temp_dir())
 *
 * If mail() fails on your host, swap the mail() call near the bottom for
 * PHPMailer + SMTP auth to Google Workspace.
 */

const INTAKE_TO        = 'LOR@blueprint-claims.com';
const INTAKE_FROM      = 'noreply@blueprint-claims.com';
const INTAKE_FROM_NAME = 'Blueprint Claims Intake';

const MAX_BODY_BYTES   = 30 * 1024 * 1024;   // 30 MB request cap
const MAX_PHOTOS       = 10;
const RATE_MAX         = 10;                 // submissions per IP per window
const RATE_WINDOW_SEC  = 3600;               // 1 hour
const RATE_DIR         = '/rol-ratelimit';   // appended to sys_get_temp_dir()

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

function fail(int $code, string $msg): void {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    fail(405, 'method not allowed');
}

$len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($len > MAX_BODY_BYTES) fail(413, 'payload too large');

$raw = file_get_contents('php://input');
if ($raw === false || strlen($raw) > MAX_BODY_BYTES) fail(413, 'payload too large');

$data = json_decode($raw, true);
if (!is_array($data)) fail(400, 'invalid json');

// Honeypot — bots that auto-fill all fields trip this; real users don't see it.
// Respond 200/ok to avoid signalling that we caught them.
if (!empty($data['_hp'])) {
    echo json_encode(['ok' => true]);
    exit;
}

$required = ['insName', 'insPhone', 'insEmail', 'propAddr', 'lossType', 'damages', 'subject', 'body'];
foreach ($required as $k) {
    if (empty($data[$k]) || !is_string($data[$k])) fail(400, "missing: $k");
}

// Rate limit (file-based, outside webroot via sys_get_temp_dir)
$rateDir = sys_get_temp_dir() . RATE_DIR;
if (!is_dir($rateDir)) @mkdir($rateDir, 0700, true);
$ip   = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$key  = substr(hash('sha256', $ip), 0, 16);
$file = "$rateDir/$key.txt";
$now  = time();
$entries = [];
if (is_file($file)) {
    foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
        $t = (int)$line;
        if ($t > $now - RATE_WINDOW_SEC) $entries[] = $t;
    }
}
if (count($entries) >= RATE_MAX) fail(429, 'rate limit — try again later');
$entries[] = $now;
@file_put_contents($file, implode("\n", $entries) . "\n", LOCK_EX);

$subject = preg_replace('/[\r\n]+/', ' ', (string)$data['subject']);
$subject = mb_substr($subject, 0, 200);
$body    = (string)$data['body'];

$photos = is_array($data['photos'] ?? null) ? $data['photos'] : [];
if (count($photos) > MAX_PHOTOS) $photos = array_slice($photos, 0, MAX_PHOTOS);

// Build MIME multipart message
$boundary = 'rol-' . bin2hex(random_bytes(16));
$eol      = "\r\n";

$headers  = "From: " . INTAKE_FROM_NAME . " <" . INTAKE_FROM . ">$eol";
$headers .= "Reply-To: " . INTAKE_FROM . "$eol";
$headers .= "MIME-Version: 1.0$eol";
$headers .= "Content-Type: multipart/mixed; boundary=\"$boundary\"$eol";
$headers .= "X-Mailer: BlueprintROL/1.0$eol";

$msg  = "--$boundary$eol";
$msg .= "Content-Type: text/plain; charset=utf-8$eol";
$msg .= "Content-Transfer-Encoding: 8bit$eol$eol";
$msg .= $body . $eol;

$attached = 0;
foreach ($photos as $i => $dataUrl) {
    if (!is_string($dataUrl)) continue;
    if (!preg_match('#^data:(image/[\w.+-]+);base64,(.+)$#', $dataUrl, $m)) continue;
    $mime = $m[1];
    $b64  = $m[2];
    $ext  = preg_match('#image/(\w+)#', $mime, $em) ? strtolower($em[1]) : 'jpg';
    if ($ext === 'jpeg') $ext = 'jpg';
    $name = sprintf('receipt-%02d.%s', $i + 1, $ext);
    $wrapped = chunk_split($b64, 76, $eol);
    $msg .= "--$boundary$eol";
    $msg .= "Content-Type: $mime; name=\"$name\"$eol";
    $msg .= "Content-Transfer-Encoding: base64$eol";
    $msg .= "Content-Disposition: attachment; filename=\"$name\"$eol$eol";
    $msg .= $wrapped . $eol;
    $attached++;
}
$msg .= "--$boundary--$eol";

$ok = @mail(INTAKE_TO, $subject, $msg, $headers, '-f' . INTAKE_FROM);

echo json_encode([
    'ok' => (bool)$ok,
    'photos_attached' => $attached,
    'error' => $ok ? null : 'mail() failed — check server mail config',
]);
