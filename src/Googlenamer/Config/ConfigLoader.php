<?php
namespace Edrard\Googlenamer\Config;

use Edrard\Googlenamer\DTO\ConfigDto;
use RuntimeException;

class ConfigLoader {
    public function load(string $path): ConfigDto {
        if (!file_exists($path)) {
            throw new RuntimeException("Config file not found: $path");
        }

        $content = @file_get_contents($path);
        if ($content === false) {
            throw new RuntimeException("Cannot read config file: $path");
        }
        $data = json_decode($content, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException("Config JSON parse error: " . json_last_error_msg());
        }

        $config = new ConfigDto();
        $configDir = dirname(realpath($path));

        if (empty($data['credentialsPath']) || !is_string($data['credentialsPath'])) {
            throw new RuntimeException("Config error: 'credentialsPath' is required and must be a string.");
        }
        $config->credentialsPath = $this->resolvePath($data['credentialsPath'], $configDir);
        if (!file_exists($config->credentialsPath)) {
            throw new RuntimeException("Credentials file not found: {$config->credentialsPath}");
        }
        $rawTokenPath = array_key_exists('tokenPath', $data) ? $data['tokenPath'] : '';
        if ($rawTokenPath === null) {
            $rawTokenPath = '';
        }
        if (!is_string($rawTokenPath)) {
            throw new RuntimeException("Config error: 'tokenPath' must be a string.");
        }
        $config->tokenPath = $rawTokenPath !== '' ? $this->resolvePath($rawTokenPath, $configDir) : '';

        if (array_key_exists('startFolderId', $data) && !is_string($data['startFolderId'])) {
            throw new RuntimeException("Config error: 'startFolderId' must be a string.");
        }
        $config->startFolderId = $data['startFolderId'] ?? '';

        $config->prepend = $data['prepend'] ?? [];
        if (!is_array($config->prepend)) {
            throw new RuntimeException("Config error: 'prepend' must be an object/array.");
        }
        foreach ($config->prepend as $key => $value) {
            if (!is_string($key) || !is_string($value)) {
                throw new RuntimeException("Config error: 'prepend' keys and values must be strings.");
            }
        }

        $config->structure = $data['structure'] ?? ['folders' => [], 'files' => []];
        if (!is_array($config->structure)) {
            throw new RuntimeException("Config error: 'structure' must be an object.");
        }
        if (array_key_exists('folders', $config->structure)) {
            if (!is_array($config->structure['folders'])) {
                throw new RuntimeException("Config error: 'structure.folders' must be an array.");
            }
        } else {
            $config->structure['folders'] = [];
        }
        if (array_key_exists('files', $config->structure)) {
            if (!is_array($config->structure['files'])) {
                throw new RuntimeException("Config error: 'structure.files' must be an array.");
            }
        } else {
            $config->structure['files'] = [];
        }

        foreach ($config->structure['folders'] as $folder) {
            if (!is_string($folder)) {
                throw new RuntimeException("Config error: 'structure.folders' items must be strings.");
            }
        }

        foreach ($config->structure['files'] as $regexStr) {
            if (!is_string($regexStr)) {
                throw new RuntimeException("Config error: 'structure.files' items must be strings.");
            }
            $pattern = '/' . str_replace('/', '\\/', $regexStr) . '/i';
            if (@preg_match($pattern, '') === false) {
                throw new RuntimeException("Config error: Invalid regex in structure.files: {$regexStr}");
            }
        }

        $config->ignoreFolders = $data['ignoreFolders'] ?? [];
        if (!is_array($config->ignoreFolders)) {
            throw new RuntimeException("Config error: 'ignoreFolders' must be an array.");
        }
        foreach ($config->ignoreFolders as $folderItem) {
            if (!is_string($folderItem)) {
                throw new RuntimeException("Config error: 'ignoreFolders' items must be strings.");
            }
        }

        $config->ignoreFolderIds = $data['ignoreFolderIds'] ?? [];
        if (!is_array($config->ignoreFolderIds)) {
            throw new RuntimeException("Config error: 'ignoreFolderIds' must be an array.");
        }
        foreach ($config->ignoreFolderIds as $idItem) {
            if (!is_string($idItem)) {
                throw new RuntimeException("Config error: 'ignoreFolderIds' items must be strings.");
            }
        }

        $rawMimeTypes = array_key_exists('renameMimeTypes', $data) ? $data['renameMimeTypes'] : [];
        if ($rawMimeTypes === null) {
            $rawMimeTypes = [];
        }
        $config->renameMimeTypes = $rawMimeTypes;
        if (!is_array($config->renameMimeTypes)) {
            throw new RuntimeException("Config error: 'renameMimeTypes' must be an array.");
        }
        foreach ($config->renameMimeTypes as $mimeType) {
            if (!is_string($mimeType)) {
                throw new RuntimeException("Config error: 'renameMimeTypes' items must be strings.");
            }
        }

        $config->smtp = $data['smtp'] ?? [];
        if (!empty($config->smtp)) {
            $requiredSmtp = ['host', 'username', 'password'];
            foreach ($requiredSmtp as $req) {
                if (empty($config->smtp[$req])) {
                    throw new RuntimeException("Config error: SMTP config is missing required field '$req'.");
                }
            }
            if (isset($config->smtp['port']) && !is_int($config->smtp['port'])) {
                throw new RuntimeException("Config error: 'smtp.port' must be an integer.");
            }
            if (isset($config->smtp['from']) && !is_string($config->smtp['from'])) {
                throw new RuntimeException("Config error: 'smtp.from' must be a string.");
            }
        }

        if (array_key_exists('dryRun', $data)) {
            if (!is_bool($data['dryRun'])) {
                throw new RuntimeException("Config error: 'dryRun' must be a boolean.");
            }
            $config->dryRun = $data['dryRun'];
        } else {
            $config->dryRun = true;
        }

        if (array_key_exists('adminEmails', $data)) {
            if (!is_array($data['adminEmails'])) {
                throw new RuntimeException("Config error: 'adminEmails' must be an array.");
            }
            foreach ($data['adminEmails'] as $email) {
                if (!is_string($email)) {
                    throw new RuntimeException("Config error: 'adminEmails' items must be strings.");
                }
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new RuntimeException("Config error: Invalid admin email provided - $email");
                }
                $config->adminEmails[] = $email;
            }
        }

