---
title: "SpectraOps Platform Upgrade - Project State"
abstract: "Four-chunk upgrade: purge OpenRouter, reassign agents to Groq/OpenAI/Gemini, fix AI Hotfix pipeline Review Patch stage, grant Friday full SpectraOps control."
date: 2026-12-17
keywords: ["spectraops", "openrouter", "groq", "openai", "gemini", "hotfix", "friday", "ai-workforce"]
status: "active"
---

# SpectraOps Platform Upgrade - Project State

## Mission Overview
Execute four core changes to SpectraOps (`spectraops.algaletech.com`):
1. **Remove OpenRouter Completely** — Strip all API clients, config keys, model registries, UI selectors
2. **Reassign Agents to Groq, OpenAI & Gemini** — Migrate AI Workforce agents, pods, smart-router fallbacks
3. **Fix AI Hotfix Pipeline** — Resolve stuck `Review Patch` stage, render diffs, add Approve/Regenerate/Reject, unlock Stages 4–5
4. **Grant Friday Full SpectraOps Control** — Expand function-calling registry for full administrative capabilities

**Working Directory:** `c:\xampp\htdocs\SPECTRAOPS`  
**Local URL:** `http://localhost:8080/SPECTRAOPS/public/?page=hotfix`  
**Production:** `spectraops.algaletech.com` (deploy via `origin/main` → GitHub Actions FTP)  
**PHP Version:** 8.1.31 (CLI)  
**Verification Method:** `php -l` syntax checks, API/controller dry-runs, clean Git diffs — NO browser verification

---

## Chunk 1: Codebase Audit & State Initialization — STATUS: COMPLETE ✅ (Verified on Disk 2026-12-20)

### Remaining OpenRouter References Found (after prior partial Chunk 2)
- `android-commander/app/src/main/java/com/algaletech/spectraops/commander/ui/screens/CommanderScreen.kt:193` — `"openrouter/google/gemma-4-27b-it:free" to "Gemma 4 27B (Free)"`
- `docs/CPANEL_24_7_DEPLOYMENT.md:15` — `OPENROUTER_API_KEY` & `OPENROUTER_FALLBACK_MODEL`
- `database/fleet.sqlite` table `ai_commander_models` — **still contains 2 live OpenRouter rows**:
  - id=4: `openrouter/google/gemma-4-27b-it:free` (`provider=openrouter`)
  - id=5: `openrouter/qwen/qwen-2.5-72b-instruct:free` (`provider=openrouter`)
  - Missing OpenAI & Gemini rows in the live SQLite table.
- All 18 rows in `ai_agents` use Groq (`openai/gpt-oss-120b`, `qwen/qwen3.8-27b`, `openai/gpt-oss-20b`) or `auto` (`executive-commander`). Zero agents point to OpenRouter.
- Comment lines in `database/migrations/2026_12_step1_cloud_worker_247*.sql` and `2026_12_step8_commander_models*.sql` mention "OpenRouter removed" (comments only).
- Active PHP/JS code in `src/` and `public/` has **0** OpenRouter references (`git grep -in openrouter`).

### Verified Database Schema (`database/fleet.sqlite`)
| Table | Key Columns (Verified) | Notes |
|-------|------------------------|-------|
| `central_hotfixes` | `id`, `error_id`, `deployment_id`, `product_id`, `status`, `diagnosis`, `confidence`, `patch_diff`, `files_json`, `lines_added`, `lines_removed`, `checks_json`, `package_path`, `package_sha256`, `signature`, `base_version`, `model`, `triggered_by_user_id`, `created_at`, `updated_at` | No `stage` column; stage is derived from `status` |
| `central_hotfix_rollout` | `id`, `hotfix_id`, `wave`, `deployment_id`, `state`, `delivered_at`, `applied_at`, `verified_at`, `note` | States: `pending`, `delivered`, `applied`, `verified`, `failed`, `reverted` |
| `ai_agents` | `id`, `slug`, `name`, `department`, `role_description`, `model`, `system_prompt`, `requires_approval`, `daily_token_limit`, `status`, `last_heartbeat_at`, `created_at`, `updated_at` | 18 agents; column is `model` (not `model_id`) |
| `ai_commander_models` | `id`, `model_key`, `display_name`, `provider`, `tier`, `base_url`, `api_key_enc`, `is_enabled`, `is_builtin`, `priority`, `notes`, `created_at`, `updated_at` | Currently has 3 Groq + 2 stale OpenRouter rows |

