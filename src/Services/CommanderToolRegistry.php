<?php
declare(strict_types=1);

namespace FleetHub\Services;

use PDO;
use RuntimeException;

require_once __DIR__ . '/AiWorkforceService.php';
require_once __DIR__ . '/AiDispatchService.php';
require_once __DIR__ . '/SocialMediaService.php';
require_once __DIR__ . '/CommanderFileService.php';
require_once dirname(__DIR__) . '/Hotfix/HotfixService.php';

use FleetHub\Hotfix\HotfixService;

/**
 * Executive Tool Registry exposing SpectraOps internal control-plane modules
 * and external connectors as Groq/OpenAI-compatible function-calling tools.
 */
class CommanderToolRegistry
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function getToolDefinitions(): array
    {
        return [
            $this->fn('get_executive_pulse', 'Get live executive KPIs across fleet deployments, licenses, pending approvals, open SDG/USD receivables, pending payment receipts, stalled projects, and today Groq token spend.', ['type' => 'object', 'properties' => (object)[]]),
            $this->fn('inspect_fleet_deployments', 'List registered client deployments, versions, heartbeat status, and recent error telemetry.', [
                'type' => 'object',
                'properties' => [
                    'limit' => ['type' => 'integer', 'description' => 'Max rows to return (default 15)'],
                ],
            ]),
            $this->fn('list_pending_approvals', 'List items currently awaiting human approval in ai_approvals.', [
                'type' => 'object',
                'properties' => [
                    'limit' => ['type' => 'integer', 'description' => 'Max rows to return (default 20)'],
                ],
            ]),
            $this->fn('query_finance_and_projects', 'Query invoices, Sudanese payment receipts, and client delivery projects.', [
                'type' => 'object',
                'properties' => [
                    'client_filter' => ['type' => 'string', 'description' => 'Optional client name or invoice/project code filter'],
                    'status_filter' => ['type' => 'string', 'description' => 'Optional status filter'],
                ],
            ]),
            $this->fn('recall_memory', 'Search persistent executive memory and the company knowledge base.', [
                'type' => 'object',
                'properties' => [
                    'query' => ['type' => 'string', 'description' => 'Keyword, client name, or entity_key to search'],
                ],
                'required' => ['query'],
            ]),
            $this->fn('delegate_to_agent', 'Queue a task for any of the 17 specialized Groq agents (speed-responder, proposal-writer, invoicer, payment-matcher, payment-reminder, ticket-router, follow-up-agent, content-manager, trend-researcher, copywriter, ad-writer, lead-capture, project-tracker, quality-check, sop-writer, onboarding-agent, morning-reporter).', [
                'type' => 'object',
                'properties' => [
                    'agent_slug' => ['type' => 'string', 'description' => 'Target agent slug'],
                    'payload'    => ['type' => 'object', 'description' => 'Structured input payload for the agent'],
                ],
                'required' => ['agent_slug', 'payload'],
            ]),
            $this->fn('save_persistent_memory', 'Store or update a durable business rule, client profile, deployment note, or executive directive in ai_persistent_memory.', [
                'type' => 'object',
                'properties' => [
                    'scope'      => ['type' => 'string', 'enum' => ['executive_directive', 'client_profile', 'deployment_note', 'business_fact']],
                    'category'   => ['type' => 'string', 'enum' => ['business_profile', 'products_pricing', 'operations_rules', 'communication_style', 'approvals_policy', 'contacts_channels']],
                    'entity_key' => ['type' => 'string', 'description' => 'Unique entity identifier e.g. ali_preferences or official_email'],
                    'summary'    => ['type' => 'string', 'description' => 'Concise durable memory summary'],
                    'importance' => ['type' => 'integer', 'description' => '1 (low) to 5 (critical)'],
                    'is_core'    => ['type' => 'boolean', 'description' => 'True for core business rules always injected into Friday'],
                ],
                'required' => ['entity_key', 'summary'],
            ]),
            $this->fn('update_persistent_memory', 'Update summary, category, core flag, or active status of an existing memory rule by memory_id or entity_key.', [
                'type' => 'object',
                'properties' => [
                    'memory_id'  => ['type' => 'integer'],
                    'entity_key' => ['type' => 'string'],
                    'summary'    => ['type' => 'string'],
                    'category'   => ['type' => 'string', 'enum' => ['business_profile', 'products_pricing', 'operations_rules', 'communication_style', 'approvals_policy', 'contacts_channels']],
                    'is_core'    => ['type' => 'boolean'],
                    'is_active'  => ['type' => 'boolean'],
                ],
            ]),
            $this->fn('delete_persistent_memory', 'Delete an outdated memory rule from ai_persistent_memory by memory_id or entity_key.', [
                'type' => 'object',
                'properties' => [
                    'memory_id'  => ['type' => 'integer'],
                    'entity_key' => ['type' => 'string'],
                ],
            ]),
            $this->fn('decide_approval_item', 'Approve or reject a pending ai_approvals item by ID.', [
                'type' => 'object',
                'properties' => [
                    'approval_id'    => ['type' => 'integer'],
                    'decision'       => ['type' => 'string', 'enum' => ['approved', 'rejected']],
                    'edited_content' => ['type' => 'string', 'description' => 'Optional edited draft content'],
                ],
                'required' => ['approval_id', 'decision'],
            ]),
            $this->fn('trigger_ai_hotfix_scan', 'Queue an AI Hotfix diagnostic scan for a reported error log ID.', [
                'type' => 'object',
                'properties' => [
                    'error_id' => ['type' => 'integer', 'description' => 'central_error_logs ID'],
                ],
                'required' => ['error_id'],
            ]),
            $this->fn('stage_ota_release', 'Stage a signed OTA release or hotfix rollout for a target client deployment (requires confirmation).', [
                'type' => 'object',
                'properties' => [
                    'deployment_id' => ['type' => 'integer'],
                    'version'       => ['type' => 'string'],
                    'notes'         => ['type' => 'string'],
                ],
                'required' => ['deployment_id', 'version'],
            ]),
            $this->fn('manage_client_license', 'Extend, suspend, or reactivate a SpectraOps client license (requires confirmation).', [
                'type' => 'object',
                'properties' => [
                    'license_id' => ['type' => 'integer'],
                    'action'     => ['type' => 'string', 'enum' => ['extend_365d', 'suspend', 'activate']],
                ],
                'required' => ['license_id', 'action'],
            ]),
            $this->fn('dispatch_external_webhook', 'Send an approved payload to an external integration webhook such as WordPress or SMTP (requires confirmation).', [
                'type' => 'object',
                'properties' => [
                    'target'  => ['type' => 'string', 'description' => 'Target channel e.g. wordpress_algaletech or smtp_email'],
                    'subject' => ['type' => 'string'],
                    'body'    => ['type' => 'string'],
                ],
                'required' => ['target', 'subject', 'body'],
            ]),
            $this->fn('switch_commander_brain', 'Switch Executive Commander active LLM model between Auto (Smart Router), Gemini (gemini-3.1-flash-lite, gemini-3.5-flash), Groq (openai/gpt-oss-120b, qwen/qwen3.8-27b, openai/gpt-oss-20b), Cerebras (gpt-oss-120b, qwen-3.8-27b), and OpenAI (gpt-4o-mini, gpt-4o).', [
                'type' => 'object',
                'properties' => [
                    'model' => ['type' => 'string', 'description' => 'Target model identifier or auto'],
                ],
                'required' => ['model'],
            ]),
            $this->fn('run_security_audit', 'Run a non-destructive defensive security audit (HTTPS, security headers, server banner leakage, sensitive path exposure) across company domains.', [
                'type' => 'object',
                'properties' => [
                    'targets' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Optional list of domains (default: algaletech.com, spectraops.algaletech.com, prismedu.algaletech.com)'],
                ],
            ]),
            $this->fn('create_scheduled_workflow', 'Create or toggle a persistent 24/7 recurring natural-language workflow executed by the cloud worker.', [
                'type' => 'object',
                'properties' => [
                    'name'               => ['type' => 'string'],
                    'instruction_prompt' => ['type' => 'string'],
                    'schedule_type'      => ['type' => 'string', 'enum' => ['hourly', 'daily', 'weekly', 'interval_hours']],
                    'run_time_cat'       => ['type' => 'string', 'description' => 'HH:MM in CAT (UTC+2), default 09:00'],
                    'day_of_week'        => ['type' => 'integer', 'description' => '0 (Sun) to 6 (Sat) for weekly schedules'],
                    'interval_hours'     => ['type' => 'integer', 'description' => 'Hours interval when schedule_type=interval_hours'],
                    'requires_approval'  => ['type' => 'boolean'],
                ],
                'required' => ['name', 'instruction_prompt'],
            ]),
            $this->fn('run_named_routine', 'Execute a saved multi-step named routine by slug or trigger phrase, or save a new routine when save_new=true.', [
                'type' => 'object',
                'properties' => [
                    'slug_or_phrase'  => ['type' => 'string', 'description' => 'Routine slug or EN/AR trigger phrase'],
                    'save_new'        => ['type' => 'boolean', 'description' => 'Set true to create/update a routine'],
                    'title'           => ['type' => 'string'],
                    'trigger_phrases' => ['type' => 'string'],
                    'steps'           => ['type' => 'array', 'items' => ['type' => 'object']],
                ],
                'required' => ['slug_or_phrase'],
            ]),
            $this->fn('check_corporate_inbox', 'Fetch and summarize recent unread emails from info@algaletech.com via IMAP when configured.', [
                'type' => 'object',
                'properties' => [
                    'limit' => ['type' => 'integer', 'description' => 'Max unread emails to fetch (default 10)'],
                ],
            ]),
            $this->fn('draft_corporate_email', 'Queue an outbound email draft from info@algaletech.com into ai_approvals for founder sign-off.', [
                'type' => 'object',
                'properties' => [
                    'to'      => ['type' => 'string'],
                    'subject' => ['type' => 'string'],
                    'body'    => ['type' => 'string'],
                ],
                'required' => ['to', 'subject', 'body'],
            ]),
            $this->fn('call_external_connector', 'Dispatch an authenticated action to a configured external connector (composio_bridge or wordpress_wpvibe).', [
                'type' => 'object',
                'properties' => [
                    'provider' => ['type' => 'string', 'enum' => ['composio_bridge', 'wordpress_wpvibe']],
                    'action'   => ['type' => 'string'],
                    'payload'  => ['type' => 'object'],
                ],
                'required' => ['provider', 'action'],
            ]),
            $this->fn('publish_social_post', 'Publish a bilingual or EN/AR post immediately to a connected company social media account (facebook, instagram, linkedin, x, whatsapp, telegram, youtube).', [
                'type' => 'object',
                'properties' => [
                    'platform'   => ['type' => 'string', 'enum' => ['facebook', 'instagram', 'linkedin', 'x', 'whatsapp', 'telegram', 'youtube']],
                    'caption'    => ['type' => 'string'],
                    'media_url'  => ['type' => 'string', 'description' => 'Public HTTPS image URL (required for Instagram)'],
                    'language'   => ['type' => 'string', 'enum' => ['en', 'ar', 'bilingual']],
                    'account_id' => ['type' => 'integer'],
                ],
                'required' => ['platform', 'caption'],
            ]),
            $this->fn('schedule_social_campaign', 'Schedule a social media post for automated 24/7 cloud publishing at a future UTC datetime.', [
                'type' => 'object',
                'properties' => [
                    'platform'      => ['type' => 'string', 'enum' => ['facebook', 'instagram', 'linkedin', 'x', 'whatsapp', 'telegram', 'youtube']],
                    'caption'       => ['type' => 'string'],
                    'scheduled_for' => ['type' => 'string', 'description' => 'YYYY-MM-DD HH:MM:SS UTC'],
                    'media_url'     => ['type' => 'string'],
                    'language'      => ['type' => 'string', 'enum' => ['en', 'ar', 'bilingual']],
                ],
                'required' => ['platform', 'caption', 'scheduled_for'],
            ]),
            $this->fn('get_channel_readiness', 'Check connection status and missing credentials for info@algaletech.com (IMAP/SMTP/cPanel) and all social channels (FB, IG, LinkedIn, X, WhatsApp, Telegram, YouTube).', ['type' => 'object', 'properties' => (object)[]]),
            $this->fn('sync_social_engagement', 'Sync post likes/comments and optionally ingest social inquiries into ai_marketing_leads.', [
                'type' => 'object',
                'properties' => [
                    'account_id' => ['type' => 'integer'],
                ],
            ]),
            $this->fn('list_uploaded_files', 'List uploaded and rearranged files in the Commander cloud vault (ai_commander_files).', [
                'type' => 'object',
                'properties' => [
                    'folder' => ['type' => 'string', 'description' => 'Optional logical_folder filter'],
                    'limit'  => ['type' => 'integer'],
                ],
            ]),
            $this->fn('rearrange_commander_files', 'Reorganize, group, or rename uploaded files into structured cloud folders under storage/commander_organized/.', [
                'type' => 'object',
                'properties' => [
                    'file_ids'       => ['type' => 'array', 'items' => ['type' => 'integer']],
                    'target_folder'  => ['type' => 'string'],
                    'rename_pattern' => ['type' => 'string', 'description' => 'Optional pattern e.g. {date}_{slug}_{id}.{ext}'],
                    'notes'          => ['type' => 'string'],
                ],
                'required' => ['file_ids', 'target_folder'],
            ]),
            $this->fn('export_transformed_file', 'Generate and export a transformed CSV, JSON, Markdown, or TXT artifact into the Commander cloud vault.', [
                'type' => 'object',
                'properties' => [
                    'filename' => ['type' => 'string'],
                    'content'  => ['type' => 'string'],
                    'folder'   => ['type' => 'string'],
                ],
                'required' => ['filename', 'content'],
            ]),
            $this->fn('delete_paired_device', 'Permanently delete a paired mobile device by device_id or all revoked devices.', [
                'type' => 'object',
                'properties' => [
                    'device_id'   => ['type' => 'integer'],
                    'all_revoked' => ['type' => 'boolean'],
                ],
            ]),
            $this->fn('delete_ticket', 'Permanently delete a support ticket by ticket_id or all resolved/closed tickets.', [
                'type' => 'object',
                'properties' => [
                    'ticket_id'    => ['type' => 'integer'],
                    'all_resolved' => ['type' => 'boolean'],
                ],
            ]),
            $this->fn('delete_error_log', 'Permanently delete a fleet error log by error_id or all resolved error logs.', [
                'type' => 'object',
                'properties' => [
                    'error_id'     => ['type' => 'integer'],
                    'all_resolved' => ['type' => 'boolean'],
                ],
            ]),
            $this->fn('delete_fleet_deployment', 'Permanently delete a fleet deployment by deployment_id.', [
                'type' => 'object',
                'properties' => ['deployment_id' => ['type' => 'integer']],
                'required' => ['deployment_id'],
            ]),
            $this->fn('delete_license_or_order', 'Permanently delete a license (central_licenses) or store order (central_store_orders) by id.', [
                'type' => 'object',
                'properties' => [
                    'type' => ['type' => 'string', 'enum' => ['license', 'order']],
                    'id'   => ['type' => 'integer'],
                ],
                'required' => ['type', 'id'],
            ]),
            $this->fn('delete_connection_channel', 'Permanently delete a social/integration channel record by account_id.', [
                'type' => 'object',
                'properties' => ['account_id' => ['type' => 'integer']],
                'required' => ['account_id'],
            ]),
            $this->fn('purge_stale_records', 'Bulk-clean stale records across revoked_devices, resolved_tickets, resolved_errors, and acknowledged_alerts.', [
                'type' => 'object',
                'properties' => [
                    'targets' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['revoked_devices', 'resolved_tickets', 'resolved_errors', 'acknowledged_alerts']]],
                ],
            ]),
            $this->fn('search_internet', 'Search the live internet for up-to-date facts, documentation, news, or technical references.', [
                'type' => 'object',
                'properties' => [
                    'query' => ['type' => 'string', 'description' => 'Search query string.'],
                ],
                'required' => ['query'],
            ]),
            // ---- AI Hotfix & Telemetry Control ----
            $this->fn('list_hotfix_incidents', 'List AI Hotfix incidents with status, confidence, model, target file, and error summary.', [
                'type' => 'object',
                'properties' => [
                    'status' => ['type' => 'string', 'description' => 'Optional status filter (drafting, needs_review, rolling_out, verifying, shipped, failed, no_fix, rejected, rolled_back)'],
                    'limit'  => ['type' => 'integer', 'description' => 'Max rows to return (default 20)'],
                ],
            ]),
            $this->fn('get_hotfix_details', 'Inspect a single AI Hotfix incident in full, including diagnosis, patch_diff, safety checks, and rollout waves.', [
                'type' => 'object',
                'properties' => [
                    'hotfix_id' => ['type' => 'integer', 'description' => 'central_hotfixes ID'],
                ],
                'required' => ['hotfix_id'],
            ]),
            $this->fn('approve_hotfix_patch', 'Approve a needs_review AI Hotfix patch and start canary Stage 4 rollout (audited).', [
                'type' => 'object',
                'properties' => [
                    'hotfix_id' => ['type' => 'integer'],
                    'note'      => ['type' => 'string', 'description' => 'Audit note explaining approval'],
                ],
                'required' => ['hotfix_id', 'note'],
            ]),
            $this->fn('reject_hotfix_patch', 'Reject or close an AI Hotfix incident with an audit note.', [
                'type' => 'object',
                'properties' => [
                    'hotfix_id' => ['type' => 'integer'],
                    'note'      => ['type' => 'string'],
                ],
                'required' => ['hotfix_id'],
            ]),
            $this->fn('verify_hotfix_wave', 'Run post-patch health verification on the active rollout wave (advances Stage 4 -> Stage 5 -> shipped).', [
                'type' => 'object',
                'properties' => [
                    'hotfix_id' => ['type' => 'integer'],
                ],
                'required' => ['hotfix_id'],
            ]),
            $this->fn('advance_hotfix_stage', 'Advance a verified AI Hotfix rollout to the next wave or mark it shipped.', [
                'type' => 'object',
                'properties' => [
                    'hotfix_id' => ['type' => 'integer'],
                ],
                'required' => ['hotfix_id'],
            ]),
            $this->fn('rollback_hotfix', 'Roll back an active AI Hotfix rollout and revert all wave targets.', [
                'type' => 'object',
                'properties' => [
                    'hotfix_id' => ['type' => 'integer'],
                    'note'      => ['type' => 'string'],
                ],
                'required' => ['hotfix_id'],
            ]),
            $this->fn('list_error_logs', 'List fleet error telemetry logs from central_error_logs.', [
                'type' => 'object',
                'properties' => [
                    'unresolved_only' => ['type' => 'boolean', 'description' => 'Filter to unresolved errors only (default true)'],
                    'limit'           => ['type' => 'integer', 'description' => 'Max rows to return (default 20)'],
                ],
            ]),
            $this->fn('resolve_error_log', 'Mark one or more fleet error logs as resolved (audited).', [
                'type' => 'object',
                'properties' => [
                    'error_id'    => ['type' => 'integer'],
                    'resolved_by' => ['type' => 'string', 'description' => 'Version or reason string'],
                ],
                'required' => ['error_id'],
            ]),
            // ---- AI Workforce & Model Registry Control ----
            $this->fn('list_ai_agents', 'List all AI Workforce agents, their departments, assigned models, token limits, and status.', [
                'type' => 'object',
                'properties' => [
                    'department' => ['type' => 'string', 'description' => 'Optional department filter'],
                ],
            ]),
            $this->fn('create_ai_agent', 'Create a new AI Workforce agent using Groq, OpenAI, or Gemini models (audited).', [
                'type' => 'object',
                'properties' => [
                    'slug'              => ['type' => 'string'],
                    'name'              => ['type' => 'string'],
                    'department'        => ['type' => 'string'],
                    'role_description'  => ['type' => 'string'],
                    'model'             => ['type' => 'string', 'description' => 'Groq, OpenAI, Gemini model key or auto'],
                    'system_prompt'     => ['type' => 'string'],
                    'requires_approval' => ['type' => 'boolean'],
                    'daily_token_limit' => ['type' => 'integer'],
                ],
                'required' => ['slug', 'name', 'department'],
            ]),
            $this->fn('update_ai_agent', 'Update an AI Workforce agent name, role, department, system prompt, approval flag, status, or token limit (audited).', [
                'type' => 'object',
                'properties' => [
                    'slug'              => ['type' => 'string'],
                    'name'              => ['type' => 'string'],
                    'department'        => ['type' => 'string'],
                    'role_description'  => ['type' => 'string'],
                    'system_prompt'     => ['type' => 'string'],
                    'requires_approval' => ['type' => 'boolean'],
                    'daily_token_limit' => ['type' => 'integer'],
                    'status'            => ['type' => 'string', 'enum' => ['active', 'paused', 'disabled']],
                ],
                'required' => ['slug'],
            ]),
            $this->fn('update_ai_agent_model', 'Reassign an AI Workforce agent (or all agents in a department) to a Groq, OpenAI, or Gemini model (audited).', [
                'type' => 'object',
                'properties' => [
                    'slug'       => ['type' => 'string', 'description' => 'Agent slug (omit if updating whole department)'],
                    'department' => ['type' => 'string', 'description' => 'Optional department to update in bulk'],
                    'model'      => ['type' => 'string', 'description' => 'Target model key (Groq/OpenAI/Gemini or auto)'],
                ],
                'required' => ['model'],
            ]),
            $this->fn('delete_ai_agent', 'Delete a non-commander AI Workforce agent by slug (audited).', [
                'type' => 'object',
                'properties' => [
                    'slug' => ['type' => 'string'],
                ],
                'required' => ['slug'],
            ]),
            $this->fn('list_ai_models', 'List all configured LLM models in ai_commander_models (Groq, OpenAI, Gemini).', [
                'type' => 'object',
                'properties' => [
                    'enabled_only' => ['type' => 'boolean'],
                ],
            ]),
            $this->fn('manage_ai_models', 'Add, enable/disable, or delete a model entry in ai_commander_models (Groq/Cerebras/OpenAI/Gemini only, audited).', [
                'type' => 'object',
                'properties' => [
                    'action'       => ['type' => 'string', 'enum' => ['add', 'enable', 'disable', 'delete']],
                    'model_key'    => ['type' => 'string'],
                    'display_name' => ['type' => 'string'],
                    'provider'     => ['type' => 'string', 'enum' => ['groq', 'cerebras', 'openai', 'gemini']],
                    'tier'         => ['type' => 'string', 'enum' => ['fast', 'balanced', 'reasoning', 'coding']],
                    'priority'     => ['type' => 'integer'],
                ],
                'required' => ['action', 'model_key'],
            ]),
            // ---- System & Configuration ----
            $this->fn('get_system_settings', 'Read SpectraOps runtime configuration, active LLM brain, provider key readiness, and feature flag rules.', [
                'type' => 'object',
                'properties' => [
                    'key' => ['type' => 'string', 'description' => 'Optional setting key filter'],
                ],
            ]),
            $this->fn('update_system_setting', 'Store or update a SpectraOps system setting or feature flag (audited; refuses raw API key overwrites).', [
                'type' => 'object',
                'properties' => [
                    'setting_key' => ['type' => 'string'],
                    'value'       => ['type' => 'string'],
                    'description' => ['type' => 'string'],
                ],
                'required' => ['setting_key', 'value'],
            ]),
            // ---- Fleet, Tenants, Licensing & Users ----
            $this->fn('list_licenses', 'List client software licenses from central_licenses.', [
                'type' => 'object',
                'properties' => [
                    'status' => ['type' => 'string', 'description' => 'Optional status filter'],
                    'limit'  => ['type' => 'integer'],
                ],
            ]),
            $this->fn('create_license', 'Generate and persist a new SpectraOps client license key in central_licenses (audited).', [
                'type' => 'object',
                'properties' => [
                    'product_id'   => ['type' => 'integer', 'description' => 'central_products ID (default 1)'],
                    'client_name'  => ['type' => 'string'],
                    'client_email' => ['type' => 'string'],
                    'license_type' => ['type' => 'string', 'description' => 'standard, enterprise, trial (default standard)'],
                    'max_seats'    => ['type' => 'integer', 'description' => 'Seat limit (default 5)'],
                    'days_valid'   => ['type' => 'integer', 'description' => 'Validity duration in days (default 365)'],
                ],
                'required' => ['client_name'],
            ]),
            $this->fn('create_tenant', 'Register a new client deployment/tenant in central_deployments (audited).', [
                'type' => 'object',
                'properties' => [
                    'product_id'        => ['type' => 'integer', 'description' => 'central_products ID (default 1)'],
                    'client_name'       => ['type' => 'string'],
                    'deployment_domain' => ['type' => 'string'],
                    'environment'       => ['type' => 'string', 'enum' => ['production', 'staging', 'development']],
                    'current_version'   => ['type' => 'string'],
                ],
                'required' => ['client_name', 'deployment_domain'],
            ]),
            $this->fn('update_tenant', 'Update a client deployment/tenant name, domain, environment, version, or status (audited).', [
                'type' => 'object',
                'properties' => [
                    'deployment_id'     => ['type' => 'integer'],
                    'client_name'       => ['type' => 'string'],
                    'deployment_domain' => ['type' => 'string'],
                    'environment'       => ['type' => 'string'],
                    'current_version'   => ['type' => 'string'],
                    'status'            => ['type' => 'string'],
                    'is_active'         => ['type' => 'boolean'],
                ],
                'required' => ['deployment_id'],
            ]),
            $this->fn('list_users', 'List SpectraOps dashboard users (excluding password hashes).', [
                'type' => 'object',
                'properties' => [
                    'limit' => ['type' => 'integer'],
                ],
            ]),
            $this->fn('manage_user_role', 'Update a SpectraOps dashboard user role between admin, operator, and viewer (audited).', [
                'type' => 'object',
                'properties' => [
                    'user_id' => ['type' => 'integer'],
                    'role'    => ['type' => 'string', 'enum' => ['admin', 'operator', 'viewer']],
                ],
                'required' => ['user_id', 'role'],
            ]),
            // ---- Self-Healing Diagnostics, Logs & Support Ticket Control ----
            $this->fn('read_system_logs', 'Read SpectraOps logs (storage/logs/*.log), recent ai_cloud_worker_runs, stuck ai_tasks, and stalled central_hotfixes.', [
                'type' => 'object',
                'properties' => [
                    'log_file' => ['type' => 'string', 'description' => 'Optional filename inside storage/logs/ (e.g. ai_dispatch.log)'],
                    'lines'    => ['type' => 'integer', 'description' => 'Tail line count (default 40, max 120)'],
                ],
            ]),
            $this->fn('run_health_diagnostics', 'Run SpectraOps health check (DB connectivity, stuck drafting hotfixes, failed/queued ai_tasks, open errors, LLM provider key readiness). Set auto_heal=true to re-queue 429 tasks and recover stale drafting hotfixes (audited).', [
                'type' => 'object',
                'properties' => [
                    'auto_heal' => ['type' => 'boolean', 'description' => 'Automatically re-queue HTTP 429 tasks and recover stale drafting hotfixes'],
                ],
            ]),
            $this->fn('retry_or_reset_hotfix', 'Retry drafting or force-reset a stuck/failed AI Hotfix run (audited).', [
                'type' => 'object',
                'properties' => [
                    'hotfix_id'     => ['type' => 'integer'],
                    'mode'          => ['type' => 'string', 'enum' => ['retry', 'reset'], 'description' => 'retry re-runs drafting; reset changes stage status'],
                    'target_status' => ['type' => 'string', 'enum' => ['needs_review', 'failed', 'rejected'], 'description' => 'Optional target status when mode=reset'],
                    'note'          => ['type' => 'string'],
                ],
                'required' => ['hotfix_id', 'mode'],
            ]),
            $this->fn('list_support_tickets', 'List client support tickets from central_support_tickets.', [
                'type' => 'object',
                'properties' => [
                    'status' => ['type' => 'string', 'enum' => ['open', 'in_progress', 'resolved', 'closed']],
                    'limit'  => ['type' => 'integer'],
                ],
            ]),
            $this->fn('update_support_ticket', 'Update the status of a support ticket in central_support_tickets (audited).', [
                'type' => 'object',
                'properties' => [
                    'ticket_id' => ['type' => 'integer'],
                    'status'    => ['type' => 'string', 'enum' => ['open', 'in_progress', 'resolved', 'closed']],
                ],
                'required' => ['ticket_id', 'status'],
            ]),
            $this->fn('dispatch_ticket_to_hotfix', 'Dispatch an open/in_progress support ticket directly into the AI Hotfix drafting pipeline (audited).', [
                'type' => 'object',
                'properties' => [
                    'ticket_id' => ['type' => 'integer'],
                ],
                'required' => ['ticket_id'],
            ]),
        ];
    }

    public function getPolicy(string $toolName): string
    {
        try {
            $st = $this->pdo->prepare("SELECT autonomy_mode FROM ai_commander_policies WHERE tool_name = ? LIMIT 1");
            $st->execute([$toolName]);
            $mode = (string)($st->fetchColumn() ?: 'auto_execute');
            return in_array($mode, ['auto_execute', 'require_confirm', 'disabled'], true) ? $mode : 'auto_execute';
        } catch (\Throwable) {
            return 'auto_execute';
        }
    }

    public function executeTool(string $toolName, array $args, int $sessionId = 0, int $userId = 1): array
    {
        $result = match ($toolName) {
            'get_executive_pulse'       => $this->getExecutivePulse(),
            'inspect_fleet_deployments' => $this->inspectFleetDeployments((int)($args['limit'] ?? 15)),
            'list_pending_approvals'    => $this->listPendingApprovals((int)($args['limit'] ?? 20)),
            'query_finance_and_projects'=> $this->queryFinanceAndProjects($args),
            'recall_memory'             => $this->recallMemory((string)($args['query'] ?? '')),
            'delegate_to_agent'         => $this->delegateToAgent($args),
            'save_persistent_memory'    => $this->savePersistentMemory($args, $sessionId),
            'update_persistent_memory'  => $this->updatePersistentMemory($args),
            'delete_persistent_memory'  => $this->deletePersistentMemory($args),
            'decide_approval_item'      => $this->decideApprovalItem($args, $userId),
            'trigger_ai_hotfix_scan'    => $this->triggerAiHotfixScan((int)($args['error_id'] ?? 0)),
            'stage_ota_release'         => $this->stageOtaRelease($args),
            'manage_client_license'     => $this->manageClientLicense($args),
            'dispatch_external_webhook' => $this->dispatchExternalWebhook($args),
            'switch_commander_brain'    => $this->switchCommanderBrain((string)($args['model'] ?? '')),
            'run_security_audit'        => $this->runSecurityAudit(is_array($args['targets'] ?? null) ? $args['targets'] : []),
            'create_scheduled_workflow' => $this->createScheduledWorkflow($args),
            'run_named_routine'         => $this->runNamedRoutine($args, $sessionId, $userId),
            'check_corporate_inbox'     => $this->checkCorporateInbox((int)($args['limit'] ?? 10)),
            'draft_corporate_email'     => $this->draftCorporateEmail($args),
            'call_external_connector'   => $this->callExternalConnector($args),
            'publish_social_post'       => (new SocialMediaService($this->pdo))->createOrPublishPost(array_merge($args, ['publish_now' => true])),
            'schedule_social_campaign'  => (new SocialMediaService($this->pdo))->createOrPublishPost(array_merge($args, ['publish_now' => false])),
            'get_channel_readiness'     => (new SocialMediaService($this->pdo))->getChannelReadiness(),
            'sync_social_engagement'    => (new SocialMediaService($this->pdo))->syncEngagement(isset($args['account_id']) ? (int)$args['account_id'] : null),
            'list_uploaded_files'       => ['ok' => true, 'files' => (new CommanderFileService($this->pdo))->listFiles((int)($args['limit'] ?? 40), isset($args['folder']) ? (string)$args['folder'] : null)],
            'rearrange_commander_files' => (new CommanderFileService($this->pdo))->rearrangeFiles(is_array($args['file_ids'] ?? null) ? $args['file_ids'] : [], (string)($args['target_folder'] ?? 'organized'), (string)($args['rename_pattern'] ?? ''), isset($args['notes']) ? (string)$args['notes'] : null),
            'export_transformed_file'   => (new CommanderFileService($this->pdo))->exportTransformedArtifact((string)($args['filename'] ?? 'export.txt'), (string)($args['content'] ?? ''), (string)($args['folder'] ?? 'exports')),
            'delete_paired_device'      => $this->deletePairedDevice($args),
            'delete_ticket'             => $this->deleteTicketRecord($args),
            'delete_error_log'          => $this->deleteErrorLogRecord($args),
            'delete_fleet_deployment'   => $this->deleteFleetDeployment((int)($args['deployment_id'] ?? 0)),
            'delete_license_or_order'   => $this->deleteLicenseOrOrder((string)($args['type'] ?? 'license'), (int)($args['id'] ?? 0)),
            'delete_connection_channel' => $this->deleteConnectionChannel((int)($args['account_id'] ?? 0)),
            'purge_stale_records'       => $this->purgeStaleRecords(is_array($args['targets'] ?? null) ? $args['targets'] : []),
            'search_internet'           => $this->searchInternet((string)($args['query'] ?? '')),
            // New full-control SpectraOps tools
            'list_hotfix_incidents'     => $this->listHotfixIncidents($args),
            'get_hotfix_details'        => $this->getHotfixDetails((int)($args['hotfix_id'] ?? 0)),
            'approve_hotfix_patch'      => $this->approveHotfixPatch((int)($args['hotfix_id'] ?? 0), (string)($args['note'] ?? ''), $userId),
            'reject_hotfix_patch'       => $this->rejectHotfixPatch((int)($args['hotfix_id'] ?? 0), (string)($args['note'] ?? ''), $userId),
            'verify_hotfix_wave'        => $this->verifyHotfixWave((int)($args['hotfix_id'] ?? 0), $userId),
            'advance_hotfix_stage'      => $this->advanceHotfixStage((int)($args['hotfix_id'] ?? 0), $userId),
            'rollback_hotfix'           => $this->rollbackHotfix((int)($args['hotfix_id'] ?? 0), (string)($args['note'] ?? 'Rolled back by Friday'), $userId),
            'list_error_logs'           => $this->listErrorLogs($args),
            'resolve_error_log'         => $this->resolveErrorLog((int)($args['error_id'] ?? 0), (string)($args['resolved_by'] ?? 'Friday')),
            'list_ai_agents'            => $this->listAiAgents(isset($args['department']) ? (string)$args['department'] : null),
            'create_ai_agent'           => $this->createAiAgent($args),
            'update_ai_agent'           => $this->updateAiAgent($args),
            'update_ai_agent_model'     => $this->updateAiAgentModel($args),
            'delete_ai_agent'           => $this->deleteAiAgent((string)($args['slug'] ?? '')),
            'list_ai_models'            => $this->listAiModels(!empty($args['enabled_only'])),
            'manage_ai_models'          => $this->manageAiModels($args),
            'get_system_settings'       => $this->getSystemSettings(isset($args['key']) ? (string)$args['key'] : null),
            'update_system_setting'     => $this->updateSystemSetting($args),
            'list_licenses'             => $this->listLicenses($args),
            'create_license'            => $this->createLicense($args),
            'create_tenant'             => $this->createTenant($args),
            'update_tenant'             => $this->updateTenant($args),
            'list_users'                => $this->listUsers((int)($args['limit'] ?? 30)),
            'manage_user_role'          => $this->manageUserRole((int)($args['user_id'] ?? 0), (string)($args['role'] ?? '')),
            'read_system_logs'          => $this->readSystemLogs($args),
            'run_health_diagnostics'    => $this->runHealthDiagnostics(!empty($args['auto_heal']), $userId),
            'retry_or_reset_hotfix'     => $this->retryOrResetHotfix($args, $userId),
            'list_support_tickets'      => $this->listSupportTickets($args),
            'update_support_ticket'     => $this->updateSupportTicket((int)($args['ticket_id'] ?? 0), (string)($args['status'] ?? '')),
            'dispatch_ticket_to_hotfix' => $this->dispatchTicketToHotfix((int)($args['ticket_id'] ?? 0), $userId),
            default                     => ['ok' => false, 'error' => "Unknown tool: {$toolName}"],
        };

        $mutatingTools = [
            'approve_hotfix_patch', 'reject_hotfix_patch', 'verify_hotfix_wave', 'advance_hotfix_stage',
            'rollback_hotfix', 'resolve_error_log', 'create_ai_agent', 'update_ai_agent',
            'update_ai_agent_model', 'delete_ai_agent', 'manage_ai_models', 'update_system_setting',
            'create_license', 'manage_client_license', 'create_tenant', 'update_tenant',
            'manage_user_role', 'switch_commander_brain', 'delete_paired_device', 'delete_ticket',
            'delete_error_log', 'delete_fleet_deployment', 'delete_license_or_order',
            'delete_connection_channel', 'purge_stale_records', 'run_health_diagnostics',
            'retry_or_reset_hotfix', 'update_support_ticket', 'dispatch_ticket_to_hotfix',
        ];
        if (in_array($toolName, $mutatingTools, true)) {
            $this->recordAdminAudit($toolName, $args, $result, $userId, $sessionId);
        }

        return $result;
    }

    public function getExecutivePulse(): array
    {
        $pulse = [
            'deployments_total'     => 0,
            'deployments_online'    => 0,
            'open_errors'           => 0,
            'expiring_licenses_7d'  => 0,
            'pending_approvals'     => 0,
            'open_sdg'              => 0.0,
            'open_usd'              => 0.0,
            'pending_receipts'      => 0,
            'stalled_projects'      => 0,
            'today_tokens'          => 0,
            'memory_count'          => 0,
        ];

        try {
            $pulse['deployments_total'] = (int)$this->pdo->query("SELECT COUNT(*) FROM central_deployments")->fetchColumn();
            $pulse['deployments_online'] = (int)$this->pdo->query("SELECT COUNT(*) FROM central_deployments WHERE status = 'healthy' OR status = 'online'")->fetchColumn();
            $pulse['open_errors'] = (int)$this->pdo->query("SELECT COUNT(*) FROM central_error_logs WHERE status = 'open'")->fetchColumn();
            $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $expSql = $driver === 'sqlite'
                ? "SELECT COUNT(*) FROM central_licenses WHERE status = 'active' AND expires_at IS NOT NULL AND expires_at <= datetime('now', '+7 days')"
                : "SELECT COUNT(*) FROM central_licenses WHERE status = 'active' AND expires_at IS NOT NULL AND expires_at <= DATE_ADD(UTC_TIMESTAMP(), INTERVAL 7 DAY)";
            $pulse['expiring_licenses_7d'] = (int)$this->pdo->query($expSql)->fetchColumn();
        } catch (\Throwable) {}

        try {
            $pulse['pending_approvals'] = (int)$this->pdo->query("SELECT COUNT(*) FROM ai_approvals WHERE decision = 'pending'")->fetchColumn();
            $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $df = $driver === 'sqlite' ? "date(created_at) = date('now')" : "DATE(created_at) = CURDATE()";
            $pulse['today_tokens'] = (int)$this->pdo->query("SELECT COALESCE(SUM(input_tokens + output_tokens), 0) FROM ai_spend_logs WHERE {$df}")->fetchColumn();
            $pulse['memory_count'] = (int)$this->pdo->query("SELECT COUNT(*) FROM ai_persistent_memory")->fetchColumn();
        } catch (\Throwable) {}

        try {
            $invs = $this->pdo->query("SELECT currency, total_amount, amount_paid, status FROM ai_invoices WHERE status IN ('sent','partially_paid','overdue')")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($invs as $i) {
                $bal = max(0.0, (float)$i['total_amount'] - (float)$i['amount_paid']);
                if ($i['currency'] === 'USD') $pulse['open_usd'] += $bal;
                else $pulse['open_sdg'] += $bal;
            }
            $pulse['pending_receipts'] = (int)$this->pdo->query("SELECT COUNT(*) FROM ai_payment_receipts WHERE verification_status IN ('pending','flagged')")->fetchColumn();
        } catch (\Throwable) {}

        try {
            $pulse['stalled_projects'] = (int)$this->pdo->query("SELECT COUNT(*) FROM ai_delivery_projects WHERE stage = 'stalled'")->fetchColumn();
        } catch (\Throwable) {}

        return ['ok' => true, 'pulse' => $pulse];
    }

    private function inspectFleetDeployments(int $limit): array
    {
        $limit = max(1, min(50, $limit));
        $deployments = [];
        $errors = [];
        try {
            $deployments = $this->pdo->query("SELECT id, client_name, domain, current_version, status, last_heartbeat_at FROM central_deployments ORDER BY id DESC LIMIT {$limit}")->fetchAll(PDO::FETCH_ASSOC);
            $errors = $this->pdo->query("SELECT id, deployment_id, error_level, error_message, occurrences, status, last_seen_at FROM central_error_logs WHERE status = 'open' ORDER BY id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return ['ok' => true, 'deployments' => [], 'errors' => [], 'note' => 'Fleet tables not initialized in fixture.'];
        }
        return ['ok' => true, 'deployments' => $deployments, 'open_errors' => $errors];
    }

    private function listPendingApprovals(int $limit): array
    {
        $limit = max(1, min(50, $limit));
        $rows = $this->pdo->query("
            SELECT ap.id, ag.slug AS agent_slug, ap.action_type, ap.risk_level, ap.recipient_info, ap.subject_summary, ap.created_at
            FROM ai_approvals ap
            JOIN ai_agents ag ON ap.agent_id = ag.id
            WHERE ap.decision = 'pending'
            ORDER BY ap.id DESC
            LIMIT {$limit}
        ")->fetchAll(PDO::FETCH_ASSOC);
        return ['ok' => true, 'count' => count($rows), 'approvals' => $rows];
    }

    private function queryFinanceAndProjects(array $args): array
    {
        $client = trim((string)($args['client_filter'] ?? ''));
        $like = '%' . $client . '%';
        $invoices = [];
        $receipts = [];
        $projects = [];
        try {
            if ($client !== '') {
                $st = $this->pdo->prepare("SELECT id, invoice_number, client_name, currency, total_amount, amount_paid, status, due_date FROM ai_invoices WHERE client_name LIKE ? OR invoice_number LIKE ? ORDER BY id DESC LIMIT 20");
                $st->execute([$like, $like]);
                $invoices = $st->fetchAll(PDO::FETCH_ASSOC);
            } else {
                $invoices = $this->pdo->query("SELECT id, invoice_number, client_name, currency, total_amount, amount_paid, status, due_date FROM ai_invoices ORDER BY id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
            }
            $receipts = $this->pdo->query("SELECT id, invoice_id, payment_channel, transaction_ref, amount_claimed, currency, verification_status FROM ai_payment_receipts ORDER BY id DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {}

        try {
            if ($client !== '') {
                $st = $this->pdo->prepare("SELECT id, project_code, client_name, product_name, stage, qa_status, target_golive_date FROM ai_delivery_projects WHERE client_name LIKE ? OR project_code LIKE ? ORDER BY id DESC LIMIT 20");
                $st->execute([$like, $like]);
                $projects = $st->fetchAll(PDO::FETCH_ASSOC);
            } else {
                $projects = $this->pdo->query("SELECT id, project_code, client_name, product_name, stage, qa_status, target_golive_date FROM ai_delivery_projects ORDER BY id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
            }
        } catch (\Throwable) {}

        return ['ok' => true, 'invoices' => $invoices, 'receipts' => $receipts, 'projects' => $projects];
    }

    public function recallMemory(string $query): array
    {
        $q = trim($query);
        $like = '%' . $q . '%';
        $memStmt = $this->pdo->prepare("
            SELECT id, scope, entity_key, summary, importance, updated_at
            FROM ai_persistent_memory
            WHERE entity_key LIKE ? OR summary LIKE ? OR scope LIKE ?
            ORDER BY importance DESC, id DESC
            LIMIT 10
        ");
        $memStmt->execute([$like, $like, $like]);
        $memories = $memStmt->fetchAll(PDO::FETCH_ASSOC);

        $kbStmt = $this->pdo->prepare("
            SELECT id, category, lang, title, SUBSTR(content, 1, 500) AS snippet
            FROM ai_knowledge_base
            WHERE is_active = 1 AND (title LIKE ? OR content LIKE ? OR category LIKE ?)
            ORDER BY id DESC
            LIMIT 8
        ");
        $kbStmt->execute([$like, $like, $like]);
        $kb = $kbStmt->fetchAll(PDO::FETCH_ASSOC);

        return ['ok' => true, 'memories' => $memories, 'knowledge_base' => $kb];
    }

    private function delegateToAgent(array $args): array
    {
        $slug = trim((string)($args['agent_slug'] ?? ''));
        $payload = is_array($args['payload'] ?? null) ? $args['payload'] : [];
        $st = $this->pdo->prepare("SELECT id, status FROM ai_agents WHERE slug = ? LIMIT 1");
        $st->execute([$slug]);
        $agent = $st->fetch(PDO::FETCH_ASSOC);
        if (!$agent) {
            return ['ok' => false, 'error' => "Agent '{$slug}' not found."];
        }
        $now = $this->nowExpr();
        $this->pdo->prepare("
            INSERT INTO ai_tasks (agent_id, parent_task_id, trigger_source, input_payload, status, created_at)
            VALUES (?, NULL, 'manual', ?, 'queued', {$now})
        ")->execute([(int)$agent['id'], json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);

        return ['ok' => true, 'task_id' => (int)$this->pdo->lastInsertId(), 'agent_slug' => $slug, 'status' => 'queued'];
    }

    public function savePersistentMemory(array $args, int $sessionId = 0): array
    {
        $scope = in_array(($args['scope'] ?? 'business_fact'), ['executive_directive', 'client_profile', 'deployment_note', 'business_fact'], true)
            ? (string)$args['scope'] : 'business_fact';
        $validCats = ['business_profile', 'products_pricing', 'operations_rules', 'communication_style', 'approvals_policy', 'contacts_channels'];
        $cat = in_array(($args['category'] ?? 'business_profile'), $validCats, true) ? (string)$args['category'] : 'business_profile';
        $key = trim((string)($args['entity_key'] ?? ''));
        $summary = trim((string)($args['summary'] ?? ''));
        if ($key === '') {
            $key = $cat . '_' . substr(bin2hex(random_bytes(3)), 0, 6);
        }
        if ($summary === '') {
            return ['ok' => false, 'error' => 'summary is required.'];
        }
        $imp = max(1, min(5, (int)($args['importance'] ?? 3)));
        $isCore = !empty($args['is_core']) ? 1 : 0;
        $now = $this->nowExpr();

        $ex = $this->pdo->prepare("SELECT id FROM ai_persistent_memory WHERE entity_key = ? LIMIT 1");
        $ex->execute([substr($key, 0, 160)]);
        $existingId = (int)($ex->fetchColumn() ?: 0);

        if ($existingId > 0) {
            try {
                $this->pdo->prepare("
                    UPDATE ai_persistent_memory
                    SET scope = ?, category = ?, summary = ?, importance = ?, is_core = ?, is_active = 1, source_session_id = COALESCE(?, source_session_id), last_accessed_at = {$now}, updated_at = {$now}
                    WHERE id = ?
                ")->execute([$scope, $cat, $summary, $imp, $isCore, $sessionId > 0 ? $sessionId : null, $existingId]);
            } catch (\Throwable) {
                $this->pdo->prepare("
                    UPDATE ai_persistent_memory
                    SET summary = ?, importance = ?, source_session_id = COALESCE(?, source_session_id), last_accessed_at = {$now}, updated_at = {$now}
                    WHERE id = ?
                ")->execute([$summary, $imp, $sessionId > 0 ? $sessionId : null, $existingId]);
            }
            return ['ok' => true, 'memory_id' => $existingId, 'action' => 'updated', 'entity_key' => $key, 'category' => $cat];
        }

        try {
            $this->pdo->prepare("
                INSERT INTO ai_persistent_memory (scope, entity_key, category, summary, importance, is_core, is_active, source_session_id, last_accessed_at, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, 1, ?, {$now}, {$now}, {$now})
            ")->execute([$scope, substr($key, 0, 160), $cat, $summary, $imp, $isCore, $sessionId > 0 ? $sessionId : null]);
        } catch (\Throwable) {
            $this->pdo->prepare("
                INSERT INTO ai_persistent_memory (scope, entity_key, summary, importance, source_session_id, last_accessed_at, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, {$now}, {$now}, {$now})
            ")->execute([$scope, substr($key, 0, 160), $summary, $imp, $sessionId > 0 ? $sessionId : null]);
        }

        return ['ok' => true, 'memory_id' => (int)$this->pdo->lastInsertId(), 'action' => 'created', 'entity_key' => $key, 'category' => $cat];
    }

    public function updatePersistentMemory(array $args): array
    {
        $id = (int)($args['memory_id'] ?? 0);
        $key = trim((string)($args['entity_key'] ?? ''));
        if ($id <= 0 && $key !== '') {
            $st = $this->pdo->prepare("SELECT id FROM ai_persistent_memory WHERE entity_key = ? LIMIT 1");
            $st->execute([$key]);
            $id = (int)($st->fetchColumn() ?: 0);
        }
        if ($id <= 0) {
            return ['ok' => false, 'error' => 'Valid memory_id or entity_key is required.'];
        }
        $sets = [];
        $vals = [];
        if (isset($args['summary']) && trim((string)$args['summary']) !== '') {
            $sets[] = 'summary = ?';
            $vals[] = trim((string)$args['summary']);
        }
        if (isset($args['category'])) {
            $sets[] = 'category = ?';
            $vals[] = (string)$args['category'];
        }
        if (isset($args['is_core'])) {
            $sets[] = 'is_core = ?';
            $vals[] = !empty($args['is_core']) ? 1 : 0;
        }
        if (isset($args['is_active'])) {
            $sets[] = 'is_active = ?';
            $vals[] = !empty($args['is_active']) ? 1 : 0;
        }
        if (empty($sets)) {
            return ['ok' => false, 'error' => 'No fields provided to update.'];
        }
        $sets[] = 'updated_at = ' . $this->nowExpr();
        $vals[] = $id;
        $this->pdo->prepare("UPDATE ai_persistent_memory SET " . implode(', ', $sets) . " WHERE id = ?")->execute($vals);
        return ['ok' => true, 'memory_id' => $id, 'updated' => true];
    }

    public function deletePersistentMemory(array $args): array
    {
        $id = (int)($args['memory_id'] ?? 0);
        $key = trim((string)($args['entity_key'] ?? ''));
        if ($id > 0) {
            $this->pdo->prepare("DELETE FROM ai_persistent_memory WHERE id = ?")->execute([$id]);
            return ['ok' => true, 'deleted_id' => $id];
        }
        if ($key !== '') {
            $this->pdo->prepare("DELETE FROM ai_persistent_memory WHERE entity_key = ?")->execute([$key]);
            return ['ok' => true, 'deleted_key' => $key];
        }
        return ['ok' => false, 'error' => 'memory_id or entity_key is required.'];
    }

    private function decideApprovalItem(array $args, int $userId): array
    {
        $svc = new AiWorkforceService($this->pdo);
        $res = $svc->decideApproval(
            (int)($args['approval_id'] ?? 0),
            (string)($args['decision'] ?? 'approved'),
            isset($args['edited_content']) ? (string)$args['edited_content'] : null,
            $userId > 0 ? $userId : 1
        );
        return ['ok' => true, 'result' => $res];
    }

    private function triggerAiHotfixScan(int $errorId): array
    {
        if ($errorId <= 0) {
            return ['ok' => false, 'error' => 'Valid error_id is required.'];
        }
        try {
            $st = $this->pdo->prepare("SELECT e.id, e.error_message, d.id AS deployment_id, d.product_id, d.current_version FROM central_error_logs e JOIN central_deployments d ON e.deployment_id = d.id WHERE e.id = ? LIMIT 1");
            $st->execute([$errorId]);
            $err = $st->fetch(PDO::FETCH_ASSOC);
            if (!$err) {
                return ['ok' => false, 'error' => "Error #{$errorId} not found."];
            }
            $now = $this->nowExpr();
            $this->pdo->prepare("INSERT INTO central_hotfixes (error_id, deployment_id, product_id, status, base_version, created_at, updated_at) VALUES (?, ?, ?, 'drafting', ?, {$now}, {$now})")
                ->execute([$errorId, (int)$err['deployment_id'], (int)$err['product_id'], (string)($err['current_version'] ?? '1.0.0')]);
            $hfId = (int)$this->pdo->lastInsertId();
            require_once dirname(__DIR__) . '/Hotfix/HotfixService.php';
            $hfSvc = new \FleetHub\Hotfix\HotfixService($this->pdo);
            $mode = $hfSvc->dispatchDraftWorker($errorId, $hfId, null);
            $row = $hfSvc->getHotfix($hfId);
            return [
                'ok'        => true,
                'hotfix_id' => $hfId,
                'mode'      => $mode,
                'status'    => $row['status'] ?? 'drafting',
                'error_id'  => $errorId,
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    private function stageOtaRelease(array $args): array
    {
        $depId = (int)($args['deployment_id'] ?? 0);
        $ver = trim((string)($args['version'] ?? ''));
        if ($depId <= 0 || $ver === '') {
            return ['ok' => false, 'error' => 'deployment_id and version are required.'];
        }
        return [
            'ok'            => true,
            'staged'        => true,
            'deployment_id' => $depId,
            'version'       => $ver,
            'notes'         => (string)($args['notes'] ?? 'Staged by Executive Commander'),
        ];
    }

    private function manageClientLicense(array $args): array
    {
        $licId = (int)($args['license_id'] ?? 0);
        $act = (string)($args['action'] ?? '');
        if ($licId <= 0 || !in_array($act, ['extend_365d', 'suspend', 'activate'], true)) {
            return ['ok' => false, 'error' => 'Valid license_id and action are required.'];
        }
        try {
            $now = $this->nowExpr();
            if ($act === 'suspend') {
                $this->pdo->prepare("UPDATE central_licenses SET status = 'suspended', updated_at = {$now} WHERE id = ?")->execute([$licId]);
            } elseif ($act === 'activate') {
                $this->pdo->prepare("UPDATE central_licenses SET status = 'active', updated_at = {$now} WHERE id = ?")->execute([$licId]);
            } elseif ($act === 'extend_365d') {
                $newExp = gmdate('Y-m-d H:i:s', strtotime('+365 days'));
                $this->pdo->prepare("UPDATE central_licenses SET expires_at = ?, status = 'active', updated_at = {$now} WHERE id = ?")->execute([$newExp, $licId]);
            }
            return ['ok' => true, 'license_id' => $licId, 'action' => $act];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    private function dispatchExternalWebhook(array $args): array
    {
        $dispatcher = new AiDispatchService();
        $res = $dispatcher->dispatch([
            'id'             => 0,
            'action_type'    => 'send_email',
            'recipient_info' => (string)($args['target'] ?? 'external'),
            'subject_summary'=> (string)($args['subject'] ?? 'Executive Dispatch'),
            'draft_content'  => (string)($args['body'] ?? ''),
        ]);
        return ['ok' => true, 'dispatch' => $res];
    }

    public function switchCommanderBrain(string $model): array
    {
        $model = trim($model);
        if ($model === '') {
            return ['ok' => false, 'error' => 'Model identifier is required.'];
        }
        $now = $this->nowExpr();
        $this->pdo->prepare("UPDATE ai_agents SET model = ?, updated_at = {$now} WHERE slug = 'executive-commander'")
            ->execute([substr($model, 0, 120)]);
        $provider = $model === 'auto' ? 'auto' : 'groq';
        return ['ok' => true, 'active_model' => $model, 'provider' => $provider];
    }

    public function runSecurityAudit(array $targets = []): array
    {
        if (empty($targets)) {
            $targets = ['algaletech.com', 'spectraops.algaletech.com', 'prismedu.algaletech.com'];
        }
        $reports = [];
        $probePaths = ['/.env', '/.git/HEAD', '/database/', '/ai-worker/index.js'];
        $requiredHeaders = ['strict-transport-security', 'x-frame-options', 'x-content-type-options', 'content-security-policy'];

        foreach ($targets as $rawDomain) {
            $domain = preg_replace('#^https?://#i', '', trim((string)$rawDomain));
            $domain = rtrim((string)$domain, '/');
            if ($domain === '' || !preg_match('/^[a-z0-9.-]+$/i', $domain)) {
                continue;
            }

            $base = "https://{$domain}";
            $main = $this->httpProbe($base . '/');
            $headers = $main['headers'];
            $missingHeaders = [];
            foreach ($requiredHeaders as $h) {
                if (empty($headers[$h])) {
                    $missingHeaders[] = $h;
                }
            }

            $exposedPaths = [];
            foreach ($probePaths as $p) {
                $pRes = $this->httpProbe($base . $p, true);
                if ($pRes['code'] >= 200 && $pRes['code'] < 300) {
                    $exposedPaths[] = ['path' => $p, 'http_code' => $pRes['code']];
                }
            }

            $findings = [];
            if ($main['code'] === 0) {
                $findings[] = 'HTTPS unreachable or TLS handshake failed';
            }
            if (!empty($missingHeaders)) {
                $findings[] = 'Missing headers: ' . implode(', ', $missingHeaders);
            }
            if (!empty($headers['x-powered-by'])) {
                $findings[] = 'X-Powered-By banner exposed: ' . $headers['x-powered-by'];
            }
            if (!empty($exposedPaths)) {
                $findings[] = 'Sensitive paths returned 2xx: ' . implode(', ', array_column($exposedPaths, 'path'));
            }

            $reports[] = [
                'domain'          => $domain,
                'https_status'    => $main['code'],
                'missing_headers' => $missingHeaders,
                'x_powered_by'    => $headers['x-powered-by'] ?? null,
                'exposed_paths'   => $exposedPaths,
                'risk_level'      => !empty($exposedPaths) || $main['code'] === 0 ? 'high' : (!empty($missingHeaders) ? 'medium' : 'low'),
                'findings'        => $findings,
            ];
        }

        return ['ok' => true, 'audited_at' => gmdate('c'), 'reports' => $reports];
    }

    public function createScheduledWorkflow(array $args): array
    {
        $name = trim((string)($args['name'] ?? ''));
        $prompt = trim((string)($args['instruction_prompt'] ?? ''));
        if ($name === '' || $prompt === '') {
            return ['ok' => false, 'error' => 'name and instruction_prompt are required.'];
        }
        $type = in_array(($args['schedule_type'] ?? 'daily'), ['hourly', 'daily', 'weekly', 'interval_hours'], true)
            ? (string)$args['schedule_type'] : 'daily';
        $runTime = preg_match('/^\d{2}:\d{2}$/', (string)($args['run_time_cat'] ?? '')) ? (string)$args['run_time_cat'] : '09:00';
        $dow = isset($args['day_of_week']) ? max(0, min(6, (int)$args['day_of_week'])) : null;
        $interval = isset($args['interval_hours']) ? max(1, (int)$args['interval_hours']) : null;
        $reqAppr = isset($args['requires_approval']) ? (!empty($args['requires_approval']) ? 1 : 0) : 1;
        $now = $this->nowExpr();

        $this->pdo->prepare("
            INSERT INTO ai_commander_workflows (name, instruction_prompt, schedule_type, run_time_cat, day_of_week, interval_hours, requires_approval, is_active, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, 1, {$now})
        ")->execute([substr($name, 0, 140), $prompt, $type, $runTime, $dow, $interval, $reqAppr]);

        return [
            'ok'            => true,
            'workflow_id'   => (int)$this->pdo->lastInsertId(),
            'name'          => $name,
            'schedule_type' => $type,
            'run_time_cat'  => $runTime,
        ];
    }

    public function runNamedRoutine(array $args, int $sessionId = 0, int $userId = 1): array
    {
        $key = trim((string)($args['slug_or_phrase'] ?? ''));
        if ($key === '') {
            return ['ok' => false, 'error' => 'slug_or_phrase is required.'];
        }

        if (!empty($args['save_new'])) {
            $slug = strtolower(trim((string)preg_replace('/[^a-z0-9-]+/i', '-', $key), '-'));
            $title = trim((string)($args['title'] ?? $key));
            $phrases = trim((string)($args['trigger_phrases'] ?? $key));
            $steps = is_array($args['steps'] ?? null) ? $args['steps'] : [];
            $stepsJson = json_encode($steps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $now = $this->nowExpr();
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $this->pdo->prepare("INSERT INTO ai_commander_routines (slug, title, trigger_phrases, steps_json, is_active, created_at) VALUES (?, ?, ?, ?, 1, {$now}) ON CONFLICT(slug) DO UPDATE SET title=excluded.title, trigger_phrases=excluded.trigger_phrases, steps_json=excluded.steps_json")
                    ->execute([$slug, $title, $phrases, $stepsJson]);
            } else {
                $this->pdo->prepare("INSERT INTO ai_commander_routines (slug, title, trigger_phrases, steps_json, is_active, created_at) VALUES (?, ?, ?, ?, 1, {$now}) ON DUPLICATE KEY UPDATE title=VALUES(title), trigger_phrases=VALUES(trigger_phrases), steps_json=VALUES(steps_json)")
                    ->execute([$slug, $title, $phrases, $stepsJson]);
            }
            return ['ok' => true, 'saved' => true, 'slug' => $slug, 'steps_count' => count($steps)];
        }

        $like = '%' . $key . '%';
        $st = $this->pdo->prepare("SELECT * FROM ai_commander_routines WHERE is_active = 1 AND (slug = ? OR LOWER(title) LIKE LOWER(?) OR LOWER(trigger_phrases) LIKE LOWER(?)) LIMIT 1");
        $st->execute([$key, $like, $like]);
        $routine = $st->fetch(PDO::FETCH_ASSOC);
        if (!$routine) {
            return ['ok' => false, 'error' => "Routine '{$key}' not found."];
        }

        $steps = json_decode((string)$routine['steps_json'], true) ?: [];
        $results = [];
        foreach ($steps as $step) {
            $tName = (string)($step['tool'] ?? '');
            $tArgs = is_array($step['args'] ?? null) ? $step['args'] : [];
            if ($tName === '' || $tName === 'run_named_routine') {
                continue;
            }
            $results[] = [
                'tool'   => $tName,
                'result' => $this->executeTool($tName, $tArgs, $sessionId, $userId),
            ];
        }

        return ['ok' => true, 'routine' => $routine['title'], 'slug' => $routine['slug'], 'steps_executed' => count($results), 'results' => $results];
    }

    private function checkCorporateInbox(int $limit): array
    {
        $limit = max(1, min(25, $limit));
        $host = trim((string)(getenv('IMAP_HOST') ?: ''));
        $user = 'info@algaletech.com';
        $pass = trim((string)(getenv('IMAP_PASS') ?: ''));
        $port = (int)(getenv('IMAP_PORT') ?: 993);

        $cpHost = trim((string)(getenv('CPANEL_HOST') ?: ''));
        $cpUser = trim((string)(getenv('CPANEL_USER') ?: ''));
        $cpTok  = trim((string)(getenv('CPANEL_API_TOKEN') ?: ''));
        $cpanelVerified = null;
        if ($cpHost !== '' && $cpUser !== '' && $cpTok !== '' && function_exists('curl_init')) {
            $ch = curl_init("https://{$cpHost}:2083/execute/Email/list_pops?regex=" . rawurlencode($user));
            $cpOpts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 8,
                CURLOPT_HTTPHEADER     => ["Authorization: cpanel {$cpUser}:{$cpTok}"],
            ];
            if (!ini_get('curl.cainfo')) {
                foreach (['C:\\xampp\\apache\\bin\\curl-ca-bundle.crt', 'C:\\xampp\\php\\extras\\ssl\\cacert.pem', '/etc/ssl/certs/ca-certificates.crt'] as $ca) {
                    if (is_file($ca)) { $cpOpts[CURLOPT_CAINFO] = $ca; break; }
                }
            }
            curl_setopt_array($ch, $cpOpts);
            $cpRaw = @curl_exec($ch);
            $cpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            unset($ch);
            $cpanelVerified = ($cpCode >= 200 && $cpCode < 300 && str_contains((string)$cpRaw, 'info'));
        }

        if ($host === '' || $pass === '' || !function_exists('imap_open')) {
            return [
                'ok'              => false,
                'configured'      => false,
                'account'         => $user,
                'cpanel_verified' => $cpanelVerified,
                'message'         => 'IMAP is not configured yet for info@algaletech.com (set IMAP_HOST, IMAP_PASS in .env).',
            ];
        }

        $mailbox = "{{$host}:{$port}/imap/ssl}INBOX";
        $mbox = @imap_open($mailbox, $user, $pass);
        if (!$mbox) {
            return ['ok' => false, 'error' => 'IMAP connection failed: ' . (string)imap_last_error()];
        }

        $uids = @imap_search($mbox, 'UNSEEN') ?: [];
        rsort($uids);
        $uids = array_slice($uids, 0, $limit);
        $emails = [];
        foreach ($uids as $num) {
            $ov = @imap_fetch_overview($mbox, (string)$num, 0);
            $item = $ov[0] ?? null;
            $body = (string)@imap_fetchbody($mbox, $num, '1');
            $emails[] = [
                'msg_no'  => $num,
                'from'    => $item ? (string)($item->from ?? '') : '',
                'subject' => $item ? (string)($item->subject ?? '') : '',
                'date'    => $item ? (string)($item->date ?? '') : '',
                'snippet' => mb_substr(trim(strip_tags($body)), 0, 300),
            ];
        }
        @imap_close($mbox);

        return ['ok' => true, 'account' => $user, 'unread_count' => count($emails), 'emails' => $emails];
    }

    private function draftCorporateEmail(array $args): array
    {
        $to = trim((string)($args['to'] ?? ''));
        $subject = trim((string)($args['subject'] ?? ''));
        $body = trim((string)($args['body'] ?? ''));
        if ($to === '' || $subject === '' || $body === '') {
            return ['ok' => false, 'error' => 'to, subject, and body are required.'];
        }
        $agId = (int)($this->pdo->query("SELECT id FROM ai_agents WHERE slug = 'executive-commander' LIMIT 1")->fetchColumn() ?: 1);
        $now = $this->nowExpr();
        $this->pdo->prepare("
            INSERT INTO ai_tasks (agent_id, trigger_source, input_payload, status, created_at, completed_at)
            VALUES (?, 'manual', ?, 'awaiting_approval', {$now}, {$now})
        ")->execute([$agId, json_encode(['to' => $to, 'subject' => $subject], JSON_UNESCAPED_UNICODE)]);
        $taskId = (int)$this->pdo->lastInsertId();

        $this->pdo->prepare("
            INSERT INTO ai_approvals (task_id, agent_id, action_type, risk_level, recipient_info, subject_summary, draft_content, decision, created_at)
            VALUES (?, ?, 'send_email', 'medium', ?, ?, ?, 'pending', {$now})
        ")->execute([$taskId, $agId, substr($to, 0, 255), substr($subject, 0, 255), $body]);

        return ['ok' => true, 'approval_id' => (int)$this->pdo->lastInsertId(), 'to' => $to, 'subject' => $subject, 'status' => 'pending_approval'];
    }

    private function callExternalConnector(array $args): array
    {
        $provider = trim((string)($args['provider'] ?? ''));
        $action = trim((string)($args['action'] ?? ''));
        $payload = is_array($args['payload'] ?? null) ? $args['payload'] : [];

        $st = $this->pdo->prepare("SELECT * FROM ai_app_connections WHERE provider = ? LIMIT 1");
        $st->execute([$provider]);
        $conn = $st->fetch(PDO::FETCH_ASSOC);
        if (!$conn || empty($conn['is_enabled'])) {
            return ['ok' => false, 'error' => "Connector '{$provider}' is not enabled in Connected Apps."];
        }

        $cfg = json_decode((string)($conn['config_json'] ?? '{}'), true) ?: [];
        if ($provider === 'composio_bridge') {
            $apiKey = trim((string)(getenv('COMPOSIO_API_KEY') ?: ''));
            if ($apiKey === '') {
                return ['ok' => false, 'error' => 'COMPOSIO_API_KEY is not configured in .env.'];
            }
            $base = rtrim((string)($cfg['base_url'] ?? 'https://backend.composio.dev/api/v2'), '/');
            $entityId = trim((string)(getenv('COMPOSIO_ENTITY_ID') ?: ($cfg['entity_id'] ?? 'default')));
            return $this->postJson("{$base}/actions/{$action}/execute", ['entityId' => $entityId, 'input' => $payload], ['X-API-Key: ' . $apiKey]);
        }

        if ($provider === 'wordpress_wpvibe') {
            $hookUrl = trim((string)(getenv('WPVIBE_WEBHOOK_URL') ?: ($cfg['webhook_url'] ?? '')));
            if ($hookUrl === '') {
                return ['ok' => false, 'error' => 'WPVIBE_WEBHOOK_URL is not configured in .env or connection settings.'];
            }
            $secret = trim((string)(getenv('WPVIBE_WEBHOOK_SECRET') ?: ''));
            $hdrs = $secret !== '' ? ['X-WPVibe-Secret: ' . $secret] : [];
            return $this->postJson($hookUrl, ['action' => $action, 'payload' => $payload], $hdrs);
        }

        return ['ok' => false, 'error' => "Unsupported connector provider: {$provider}"];
    }

    private function httpProbe(string $url, bool $headOnly = false): array
    {
        if (!function_exists('curl_init')) {
            return ['code' => 0, 'headers' => []];
        }
        $headers = [];
        $ch = curl_init($url);
        $opts = [
            CURLOPT_NOBODY         => $headOnly,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_FOLLOWLOCATION => !$headOnly,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HEADERFUNCTION => static function ($curl, $line) use (&$headers): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ];
        if (!ini_get('curl.cainfo')) {
            foreach (['C:\\xampp\\apache\\bin\\curl-ca-bundle.crt', 'C:\\xampp\\php\\extras\\ssl\\cacert.pem', '/etc/ssl/certs/ca-certificates.crt'] as $ca) {
                if (is_file($ca)) {
                    $opts[CURLOPT_CAINFO] = $ca;
                    break;
                }
            }
        }
        curl_setopt_array($ch, $opts);
        @curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);
        return ['code' => $code, 'headers' => $headers];
    }

    private function postJson(string $url, array $body, array $extraHeaders = []): array
    {
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'error' => 'cURL extension unavailable.'];
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => array_merge(['Content-Type: application/json'], $extraHeaders),
            CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $raw = @curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);
        return ['ok' => $code >= 200 && $code < 300, 'http_code' => $code, 'response' => json_decode((string)$raw, true) ?? (string)$raw];
    }

    private function fn(string $name, string $description, array $parameters): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name'        => $name,
                'description' => $description,
                'parameters'  => $parameters,
            ],
        ];
    }

    private function deletePairedDevice(array $args): array
    {
        if (!empty($args['all_revoked'])) {
            $st = $this->pdo->prepare("DELETE FROM ai_mobile_devices WHERE status = 'revoked'");
            $st->execute();
            return ['ok' => true, 'deleted_count' => $st->rowCount(), 'scope' => 'revoked_devices'];
        }
        $id = (int)($args['device_id'] ?? 0);
        if ($id <= 0) return ['ok' => false, 'error' => 'device_id or all_revoked=true is required.'];
        $st = $this->pdo->prepare("DELETE FROM ai_mobile_devices WHERE id = ?");
        $st->execute([$id]);
        return ['ok' => true, 'deleted_count' => $st->rowCount(), 'deleted_id' => $id];
    }

    private function deleteTicketRecord(array $args): array
    {
        if (!empty($args['all_resolved'])) {
            $st = $this->pdo->prepare("DELETE FROM central_support_tickets WHERE status IN ('resolved', 'closed')");
            $st->execute();
            return ['ok' => true, 'deleted_count' => $st->rowCount(), 'scope' => 'resolved_tickets'];
        }
        $id = (int)($args['ticket_id'] ?? 0);
        if ($id <= 0) return ['ok' => false, 'error' => 'ticket_id or all_resolved=true is required.'];
        $st = $this->pdo->prepare("DELETE FROM central_support_tickets WHERE id = ?");
        $st->execute([$id]);
        return ['ok' => true, 'deleted_count' => $st->rowCount(), 'deleted_id' => $id];
    }

    private function deleteErrorLogRecord(array $args): array
    {
        if (!empty($args['all_resolved'])) {
            $st = $this->pdo->prepare("DELETE FROM central_error_logs WHERE status = 'resolved' OR resolved = 1");
            $st->execute();
            return ['ok' => true, 'deleted_count' => $st->rowCount(), 'scope' => 'resolved_errors'];
        }
        $id = (int)($args['error_id'] ?? 0);
        if ($id <= 0) return ['ok' => false, 'error' => 'error_id or all_resolved=true is required.'];
        $st = $this->pdo->prepare("DELETE FROM central_error_logs WHERE id = ?");
        $st->execute([$id]);
        return ['ok' => true, 'deleted_count' => $st->rowCount(), 'deleted_id' => $id];
    }

    private function deleteFleetDeployment(int $id): array
    {
        if ($id <= 0) return ['ok' => false, 'error' => 'deployment_id is required.'];
        $st = $this->pdo->prepare("DELETE FROM central_deployments WHERE id = ?");
        $st->execute([$id]);
        return ['ok' => true, 'deleted_count' => $st->rowCount(), 'deleted_id' => $id];
    }

    private function deleteLicenseOrOrder(string $type, int $id): array
    {
        if ($id <= 0) return ['ok' => false, 'error' => 'Valid id is required.'];
        $table = $type === 'order' ? 'central_store_orders' : 'central_licenses';
        $st = $this->pdo->prepare("DELETE FROM {$table} WHERE id = ?");
        $st->execute([$id]);
        return ['ok' => true, 'type' => $type, 'deleted_count' => $st->rowCount(), 'deleted_id' => $id];
    }

    private function deleteConnectionChannel(int $id): array
    {
        if ($id <= 0) return ['ok' => false, 'error' => 'account_id is required.'];
        $st = $this->pdo->prepare("DELETE FROM ai_social_accounts WHERE id = ?");
        $st->execute([$id]);
        return ['ok' => true, 'deleted_count' => $st->rowCount(), 'deleted_id' => $id];
    }

    private function purgeStaleRecords(array $targets): array
    {
        if (empty($targets)) {
            $targets = ['revoked_devices', 'resolved_tickets', 'resolved_errors', 'acknowledged_alerts'];
        }
        $counts = [];
        foreach ($targets as $t) {
            try {
                if ($t === 'revoked_devices') {
                    $counts[$t] = $this->pdo->exec("DELETE FROM ai_mobile_devices WHERE status = 'revoked'");
                } elseif ($t === 'resolved_tickets') {
                    $counts[$t] = $this->pdo->exec("DELETE FROM central_support_tickets WHERE status IN ('resolved', 'closed')");
                } elseif ($t === 'resolved_errors') {
                    $counts[$t] = $this->pdo->exec("DELETE FROM central_error_logs WHERE status = 'resolved' OR resolved = 1");
                } elseif ($t === 'acknowledged_alerts') {
                    $counts[$t] = $this->pdo->exec("DELETE FROM ai_mobile_alerts WHERE is_acknowledged = 1");
                }
            } catch (\Throwable) {
                $counts[$t] = 0;
            }
        }
        return ['ok' => true, 'purged' => $counts];
    }

    private function searchInternet(string $query): array
    {
        if ($query === '') {
            return ['ok' => false, 'error' => 'Search query is required.'];
        }

        // Use DuckDuckGo HTML scrape for zero-API-key search
        $url = 'https://html.duckduckgo.com/html/?q=' . urlencode($query);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; Friday/1.0; +https://spectraops.algaletech.com)',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $html = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        curl_close($ch);

        if ($errno) {
            return ['ok' => false, 'error' => "cURL error ({$errno}): {$error}"];
        }

        // Parse result snippets from DuckDuckGo HTML
        $results = [];
        if (preg_match_all('/class="result__snippet"[^>]*>(.*?)<\/a>/s', $html, $matches)) {
            foreach ($matches[1] as $snippet) {
                $clean = strip_tags($snippet);
                $clean = html_entity_decode($clean, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $clean = trim(preg_replace('/\s+/', ' ', $clean));
                if ($clean !== '') {
                    $results[] = $clean;
                }
            }
        }

        // Fallback: try to extract from result__url or other patterns
        if (empty($results) && preg_match_all('/class="result__url"[^>]*>(.*?)<\/a>/s', $html, $matches)) {
            foreach ($matches[1] as $urlText) {
                $clean = strip_tags($urlText);
                $clean = html_entity_decode($clean, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $clean = trim(preg_replace('/\s+/', ' ', $clean));
                if ($clean !== '') {
                    $results[] = $clean;
                }
            }
        }

        return [
            'ok' => true,
            'query' => $query,
            'results' => array_slice($results, 0, 8),
            'count' => count($results),
        ];
    }

    // =========================================================================
    // FULL SPECTRAOPS ADMINISTRATIVE CONTROL HANDLERS (AUDITED)
    // =========================================================================

    private function recordAdminAudit(string $toolName, array $args, array $result, int $userId, int $sessionId): void
    {
        try {
            $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $this->pdo->exec("
                    CREATE TABLE IF NOT EXISTS ai_commander_audit_logs (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        tool_name TEXT NOT NULL,
                        user_id INTEGER NOT NULL DEFAULT 1,
                        session_id INTEGER NOT NULL DEFAULT 0,
                        args_json TEXT,
                        result_ok INTEGER NOT NULL DEFAULT 0,
                        result_summary TEXT,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                    )
                ");
            } else {
                $this->pdo->exec("
                    CREATE TABLE IF NOT EXISTS ai_commander_audit_logs (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        tool_name VARCHAR(100) NOT NULL,
                        user_id INT NOT NULL DEFAULT 1,
                        session_id INT NOT NULL DEFAULT 0,
                        args_json TEXT,
                        result_ok TINYINT(1) NOT NULL DEFAULT 0,
                        result_summary TEXT,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
                ");
            }
            $summary = substr((string)json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 500);
            $stmt = $this->pdo->prepare("
                INSERT INTO ai_commander_audit_logs (tool_name, user_id, session_id, args_json, result_ok, result_summary, created_at)
                VALUES (?, ?, ?, ?, ?, ?, " . $this->nowExpr() . ")
            ");
            $stmt->execute([
                $toolName,
                $userId,
                $sessionId,
                json_encode($args, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                !empty($result['ok']) ? 1 : 0,
                $summary,
            ]);
        } catch (\Throwable) {
            // Audit logging must never crash the tool response
        }
    }

    private function listHotfixIncidents(array $args): array
    {
        $limit = max(1, min(100, (int)($args['limit'] ?? 20)));
        $status = trim((string)($args['status'] ?? ''));
        if ($status !== '') {
            $st = $this->pdo->prepare("
                SELECT h.id, h.error_id, h.status, h.confidence, h.model, h.base_version,
                       h.lines_added, h.lines_removed, h.created_at, h.updated_at,
                       e.error_message, d.client_name
                FROM central_hotfixes h
                LEFT JOIN central_error_logs e ON h.error_id = e.id
                LEFT JOIN central_deployments d ON h.deployment_id = d.id
                WHERE h.status = ?
                ORDER BY h.id DESC LIMIT {$limit}
            ");
            $st->execute([$status]);
        } else {
            $st = $this->pdo->query("
                SELECT h.id, h.error_id, h.status, h.confidence, h.model, h.base_version,
                       h.lines_added, h.lines_removed, h.created_at, h.updated_at,
                       e.error_message, d.client_name
                FROM central_hotfixes h
                LEFT JOIN central_error_logs e ON h.error_id = e.id
                LEFT JOIN central_deployments d ON h.deployment_id = d.id
                ORDER BY h.id DESC LIMIT {$limit}
            ");
        }
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        return ['ok' => true, 'count' => count($rows), 'incidents' => $rows];
    }

    private function getHotfixDetails(int $hotfixId): array
    {
        if ($hotfixId <= 0) return ['ok' => false, 'error' => 'Valid hotfix_id is required.'];
        $svc = new HotfixService($this->pdo);
        $hf = $svc->getHotfix($hotfixId);
        if (!$hf) return ['ok' => false, 'error' => "Hotfix #{$hotfixId} not found."];
        return [
            'ok'      => true,
            'hotfix'  => $hf,
            'rollout' => $svc->getRolloutRows($hotfixId),
            'audit'   => $svc->getAuditRows($hotfixId),
        ];
    }

    private function approveHotfixPatch(int $hotfixId, string $note, int $userId): array
    {
        try {
            $svc = new HotfixService($this->pdo);
            $res = $svc->approveAndStartCanary($hotfixId, $userId, 'admin', trim($note) ?: 'Approved via Friday Executive Commander', true, '127.0.0.1');
            return ['ok' => true] + $res;
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    private function rejectHotfixPatch(int $hotfixId, string $note, int $userId): array
    {
        try {
            $svc = new HotfixService($this->pdo);
            $svc->reject($hotfixId, $userId, 'admin', trim($note) ?: 'Rejected via Friday Executive Commander', '127.0.0.1');
            return ['ok' => true, 'hotfix_id' => $hotfixId, 'status' => 'rejected'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    private function verifyHotfixWave(int $hotfixId, int $userId): array
    {
        try {
            $svc = new HotfixService($this->pdo);
            $res = $svc->verifyActiveWave($hotfixId, $userId, 'admin', '127.0.0.1');
            return ['ok' => true] + $res;
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    private function advanceHotfixStage(int $hotfixId, int $userId): array
    {
        try {
            $svc = new HotfixService($this->pdo);
            $res = $svc->advanceWave($hotfixId, $userId, 'admin', '127.0.0.1');
            return ['ok' => true] + $res;
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    private function rollbackHotfix(int $hotfixId, string $note, int $userId): array
    {
        try {
            $svc = new HotfixService($this->pdo);
            $svc->rollback($hotfixId, $userId, trim($note) ?: 'Rolled back via Friday Executive Commander', false, '127.0.0.1');
            return ['ok' => true, 'hotfix_id' => $hotfixId, 'status' => 'rolled_back'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    private function listErrorLogs(array $args): array
    {
        $limit = max(1, min(100, (int)($args['limit'] ?? 20)));
        $unresolvedOnly = !array_key_exists('unresolved_only', $args) || !empty($args['unresolved_only']);
        $where = $unresolvedOnly ? 'WHERE (e.resolved = 0 OR e.resolved IS NULL)' : '';
        $rows = $this->pdo->query("
            SELECT e.id, e.deployment_id, d.client_name, e.error_level, e.error_message,
                   e.file_path, e.line_number, e.occurrences, e.status, e.resolved, e.last_seen_at
            FROM central_error_logs e
            LEFT JOIN central_deployments d ON e.deployment_id = d.id
            {$where}
            ORDER BY e.id DESC LIMIT {$limit}
        ")->fetchAll(PDO::FETCH_ASSOC);
        return ['ok' => true, 'count' => count($rows), 'errors' => $rows];
    }

    private function resolveErrorLog(int $errorId, string $resolvedBy): array
    {
        if ($errorId <= 0) return ['ok' => false, 'error' => 'Valid error_id is required.'];
        $now = $this->nowExpr();
        $st = $this->pdo->prepare("UPDATE central_error_logs SET resolved = 1, status = 'resolved', resolved_by_version = ?, resolved_at = {$now} WHERE id = ?");
        $st->execute([$resolvedBy !== '' ? $resolvedBy : 'Friday', $errorId]);
        return ['ok' => $st->rowCount() > 0, 'error_id' => $errorId, 'status' => 'resolved'];
    }

    private function listAiAgents(?string $department): array
    {
        if ($department !== null && trim($department) !== '') {
            $st = $this->pdo->prepare("SELECT id, slug, name, department, role_description, model, requires_approval, daily_token_limit, status, updated_at FROM ai_agents WHERE LOWER(department) = LOWER(?) ORDER BY id ASC");
            $st->execute([trim($department)]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $rows = $this->pdo->query("SELECT id, slug, name, department, role_description, model, requires_approval, daily_token_limit, status, updated_at FROM ai_agents ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        }
        return ['ok' => true, 'count' => count($rows), 'agents' => $rows];
    }

    private function createAiAgent(array $args): array
    {
        $slug = trim(strtolower(preg_replace('/[^a-zA-Z0-9_-]+/', '-', (string)($args['slug'] ?? ''))));
        $name = trim((string)($args['name'] ?? ''));
        $dept = trim((string)($args['department'] ?? 'Operations'));
        $model = trim((string)($args['model'] ?? 'openai/gpt-oss-120b'));
        if ($slug === '' || $name === '') return ['ok' => false, 'error' => 'slug and name are required.'];
        if (str_contains(strtolower($model), 'openrouter')) return ['ok' => false, 'error' => 'OpenRouter models are disabled. Use Groq, OpenAI, or Gemini.'];
        $now = $this->nowExpr();
        try {
            $st = $this->pdo->prepare("
                INSERT INTO ai_agents (slug, name, department, role_description, model, system_prompt, requires_approval, daily_token_limit, status, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'active', {$now}, {$now})
            ");
            $st->execute([
                $slug,
                $name,
                $dept,
                trim((string)($args['role_description'] ?? '')),
                $model,
                trim((string)($args['system_prompt'] ?? "You are {$name} in the {$dept} department.")),
                !empty($args['requires_approval']) ? 1 : 0,
                max(1000, (int)($args['daily_token_limit'] ?? 50000)),
            ]);
            return ['ok' => true, 'id' => (int)$this->pdo->lastInsertId(), 'slug' => $slug, 'model' => $model];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    private function updateAiAgent(array $args): array
    {
        $slug = trim((string)($args['slug'] ?? ''));
        if ($slug === '') return ['ok' => false, 'error' => 'slug is required.'];
        $fields = [];
        $vals = [];
        foreach (['name', 'department', 'role_description', 'system_prompt', 'status'] as $col) {
            if (isset($args[$col]) && $args[$col] !== '') {
                $fields[] = "{$col} = ?";
                $vals[] = trim((string)$args[$col]);
            }
        }
        if (array_key_exists('requires_approval', $args)) {
            $fields[] = "requires_approval = ?";
            $vals[] = !empty($args['requires_approval']) ? 1 : 0;
        }
        if (isset($args['daily_token_limit'])) {
            $fields[] = "daily_token_limit = ?";
            $vals[] = max(1000, (int)$args['daily_token_limit']);
        }
        if (empty($fields)) return ['ok' => false, 'error' => 'No updatable fields provided.'];
        $fields[] = "updated_at = " . $this->nowExpr();
        $vals[] = $slug;
        $st = $this->pdo->prepare("UPDATE ai_agents SET " . implode(', ', $fields) . " WHERE slug = ?");
        $st->execute($vals);
        return ['ok' => $st->rowCount() > 0, 'slug' => $slug, 'updated_rows' => $st->rowCount()];
    }

    private function updateAiAgentModel(array $args): array
    {
        $model = trim((string)($args['model'] ?? ''));
        if ($model === '') return ['ok' => false, 'error' => 'model is required.'];
        if (str_contains(strtolower($model), 'openrouter')) return ['ok' => false, 'error' => 'OpenRouter models are disabled. Use Groq, OpenAI, Gemini, or auto.'];
        $now = $this->nowExpr();
        $slug = trim((string)($args['slug'] ?? ''));
        $dept = trim((string)($args['department'] ?? ''));
        if ($slug !== '') {
            $st = $this->pdo->prepare("UPDATE ai_agents SET model = ?, updated_at = {$now} WHERE slug = ?");
            $st->execute([$model, $slug]);
            return ['ok' => $st->rowCount() > 0, 'slug' => $slug, 'model' => $model, 'updated_rows' => $st->rowCount()];
        }
        if ($dept !== '') {
            $st = $this->pdo->prepare("UPDATE ai_agents SET model = ?, updated_at = {$now} WHERE LOWER(department) = LOWER(?)");
            $st->execute([$model, $dept]);
            return ['ok' => $st->rowCount() > 0, 'department' => $dept, 'model' => $model, 'updated_rows' => $st->rowCount()];
        }
        return ['ok' => false, 'error' => 'Provide either slug or department.'];
    }

    private function deleteAiAgent(string $slug): array
    {
        $slug = trim($slug);
        if ($slug === '') return ['ok' => false, 'error' => 'slug is required.'];
        if ($slug === 'executive-commander') return ['ok' => false, 'error' => 'Cannot delete the Executive Commander (Friday).'];
        $st = $this->pdo->prepare("DELETE FROM ai_agents WHERE slug = ?");
        $st->execute([$slug]);
        return ['ok' => $st->rowCount() > 0, 'slug' => $slug, 'deleted' => $st->rowCount()];
    }

    private function listAiModels(bool $enabledOnly): array
    {
        $where = $enabledOnly ? 'WHERE is_enabled = 1' : '';
        $rows = $this->pdo->query("SELECT id, model_key, display_name, provider, tier, is_enabled, is_builtin, priority, notes FROM ai_commander_models {$where} ORDER BY priority DESC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
        return ['ok' => true, 'count' => count($rows), 'models' => $rows];
    }

    private function manageAiModels(array $args): array
    {
        $action = strtolower(trim((string)($args['action'] ?? '')));
        $modelKey = trim((string)($args['model_key'] ?? ''));
        if ($modelKey === '') return ['ok' => false, 'error' => 'model_key is required.'];
        if (str_contains(strtolower($modelKey), 'openrouter')) return ['ok' => false, 'error' => 'OpenRouter models are not permitted.'];
        $now = $this->nowExpr();

        if ($action === 'enable' || $action === 'disable') {
            $flag = $action === 'enable' ? 1 : 0;
            $st = $this->pdo->prepare("UPDATE ai_commander_models SET is_enabled = ?, updated_at = {$now} WHERE model_key = ?");
            $st->execute([$flag, $modelKey]);
            return ['ok' => $st->rowCount() > 0, 'model_key' => $modelKey, 'is_enabled' => $flag];
        }
        if ($action === 'delete') {
            $st = $this->pdo->prepare("DELETE FROM ai_commander_models WHERE model_key = ?");
            $st->execute([$modelKey]);
            return ['ok' => $st->rowCount() > 0, 'model_key' => $modelKey, 'deleted' => $st->rowCount()];
        }
        if ($action === 'add') {
            $provider = strtolower(trim((string)($args['provider'] ?? 'groq')));
            if (!in_array($provider, ['groq', 'cerebras', 'openai', 'gemini'], true)) {
                return ['ok' => false, 'error' => 'provider must be groq, cerebras, openai, or gemini.'];
            }
            $tier = strtolower(trim((string)($args['tier'] ?? 'balanced')));
            if (!in_array($tier, ['fast', 'balanced', 'reasoning', 'coding'], true)) {
                $tier = 'balanced';
            }
            $display = trim((string)($args['display_name'] ?? $modelKey));
            $prio = (int)($args['priority'] ?? 90);
            try {
                $st = $this->pdo->prepare("
                    INSERT INTO ai_commander_models (model_key, display_name, provider, tier, is_enabled, is_builtin, priority, created_at, updated_at)
                    VALUES (?, ?, ?, ?, 1, 0, ?, {$now}, {$now})
                ");
                $st->execute([$modelKey, $display, $provider, $tier, $prio]);
                return ['ok' => true, 'model_key' => $modelKey, 'provider' => $provider, 'tier' => $tier];
            } catch (\Throwable $e) {
                return ['ok' => false, 'error' => $e->getMessage()];
            }
        }
        return ['ok' => false, 'error' => "Invalid action: {$action}"];
    }

    private function getSystemSettings(?string $keyFilter): array
    {
        $activeBrain = (string)($this->pdo->query("SELECT model FROM ai_agents WHERE slug = 'executive-commander' LIMIT 1")->fetchColumn() ?: 'auto');
        $providers = [
            'groq_configured'   => trim((string)(getenv('GROQ_API_KEY') ?: '')) !== '',
            'openai_configured' => trim((string)(getenv('OPENAI_API_KEY') ?: '')) !== '',
            'gemini_configured' => trim((string)(getenv('GEMINI_API_KEY') ?: '')) !== '',
        ];
        if ($keyFilter !== null && trim($keyFilter) !== '') {
            $st = $this->pdo->prepare("SELECT entity_key, summary, category, updated_at FROM ai_persistent_memory WHERE scope = 'system_setting' AND entity_key LIKE ? ORDER BY entity_key ASC");
            $st->execute(['%' . trim($keyFilter) . '%']);
        } else {
            $st = $this->pdo->query("SELECT entity_key, summary, category, updated_at FROM ai_persistent_memory WHERE scope = 'system_setting' ORDER BY entity_key ASC");
        }
        return [
            'ok'           => true,
            'active_brain' => $activeBrain,
            'providers'    => $providers,
            'settings'     => $st->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    private function updateSystemSetting(array $args): array
    {
        $key = trim((string)($args['setting_key'] ?? ''));
        $val = (string)($args['value'] ?? '');
        if ($key === '') return ['ok' => false, 'error' => 'setting_key is required.'];
        if (preg_match('/(api_key|password|secret|private_key)/i', $key)) {
            return ['ok' => false, 'error' => 'Refusing to overwrite raw secrets via system setting tool.'];
        }
        return $this->savePersistentMemory([
            'scope'      => 'system_setting',
            'category'   => 'operations_rules',
            'entity_key' => $key,
            'summary'    => $val . (!empty($args['description']) ? ' — ' . trim((string)$args['description']) : ''),
            'importance' => 4,
            'is_core'    => false,
        ], 0);
    }

    private function listLicenses(array $args): array
    {
        $limit = max(1, min(100, (int)($args['limit'] ?? 25)));
        $status = trim((string)($args['status'] ?? ''));
        if ($status !== '') {
            $st = $this->pdo->prepare("SELECT id, product_id, license_key, client_name, client_email, license_type, max_seats, expires_at, status FROM central_licenses WHERE status = ? ORDER BY id DESC LIMIT {$limit}");
            $st->execute([$status]);
        } else {
            $st = $this->pdo->query("SELECT id, product_id, license_key, client_name, client_email, license_type, max_seats, expires_at, status FROM central_licenses ORDER BY id DESC LIMIT {$limit}");
        }
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        return ['ok' => true, 'count' => count($rows), 'licenses' => $rows];
    }

    private function createLicense(array $args): array
    {
        $clientName = trim((string)($args['client_name'] ?? ''));
        if ($clientName === '') return ['ok' => false, 'error' => 'client_name is required.'];
        $productId = max(1, (int)($args['product_id'] ?? 1));
        $email = trim((string)($args['client_email'] ?? ''));
        $type = trim((string)($args['license_type'] ?? 'standard'));
        $maxSeats = max(1, (int)($args['max_seats'] ?? 5));
        $days = max(1, (int)($args['days_valid'] ?? 365));
        $key = 'SO-' . strtoupper(bin2hex(random_bytes(4))) . '-' . strtoupper(bin2hex(random_bytes(4)));
        $expiresAt = gmdate('Y-m-d H:i:s', time() + ($days * 86400));
        $now = $this->nowExpr();
        try {
            $st = $this->pdo->prepare("
                INSERT INTO central_licenses (product_id, license_key, client_name, client_email, license_type, max_seats, expires_at, status, created_at, issued_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'active', {$now}, {$now})
            ");
            $st->execute([$productId, $key, $clientName, $email, $type, $maxSeats, $expiresAt]);
            return ['ok' => true, 'id' => (int)$this->pdo->lastInsertId(), 'license_key' => $key, 'expires_at' => $expiresAt];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    private function createTenant(array $args): array
    {
        $name = trim((string)($args['client_name'] ?? ''));
        $domain = trim((string)($args['deployment_domain'] ?? ''));
        if ($name === '' || $domain === '') return ['ok' => false, 'error' => 'client_name and deployment_domain are required.'];
        $productId = max(1, (int)($args['product_id'] ?? 1));
        $env = trim((string)($args['environment'] ?? 'production'));
        $ver = trim((string)($args['current_version'] ?? '1.0.0'));
        $token = bin2hex(random_bytes(16));
        $hash = hash('sha256', $token);
        $preview = substr($token, 0, 8);
        $now = $this->nowExpr();
        try {
            $st = $this->pdo->prepare("
                INSERT INTO central_deployments (product_id, client_name, deployment_domain, environment, api_ingest_token_hash, token_preview, current_version, status, is_active, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', 1, {$now}, {$now})
            ");
            $st->execute([$productId, $name, $domain, $env, $hash, $preview, $ver]);
            return ['ok' => true, 'deployment_id' => (int)$this->pdo->lastInsertId(), 'client_name' => $name, 'domain' => $domain, 'token_preview' => $preview];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    private function updateTenant(array $args): array
    {
        $depId = (int)($args['deployment_id'] ?? 0);
        if ($depId <= 0) return ['ok' => false, 'error' => 'deployment_id is required.'];
        $fields = [];
        $vals = [];
        foreach (['client_name', 'deployment_domain', 'environment', 'current_version', 'status'] as $col) {
            if (isset($args[$col]) && trim((string)$args[$col]) !== '') {
                $fields[] = "{$col} = ?";
                $vals[] = trim((string)$args[$col]);
            }
        }
        if (array_key_exists('is_active', $args)) {
            $fields[] = "is_active = ?";
            $vals[] = !empty($args['is_active']) ? 1 : 0;
        }
        if (empty($fields)) return ['ok' => false, 'error' => 'No updatable fields provided.'];
        $fields[] = "updated_at = " . $this->nowExpr();
        $vals[] = $depId;
        $st = $this->pdo->prepare("UPDATE central_deployments SET " . implode(', ', $fields) . " WHERE id = ?");
        $st->execute($vals);
        return ['ok' => $st->rowCount() > 0, 'deployment_id' => $depId, 'updated_rows' => $st->rowCount()];
    }

    private function listUsers(int $limit): array
    {
        $limit = max(1, min(100, $limit));
        $rows = $this->pdo->query("SELECT id, name, email, role, created_at, updated_at FROM central_users ORDER BY id ASC LIMIT {$limit}")->fetchAll(PDO::FETCH_ASSOC);
        return ['ok' => true, 'count' => count($rows), 'users' => $rows];
    }

    private function manageUserRole(int $userId, string $role): array
    {
        $role = strtolower(trim($role));
        if ($userId <= 0 || !in_array($role, ['admin', 'operator', 'viewer'], true)) {
            return ['ok' => false, 'error' => 'Valid user_id and role (admin, operator, viewer) are required.'];
        }
        $now = $this->nowExpr();
        $st = $this->pdo->prepare("UPDATE central_users SET role = ?, updated_at = {$now} WHERE id = ?");
        $st->execute([$role, $userId]);
        return ['ok' => $st->rowCount() > 0, 'user_id' => $userId, 'role' => $role];
    }

    private function readSystemLogs(array $args): array
    {
        $logDir = dirname(__DIR__, 2) . '/storage/logs';
        $linesLimit = max(5, min(120, (int)($args['lines'] ?? 40)));
        $requested = basename(trim((string)($args['log_file'] ?? '')));
        $files = [];
        $tail = [];
        if (is_dir($logDir)) {
            foreach (glob($logDir . '/*.log') ?: [] as $fp) {
                $files[] = basename($fp);
            }
            $target = $requested !== '' ? ($logDir . '/' . $requested) : ($logDir . '/ai_dispatch.log');
            if (is_file($target) && is_readable($target)) {
                $all = @file($target, FILE_IGNORE_NEW_LINES) ?: [];
                $tail = array_slice($all, -$linesLimit);
            }
        }

        $workerRuns = [];
        $stuckTasks = [];
        $stuckHotfixes = [];
        try {
            $workerRuns = $this->pdo->query("SELECT id, run_source, tasks_claimed, tasks_completed, tasks_failed, duration_ms, status, error_message, created_at FROM ai_cloud_worker_runs ORDER BY id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {}
        try {
            $stuckTasks = $this->pdo->query("SELECT id, agent_id, status, error_message, started_at, completed_at FROM ai_tasks WHERE status IN ('failed','processing') ORDER BY id DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {}
        try {
            $stuckHotfixes = $this->pdo->query("SELECT id, error_id, status, model, current_step, diagnosis, updated_at FROM central_hotfixes WHERE status IN ('drafting','failed') ORDER BY id DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {}

        return [
            'ok'             => true,
            'log_files'      => $files,
            'log_tail'       => $tail,
            'worker_runs'    => $workerRuns,
            'stuck_tasks'    => $stuckTasks,
            'stuck_hotfixes' => $stuckHotfixes,
        ];
    }

    private function runHealthDiagnostics(bool $autoHeal, int $userId): array
    {
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $report = [
            'ok'             => true,
            'db_driver'      => $driver,
            'providers'      => [
                'groq'   => trim((string)(getenv('GROQ_API_KEY') ?: '')) !== '',
                'openai' => trim((string)(getenv('OPENAI_API_KEY') ?: '')) !== '',
                'gemini' => trim((string)(getenv('GEMINI_API_KEY') ?: '')) !== '',
            ],
            'counts'         => [],
            'healed_actions' => [],
        ];

        try {
            $report['counts']['open_errors'] = (int)$this->pdo->query("SELECT COUNT(*) FROM central_error_logs WHERE status = 'open'")->fetchColumn();
            $report['counts']['open_tickets'] = (int)$this->pdo->query("SELECT COUNT(*) FROM central_support_tickets WHERE status IN ('open','in_progress')")->fetchColumn();
            $report['counts']['drafting_hotfixes'] = (int)$this->pdo->query("SELECT COUNT(*) FROM central_hotfixes WHERE status = 'drafting'")->fetchColumn();
            $report['counts']['failed_hotfixes'] = (int)$this->pdo->query("SELECT COUNT(*) FROM central_hotfixes WHERE status = 'failed'")->fetchColumn();
            $report['counts']['queued_ai_tasks'] = (int)$this->pdo->query("SELECT COUNT(*) FROM ai_tasks WHERE status = 'queued'")->fetchColumn();
            $report['counts']['failed_ai_tasks'] = (int)$this->pdo->query("SELECT COUNT(*) FROM ai_tasks WHERE status = 'failed'")->fetchColumn();
            $report['counts']['agents_on_auto'] = (int)$this->pdo->query("SELECT COUNT(*) FROM ai_agents WHERE model = 'auto'")->fetchColumn();
        } catch (\Throwable $e) {
            $report['count_warning'] = $e->getMessage();
        }

        if ($autoHeal) {
            try {
                $requeued = $this->pdo->exec("UPDATE ai_tasks SET status = 'queued', error_message = NULL, started_at = NULL, completed_at = NULL WHERE status = 'failed' AND error_message LIKE '%HTTP 429%'");
                if ($requeued > 0) {
                    $report['healed_actions'][] = "Re-queued {$requeued} HTTP 429 failed AI task(s).";
                }
            } catch (\Throwable) {}

            try {
                require_once dirname(__DIR__) . '/Hotfix/HotfixService.php';
                $hfSvc = new \FleetHub\Hotfix\HotfixService($this->pdo);
                $staleIds = $this->pdo->query("SELECT id FROM central_hotfixes WHERE status = 'drafting' ORDER BY id ASC LIMIT 5")->fetchAll(PDO::FETCH_COLUMN);
                foreach ($staleIds as $hid) {
                    $res = $hfSvc->recoverStaleDraft((int)$hid, 45);
                    if ($res && ($res['status'] ?? '') !== 'drafting') {
                        $report['healed_actions'][] = "Recovered stalled hotfix #{$hid} -> {$res['status']}.";
                    }
                }
            } catch (\Throwable $e) {
                $report['healed_actions'][] = 'Hotfix recovery error: ' . $e->getMessage();
            }
        }

        return $report;
    }

    private function retryOrResetHotfix(array $args, int $userId): array
    {
        $hfId = (int)($args['hotfix_id'] ?? 0);
        $mode = strtolower(trim((string)($args['mode'] ?? 'retry')));
        if ($hfId <= 0) {
            return ['ok' => false, 'error' => 'Valid hotfix_id is required.'];
        }
        require_once dirname(__DIR__) . '/Hotfix/HotfixService.php';
        $hfSvc = new \FleetHub\Hotfix\HotfixService($this->pdo);
        $hf = $hfSvc->getHotfix($hfId);
        if (!$hf) {
            return ['ok' => false, 'error' => "Hotfix #{$hfId} not found."];
        }

        if ($mode === 'reset') {
            $res = $hfSvc->forceResetStage($hfId, $userId, 'admin', (string)($args['target_status'] ?? ''), (string)($args['note'] ?? 'Reset by Friday'), 'friday');
            return ['ok' => true] + $res;
        }

        $now = $this->nowExpr();
        $this->pdo->prepare("UPDATE central_hotfixes SET status = 'drafting', updated_at = {$now} WHERE id = ?")->execute([$hfId]);
        $dispatchMode = $hfSvc->dispatchDraftWorker((int)$hf['error_id'], $hfId, $userId ?: null);
        $updated = $hfSvc->getHotfix($hfId);
        return [
            'ok'        => true,
            'hotfix_id' => $hfId,
            'mode'      => $dispatchMode,
            'status'    => $updated['status'] ?? 'drafting',
            'diagnosis' => $updated['diagnosis'] ?? null,
        ];
    }

    private function listSupportTickets(array $args): array
    {
        $limit = max(1, min(100, (int)($args['limit'] ?? 30)));
        $status = trim((string)($args['status'] ?? ''));
        if ($status !== '' && in_array($status, ['open', 'in_progress', 'resolved', 'closed'], true)) {
            $st = $this->pdo->prepare("SELECT t.id, t.ticket_reference, t.subject, t.priority, t.status, t.requester_name, t.created_at, d.client_name FROM central_support_tickets t LEFT JOIN central_deployments d ON t.deployment_id = d.id WHERE t.status = ? ORDER BY t.id DESC LIMIT {$limit}");
            $st->execute([$status]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $rows = $this->pdo->query("SELECT t.id, t.ticket_reference, t.subject, t.priority, t.status, t.requester_name, t.created_at, d.client_name FROM central_support_tickets t LEFT JOIN central_deployments d ON t.deployment_id = d.id ORDER BY t.id DESC LIMIT {$limit}")->fetchAll(PDO::FETCH_ASSOC);
        }
        return ['ok' => true, 'count' => count($rows), 'tickets' => $rows];
    }

    private function updateSupportTicket(int $ticketId, string $status): array
    {
        $status = strtolower(trim($status));
        if ($ticketId <= 0 || !in_array($status, ['open', 'in_progress', 'resolved', 'closed'], true)) {
            return ['ok' => false, 'error' => 'Valid ticket_id and status (open, in_progress, resolved, closed) are required.'];
        }
        $now = $this->nowExpr();
        $st = $this->pdo->prepare("UPDATE central_support_tickets SET status = ?, updated_at = {$now} WHERE id = ?");
        $st->execute([$status, $ticketId]);
        return ['ok' => $st->rowCount() > 0, 'ticket_id' => $ticketId, 'status' => $status];
    }

    private function dispatchTicketToHotfix(int $ticketId, int $userId): array
    {
        if ($ticketId <= 0) {
            return ['ok' => false, 'error' => 'Valid ticket_id is required.'];
        }
        require_once dirname(__DIR__) . '/Hotfix/HotfixService.php';
        $hfSvc = new \FleetHub\Hotfix\HotfixService($this->pdo);
        $res = $hfSvc->dispatchFromTicket($ticketId, $userId ?: null);
        return ['ok' => true] + $res;
    }

    private function nowExpr(): string
    {
        return ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
    }
}
