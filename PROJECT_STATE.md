---
title: "SpectraOps Platform Upgrade - Project State"
abstract: "Four-part upgrade: unify AI agents & Hotfix on Friday's Smart Router, add live Hotfix drafting monitor & controls, connect Support Tickets to AI Hotfix, and grant Friday self-healing tools."
date: 2026-12-27
keywords: ["spectraops", "hotfix", "smart-router", "support-tickets", "friday", "self-healing"]
status: "active"
---

# SpectraOps Platform Upgrade - Project State

**Working Directory:** `c:\xampp\htdocs\SPECTRAOPS`  
**Production:** `spectraops.algaletech.com` (deploy via `origin/main` → GitHub Actions FTP `.github/workflows/deploy.yml`)  
**PHP Version:** 8.1.31 (CLI)  
**Verification Method:** `php -l` syntax checks, DB/query & unit/integration verification, clean `git diff` — NO browser verification loops.

---

## Chunk 1: Codebase Audit & State Initialization — STATUS: COMPLETE ✅

### 1. AI Hotfix Drafting, Monitoring & Controls
- **Backend:** `src/Hotfix/HotfixService.php`, `src/Hotfix/ProviderAiClient.php`, `src/Hotfix/DiffValidator.php`, `bin/hotfix-draft.php`, `public/api/v1/hotfix.php`, `public/dashboard.php` (`hotfix_draft`, `hotfix_redraft`, `hotfix_approve`, `hotfix_reject`, `hotfix_verify`, `hotfix_advance`, `hotfix_rollback`).
- **Schema (`central_hotfixes`):** `id`, `error_id`, `deployment_id`, `product_id`, `status`, `diagnosis`, `confidence`, `patch_diff`, `files_json`, `lines_added`, `lines_removed`, `checks_json`, `package_path`, `package_sha256`, `signature`, `base_version`, `model`, `triggered_by_user_id`, `created_at`, `updated_at`.
- **Audit Findings:**
  - `central_hotfixes` lacks `current_step`, `activity_log_json`, and `ticket_id` columns for step-by-step live monitoring.
  - `HotfixView.php` renders Diagnosis, Proposed patch, Safety checks, Staged rollout, and Your decision, **but** lacks a live **Process Monitor / Activity Log** panel and a **Force Reset Stage** control.
  - `ProviderAiClient.php` only reads single env keys (`AI_PROVIDER`/`AI_MODEL`/`GROQ_API_KEY`) instead of routing through Friday's `ai_commander_models` Smart Router with cross-provider failover.

### 2. Support Tickets → AI Hotfix Integration
- **Schema (`central_support_tickets`):** `id`, `deployment_id`, `ticket_reference`, `requester_name`, `requester_email`, `requester_role`, `subject`, `category`, `priority`, `message`, `system_snapshot`, `status` (`open`, `in_progress`, `resolved`, `closed`), `created_at`, `updated_at`.
- **UI/API:** Handled in `public/dashboard.php` (`?page=tickets`), `src/Services/SyncGatewayService.php`, `src/Services/MobileCommanderController.php`.
- **Audit Findings:**
  - `public/dashboard.php:2440-2452` (`$hotfixQueue`) only queries `central_hotfixes` joined to `central_error_logs`.
  - Support tickets do not appear in the AI Hotfix queue, have no **Draft Hotfix from Ticket** action, and do not sync status when a linked hotfix ships or is rejected.
  - Since `central_hotfixes.error_id` has a `NOT NULL` FK to `central_error_logs(id)`, dispatching a ticket can create/link a `central_error_logs` entry + store `ticket_id` on `central_hotfixes` cleanly for both SQLite and MySQL.

