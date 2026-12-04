<?php
declare(strict_types=1);

/**
 * Formularz kontaktowy — Outstanding Studios (dhosting / PHP mail)
 *
 * Przed pierwszym użyciem ustaw MAIL_TO i MAIL_FROM poniżej.
 * MAIL_FROM: adres z Twojej domeny (lepsza dostarczalność, zgodność z SPF).
 */

// ========== KONFIGURACJA ==========
const MAIL_TO = 'contact@ostudios.pl';
const MAIL_FROM = 'noreply@ostudios.pl';
const MAIL_FROM_NAME = 'Outstanding Studios — formularz';
const MAX_MESSAGE_LEN = 8000;
const MAX_NAME_LEN = 200;
// ==================================

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method === 'GET' && ($_GET['form_token'] ?? '') === '1') {
    start_contact_session();
    $token = bin2hex(random_bytes(32));
    $_SESSION['tokens'] = array_slice($_SESSION['tokens'] ?? [], -7, null, true);
    $_SESSION['tokens'][$token] = time();
    session_write_close();
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode(['token' => $token, 'wait_ms' => 2200]);
    exit;
}
if ($method !== 'POST') {
    header('Location: index.html', true, 302);
    exit;
}

$lang = isset($_POST['lang']) && $_POST['lang'] === 'en' ? 'en' : 'pl';
$returnPage = $lang === 'en' ? 'en/index.html' : 'index.html';

$name = contact_field('name');
$email = contact_field('email');
$message = contact_field('message');
$honeypot = contact_field('website');

if ($honeypot !== '') {
    redirect_ok($returnPage);
}

$token = contact_field('form_token');
if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
    redirect_err($returnPage);
}
start_contact_session();
$issued = $_SESSION['tokens'][$token] ?? null;
unset($_SESSION['tokens'][$token]);
session_write_close();
$age = is_int($issued) ? time() - $issued : -1;
if ($age < 2 || $age > 1800) {
    redirect_err($returnPage);
}

if ($name === '' || $email === '' || $message === '') {
    redirect_err($returnPage);
}

if (str_len_utf8($name) > MAX_NAME_LEN || str_len_utf8($message) > MAX_MESSAGE_LEN) {
    redirect_err($returnPage);
}

if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    redirect_err($returnPage);
}

$name = strip_tags($name);
$message = strip_tags($message);

$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
if (!reserve_contact_attempt($ip, $email)) {
    redirect_err($returnPage);
}
$date = date('Y-m-d H:i:s T');

$bodyLines = [
    $lang === 'en' ? 'New message from ostudios.pl (EN)' : 'Nowa wiadomość ze strony ostudios.pl (PL)',
    '',
    $lang === 'en' ? 'Name / company:' : 'Imię i nazwisko / firma:',
    $name,
    '',
    'E-mail:',
    $email,
    '',
    $lang === 'en' ? 'Message:' : 'Wiadomość:',
    $message,
    '',
    '---',
    'IP: ' . $ip,
    'Data: ' . $date,
];

$body = implode("\n", $bodyLines);

$subject = $lang === 'en'
    ? '[ostudios.pl] Message from contact form'
    : '[ostudios.pl] Wiadomość z formularza';

$fromHeader = sprintf(
    '%s <%s>',
    encode_mime_header(MAIL_FROM_NAME),
    MAIL_FROM
);

$headers = [
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: 8bit',
    'From: ' . $fromHeader,
    'Reply-To: ' . $email,
    'X-Mailer: PHP/' . PHP_VERSION,
];

$sent = @mail(
    MAIL_TO,
    encode_mime_header($subject),
    $body,
    implode("\r\n", $headers)
);

if ($sent) {
    redirect_ok($returnPage);
}

redirect_err($returnPage);

function redirect_ok(string $returnPage): void
{
    $q = http_build_query(['sent' => '1']);
    header('Location: ' . $returnPage . '?' . $q, true, 303);
    exit;
}

function redirect_err(string $returnPage): void
{
    $q = http_build_query(['error' => '1']);
    header('Location: ' . $returnPage . '?' . $q, true, 303);
    exit;
}

function encode_mime_header(string $text): string
{
    if (preg_match('/[^\x20-\x7E]/', $text)) {
        return '=?UTF-8?B?' . base64_encode($text) . '?=';
    }
    return $text;
}

function str_len_utf8(string $s): int
{
    if (function_exists('mb_strlen')) {
        return mb_strlen($s, 'UTF-8');
    }
    return strlen($s);
}


function contact_field(string $key): string
{
    $value = $_POST[$key] ?? '';
    return is_string($value) ? trim($value) : '';
}

function start_contact_session(): void
{
    session_name('ostudios_contact');
    if (!session_start([
        'use_strict_mode' => 1,
        'cookie_secure' => true,
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
    ])) {
        http_response_code(503);
        exit;
    }
}

function reserve_contact_attempt(string $ip, string $email): bool
{
    $directory = dirname(__DIR__).'/ostudios-contact-private';
    if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
        error_log('Outstanding Studios: contact rate directory is unavailable.');
        return false;
    }

    $handle = @fopen($directory.'/rate.json', 'c+');
    if ($handle === false) return false;
    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        return false;
    }

    $now = time();
    $state = json_decode(stream_get_contents($handle), true);
    $active = array_filter(is_array($state) ? $state : [], static function ($entry) use ($now) {
        return ($entry['until'] ?? 0) > $now;
    });
    foreach ([hash('sha256', 'ip:'.$ip), hash('sha256', 'email:'.strtolower($email))] as $key) {
        $entry = $active[$key] ?? ['until' => $now + 900, 'count' => 0];
        if ($entry['count'] >= 3) {
            fclose($handle);
            return false;
        }
        $entry['count']++;
        $active[$key] = $entry;
    }

    $encoded = json_encode($active);
    $saved = $encoded !== false && rewind($handle) && ftruncate($handle, 0)
        && fwrite($handle, $encoded) === strlen($encoded) && fflush($handle);
    fclose($handle);
    return $saved;
}