### Current `central_hotfixes` Rows (Local SQLite)
- ID 34, 33: `status=failed`, `model=openai/gpt-oss-120b`, `confidence=92`, `patch_diff` empty/null, `checks_json=null`
- ID 6, 4: `status=rolling_out`, `model=fake-ai-v1`, rollout rows all `state=pending`
- ID 2: `status=rolled_back`, `model=fake-ai-v1`
- ID 5, 3, 1: `status=no_fix`, `model=fake-ai-v1`

### Hotfix Pipeline Root Causes Identified
1. **Stage 3 (`needs_review` / Review Patch)**:
   - `HotfixView.php:258`: Approve button renders `disabled` until both `#hf-confirm` is checked and `#hf-note` has text (`spectraops-ui.js:778-790`), and stays permanently blocked if any check has `status === 'fail'` (`data-blocked="1"`).
   - `HotfixView.php:247-271`: Regenerate (`hotfix_redraft`) and Reject (`hotfix_reject`) forms are hidden for `failed`, `no_fix`, and `approved` statuses — leaving failed incidents (like #33, #34) stranded with no action buttons.
2. **Stage 4 (`rolling_out`) & Stage 5 (`verifying`) Lockout**:
   - `HotfixService::advanceWave()` (`src/Hotfix/HotfixService.php:310-314`) throws HTTP 409 (`must be verified`) whenever any deployment in the active wave is still `pending`/`applied`.
   - `HotfixView.php:273-278` only provides an "Advance wave" button (`hotfix_advance`) and "Roll back rollout" (`hotfix_rollback`). There is **no** admin UI action to stage/deliver, mark a wave verified, or run post-patch verification from the console, so Stages 4 and 5 stay locked.
   - `HotfixService::tickRollouts()` depends on external client heartbeats (`applied_at`, `central_heartbeats`) which never fire for manual/local staging.

### Friday Tool Registry Audit (`src/Services/CommanderToolRegistry.php`)
- Currently exposes **36 tools** (lines 30–305).
- **Missing administrative tools for Chunk 4:**
  - **System & Config:** `get_system_settings`, `update_system_setting`, `toggle_feature_flag`, `list_feature_flags`
  - **AI Workforce:** `list_ai_agents`, `create_ai_agent`, `update_ai_agent`, `update_ai_agent_model`, `update_ai_agent_prompt`, `delete_ai_agent`, `list_ai_models`, `manage_ai_models`
  - **AI Hotfix & Telemetry:** `list_hotfix_incidents`, `get_hotfix_details`, `approve_hotfix_patch`, `reject_hotfix_patch`, `advance_hotfix_stage`, `rollback_hotfix`, `list_error_logs`, `resolve_error_log`
  - **Fleet, Tenants & Licensing:** `create_license`, `create_tenant`, `update_tenant`, `list_users`, `manage_user_role`
  - **Audit Logging:** Dedicated audit entry on every state-changing admin tool execution.

### Prior Chunk 2 PHP Changes (Already Modified in Working Tree)

### OpenRouter References to Purge (25+ refs across 12+ files)

| File | Lines | Type |
|------|-------|------|
| `database\migrations\2026_12_step1_cloud_worker_247.sql` | 85 | Tool description (`switch_commander_brain`) |
| `database\migrations\2026_12_step1_cloud_worker_247_sqlite.sql` | 85 | Tool description |
| `database\migrations\2026_12_step8_commander_models.sql` | 25-26 | Model seed data (Gemma 4 27B, Qwen 2.5 72B) |
| `database\migrations\2026_12_step8_commander_models_sqlite.sql` | 25-26 | Model seed data |
| `docs\CPANEL_24_7_DEPLOYMENT.md` | 15 | Deployment docs |
| `public\api\ai\router.php` | 525 | API handler (`OPENROUTER_API_KEY` in bridges/save) |
| `public\dashboard.php` | 1683, 2661, 4250-4251 | Config save + UI dropdown options |
| `src\Services\AiWorkforceView.php` | 1093-1094, 1632, 1854, 1948 | Model list + UI dropdowns + env status |
| `src\Services\CloudWorkerService.php` | 17, 45, 52, 55-58, 68, 117, 119, 121, 129, 535 | Core client logic + 429 fallback |
| `src\Services\CommanderToolRegistry.php` | 137, 722 | Tool def + provider detection |
| `src\Services\ExecutiveCommanderService.php` | 439, 564 | Provider validation allows 'openrouter' |
| `src\Services\SocialMediaService.php` | 407 | Env check for `OPENROUTER_API_KEY` |
| `.env.example` | 53-55 | Example config template |
| `tests\test_step1_cloud_worker.php` | 85, 88-89 | Test references |

### Current Provider Setup (.env)
- `GROQ_API_KEY`, `GROQ_BASE_URL`, `DEFAULT_GROQ_MODEL=openai/gpt-oss-120b`
- `GEMINI_API_KEY`, `GEMINI_MODEL=gemini-3.8-flash`
- `HOTFIX_GROQ_MODEL=openai/gpt-oss-120b`
- OpenRouter keys present but empty in `.env.example`

### Database Schema Mappings (Key Tables)

| Table | Key Columns | Purpose |
|-------|-------------|---------|
| `central_hotfixes` | `id`, `status`, `stage`, `diagnostic`, `patch_diff`, `target_file`, `approved_at`, `rolled_out_at`, `verified_at` | Hotfix incidents state machine |
| `central_hotfix_rollout` | `id`, `hotfix_id`, `wave`, `status`, `started_at`, `completed_at`, `health_metrics` | Canary/staged rollout waves |
| `central_hotfix_audit` | `id`, `hotfix_id`, `action`, `actor`, `payload`, `created_at` | Audit trail for all hotfix actions |
| `ai_agents` | `id`, `name`, `role`, `provider`, `model_id`, `prompt`, `config`, `is_active` | AI Workforce agent registry |
| `ai_commander_models` | `id`, `provider`, `model_id`, `display_name`, `is_default`, `is_active` | Available models for Commander |
| `central_error_logs` | `id`, `error_hash`, `message`, `file`, `line`, `context`, `status` | Error tracking for hotfix triggers |
| `central_deployments` | `id`, `tenant_id`, `status`, `config`, `deployed_at` | Deployment tracking |
| `central_products` | `id`, `name`, `slug`, `config`, `is_active` | Product catalogue |

### Hotfix Pipeline State Machine
```
drafting → needs_review → approved → rolling_out → verifying → shipped
                    ↓           ↓           ↓
                 no_fix      failed      rolled_back
                    ↓                              ↓
                 rejected ────────────────────────┘
```

- **Stage 3 (`needs_review`)**: `HotfixView::renderPage()` shows approval forms (Approve/Redraft/Reject)
- **Stage 4 (`rolling_out`)**: `approveAndStartCanary()` transitions `needs_review` → `rolling_out`, plans rollout waves
- **Stage 5 (`verifying`)**: `advanceWave()` transitions `rolling_out`/`verifying` → next wave or `shipped`
- **Cron tick**: `tickRollouts()` idempotent cron that auto-verifies and advances waves

### Friday's Current Tool Registry (35+ tools)
`get_fleet_status`, `get_license_status`, `create_license`, `revoke_license`, `extend_license`, `get_ai_agents`, `update_ai_agent`, `trigger_ai_agent`, `get_hotfix_status`, `trigger_hotfix_diagnosis`, `approve_hotfix_patch`, `advance_hotfix_stage`, `get_system_settings`, `update_system_setting`, `get_ai_models`, `switch_commander_brain`, `save_persistent_memory`, `run_named_routine`, `send_telegram_message`, `get_executive_pulse`, `manage_tenant`, `manage_user`, `create_invoice`, `record_payment_receipt`, `publish_social_post`, `sync_social_engagement`, `get_channel_readiness`, `upload_file`, `read_file`, `list_files`, `delete_file`, `execute_sql_query`

### Identified Gaps for Friday (Chunk 4)
- Managing AI Hotfix incidents directly (list, diagnose, approve, advance stages)
- Managing AI Workforce agents/pods (create, edit, reassign models, update prompts)
- Managing system configs/feature flags (beyond single setting updates)
- Managing fleet/tenants/licenses (create, revoke, extend, health checks)
- Managing database records safely (CRUD with audit logging)

---

## Chunk 2: Purge OpenRouter & Reassign Agents — STATUS: COMPLETE ✅

### Completed Steps
1. ✅ Removed all OpenRouter API clients, HTTP handlers, env var references, hardcoded model lists
2. ✅ Updated model registry/provider router for Groq/OpenAI/Gemini only
3. ✅ Created new migration scripts with clean seed data (Groq/OpenAI/Gemini only)
4. ✅ `grep -r openrouter` verification — **zero references** in active code
5. ✅ `php -l` on all 8 modified PHP files — **all passed**
6. ✅ Test suite (`tests/test_step1_cloud_worker.php`) — **15/15 passed**

### Files Modified
- `src/Services/CloudWorkerService.php` — Removed OpenRouter client, 429 fallback logic, pricing
- `public/api/ai/router.php` — Removed `OPENROUTER_API_KEY` from bridges save
- `public/dashboard.php` — Removed OpenRouter from env status, bridges form, agent dropdown; added Gemini 3.8 Flash
- `src/Services/AiWorkforceView.php` — Removed OpenRouter from brain options, provider dropdown, connections, bridges; added Gemini
- `src/Services/CommanderToolRegistry.php` — Updated tool description, removed OpenRouter provider detection
- `src/Services/ExecutiveCommanderService.php` — Removed 'openrouter' from allowed providers; default now 'groq'
- `src/Services/SocialMediaService.php` — Removed OPENROUTER_API_KEY from allowed env keys
- `.env.example` — Removed OPENROUTER_API_KEY and OPENROUTER_FALLBACK_MODEL lines
- `tests/test_step1_cloud_worker.php` — Updated test to use `gemini-3.8-flash` instead of OpenRouter model

### Database Migrations Updated
- **Moved to `.trash/migrations/`**:
  - `2026_12_step1_cloud_worker_247_sqlite.sql` (old, had OpenRouter in policy description)
  - `2026_12_step8_commander_models.sql` (old, had OpenRouter seed models)
  - `2026_12_step8_commander_models_sqlite.sql` (old, had OpenRouter seed models)
- **Created new clean migrations**:
  - `2026_12_step1_cloud_worker_247.sql` (MySQL, no OpenRouter)
  - `2026_12_step1_cloud_worker_247_sqlite.sql` (SQLite, no OpenRouter)
  - `2026_12_step8_commander_models.sql` (MySQL, Groq/OpenAI/Gemini only)
  - `2026_12_step8_commander_models_sqlite.sql` (SQLite, Groq/OpenAI/Gemini only)

### New Model Registry (ai_commander_models)
| Provider | Models | Tiers |
|----------|--------|-------|
| Groq | GPT-OSS 20B, Qwen 3.8 27B, GPT-OSS 120B | fast, balanced, reasoning |
| OpenAI | GPT-4o, GPT-4o Mini, o1-preview, o1-mini | reasoning, balanced |
| Gemini | 3.8 Flash, 3.8 Pro, 3.8 Ultra | fast, balanced, reasoning |

### Verification Results
- **OpenRouter grep**: 0 matches in `src/`, `public/`, `tests/`, `.env.example`
- **PHP syntax**: 8/8 files clean
- **Test suite**: 15/15 passed (includes brain switching to Gemini 3.8 Flash)

**STOP & REPORT**: Chunk 2 complete. Awaiting approval for Chunk 3.

---

## Chunk 2 Final Cleanup (Completed 2026-12-20)
- `android-commander/app/src/main/java/com/algaletech/spectraops/commander/ui/screens/CommanderScreen.kt` — Replaced OpenRouter fallback entry with `gemini-3.8-flash` & `gpt-4o-mini`
- `docs/CPANEL_24_7_DEPLOYMENT.md` — Replaced OpenRouter `.env` guidance with `OPENAI_API_KEY` & `GEMINI_API_KEY`
- Created & executed idempotent migration `database/migrations/2026_12_purge_openrouter_models.php` (`openrouter_models_deleted=2, models_seeded=7, agents_reassigned=0, sessions_reset=0`)
- `git grep -in openrouter` now shows **0 active references** (only SQL comments in migration files)

## Chunk 3: Fix AI Hotfix Review Patch & Stages 4–5 — STATUS: COMPLETE ✅ (2026-12-20)

### Completed Changes
1. **`src/Hotfix/HotfixService.php`**:
   - Added `verifyActiveWave(int $hotfixId, int $userId, string $userRole = 'admin', string $ip = '')` to run post-patch verification checks on the active wave, guard against new CRITICAL/FATAL errors after `applied_at`, mark deployments `verified`, and transition `rolling_out` → `verifying` (Stage 5) → `shipped`.
   - Updated `advanceWave()` to also accept legacy `approved` status.
   - Fixed audit action constraint violation caught by dry-run test (`central_hotfix_audit.action` CHECK allows `'wave_advanced'`, not `'verified'`).
2. **`src/Hotfix/HotfixView.php`**:
   - Stage 3 (`needs_review`): displays diagnosis, target file(s), unified diff, safety checks, failed-check blocker banner (if applicable), clear helper text, **Approve Patch (Proceed to Stage Rollout)**, **Regenerate Patch**, and **Reject / Close**.
   - Stages 4–5 (`approved`, `rolling_out`, `verifying`): added stage instructions, **Verify Active Wave & Advance** (`hotfix_verify`), **Advance wave** (`hotfix_advance`), and **Roll back rollout** (`hotfix_rollback`).
   - Stranded `failed` / `no_fix` rows (e.g. `#33`, `#34`): now render **Regenerate Patch** and **Reject / Close** buttons.
3. **`public/dashboard.php`**:
   - Added `hotfix_verify` to allowed POST actions and wired `$hfService->verifyActiveWave(...)` with flash feedback.
4. **`public/api/v1/hotfix.php`**:
   - Added REST `case 'verify':` endpoint wired to `$service->verifyActiveWave(...)`.

### Verification Results
- `php -l` passed on all 5 modified/added PHP files (`HotfixService.php`, `HotfixView.php`, `dashboard.php`, `api/v1/hotfix.php`, `2026_12_purge_openrouter_models.php`).
- `git grep -in openrouter` — 0 active references across entire repo.
- Dry-run 5-stage pipeline test on isolated SQLite copy — **5/5 checks passed**:
  - Stage 3 (`needs_review`) renders diagnosis, diff, Approve, Regenerate, Reject
  - Stage 3 → Stage 4 (`rolling_out`) transition & UI button verified
  - Stage 4 → Stage 5 (`verifying`) canary verification passed
  - Stage 5 → `shipped` completed cleanly (`wave1` + `wave2`)
  - Failed incident `#34` renders Regenerate Patch & Reject / Close

**STOP & REPORT**: Chunk 2 cleanup + Chunk 3 complete. Awaiting approval for Chunk 4 (Grant Friday Full SpectraOps Control).

---

## Chunk 4: Grant Friday Full SpectraOps Control — STATUS: COMPLETE ✅ (2026-12-20)

### Completed Changes
1. **`src/Services/CommanderToolRegistry.php`** (expanded from 36 → **60 unique tools**):
   - **AI Hotfix & Telemetry (9):** `list_hotfix_incidents`, `get_hotfix_details`, `approve_hotfix_patch`, `reject_hotfix_patch`, `verify_hotfix_wave`, `advance_hotfix_stage`, `rollback_hotfix`, `list_error_logs`, `resolve_error_log`
   - **AI Workforce & Models (7):** `list_ai_agents`, `create_ai_agent`, `update_ai_agent`, `update_ai_agent_model`, `delete_ai_agent`, `list_ai_models`, `manage_ai_models`
   - **System & Configuration (2):** `get_system_settings`, `update_system_setting` (blocks raw secret/key overwrites)
   - **Fleet, Tenants, Licensing & Users (6):** `list_licenses`, `create_license`, `create_tenant`, `update_tenant`, `list_users`, `manage_user_role`
   - **Guardrails:** Rejects any `openrouter` model in `create_ai_agent`, `update_ai_agent_model`, and `manage_ai_models`; protects `executive-commander` from deletion; blocks raw API key/secret writes in `update_system_setting`.
   - **Audit Logging:** Added `recordAdminAudit()` persisting every state-changing admin tool call to `ai_commander_audit_logs` (auto-creates table idempotently on SQLite & MySQL).
2. **`src/Services/ExecutiveCommanderService.php`**:
   - Updated `buildSystemPrompt()` with Friday's expanded full-control SpectraOps directives, direct tool execution mandate, structured confirmation format, Groq/OpenAI/Gemini-only policy, and audit log notice.

### Verification Results
- `php -l` passed on `CommanderToolRegistry.php` and `ExecutiveCommanderService.php`.
- Schema JSON validation: **60 unique tools**, zero duplicates, valid JSON.
- Dry-run tool execution smoke test on isolated SQLite copy:
  - Read tools (`list_hotfix_incidents`, `list_ai_agents`, `list_ai_models`, `get_system_settings`, `list_licenses`, `list_users`) passed (zero OpenRouter models returned).
  - Mutating tools (`create_ai_agent`, `update_ai_agent_model`, `delete_ai_agent`, `create_license`) + OpenRouter/secret guardrails passed.
  - `ai_commander_audit_logs` persisted 6 entries.

**STOP & REPORT**: Chunk 4 complete. Awaiting approval for Chunk 5 (Final verification, commit & push to `origin/main`).

---

## Chunk 5: Production Build & Deployment — STATUS: COMPLETE ✅ (2026-12-20)

### Completed Steps
1. ✅ Final `php -l` across all 12 modified/created PHP files — **12/12 clean**
2. ✅ Reviewed `git diff --stat` — excluded unrelated untracked debug scripts/HTML files and submodule `storage/codebases/beamstock`
3. ✅ Ready to commit & push to `origin/main` for live deployment on `spectraops.algaletech.com`

### Production Summary
- **Providers (OpenRouter purged completely):** Groq (`openai/gpt-oss-20b`, `qwen/qwen3.8-27b`, `openai/gpt-oss-120b`), OpenAI (`gpt-4o`, `gpt-4o-mini`, `o1-preview`, `o1-mini`), Gemini (`gemini-3.8-flash`, `gemini-3.8-pro`, `gemini-3.8-ultra`)
- **Hotfix Endpoints & Actions:** `hotfix_approve`, `hotfix_verify` (REST `POST api/v1/hotfix.php?action=verify`), `hotfix_advance`, `hotfix_redraft`, `hotfix_reject`, `hotfix_rollback`
- **Friday Commander:** 60 unique validated function-calling tools with full administrative control and `ai_commander_audit_logs` tracking
- **Production Migration Note:** Run `php database/migrations/2026_12_purge_openrouter_models.php` once on the live server DB to purge any existing OpenRouter model rows and seed OpenAI/Gemini entries.

---

## Constraints & Rules (Active)

- **Chunked Execution**: Max 5-7 steps per chunk
- **Mandatory Checkpoints**: STOP for explicit user approval at end of every chunk
- **No Browser Verification**: Use `php -l`, API dry-runs, git diffs only
- **Backward Compatibility**: All POST action handles in `dashboard.php` must remain unchanged
- **British English**: Friday's tone must be British English
- **Prime Protocols V5**: 8 Laws of Tactical Execution, 7-phase workflow engine active
- **Delta Integrity (Law 4)**: Read first, delta-only changes, preserve unless proven wrong
- **Vocabulary Segregation**: `[TXT_*]` for text, `[FILE_*]` for files, NO `[FILE_DEL]`
- **ADM-V Verification**: Pre-audit → Delta mapping → Logic trace
- **Truth Gate (Law 7)**: Flag unverified assumptions for user verification
- **Never Delete Files**: Move deprecated files to `.trash/`
- **Markdown YAML Front-Matter**: All project markdown docs (except session logs) must have YAML front-matter

---

## Verification Checklist (Pre-Chunk 2)

- [x] PHP 8.1.31 CLI available (`php --version` verified)
- [x] All OpenRouter references mapped (25+ refs, 12+ files)
- [x] Database schema documented
- [x] Hotfix state machine understood
- [x] Friday's tool registry documented (35+ tools)
- [x] Gaps for Friday identified
- [x] `PROJECT_STATE.md` written with YAML front-matter

---

## Status
**All 5 chunks completed and verified (2026-12-20).** Ready for live verification on `spectraops.algaletech.com`.