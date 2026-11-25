# SpectraOps Client-Side AI Hotfix Contract

This document describes the client-side OTA hotfix delivery, verification, backup/rollback, and heartbeat reporting contract implemented in `client-sdk/UpdateApplier.php` and `client-sdk/SpectraTelemetryGateway.php`.

## 1. Update Check Endpoint (`GET/POST /api/v1/updates/check.php`)

When an authenticated deployment is in the active rollout wave (`pending` or `delivered`) and matches `base_version`, `check.php` returns:

```json
{
  "update_available": true,
  "update_type": "hotfix",
  "is_silent_patch": true,
  "requires_manual_approval": false,
  "hotfix_id": 12,
  "base_version": "1.0.0",
  "latest_version": "1.0.0",
  "current_version": "1.0.0",
  "changelog": "Diagnosis summary",
  "download_url": "https://hub.example.com/api/v1/updates/check.php?action=download_hotfix&hotfix_id=12",
  "checksum": "<sha256_of_zip>",
  "signature": "<base64_rsa_sha256_signature>"
}
```

Deployments outside the active wave receive the standard `{"update_available": false, ...}` response and receive HTTP `403` if they attempt to request `download_hotfix`.

## 2. Hotfix Package & `hotfix_manifest.json`

Hotfix archives contain **only** the changed files plus `hotfix_manifest.json`:

```json
{
  "hotfix_id": 12,
  "product_slug": "prism-edu",
  "base_version": "1.0.0",
  "files": {
    "app/Services/Example.php": "<sha256_hex>"
  },
  "created_at": "2026-11-25T12:00:00+00:00"
}
```

## 3. Client Apply Sequence (`UpdateApplier::applyHotfix`)

1. **Idempotency**: Checks `storage/cache/spectra_applied_hotfixes.json`; if `hotfix_id` is already marked `applied`, exits immediately without modifying files.
2. **Signature & Zip Checksum**: Verifies `signature` against the embedded RSA-2048 public key and verifies `hash_file('sha256', $zip)` against `checksum` before extracting anything.
3. **Zip-Slip & Manifest Validation**: Rejects any zip entry not listed in `hotfix_manifest.json`, rejects absolute paths or `..`, and verifies each file's SHA-256 against `manifest['files']`.
4. **Backup & Apply**: Copies every target file being replaced into `storage/cache/hotfix_backups/hotfix_<id>/`, then writes the new files.
5. **Syntax Check & Auto-Restore**: Runs `php -l` on every modified `.php` file. If any lint check or write fails, restores all backups (and removes newly created files).

## 4. Heartbeat Status Reporting (`POST /api/v1/sync` or `/api/v1/telemetry/ingest.php`)

Call `SpectraTelemetryGateway::reportHotfixStatus($hotfixId, $state, $note)` after `applyHotfix()` returns:

- `hotfix_id`: integer hotfix ID
- `hotfix_state`: `'applied'`, `'apply_failed'`, or `'reverted'`
- `hotfix_note`: short diagnostic reason (max 250 chars)
