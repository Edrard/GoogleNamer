<?php
namespace Edrard\Googlenamer\Services;

use Edrard\Googlenamer\DTO\StructureCheckResultDto;
use Edrard\Googlenamer\DTO\AppStatsDto;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;
use edrard\Log\MyLog;

class EmailNotifier {
    private array $smtpConfig;
    private array $adminEmails;
    private bool $dryRun;

    public function __construct(array $smtpConfig, array $adminEmails, bool $dryRun) {
        $this->smtpConfig = $smtpConfig;
        $this->adminEmails = $adminEmails;
        $this->dryRun = $dryRun;
    }

    public function notifyViolations(array $results, AppStatsDto $stats): void {
        $hasAnyViolations = false;
        $body = "<h2>Google Drive Structure Violations</h2>";

        foreach ($results as $folderName => $result) {
            if ($result->hasViolations()) {
                $hasAnyViolations = true;
                $stats->structureViolationsCount++;
                MyLog::warning("STRUCTURE VIOLATION: {$folderName}");

                if (!empty($result->missingFolders)) {
                    MyLog::warning("  Missing Folders: " . implode(', ', $result->missingFolders));
                }

                if (!empty($result->extraFolders)) {
                    MyLog::warning("  Extra Folders: " . implode(', ', $result->extraFolders));
                }

                if (!empty($result->missingFiles)) {
                    MyLog::warning("  Missing Files: " . implode(', ', $result->missingFiles));
                }

                if (!empty($result->extraFiles)) {
                    MyLog::warning("  Extra / Unknown Files: " . implode(', ', $result->extraFiles));
                }

                $safeFolderName = htmlspecialchars($folderName, ENT_QUOTES, 'UTF-8');
                $body .= "<h3>Folder: {$safeFolderName}</h3><ul>";

                $safeEscape = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

                if (!empty($result->missingFolders)) {
                    $safeVals = array_map($safeEscape, $result->missingFolders);
                    $body .= "<li>Missing Folders: " . implode(', ', $safeVals) . "</li>";
                }
                if (!empty($result->extraFolders)) {
                    $safeVals = array_map($safeEscape, $result->extraFolders);
                    $body .= "<li>Extra Folders: " . implode(', ', $safeVals) . "</li>";
                }
                if (!empty($result->missingFiles)) {
                    $safeVals = array_map($safeEscape, $result->missingFiles);
                    $body .= "<li>Missing Files: " . implode(', ', $safeVals) . "</li>";
                }
                if (!empty($result->extraFiles)) {
                    $safeVals = array_map($safeEscape, $result->extraFiles);
                    $body .= "<li>Extra / Unknown Files: " . implode(', ', $safeVals) . "</li>";
                }
                $body .= "</ul><hr />";
            }
        }

        if (!$hasAnyViolations) {
            return;
        }

        if (empty($this->adminEmails)) {
            MyLog::warning("No valid admin emails configured. Skipping email notification.");
            return;
        }

        if ($this->dryRun) {
            MyLog::info("DRY-RUN EMAIL: Would send email to admins.");
            $stats->emailSent = true;
            return;
        }

        MyLog::info("Sending violation report email to admins.");

        $mail = new PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host       = $this->smtpConfig['host'] ?? '';
            $mail->SMTPAuth   = true;
            $mail->Username   = $this->smtpConfig['username'] ?? '';
            $mail->Password   = $this->smtpConfig['password'] ?? '';
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port       = $this->smtpConfig['port'] ?? 587;

            $mail->setFrom($this->smtpConfig['from'] ?? 'noreply@example.com', 'Google Drive Namer');
            foreach ($this->adminEmails as $email) {
                $mail->addAddress($email);
            }

            $mail->isHTML(true);
            $mail->Subject = 'Google Drive Structure Violations Found';
            $mail->Body    = $body;
            $mail->AltBody = strip_tags(str_replace(['<ul>', '<li>', '</ul>', '<hr />'], ["\n\n", "- ", "", "\n---\n"], $body));

            $mail->send();
            $stats->emailSent = true;
            MyLog::info("Email sent successfully.");
        } catch (\Throwable $e) {
            MyLog::error("Message could not be sent. Mailer Error: " . $e->getMessage());
        }
    }

    public function notifyFatalError(\Throwable $e, array $context = []): void {
        if (empty($this->adminEmails) || empty($this->smtpConfig)) {
            return;
        }

        $date = date('Y-m-d H:i:s');
        $exceptionClass = get_class($e);
        $exceptionMsg = htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
        $trace = htmlspecialchars($e->getTraceAsString(), ENT_QUOTES, 'UTF-8');
        
        $body = "<h2>GoogleNamer Fatal Error</h2>";
        $body .= "<p><strong>Time:</strong> {$date}</p>";
        $body .= "<p><strong>Exception:</strong> {$exceptionClass}</p>";
        $body .= "<p><strong>Message:</strong> {$exceptionMsg}</p>";
        
        if (!empty($context)) {
            $body .= "<h3>Context</h3><ul>";
            foreach ($context as $key => $val) {
                $safeKey = htmlspecialchars((string)$key, ENT_QUOTES, 'UTF-8');
                $safeVal = htmlspecialchars((string)$val, ENT_QUOTES, 'UTF-8');
                $body .= "<li><strong>{$safeKey}:</strong> {$safeVal}</li>";
            }
            $body .= "</ul>";
        }
        
        $body .= "<h3>Stack Trace</h3><pre>{$trace}</pre>";

        $mail = new PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host       = $this->smtpConfig['host'] ?? '';
            $mail->SMTPAuth   = true;
            $mail->Username   = $this->smtpConfig['username'] ?? '';
            $mail->Password   = $this->smtpConfig['password'] ?? '';
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port       = $this->smtpConfig['port'] ?? 587;

            $mail->setFrom($this->smtpConfig['from'] ?? 'noreply@example.com', 'Google Drive Namer');
            foreach ($this->adminEmails as $email) {
                $mail->addAddress($email);
            }

            $mail->isHTML(true);
            $mail->Subject = 'GoogleNamer fatal error';
            $mail->Body    = $body;
            $mail->AltBody = strip_tags(str_replace(['<ul>', '<li>', '</ul>', '<hr />', '<pre>', '</pre>'], ["\n\n", "- ", "", "\n---\n", "\n", "\n"], $body));

            $mail->send();
            MyLog::info("Fatal error email notification sent.");
        } catch (\Throwable $sendError) {
            MyLog::error("Fatal error email notification failed: " . $sendError->getMessage());
        }
    }
}
