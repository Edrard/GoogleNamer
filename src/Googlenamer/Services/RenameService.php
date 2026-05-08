<?php
namespace Edrard\Googlenamer\Services;

use Edrard\Googlenamer\DTO\RenameResultDto;
use edrard\Log\MyLog;
use Exception;

class RenameService {
    public const STATUS_SKIPPED = 'skipped';
    public const STATUS_DRY_RUN = 'dry_run';
    public const STATUS_RENAMED = 'renamed';
    public const STATUS_FAILED = 'failed';

    private GoogleDriveService $driveService;
    private bool $dryRun;

    public function __construct(GoogleDriveService $driveService, bool $dryRun) {
        $this->driveService = $driveService;
        $this->dryRun = $dryRun;
    }

    public function processRename(string $fileId, RenameResultDto $result): string {
        if (!$result->changed) {
            MyLog::info("SKIP: '{$result->oldName}' -> already correct or ignored.");
            return self::STATUS_SKIPPED;
        }

        $action = $result->normalizedOnly ? "NORMALIZE" : "RENAME";

        if ($this->dryRun) {
            MyLog::info("DRY-RUN $action: '{$result->oldName}' -> '{$result->newName}'");
            return self::STATUS_DRY_RUN;
        }

        MyLog::info("$action: '{$result->oldName}' -> '{$result->newName}'");
        try {
            $this->driveService->renameFile($fileId, $result->newName);
            return self::STATUS_RENAMED;
        } catch (Exception $e) {
            MyLog::error("ERROR $action on '{$result->oldName}': " . $e->getMessage());
            return self::STATUS_FAILED;
        }
    }
}
