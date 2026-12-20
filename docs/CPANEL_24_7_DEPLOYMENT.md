---
title: "SpectraOps 24/7 Cloud cPanel Deployment & Cutover Guide"
abstract: "Deployment checklist for running SpectraOps Executive Commander, Cloud PHP Worker, Mobile API, and Social Media Engine 24/7 on iFastNet cPanel."
date: 2026-12-03
keywords: ["cpanel", "cron", "deployment", "android-apk", "24-7"]
status: "active"
---

# SpectraOps 24/7 Cloud cPanel Deployment Guide

## 1. Code & `.env` Cutover (`https://spectraops.algaletech.com`)
1. Deploy `main` via GitHub Actions FTP sync or cPanel Git/File Manager.
2. Verify `.env` at the project root contains production MySQL credentials (`DB_CONNECTION=mysql`) and:
   - `GROQ_API_KEY` & `DEFAULT_GROQ_MODEL=openai/gpt-oss-120b`
   - `OPENAI_API_KEY` (optional GPT-4o / GPT-4o Mini models) & `GEMINI_API_KEY` / `GEMINI_MODEL=gemini-3.8-flash`
   - `SPECTRA_WORKER_KEY` (64-char hex) & `APP_KEY` (for AES-256-CBC social token encryption)
   - `SPECTRA_BASE_URL=https://spectraops.algaletech.com/public`
   - Corporate Email (`info@algaletech.com`): `IMAP_HOST`, `IMAP_PORT=993`, `IMAP_USER=info@algaletech.com`, `IMAP_PASS`, `SMTP_HOST`, `SMTP_PORT=587`
   - Optional External/Social Connectors: `COMPOSIO_API_KEY`, `META_APP_ID`, `META_APP_SECRET`, `META_WEBHOOK_VERIFY_TOKEN`, `LINKEDIN_CLIENT_ID`
3. Run `php scripts/prepare_release.php` before deploying to verify syntax, idempotent migrations, and `storage/releases/release-manifest.json`.
4. Database migrations (`2026_12_phase5_*` through `2026_12_step3_*`) are idempotently applied by `Database::ensureCoreTables()` on first request or `php cron_worker.php`.

## 2. 24/7 cPanel Cron Job Setup
In **cPanel -> Cron Jobs**, add a **5-minute** cron job:
```bash
*/5 * * * * /usr/local/bin/php /home/<cpanel_user>/spectraops.algaletech.com/cron_worker.php >/dev/null 2>&1
```
Optional 1-minute external uptime/cron ping (e.g. Cloudflare Workers / UptimeRobot) for near-instant responsiveness:
```http
POST https://spectraops.algaletech.com/public/api/ai/worker/cloud-tick
X-Spectra-Worker-Key: <SPECTRA_WORKER_KEY>
```

## 3. HTTP Hardening (`.htaccess`)
- Ensure `public/` is the web document root (or root `.htaccess` rewrites cleanly into `public/`).
- Confirm `/.env`, `/.git/HEAD`, `/database/`, `/storage/`, and `/ai-worker/` return HTTP `403` or `404` over HTTPS (verify via Commander's `run_security_audit` tool).
- `storage/releases/SpectraOps-Commander.apk` is served only through authenticated admin route `GET /public/api/ai/mobile/download-apk`.

## 4. Android Commander APK & QR Pairing
1. Build the APK on a workstation with Android SDK + Gradle (`android-commander/build-release.ps1` or `build-release.sh`), which copies `SpectraOps-Commander.apk` to `storage/releases/`.
2. Open `https://spectraops.algaletech.com/public/dashboard.php?page=ai_mobile`, download the APK, generate a 15-minute QR code, and scan it in **SpectraOps Commander** on Android.
