<?php
namespace Edrard\Googlenamer\DTO;

class RenameResultDto {
    public string $oldName;
    public string $newName;
    public bool $changed;
    public bool $normalizedOnly;

    public function __construct(string $oldName, string $newName, bool $changed, bool $normalizedOnly) {
        $this->oldName = $oldName;
        $this->newName = $newName;
        $this->changed = $changed;
        $this->normalizedOnly = $normalizedOnly;
    }
}