### 3. Friday's Smart Router vs. Agents & Pods
- **Friday:** `ExecutiveCommanderService::selectCandidateModels()` + `callLlm()` (`src/Services/ExecutiveCommanderService.php`) classifies prompt tier (`fast`, `balanced`, `reasoning`, `coding`) and fails over across enabled `ai_commander_models` (Groq, OpenAI, Gemini).
- **Workforce Agents (`ai_agents`):** `CloudWorkerService::processQueue()` (`src/Services/CloudWorkerService.php`) now has `callTaskLlmWithFailover()`, **but** `ai_agents` rows still store single model IDs (`openai/gpt-oss-120b`, `qwen/qwen3.8-27b`, `openai/gpt-oss-20b`), `public/dashboard.php:4241` (`#ai-agent-model`) has no `auto` (`Auto (Smart Router)`) option, and `AiWorkforceView::renderAgents()` still labels it `Groq Model`.
- **Hotfix Drafter:** `ProviderAiClient` does not use `ai_commander_models` / Smart Router at all.

### 4. Friday's Tool Registry (`src/Services/CommanderToolRegistry.php`)
- **Existing:** 50+ tools (`list_hotfix_incidents`, `get_hotfix_details`, `trigger_ai_hotfix_scan`, `approve_hotfix_patch`, `reject_hotfix_patch`, `verify_hotfix_wave`, `advance_hotfix_stage`, `rollback_hotfix`, `list_error_logs`, `resolve_error_log`, `list_ai_agents`, `update_ai_agent_model`, `get_system_settings`, `update_system_setting`, etc.).
- **Missing / Broken:**
  - `trigger_ai_hotfix_scan` inserts a `'drafting'` row without calling `HotfixService::dispatchDraftWorker()`.
  - Missing `retry_or_reset_hotfix` (unstick/retry/reset stage on `central_hotfixes`).
  - Missing `list_support_tickets`, `update_support_ticket`, `dispatch_ticket_to_hotfix`.
  - Missing `read_system_logs` (inspect `storage/logs/*.log`, `ai_cloud_worker_runs`, stuck `ai_tasks` / `central_hotfixes`).
  - Missing `run_health_diagnostics` (DB, queue backlog, stuck jobs, provider readiness).

---

## Execution Chunks
- **Chunk 1:** Codebase Audit & State Initialization — **COMPLETE ✅**
- **Chunk 2:** Unify All AI Agents & Hotfix Drafter on Friday's Smart Router — **COMPLETE ✅**
  - `src/Hotfix/ProviderAiClient.php`: routes `generatePatch()` through `ai_commander_models` (`CloudWorkerService::callLlmChat`) prioritizing `coding`/`reasoning` tiers with cross-provider failover (Groq/OpenAI/Gemini) and env fallback.
  - `src/Hotfix/HotfixService.php`: passes `$pdo` to `ProviderAiClient` and records the winning failover model in `central_hotfixes.model`.
  - `src/Services/CloudWorkerService.php`: treats empty LLM content as an error inside `callTaskLlmWithFailover()` so it fails over to the next healthy model.
  - `src/Database.php`: one-time idempotent migration (`agents_smart_router_v1` in `ai_cron_state`) sets `ai_agents.model = 'auto'`.
  - `public/dashboard.php` & `src/Services/AiWorkforceView.php`: added `Auto (Friday Smart Router — Groq / OpenAI / Gemini)` option in `#ai-agent-model` and `Model / Router` badge in the agent roster.
- **Chunk 3:** Fix AI Hotfix Drafting, Live Monitoring & Approval/Reset Controls — **COMPLETE ✅**
  - `src/Database.php`: idempotently added `current_step`, `activity_log_json`, and `ticket_id` to `central_hotfixes` (SQLite & MySQL).
  - `src/Hotfix/HotfixService.php`: added `appendActivity()` and `forceResetStage()`, and instrumented `draftFromError()` with step-by-step live logs (`init`, `source_prep`, `ai_request`, `diff_validate`, `diff_apply`, `safety_checks`, `package_sign`, `needs_review`/`failed`/`no_fix`).
  - `src/Hotfix/HotfixView.php` & `public/assets/js/spectraops-ui.js`: added live **Process monitor & activity log** (`#hf-monitor`) with 5s live DOM polling updates, plus **Force Reset Stage** (`hotfix_reset`) and **Retry / Regenerate Patch** controls.
  - `public/dashboard.php` & `public/api/v1/hotfix.php`: wired `hotfix_reset` and `action=reset`.
