<?php
namespace Edrard\Googlenamer\Services;

use Edrard\Googlenamer\DTO\DriveItemDto;
use Edrard\Googlenamer\DTO\AppStatsDto;
use edrard\Log\MyLog;

class TraversalService {
    private GoogleDriveService $driveService;
    private NamingPolicyService $namingPolicy;
    private RenameService $renameService;
    private array $prependConfig;
    private array $ignoreFoldersMap;
    private array $ignoreFolderIds;
    private array $renameMimeTypes;

    public function __construct(
        GoogleDriveService $driveService,
        NamingPolicyService $namingPolicy,
        RenameService $renameService,
        array $prependConfig,
        array $ignoreFolders = [],
        array $ignoreFolderIds = [],
        array $renameMimeTypes = []
    ) {
        $this->driveService = $driveService;
        $this->namingPolicy = $namingPolicy;
        $this->renameService = $renameService;
        $this->prependConfig = $prependConfig;
        
        $this->ignoreFoldersMap = [];
        foreach ($ignoreFolders as $f) {
            $this->ignoreFoldersMap[strtolower(trim($f))] = true;
        }
        
        $this->ignoreFolderIds = $ignoreFolderIds;
        $this->renameMimeTypes = $renameMimeTypes;
    }

    public function getFolderIgnoreReason(string $folderId, string $folderName): ?string {
        $ignoreById = in_array($folderId, $this->ignoreFolderIds, true);
        if ($ignoreById) {
            return 'id';
        }

        if (isset($this->ignoreFoldersMap[strtolower(trim($folderName))])) {
            return 'name';
        }

        return null;
    }

    public function traverseAndRename(string $folderId, string $suffix, AppStatsDto $stats, ?string $currentPrefix = null): void {
        $items = $this->driveService->getChildren($folderId);
        $this->traverseItems($items, $suffix, $stats, $currentPrefix);
    }

    /**
     * Optimized to avoid an extra API call if we already have the items.
     * @param DriveItemDto[] $items
     */
    public function traverseItems(array $items, string $suffix, AppStatsDto $stats, ?string $currentPrefix = null): void {
        foreach ($items as $item) {
            $prefixToUse = $currentPrefix;

            if ($item->isFolder) {
                $ignoreReason = $this->getFolderIgnoreReason($item->id, $item->name);
                if ($ignoreReason === 'id') {
                    MyLog::info("SKIP FOLDER: {$item->id} (ignored by id)");
                    continue;
                } elseif ($ignoreReason === 'name') {
                    MyLog::info("SKIP FOLDER: {$item->name} (ignored by name)");
                    continue;
                }

                $newPrefix = $currentPrefix;
                foreach ($this->prependConfig as $ruleKey => $ruleValue) {
                    if (strcasecmp($item->name, $ruleKey) === 0) {
                        $newPrefix = $ruleValue;
                        break;
                    }
                }
                
                if ($newPrefix !== $currentPrefix && $newPrefix !== null) {
                    MyLog::info("ENTER PREPEND ZONE: {$item->name} -> prefix '{$newPrefix}'");
                }
                
                $this->traverseAndRename($item->id, $suffix, $stats, $newPrefix);
            } else {
                if (!empty($this->renameMimeTypes) && !in_array($item->mimeType, $this->renameMimeTypes, true)) {
                    MyLog::info("SKIP rename by MIME type: {$item->name} [{$item->mimeType}]");
                    $stats->skipped++;
                    continue;
                }

                $stats->filesExplored++;
                $result = $this->namingPolicy->getRenameResult($item->name, $prefixToUse, $suffix, $item->mimeType);
                $status = $this->renameService->processRename($item->id, $result);
                
                switch ($status) {
                    case RenameService::STATUS_SKIPPED:
                        $stats->skipped++;
                        break;
                    case RenameService::STATUS_DRY_RUN:
                        if ($result->changed && $result->normalizedOnly) {
                            $stats->normalizedOnly++;
                        } else {
                            $stats->renamed++;
                        }
                        break;
                    case RenameService::STATUS_RENAMED:
                        if ($result->normalizedOnly) {
                            $stats->normalizedOnly++;
                        } else {
                            $stats->renamed++;
                        }
                        break;
                    case RenameService::STATUS_FAILED:
                        $stats->errors++;
                        break;
                }
            }
        }
    }
    /**
     * Fixes folder names in the given items list based on expected folder names and explicit fixes map.
     * @param DriveItemDto[] $items
     */
    public function fixFolderStructure(array &$items, array $expectedFolders, array $folderFixesConfig, bool $dryRun): void {
        if (empty($expectedFolders)) {
            return;
        }

        $enabled = $folderFixesConfig['enabled'] ?? false;
        $map = $folderFixesConfig['map'] ?? [];

        foreach ($items as $item) {
            if (!$item->isFolder) {
                continue;
            }

            $actualName = $item->name;
            $trimmedActual = trim($actualName);
            $lowerTrimmedActual = strtolower($trimmedActual);
            $targetName = null;

            // 1. Check automatic trim/case-insensitive match
            foreach ($expectedFolders as $expected) {
                if (strcasecmp($trimmedActual, $expected) === 0) {
                    if ($actualName !== $expected) {
                        $targetName = $expected;
                    }
                    break;
                }
            }

            // 2. Check explicit map if enabled and no automatic match found yet
            if ($targetName === null && $enabled && isset($map[$lowerTrimmedActual])) {
                $targetName = $map[$lowerTrimmedActual];
            }

            if ($targetName !== null && $actualName !== $targetName) {
                // Safety: check if target already exists in current items
                $exists = false;
                foreach ($items as $other) {
                    if ($other->isFolder && $other->name === $targetName) {
                        $exists = true;
                        break;
                    }
                }

                if ($exists) {
                    MyLog::info("SKIP STRUCTURE FIX: target already exists: '{$targetName}'");
                    continue;
                }

                $logPrefix = $dryRun ? "DRY-RUN " : "";
                MyLog::info("{$logPrefix}STRUCTURE FIX: '{$actualName}' -> '{$targetName}'");

                if (!$dryRun) {
                    try {
                        $this->driveService->renameFile($item->id, $targetName);
                        $item->name = $targetName; // Update in-memory DTO
                    } catch (\Exception $e) {
                        MyLog::error("ERROR STRUCTURE FIX on '{$actualName}': " . $e->getMessage());
                    }
                } else {
                    $item->name = $targetName; // Update in-memory DTO for StructureChecker in dry-run
                }
            }
        }
    }
}
