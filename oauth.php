<?php
require __DIR__ . '/vendor/autoload.php';

use Google\Client;
use Google\Service\Drive;

$credentialsPath = __DIR__ . '/credentials.json';
$tokenPath = __DIR__ . '/token.json';

if (!file_exists($credentialsPath)) {
    fwrite(STDERR, "Error: credentials.json not found at: $credentialsPath" . PHP_EOL);
    exit(1);
}

$credContent = @file_get_contents($credentialsPath);
if ($credContent === false) {
    fwrite(STDERR, "Error: Cannot read credentials file: $credentialsPath" . PHP_EOL);
    exit(1);
}

$client = new Client();
$client->setAuthConfig($credentialsPath);
$client->addScope(Drive::DRIVE);
$client->setAccessType('offline');
$client->setPrompt('consent');

$authUrl = $client->createAuthUrl();

echo "Open this link:\n$authUrl\n\n";
echo "Paste code here: ";

$code = trim(fgets(STDIN));

$accessToken = $client->fetchAccessTokenWithAuthCode($code);

if (isset($accessToken['error'])) {
    fwrite(STDERR, "OAuth error: " . json_encode($accessToken) . PHP_EOL);
    exit(1);
}

$client->setAccessToken($accessToken);

$tmpPath = $tokenPath . '.tmp';
$tokenJson = json_encode($client->getAccessToken(), JSON_PRETTY_PRINT);
$res = @file_put_contents($tmpPath, $tokenJson, LOCK_EX);
if ($res === false) {
    fwrite(STDERR, "Error: Cannot write token file: $tokenPath" . PHP_EOL);
    exit(1);
}
if (!@rename($tmpPath, $tokenPath)) {
    @unlink($tmpPath);
    fwrite(STDERR, "Error: Cannot rename temp token file to: $tokenPath" . PHP_EOL);
    exit(1);
}

echo "✔ token.json created\n";