- **Chunk 4:** Connect Support Tickets to AI Hotfix — **COMPLETE ✅**
  - `src/Hotfix/HotfixService.php`: added `dispatchFromTicket()` (reuses active hotfix or creates/links `central_error_logs` + `central_hotfixes.ticket_id`, sets ticket `in_progress`, dispatches drafting) and `syncTicketStatus()` (syncs ticket to `resolved` on `shipped`, `in_progress` on rollout, `open` on `rejected`/`rolled_back`).
  - `src/Hotfix/HotfixView.php`: added `Source` (`Support Ticket` vs `Error`) badge in Hotfix queue and **Open support tickets** panel with one-click **Draft Hotfix from Ticket**.
  - `public/dashboard.php` & `public/api/v1/hotfix.php`: wired `hotfix_draft_ticket`, `action=draft_ticket`, and `Draft Hotfix` button on `?page=tickets`.
- **Chunk 5:** Grant Friday Full SpectraOps Self-Healing & Control Tools — **COMPLETE ✅**
  - `src/Services/CommanderToolRegistry.php`: expanded Friday to 66 tools by adding `read_system_logs`, `run_health_diagnostics` (with `auto_heal`), `retry_or_reset_hotfix`, `list_support_tickets`, `update_support_ticket`, and `dispatch_ticket_to_hotfix`, fixed `trigger_ai_hotfix_scan` to call `HotfixService::dispatchDraftWorker()`, and audited all new state-changing tools.
  - `src/Services/ExecutiveCommanderService.php`: updated Friday's system prompt with the expanded diagnostics, self-healing, ticket, and hotfix retry/reset capabilities.
- **Chunk 6:** Production Deployment — **COMPLETE ✅**
  - Final `php -l` syntax checks passed across all changed PHP files.
  - Committed and pushed to `origin/main` to trigger `.github/workflows/deploy.yml` FTP deployment to `spectraops.algaletech.com`.
  - **Delivered:** Unified Smart Router (Groq/OpenAI/Gemini failover + `Auto (Smart Router)` UI & one-time agent migration), live AI Hotfix Process Monitor & Activity Log (`#hf-monitor`) with `hotfix_reset` and stale-draft recovery, Support Tickets integrated into AI Hotfix (`dispatchFromTicket` + bidirectional `syncTicketStatus`), and Friday expanded to 66 audited admin/self-healing tools.


---

## Unified Resilience Backend Refactor (2026-12-29) — COMPLETE ✅

### New Migrations (Idempotent)
- `database/migrations/2026_12_unified_resilience.sql` (MySQL/MariaDB for `central_fleet_db`)
- `database/migrations/2026_12_unified_resilience_sqlite.sql` (SQLite)
- Tables added: `ai_api_keys`, `ai_provider_settings`, `ai_provider_health`, `ai_router_logs`, `friday_notifications`.
- Columns added idempotently via `src/Database.php`: `central_hotfixes` (`started_at`, `heartbeat_at`, `attempts`), `ai_tasks` (`heartbeat_at`, `attempts`).

### New Backend Services & Entrypoints
- `src/Services/ApiKeyVaultService.php` — AES-256-CBC encrypted multi-key vault (`gemini`, `groq`, `cerebras`, `openai`), masked previews, priority ordering, `testKey()`, audit logging.
- `src/Services/SmartRouterService.php` — Centralized LLM router with `CLOSED`/`OPEN`/`HALF_OPEN` circuit breaker, `429` RPM vs RPD cooldowns, `401/402/403` rotation + warning alerts, `5s` connect / `30s` request / `55s` deadline caps, `ai_router_logs`.
- `src/Services/WatchdogService.php` & `bin/watchdog.php` — Idempotent stuck-job recovery (`central_hotfixes` + `ai_tasks`), retry cap (`max_attempts = 3`), critical escalation notifications.
- `src/Services/ExecutivePulseService.php` — Cross-pillar snapshot (`pillar_1_core`, `pillar_2_hotfix`, `pillar_3_workforce`, `router_health`) injected into Friday's system prompt.
- `src/Services/FridayNotificationService.php` — Deduplicated dual notification engine (`browser,android`).
- `tests/test_unified_resilience.php` — CLI smoke test (8 passed, 0 failed).


