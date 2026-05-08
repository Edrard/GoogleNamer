<?php
namespace Edrard\Googlenamer\Services;

use Google_Client;
use Google_Service_Drive;
use Google_Service_Drive_DriveFile;
use Edrard\Googlenamer\DTO\DriveItemDto;
use edrard\Log\MyLog;
use RuntimeException;
use Exception;

class GoogleDriveService {
    private Google_Service_Drive $service;
    private Google_Client $client;
    private string $tokenPath;

    public function __construct(string $credentialsPath, string $tokenPath = '') {
        $this->tokenPath = $tokenPath;

        $client = new Google_Client();
        $client->setAuthConfig($credentialsPath);
        $client->addScope(Google_Service_Drive::DRIVE);
        $client->setAccessType('offline');

        if ($tokenPath !== '') {
            if (file_exists($tokenPath)) {
                $content = @file_get_contents($tokenPath);
                if ($content === false) {
                    throw new RuntimeException("Cannot read token file: $tokenPath");
                }
                $accessToken = json_decode($content, true);
                if (!is_array($accessToken)) {
                    throw new RuntimeException("Invalid token format in $tokenPath. Please re-authenticate.");
                }
                $client->setAccessToken($accessToken);
            } else {
                throw new RuntimeException(
                    "User OAuth flow is enabled (tokenPath provided) but token file does not exist at: $tokenPath.\n" .
                    "Please obtain the token.json beforehand via standard Google OAuth 2.0 flow.\n" .
                    "If using Service Account, remove tokenPath from your config."
                );
            }

            // Initial refresh if already expired at startup
            if ($client->isAccessTokenExpired()) {
                if ($client->getRefreshToken()) {
                    $this->doRefresh($client);
                } else {
                    throw new RuntimeException("Google OAuth token expired and no refresh token available in $tokenPath. Please re-authenticate manually.");
                }
            }
        }

        $this->client = $client;
        $this->service = new Google_Service_Drive($client);
    }

    // ─── Token refresh ───────────────────────────────────────────────

    private function ensureFreshAccessToken(bool $force = false): void {
        if ($this->tokenPath === '') {
            return; // Service Account — managed by Google_Client internally
        }

        $token = $this->client->getAccessToken();
        if (!is_array($token) || empty($token)) {
            return;
        }

        $now = time();
        $created = $token['created'] ?? $now;
        $expiresIn = $token['expires_in'] ?? 3600;

        // Time skew protection
        $allowedFutureSkew = max(60, (int) floor($expiresIn / 10));
        if ($created > $now + $allowedFutureSkew) {
            MyLog::warning("WARNING: Token created time ({$created}) is too far in the future (now={$now}, skew={$allowedFutureSkew}). Local system time may be incorrect. Using current time for refresh calculation.");
            $created = $now;
        }

        $refreshAfter = $created + (int) floor($expiresIn / 2);

        if ($force) {
            MyLog::info("OAuth token force refresh requested...");
            $this->doRefresh($this->client);
            return;
        }

        MyLog::debug("OAuth token lifetime check: created={$created}, now={$now}, expires_in={$expiresIn}, refresh_after={$refreshAfter}");

        if ($now >= $refreshAfter) {
            MyLog::info("OAuth token reached refresh threshold, refreshing...");
            $this->doRefresh($this->client);
        }
    }

    private function doRefresh(Google_Client $client): void {
        $oldRefreshToken = $client->getRefreshToken();
        if (empty($oldRefreshToken)) {
            throw new RuntimeException("No refresh token available. Re-run OAuth bootstrap.");
        }

        try {
            $client->fetchAccessTokenWithRefreshToken($oldRefreshToken);
            $newToken = $client->getAccessToken();

            // Google sometimes does not return refresh_token in refreshed payload — preserve old one
            if (empty($newToken['refresh_token']) && !empty($oldRefreshToken)) {
                $newToken['refresh_token'] = $oldRefreshToken;
                $client->setAccessToken($newToken);
            }

            if ($this->tokenPath !== '') {
                $tmpPath = $this->tokenPath . '.tmp';
                $res = @file_put_contents($tmpPath, json_encode($newToken, JSON_PRETTY_PRINT), LOCK_EX);
                if ($res === false) {
                    throw new RuntimeException("Cannot write token file: {$this->tokenPath}");
                }
                if (!@rename($tmpPath, $this->tokenPath)) {
                    @unlink($tmpPath);
                    throw new RuntimeException("Cannot rename token temp file to: {$this->tokenPath}");
                }
            }

            MyLog::info("OAuth token refreshed successfully.");
        } catch (\Throwable $e) {
            MyLog::error("OAuth token refresh failed: " . $e->getMessage());
            throw $e;
        }
    }

