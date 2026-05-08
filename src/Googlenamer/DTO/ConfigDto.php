<?php
namespace Edrard\Googlenamer\DTO;

class ConfigDto {
    public string $startFolderId = '';
    public array $prepend = [];
    public array $structure = ['folders' => [], 'files' => []];
    public array $ignoreFolders = [];
    public array $ignoreFolderIds = [];
    public array $smtp = [];
    public bool $dryRun = true;
    public string $credentialsPath = '';
    public string $tokenPath = '';
    public array $adminEmails = [];
    public array $renameMimeTypes = [];
    public array $structureFolderFixes = ['enabled' => false, 'map' => []];
}
