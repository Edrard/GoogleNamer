<?php
namespace Edrard\Googlenamer\DTO;

class StructureCheckResultDto {
    public array $missingFolders = [];
    public array $extraFolders = [];
    public array $missingFiles = [];
    public array $extraFiles = [];

    public function hasViolations(): bool {
        return !empty($this->missingFolders) || !empty($this->extraFolders) || 
               !empty($this->missingFiles) || !empty($this->extraFiles);
    }
}
