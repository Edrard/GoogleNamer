<?php
namespace Edrard\Googlenamer\Services;

use Edrard\Googlenamer\DTO\RenameResultDto;

class NamingPolicyService {
    private function normalizeForComparison(string $value): string {
        $val = strtolower($value);
        $val = preg_replace('/[_\-]+/', ' ', $val);
        $val = preg_replace('/\s+/', ' ', $val);
        return trim($val);
    }

    private function buildRelaxedRegex(string $marker): string {
        $normMarker = $this->normalizeForComparison($marker);
        $parts = explode(' ', $normMarker);
        $regexParts = array_map(function($p) { return preg_quote($p, '/'); }, $parts);
        return implode('[_\-\s]*', $regexParts);
    }

    private function stripMarkerFromEdges(string &$body, string $marker): void {
        if (trim($marker) === '') return;
        $relaxedRegex = $this->buildRelaxedRegex($marker);
        
        // Match start edge
        $startPattern = '/^' . $relaxedRegex . '([_\-\s]+|$)/i';
        $body = preg_replace($startPattern, '', $body);
        
        // Match end edge
        $endPattern = '/(^|[_\-\s]+)' . $relaxedRegex . '$/i';
        $body = preg_replace($endPattern, '', $body);
        
        $body = trim($body);
    }

    public function getRenameResult(string $currentName, ?string $prefix, ?string $suffix, ?string $mimeType = null): RenameResultDto {
        if ($currentName === '.' || $currentName === '..') {
            return new RenameResultDto($currentName, $currentName, false, false);
        }

        $nativeMimeTypes = [
            'application/vnd.google-apps.document',
            'application/vnd.google-apps.spreadsheet',
            'application/vnd.google-apps.presentation'
        ];

        if ($mimeType && in_array($mimeType, $nativeMimeTypes, true)) {
            return $this->getNativeRenameResult($currentName, $suffix);
        }

        $baseName = $currentName;
        $ext = '';

        $dotPos = strrpos($currentName, '.');
        if ($dotPos !== false && $dotPos > 0 && $dotPos < strlen($currentName) - 1) {
            $baseName = substr($currentName, 0, $dotPos);
            $ext = substr($currentName, $dotPos + 1);
        }

        $body = trim($baseName);

        if ($prefix) {
            $this->stripMarkerFromEdges($body, $prefix);
        }
        if ($suffix) {
            $this->stripMarkerFromEdges($body, $suffix);
        }

        $parts = [];
        if ($prefix) {
            $parts[] = $prefix;
        }
        if ($body !== '') {
            $parts[] = $body;
        }
        if ($suffix) {
            $parts[] = $suffix;
        }

        $newBaseName = implode(' ', $parts);
        $newBaseName = preg_replace('/\s+/', ' ', $newBaseName);

        $newName = $newBaseName;
        if ($ext !== '') {
            $newName .= '.' . $ext;
        }

        $changed = ($currentName !== $newName);
        $normalizedOnly = false;

        if ($changed) {
            if ($this->normalizeForComparison($currentName) === $this->normalizeForComparison($newName)) {
                $normalizedOnly = true;
            }
        }

        return new RenameResultDto($currentName, $newName, $changed, $normalizedOnly);
    }

    private function getNativeRenameResult(string $currentName, ?string $suffix): RenameResultDto {
        if (!$suffix || trim($suffix) === '') {
            return new RenameResultDto($currentName, $currentName, false, false);
        }

        $trimmedSuffix = trim($suffix);
        $normCurrent = $this->normalizeForComparison($currentName);
        $normSuffix = $this->normalizeForComparison($trimmedSuffix);

        // Check if current name already ends with the suffix (relaxed comparison)
        // We check if the normalized current name ends with the normalized suffix
        if (str_ends_with($normCurrent, $normSuffix)) {
            return new RenameResultDto($currentName, $currentName, false, false);
        }

        $newName = $currentName . ' ' . $trimmedSuffix;
        return new RenameResultDto($currentName, $newName, true, false);
    }
}
