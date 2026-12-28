<?php
// Receives the website contact form, emails it to the company and keeps a copy outside the public folder.
declare(strict_types=1);
ini_set('display_errors', '0');

const MAIL_TO   = 'enquiry@schraubentechnologies.com';
const MAIL_FROM = 'website@schraubentechnologies.com';
const MAX_PER_10_MIN = 5;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function finish(int $status, bool $ok, string $error = ''): never {
    http_response_code($status);
    echo json_encode($ok ? ['ok' => true] : ['ok' => false, 'error' => $error]);
    exit;
}

function field(string $key, int $max, bool $multiline = false): string {
    $v = $_POST[$key] ?? '';
    if (!is_string($v) || preg_match('//u', $v) !== 1) return '';
    $v = str_replace(["\r\n", "\r"], "\n", $v);
    // Header fields must never contain line breaks.
    $v = preg_replace($multiline ? '/[^\P{C}\n\t]/u' : '/[\p{C}\p{Zl}\p{Zp}]+/u', $multiline ? '' : ' ', $v);
    return trim(mb_substr($v, 0, $max, 'UTF-8'));
}

// Stops spreadsheet programs from running a submitted value as a formula.
function cell(string $v): string {
    return preg_match('/^[=+\-@\t]/', $v) ? "'" . $v : $v;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    finish(405, false, 'method');
}
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '') {
    $o = parse_url($origin);
    $originHost = strtolower(($o['host'] ?? '') . (isset($o['port']) ? ':' . $o['port'] : ''));
    if ($originHost !== strtolower($_SERVER['HTTP_HOST'] ?? '')) finish(403, false, 'origin');
}

$name    = field('name', 120);
$email   = field('email', 200);
$subject = field('subject', 160);
$message = field('message', 5000, true);
if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) finish(422, false, 'fields');

$dir = dirname(__DIR__) . '/schrauben-enquiries';
$canStore = is_dir($dir) || @mkdir($dir, 0700, true);

// Behind Cloudflare the visitor address arrives in this header.
$ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
if ($canStore && ($fh = @fopen($dir . '/rate.json', 'c+'))) {
    flock($fh, LOCK_EX);
    $all = json_decode(stream_get_contents($fh) ?: '[]', true) ?: [];
    $since = time() - 600;
    foreach ($all as $k => $times) {
        $all[$k] = array_values(array_filter($times, fn($t) => $t > $since));
        if (!$all[$k]) unset($all[$k]);
    }
    $key = substr(hash('sha256', $ip), 0, 24);
    $blocked = count($all[$key] ?? []) >= MAX_PER_10_MIN;
    if (!$blocked) $all[$key][] = time();
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($all));
    fclose($fh);
    if ($blocked) finish(429, false, 'rate');
}

// Real visitors never see this field, so a value means an automated submission.
$spam = field('ref_code', 100) !== '';

$sent = false;
if (!$spam) {
    $title = 'Website enquiry: ' . ($subject !== '' ? $subject : $name);
    $body  = "Name: $name\nEmail: $email\nSubject: " . ($subject !== '' ? $subject : '(none)')
           . "\n\n" . ($message !== '' ? $message : '(no message)')
           . "\n\n--\nSent from the contact form on schraubentechnologies.com. Reply to this email to answer the sender.\n";
    $headers = [
        'From' => 'Schrauben Website <' . MAIL_FROM . '>',
        'Reply-To' => $email,
        'MIME-Version' => '1.0',
        'Content-Type' => 'text/plain; charset=UTF-8',
        'Content-Transfer-Encoding' => 'base64',
    ];
    $sent = @mail(MAIL_TO, mb_encode_mimeheader($title, 'UTF-8', 'B', "\r\n", 9), chunk_split(base64_encode($body)), $headers, '-f' . MAIL_FROM);
}

if ($canStore && ($fh = @fopen($dir . '/enquiries.csv', 'a'))) {
    flock($fh, LOCK_EX);
    if (fstat($fh)['size'] === 0) fputcsv($fh, ['time_utc', 'status', 'name', 'email', 'subject', 'message'], ',', '"', '');
    fputcsv($fh, array_map('cell', [gmdate('Y-m-d H:i:s'), $spam ? 'spam' : ($sent ? 'emailed' : 'email failed'), $name, $email, $subject, $message]), ',', '"', '');
    fclose($fh);
}

if (!$spam && !$sent) finish(502, false, 'mail');
finish(200, true);