### UI Endpoint Wiring (2026-12-29) — COMPLETE ✅
- `src/Services/AiWorkforceView.php`: Added `#so-vault-root`, `[data-pulse-summary]`, `[data-watchdog-run]`, `[data-notif-perm]`, and `[data-cmd-stop-audio]` inside `#dlg-cmd-models` using native classes (zero CSS/layout edits).
- `public/assets/js/spectraops-ui.js`: Wired `vault/list`, `vault/keys/add|toggle|delete|test`, `vault/providers/toggle`, `router/health`, `executive/pulse`, `watchdog/run`, `notifications` polling (30s + Browser `Notification` API + in-app toast Ack/Dismiss), and decoupled `SO.speakBritish` (`commander/tts` 8s AbortController + `speechSynthesis` `en-GB` fallback + `SO.stopAudio`).
- Verified: `node --check public/assets/js/spectraops-ui.js` (exit 0), `php -l src/Services/AiWorkforceView.php` (no errors).

---

## HTTP 404 Resolution, Full Vault Integration & Full-Page Friday Tools Vault (2026-12-31) — COMPLETE ✅

### 1. Exact Root Causes of HTTP `404` Errors Fixed
- **Subdomain Root & API Rewrite 404s (`.htaccess`, `public/.htaccess`, `public/api/ai/router.php`):**
  - Root `.htaccess` lacked rewrite rules for `^dashboard\.php$`, `^product_view\.php$`, `^assets/(.*)$`, and `^ai/(.*)$`, causing `https://spectraops.algaletech.com/dashboard.php` to return Apache **HTTP 404**.
  - `public/.htaccess` lacked `RewriteCond %{REQUEST_FILENAME} !-f` before `RewriteRule ^api/ai/(.*)$ api/ai/router.php?route=$1 [L,QSA]` and `^api/mobile/(.*)$`, re-matching direct `api/ai/router.php?route=...` requests; hardened both `.htaccess` files and normalized `$route` inside `public/api/ai/router.php`.
- **Upstream LLM Provider `404` Model IDs (`ApiKeyVaultService.php`, `SmartRouterService.php`, `Database.php`):**
  - **Cerebras `HTTP 404` (`model_not_found`):** `ApiKeyVaultService::DEFAULT_MODELS['cerebras']` referenced retired models `llama3.1-8b` and `llama-3.3-70b`. Updated to live verified Cerebras models (`fast => qwen-3.8-27b`, `primary => gpt-oss-120b`) and updated `SmartRouterService::modelMatchesProvider()`.
  - **Gemini `HTTP 404` (`model not found`):** `DEFAULT_MODELS['gemini']['primary']` and `ai_commander_models` referenced `gemini-3.8-pro`, `gemini-3.8-ultra`, `gemini-2.5-flash`, and `gemini-2.5-pro`, which return **HTTP 404** on Google's `v1beta/openai/chat/completions` endpoint (and `gemini-3.5-flash` timed out at 30s with 66 tools). Updated to verified low-latency `fast => gemini-3.1-flash-lite` and `primary => gemini-3.5-flash-lite` (~1.7s HTTP 200 with all 66 tools), added `SmartRouterService::RETIRED_404_MODELS` auto-remapping, and added idempotent DB migrations `models_fix_404_v1` + `policies_no_openrouter_v1` in `src/Database.php`.

