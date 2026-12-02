<?php

declare(strict_types=1);

// The router of PHP's built-in server (php -S) that serves the fake redu. Its state lives in the JSON file
// named by FAKE_STATE, read and written under a lock around each request, so the tests can set it up and read
// it back between requests (tests/Support/FakeServer.php).

require __DIR__ . '/FakeRedu.php';

use Redu\Sandbox\Tests\Fake\FakeRedu;

$file = getenv('FAKE_STATE');
if (!is_string($file) || $file === '') {
    http_response_code(500);
    echo 'FAKE_STATE is not set';
    return true;
}

$headers = [];
foreach (getallheaders() as $name => $value) {
    $headers[strtolower((string) $name)] = (string) $value;
}
$raw = (string) file_get_contents('php://input');

$lock = fopen($file . '.lock', 'c');
flock($lock, LOCK_EX);
$state = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
$fake = new FakeRedu($state);
[$status, $type, $body, $extra, $delayMs] = $fake->handle($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'], $headers, $raw);
file_put_contents($file, json_encode($fake->s, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
flock($lock, LOCK_UN);
fclose($lock);

if ($delayMs > 0) {
    usleep($delayMs * 1000);
}
http_response_code($status);
if ($type !== '') {
    header('Content-Type: ' . $type);
}
foreach ($extra as $name => $value) {
    header($name . ': ' . $value);
}
if ($status !== 204) {
    echo $body;
}
return true;
