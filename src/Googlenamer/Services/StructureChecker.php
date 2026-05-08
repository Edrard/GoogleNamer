<?php
namespace Edrard\Googlenamer\Services;

use Edrard\Googlenamer\DTO\DriveItemDto;
use Edrard\Googlenamer\DTO\StructureCheckResultDto;

class StructureChecker {
    private array $requiredFolders;
    private array $compiledFilesRegex;

    public function __construct(array $requiredFolders, array $requiredFilesRegex) {
        $this->requiredFolders = $requiredFolders;
        $this->compiledFilesRegex = [];
        foreach ($requiredFilesRegex as $regexStr) {
            $this->compiledFilesRegex[$regexStr] = '/' . str_replace('/', '\\/', $regexStr) . '/i';
        }
    }

    /**
     * @param DriveItemDto[] $items Items found directly under the level 1 folder
     */
    public function check(array $items): StructureCheckResultDto {
        $result = new StructureCheckResultDto();

        $foundFolders = [];
        $foundFiles = [];

        foreach ($items as $item) {
            if ($item->isFolder) {
                $foundFolders[] = $item->name;
            } else {
                $foundFiles[] = $item->name;
            }
        }

        // Strict comparisons
        foreach ($this->requiredFolders as $reqFolder) {
            if (!in_array($reqFolder, $foundFolders, true)) {
                $result->missingFolders[] = $reqFolder;
            }
        }

        foreach ($foundFolders as $folder) {
            if (!in_array($folder, $this->requiredFolders, true)) {
                $result->extraFolders[] = $folder;
            }
        }

        $unmatchedFiles = $foundFiles;

        foreach ($this->compiledFilesRegex as $regexStr => $pattern) {
            $ruleMatched = false;

            foreach ($unmatchedFiles as $idx => $file) {
                if (preg_match($pattern, $file)) {
                    $ruleMatched = true;
                    unset($unmatchedFiles[$idx]);
                    break;
                }
            }

            if (!$ruleMatched) {
                $result->missingFiles[] = $regexStr;
            }
        }

        foreach ($foundFiles as $file) {
            $matchesAny = false;
            foreach ($this->compiledFilesRegex as $pattern) {
                if (preg_match($pattern, $file)) {
                    $matchesAny = true;
                    break;
                }
            }
            if (!$matchesAny) {
                $result->extraFiles[] = $file;
            }
        }

        return $result;
    }
}