        if (!array_key_exists('structureFolderFixes', $data)) {
            $config->structureFolderFixes = ['enabled' => false, 'map' => []];
        } else {
            if (!is_array($data['structureFolderFixes'])) {
                throw new RuntimeException("Config error: 'structureFolderFixes' must be an object.");
            }
            $config->structureFolderFixes = $data['structureFolderFixes'];
        }

        $enabled = $config->structureFolderFixes['enabled'] ?? false;
        if (!is_bool($enabled)) {
            throw new RuntimeException("Config error: 'structureFolderFixes.enabled' must be a boolean.");
        }
        $config->structureFolderFixes['enabled'] = $enabled;

        if (!isset($config->structureFolderFixes['map']) || !is_array($config->structureFolderFixes['map'])) {
            $config->structureFolderFixes['map'] = [];
        }

        $normalizedMap = [];
        foreach ($config->structureFolderFixes['map'] as $key => $value) {
            if (!is_string($key) || !is_string($value)) {
                throw new RuntimeException("Config error: 'structureFolderFixes.map' keys and values must be strings.");
            }
            $normalizedMap[strtolower(trim($key))] = $value;
        }
        $config->structureFolderFixes['map'] = $normalizedMap;

        return $config;
    }

    private function resolvePath(string $path, string $configDir): string {
        if ($path === '') {
            return '';
        }
        if (str_starts_with($path, '~/')) {
            $home = getenv('HOME');
            if ($home === false || $home === '') {
                $home = getenv('USERPROFILE');
            }
            if ($home === false || $home === '') {
                throw new RuntimeException("Cannot resolve '~' in path '$path': HOME environment variable is not set.");
            }
            return $home . substr($path, 1);
        }
        if ($path[0] === '/') {
            return $path;
        }
        return $configDir . DIRECTORY_SEPARATOR . $path;
    }
}
