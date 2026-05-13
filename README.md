# GoogleNamer

![PHP](https://img.shields.io/badge/PHP-8.3+-blue)
![License](https://img.shields.io/badge/license-MIT-green)

GoogleNamer is a CLI tool for automated Google Drive management.

It helps:
- Normalize file naming
- Enforce folder structure

---

## Features

- Smart file renaming
- Enforce targeted directory structure
- Google Drive OAuth (auto refresh)
- Dry-run mode for safe testing
- Debug logging support
- Fatal error email notifications

---

## Requirements

- PHP 8.3+
- Composer
- Google Cloud project (OAuth Desktop App)

---

## Installation

```bash
git clone <repository_url> googlenamer
cd googlenamer
composer install
```

---

## Google API Setup (OAuth)

### 1. Create Project
https://console.cloud.google.com/

### 2. Enable API
Enable: **Google Drive API**

### 3. OAuth Consent Screen
Add scope: `https://www.googleapis.com/auth/drive`

### 4. Create Credentials
Type: **Desktop App**. Download and rename to `credentials.json`.

### 5. Generate token

```bash
php oauth.php
```
Open the generated URL, login, and paste the code back into the terminal.

---

## Config

See `config.example` for a minimal configuration example.

Note: By default, all files are processed. Use `renameMimeTypes` to restrict file types. File renaming behavior is controlled by the `prepend` configuration.

Full structure example:
```json
{
  "structure": {
    "folders": ["Archive", "Info", "Planning"]
  },
  "structureFolderFixes": {
    "enabled": true,
    "map": {
      "planing": "Planning"
    }
  }
}
```

### Config Options

- `structure`: Defines expected folder and file structure.
- `structureFolderFixes`: Allows automatic correction of folder names based on `structure.folders`.
- `renameMimeTypes`: Controls which file types are allowed to be renamed.
  - If missing, `null`, or `[]` - filter is disabled (all files processed).
  - If specified - only these MIME types will be renamed.

**Example:**
- With filter: Only selected MIME types (e.g., Google Docs, PDF, Excel) will be renamed.
- Without filter: All files will be processed.

---

## Structure Folder Fixes

Allows automatic correction of folder names in the structure. 
Fixes are applied **before** structure validation and before violation reporting, so corrected folders are not counted as violations.

### Two levels of fixes are supported:

1. **Automatic Normalization** (no extra config needed):
   - Removes outer spaces (`trim`)
   - Case-insensitive comparison
   - Examples: `info` → `Info`, `  INFO` → `Info`

2. **Map-based Fixes** (for typos):
   - Allows explicit mapping for common mistakes.
   - Keys are matched case-insensitively and trimmed automatically.
   ```json
   "structureFolderFixes": {
     "enabled": true,
     "map": {
       "planing": "Planning"
     }
   }
   ```

### Behavior
- Applied only to **folders** listed in `structure.folders`.
- Does not affect file rename logic.
- **Safety**: If a folder with the target name already exists, the fix is skipped (`SKIP STRUCTURE FIX: target already exists`).
- **Dry-run**: Logs the intended change without applying it (`DRY-RUN STRUCTURE FIX: Planing -> Planning`).

**Note:** Functionality is disabled if `structureFolderFixes` is missing or `enabled: false`.

---

## Usage

```bash
php bin/run --config=config.json --stdout
```

---

## Options

- `--config` path to config JSON
- `--stdout` print logs to console
- `--debug` enable debug level logging

---

## Logging

| Mode | Output |
|-----|--------|
| default | files |
| --stdout | console |
| --debug | debug level logs |

---

## Notes
- Google Drive allows duplicate names - the tool works carefully to avoid structural issues.
- Folder copying is intentionally not implemented here; use `rclone` for Drive-to-Drive copy operations.
- Fatal errors (e.g. OAuth token expiration or revoked token) can trigger email notifications if SMTP and adminEmails are configured.

---

## Workflow

**For Analysis (Dry-run):** Set `"dryRun": true` in `config.json` and run:
```bash
php bin/run --config=config.json --stdout
```
**Note:** Fatal error notifications are still sent in dry-run mode.

**For Real Execution:** Set `"dryRun": false` in `config.json` and run:
```bash
php bin/run --config=config.json --stdout
```

---

## License
MIT
