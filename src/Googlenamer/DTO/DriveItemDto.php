<?php
namespace Edrard\Googlenamer\DTO;

class DriveItemDto {
    public string $id;
    public string $name;
    public bool $isFolder;
    public string $mimeType;

    public function __construct(string $id, string $name, bool $isFolder, string $mimeType) {
        $this->id = $id;
        $this->name = $name;
        $this->isFolder = $isFolder;
        $this->mimeType = $mimeType;
    }
}