    // ─── Retry / Execution ───────────────────────────────────────────

    private function executeWithRetry(callable $action, int $maxRetries = 3) {
        $attempt = 0;
        $did401Retry = false;

        while ($attempt < $maxRetries) {
            $this->ensureFreshAccessToken(false);

            try {
                return $action();
            } catch (\Google\Service\Exception $e) {
                $code = (int)$e->getCode();

                // 401 — force refresh once and retry
                if ($code === 401 && !$did401Retry) {
                    $did401Retry = true;
                    MyLog::warning("Google API returned 401, forcing token refresh and retrying once...");
                    try {
                        $this->ensureFreshAccessToken(true);
                    } catch (Exception $refreshEx) {
                        throw $e; // original 401
                    }
                    continue; // retry same attempt, don't increment
                }

                // Retryable transient errors
                $isRetryable = in_array($code, [429, 500, 502, 503, 504], true);
                if (!$isRetryable && $code === 403) {
                    $msg = strtolower($e->getMessage());
                    $isRetryable = (strpos($msg, 'rate limit') !== false || strpos($msg, 'user rate') !== false);
                }

                if (!$isRetryable) {
                    throw $e;
                }

                $attempt++;
                if ($attempt >= $maxRetries) {
                    throw $e;
                }
                $sleepSeconds = pow(2, $attempt);
                MyLog::warning("Drive API Transient Error ($code): " . $e->getMessage() . ". Retrying in {$sleepSeconds}s...");
                sleep($sleepSeconds);
            } catch (Exception $e) {
                // Transport errors (curl, timeout, connection)
                $msg = strtolower($e->getMessage());
                if (strpos($msg, 'curl') === false && strpos($msg, 'timeout') === false && strpos($msg, 'connection') === false) {
                    throw $e;
                }
                $attempt++;
                if ($attempt >= $maxRetries) {
                    throw $e;
                }
                $sleepSeconds = pow(2, $attempt);
                MyLog::warning("Drive API Transport Error: " . $e->getMessage() . ". Retrying in {$sleepSeconds}s...");
                sleep($sleepSeconds);
            }
        }
    }

    // ─── API Methods ─────────────────────────────────────────────────

    public function getChildren(string $folderId): array {
        return $this->executeWithRetry(function() use ($folderId) {
            $items = [];
            $pageToken = null;

            do {
                $response = $this->service->files->listFiles([
                    'q' => "'" . $folderId . "' in parents and trashed=false",
                    'spaces' => 'drive',
                    'pageToken' => $pageToken,
                    'fields' => 'nextPageToken, files(id, name, mimeType)',
                    'supportsAllDrives' => true,
                    'includeItemsFromAllDrives' => true
                ]);

                foreach ($response->files as $file) {
                    $isFolder = ($file->mimeType === 'application/vnd.google-apps.folder');
                    $items[] = new DriveItemDto($file->id, $file->name, $isFolder, $file->mimeType);
                }
                $pageToken = $response->getNextPageToken();
            } while ($pageToken !== null);

            return $items;
        });
    }

    public function renameFile(string $fileId, string $newName): void {
        $this->executeWithRetry(function() use ($fileId, $newName) {
            $emptyFile = new Google_Service_Drive_DriveFile();
            $emptyFile->setName($newName);
            $this->service->files->update($fileId, $emptyFile, [
                'supportsAllDrives' => true
            ]);
        });
    }
}
