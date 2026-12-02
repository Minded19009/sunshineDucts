<?php
/**
 * Sunshine Ducts contact form handler.
 * Requires PHP sessions + configured PHP mail() on the live host.
 * Uses a short-lived session CAPTCHA, honeypot and IP/session throttling.
 */
$recipient = 'infosunshineducts@gmail.com';
$fromAddress = 'info@sunshineducts.com';
$fromName = 'Sunshine Ducts Website';

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
if (PHP_VERSION_ID >= 70300) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
}
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
session_start();

function contact_response(string $status, string $message, int $code = 200): void {
    http_response_code($code);
    echo json_encode(['status' => $status, 'message' => $message]);
    exit;
}
function contact_clean($value): string {
    return trim(strip_tags(is_string($value) ? $value : ''));
}
function captcha_issue(): void {
    $a = random_int(2, 12);
    $b = random_int(1, 9);
    $token = bin2hex(random_bytes(20));
    $_SESSION['contact_challenge'] = [
        'token' => $token,
        'answer' => $a + $b,
        'issued_at' => time()
    ];
    echo json_encode([
        'status' => 'success',
        'question' => $a . ' + ' . $b . ' = ?',
        'token' => $token
    ]);
    exit;
}

// GET provides a challenge; no challenge answer is sent to the browser.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && ($_GET['challenge'] ?? '') === '1') {
    captcha_issue();
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: GET, POST');
    contact_response('error', 'Method not allowed.', 405);
}

// Reject oversized requests before processing input.
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 18000) {
    contact_response('error', 'Request is too large.', 413);
}

// Server-side throttling: max 5 submissions per hour per IP, 60 seconds apart.
// PHP's temporary directory must be writable for this additional IP limit.
$ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
$ratePath = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
    . DIRECTORY_SEPARATOR . 'sunshine_contact_' . hash('sha256', $ip) . '.json';
$rateFile = @fopen($ratePath, 'c+');
if ($rateFile === false) {
    contact_response('error', 'Contact service is temporarily unavailable. Please call us.', 503);
}
try {
    if (!flock($rateFile, LOCK_EX)) {
        contact_response('error', 'Contact service is temporarily unavailable.', 503);
    }
    rewind($rateFile);
    $state = json_decode(stream_get_contents($rateFile), true);
    if (!is_array($state)) $state = [];
    $now = time();
    $recent = array_values(array_filter((array) ($state['times'] ?? []),
        fn($t) => is_numeric($t) && (int) $t > $now - 3600));
    if (count($recent) >= 5 || (!empty($recent) && max($recent) > $now - 60)) {
        contact_response('error', 'Too many submissions. Please try again later or call us.', 429);
    }
    // Reserve a submission attempt even if it fails validation, to discourage spam.
    $recent[] = $now;
    rewind($rateFile);
    ftruncate($rateFile, 0);
    fwrite($rateFile, json_encode(['times' => $recent]));
    fflush($rateFile);
} finally {
    flock($rateFile, LOCK_UN);
    fclose($rateFile);
}

// Invisible trap field: bots commonly fill every input.
if (contact_clean($_POST['website'] ?? '') !== '') {
    contact_response('error', 'Your submission could not be processed.', 422);
}

$challenge = $_SESSION['contact_challenge'] ?? null;
unset($_SESSION['contact_challenge']); // single use, even on incorrect answers
$token = contact_clean($_POST['captchaToken'] ?? '');
$answer = contact_clean($_POST['captchaAnswer'] ?? '');
if (!is_array($challenge)
    || time() - (int) ($challenge['issued_at'] ?? 0) > 1200
    || !hash_equals((string) ($challenge['token'] ?? ''), $token)
    || !preg_match('/^\d{1,2}$/', $answer)
    || (int) $answer !== (int) ($challenge['answer'] ?? -1)) {
    contact_response('error', 'Security answer incorrect or expired. A new question will load; please try again.', 422);
}

$firstName = contact_clean($_POST['firstName'] ?? '');
$lastName  = contact_clean($_POST['lastName'] ?? '');
$phone     = contact_clean($_POST['phone'] ?? '');
$zipCode   = contact_clean($_POST['zipCode'] ?? '');
$service   = contact_clean($_POST['service'] ?? '');
$message   = contact_clean($_POST['message'] ?? '');

if ($firstName === '' || $lastName === '' || $phone === '' || $zipCode === '' || $service === '' || $message === '') {
    contact_response('error', 'Please complete all required fields.', 422);
}
foreach ([$firstName, $lastName, $phone, $zipCode, $service] as $field) {
    if (preg_match('/[\r\n]/', $field)) contact_response('error', 'Invalid form input.', 422);
}
if (strlen($firstName) > 100 || strlen($lastName) > 100 || strlen($phone) > 30
    || strlen($zipCode) > 10 || strlen($message) > 5000) {
    contact_response('error', 'One or more fields are too long.', 422);
}
if (!preg_match('/^[\p{L}\p{M} .\x27-]{1,100}$/u', $firstName)
    || !preg_match('/^[\p{L}\p{M} .\x27-]{1,100}$/u', $lastName)) {
    contact_response('error', 'Please enter a valid first and last name.', 422);
}
if (!preg_match('/^\+?[0-9 ()-]{7,30}$/', $phone) || strlen(preg_replace('/\D/', '', $phone)) < 7) {
    contact_response('error', 'Please enter a valid phone number.', 422);
}
if (!preg_match('/^[0-9]{5}(?:-[0-9]{4})?$/', $zipCode)) {
    contact_response('error', 'Please enter a valid US ZIP Code.', 422);
}
$allowedServices = [
    'Air Duct Cleaning', 'Dryer Vent Cleaning', 'Furnace Cleaning',
    'AC Coil Cleaning', 'Chimney Cleaning', 'Other'
];
if (!in_array($service, $allowedServices, true)) {
    contact_response('error', 'Please select a valid service.', 422);
}

$subject = 'New Contact Form Submission - Sunshine Ducts';
$body = "New message from the Sunshine Ducts website contact form.\n\n"
      . "First Name: {$firstName}\n"
      . "Last Name: {$lastName}\n"
      . "Phone: {$phone}\n"
      . "ZIP Code: {$zipCode}\n"
      . "Service: {$service}\n\n"
      . "Message:\n{$message}\n";
$headers = [
    'From' => $fromName . ' <' . $fromAddress . '>',
    'Content-Type' => 'text/plain; charset=UTF-8'
];

// mail() returning true means PHP accepted the message for delivery, not inbox arrival.
if (@mail($recipient, $subject, $body, $headers)) {
    contact_response('success', 'Thank you! Your message has been submitted.');
}
contact_response('error', 'Unable to send your message. Please call us directly.', 500);