### 2. Unified Vault + Smart Router Wiring Across All Systems
- **`src/Services/ApiKeyVaultService.php`:** Multi-secret AES-256-CBC decryption fallback (`APP_KEY` / `SPECTRA_VAULT_KEY` / `SPECTRA_WORKER_KEY` / legacy fallback secret), duplicate `.env` key deduplication, cross-provider `.env` paste guard on `OPENAI_API_KEY`, and hardened `testKey()` (`User-Agent: SpectraOps/1.0`, CA bundle fallback, JSON error extraction, circuit reset on 200 OK).
- **`src/Services/ExecutiveCommanderService.php`:** Wired `callLlm()` directly through `SmartRouterService::route()` so Friday uses uploaded `ai_api_keys` Vault keys across `gemini -> groq -> cerebras -> openai`.
- **`src/Services/CloudWorkerService.php`:** Wired `callTaskLlmWithFailover()` and `callLlmChat()` through `SmartRouterService` + `ApiKeyVaultService` with first-class `cerebras` support.
- **`src/Hotfix/ProviderAiClient.php`, `services/GeminiHotfixAgent.php`, `public/dashboard.php`, `src/Services/CloudVoiceService.php`:** Connected all AI Hotfix diagnosis/drafting and Groq Whisper STT lookups to `ApiKeyVaultService` / `SmartRouterService`.
- **Helper & Migration Scripts Fixed:** `debug_tables.php`, `migrate_vault.php`, `scratch/check_error.php`, `test_deletion_bug.php`, and `init_db.php` (zero syntax errors, driver-aware SQLite/MySQL queries, zero hardcoded plaintext keys).

### 3. Full-Page API Key Vault Inside Friday → Tools (`AiWorkforceView.php` & `spectraops-ui.js`)
- Relocated `#so-vault-root` out of the cramped `#dlg-cmd-models` modal into a full-width workspace (`#friday-tools-page`, `[data-friday-pane="tools"]`) inside Friday's **Tools** tab with `.seg` sub-navigation (`API Key Vault & Smart Router`, `Connected Apps & Channels`, `Tool Autonomy Matrix`) and `?tab=tools` deep-link support.
- Wired provider priority reordering (`POST vault/providers/order`), provider enable/disable (`POST vault/providers/toggle`), add/replace/toggle/delete/test key (`POST vault/keys/add|replace|toggle|delete|test`), live Circuit Breaker Health (`GET router/health`), recent Smart Router logs (`GET router/logs`), Executive Pulse (`GET executive/pulse`), Watchdog (`POST watchdog/run`), dual notifications (`GET notifications`, `POST notifications/ack|dismiss|test`), and decoupled AJAX Friday chat (`POST commander/chat`) + async `en-GB` voice (`commander/tts` + Stop/Reset Audio).

### 4. CLI & Google Chrome Verification Results
- **CLI Verification:**
  - `php -l` across all 18 touched PHP files: **0 syntax errors**.
  - `node --check public/assets/js/spectraops-ui.js`: **exit 0**.
  - `php tests/test_unified_resilience.php`: **13 Passed, 0 Failed**.
  - Live Vault `testKey()` pings: Gemini `#1` (`AQ.A...6Okg`) **200 OK (1452 ms)**, Groq `#3` (`gsk_...Zzz7`) **200 OK (700 ms)**, Cerebras `#2` (`csk-...9kfn`) **200 OK (584 ms)**.
  - Active OpenRouter runtime references: **0**.
- **Google Chrome Live Check (`http://localhost:8080/SPECTRAOPS/public/dashboard.php`):**
  - **19/19 HTTP 200**, **0 HTTP 404s**, **0 failed 4xx/5xx requests**, **0 Console JS errors**.
  - **Friday → Tools → API Key Vault & Smart Router** rendered full-page (`887px × 2102px`) with masked keys, priority controls, Circuit Breaker matrix, and Router logs; live **Test Key** returned `200 OK · 1653 ms (qwen-3.8-27b)`.
  - **Friday → Chat** returned immediate `HTTP 200` reply via `gemini/gemini-3.1-flash-lite`.
  - *(Note: Remote `https://spectraops.algaletech.com` is still serving the prior deployed commit until changes are committed and pushed to `origin/main`.)*

### 5. Production Release & Deployment (2026-12-31)
- Added one-time idempotent `.env` → `ai_api_keys` Vault seed (`vault_seed_env_keys_v1` in `src/Database.php`) so production `GROQ_API_KEY` automatically appears encrypted & masked alongside `gemini` and `cerebras` in `Friday → Tools → API Key Vault`.
- Hardened `.gitignore` to exclude all local CLI scratch/debug scripts, HTML dumps, and `.env` / SQLite files from production FTP sync.
- Committed verified source, `.htaccess`, migration, test, and `PROJECT_STATE.md` files to `origin/main` to trigger `.github/workflows/deploy.yml`.
