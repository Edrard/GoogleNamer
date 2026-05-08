<?php
namespace Edrard\Googlenamer\DTO;

class AppStatsDto {
    public int $level1FoldersProcessed = 0;
    public int $filesExplored = 0;
    public int $renamed = 0;
    public int $normalizedOnly = 0;
    public int $skipped = 0;
    public int $errors = 0;
    public int $structureViolationsCount = 0;
    public bool $emailSent = false;
}
