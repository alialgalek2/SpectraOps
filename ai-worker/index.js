import path from 'node:path';
import { fileURLToPath } from 'node:url';
import dotenv from 'dotenv';
import cron from 'node-cron';

const __dirname = path.dirname(fileURLToPath(import.meta.url));

// Load root SpectraOps .env first (reusing GROQ_API_KEY & SPECTRA_WORKER_KEY), then local .env overrides
dotenv.config({ path: path.resolve(__dirname, '../.env') });
dotenv.config({ path: path.resolve(__dirname, '.env'), override: true });

const GROQ_API_KEY = (process.env.GROQ_API_KEY || '').trim();
const GROQ_BASE_URL = (process.env.GROQ_BASE_URL || 'https://api.groq.com/openai/v1').replace(/\/+$/, '');
const DEFAULT_GROQ_MODEL = (process.env.DEFAULT_GROQ_MODEL || 'openai/gpt-oss-120b').trim();
const SPECTRA_WORKER_KEY = (process.env.SPECTRA_WORKER_KEY || '').trim();
const SPECTRA_BASE_URL = (process.env.SPECTRA_BASE_URL || 'http://localhost:8080/SPECTRAOPS/public').replace(/\/+$/, '');
const SPECTRA_API_BASE = (process.env.SPECTRA_API_BASE || `${SPECTRA_BASE_URL}/api/ai`).replace(/\/+$/, '');
const WORKER_POLL_MS = Math.max(1000, Number(process.env.WORKER_POLL_MS || 5000));
const HEARTBEAT_MS = Math.max(5000, Number(process.env.HEARTBEAT_MS || 30000));
const BRIEFING_CRON = process.env.BRIEFING_CRON || '30 7 * * *';
const COLLECTIONS_CRON = process.env.COLLECTIONS_CRON || '0 9 * * *';
const MARKETING_CRON = process.env.MARKETING_CRON || '0 8 * * 1';
const DELIVERY_CRON = process.env.DELIVERY_CRON || '0 10 * * *';
const COMMANDER_HEARTBEAT_CRON = process.env.COMMANDER_HEARTBEAT_CRON || '0 */4 * * *';
const BRIEFING_TZ = process.env.BRIEFING_TZ || undefined;

if (!GROQ_API_KEY) {
  console.error('[ai-worker] WARNING: Missing GROQ_API_KEY in ../.env or .env. Set GROQ_API_KEY before starting the worker.');
  process.exit(1);
}
if (!SPECTRA_WORKER_KEY) {
  console.error('[ai-worker] Missing SPECTRA_WORKER_KEY in ../.env or .env');
  process.exit(1);
}

const ACTIVE_SLUGS = [
  'speed-responder',
  'proposal-writer',
  'morning-reporter',
  'invoicer',
  'payment-matcher',
  'payment-reminder',
  'ticket-router',
  'follow-up-agent',
  'content-manager',
  'trend-researcher',
  'copywriter',
  'ad-writer',
  'lead-capture',
  'project-tracker',
  'quality-check',
  'sop-writer',
  'onboarding-agent',
];

// Approximate Groq USD per 1M tokens for spend telemetry
const PRICING = {
  'openai/gpt-oss-120b': { in: 0.15, out: 0.60 },
  'openai/gpt-oss-20b': { in: 0.075, out: 0.30 },
  'qwen/qwen3.8-27b': { in: 0.80, out: 4.00 },
  'llama-3.3-70b-versatile': { in: 0.59, out: 0.79 },
};

function estimateCostUsd(model, promptTokens, completionTokens) {
  const rate = PRICING[model] || PRICING['openai/gpt-oss-120b'];
  return Number((((promptTokens / 1_000_000) * rate.in) + ((completionTokens / 1_000_000) * rate.out)).toFixed(6));
}

async function apiRequest(routePath, method = 'GET', body = null) {
  const url = `${SPECTRA_API_BASE}/${routePath.replace(/^\/+/, '')}`;
  const res = await fetch(url, {
    method,
    headers: {
      'Content-Type': 'application/json',
      'X-Spectra-Worker-Key': SPECTRA_WORKER_KEY,
    },
    body: body !== null ? JSON.stringify(body) : undefined,
  });

  const text = await res.text();
  let json;
  try {
    json = JSON.parse(text);
  } catch {
    throw new Error(`HTTP ${res.status} non-JSON response from ${url}: ${text.slice(0, 200)}`);
  }

  if (!res.ok || json.status === 'error') {
    throw new Error(json.message || `HTTP ${res.status} error from ${url}`);
  }
  return json.data;
}

function buildPrompts(claimed) {
  const task = claimed.task || {};
  const agent = claimed.agent || {};
  const kbList = Array.isArray(claimed.knowledge_base) ? claimed.knowledge_base : [];
  const kbBlock = kbList.length > 0
    ? kbList.map((k) => `[${k.category.toUpperCase()} | ${k.lang.toUpperCase()}] ${k.title}:\n${k.content}`).join('\n\n')
    : 'No knowledge base entries provided.';

  const compiledSystemPrompt = [
    agent.system_prompt || 'You are a SpectraOps AI Workforce agent.',
    '',
    '### Company Knowledge Base',
    kbBlock,
    '',
    'You MUST respond with a valid JSON object matching the schema: {"reply_subject": string, "draft_body": string, "risk_level": "low"|"medium"|"high", "requires_human_signoff": boolean, "summary": string}.',
  ].join('\n');

  const payload = task.input_payload || {};
  let taskPrompt = '';
  if (agent.slug === 'speed-responder') {
    taskPrompt = [
      'Process this incoming lead/inquiry and return a valid JSON object with keys:',
      '{"reply_subject": string, "draft_body": string, "risk_level": "low"|"medium"|"high", "requires_human_signoff": boolean, "summary": string}',
      '',
      'Lead payload:',
      JSON.stringify(payload, null, 2),
    ].join('\n');
  } else if (agent.slug === 'proposal-writer') {
    taskPrompt = [
      'Generate a structured quotation/proposal draft grounded in the Company Knowledge Base. Return a valid JSON object with keys:',
      '{"reply_subject": string, "draft_body": string, "risk_level": "low"|"medium"|"high", "requires_human_signoff": boolean, "summary": string}',
      '',
      'Quote request payload:',
      JSON.stringify(payload, null, 2),
    ].join('\n');
  } else if (agent.slug === 'morning-reporter') {
    taskPrompt = [
      'Compile today\'s 7:30 AM executive briefing from the live metrics below. Return a valid JSON object with keys:',
      '{"reply_subject": string, "draft_body": string, "what_came_in": [string], "what_went_out": [string], "needs_your_yes": [string], "raw_markdown": string, "risk_level": "low", "requires_human_signoff": false, "summary": string}',
      '',
      'Live telemetry & task payload:',
      JSON.stringify(payload, null, 2),
    ].join('\n');
  } else if (agent.slug === 'invoicer') {
    taskPrompt = [
      'Convert this quote/billing request into a bilingual itemized invoice with Sudanese payment instructions (Bankak, Fawry, OCash, or cash). Return a valid JSON object with keys:',
      '{"reply_subject": string, "draft_body": string, "risk_level": "low"|"medium"|"high", "requires_human_signoff": true, "summary": string, "structured_data": {"language": "en"|"ar", "currency": "SDG"|"USD", "payment_channel": "bankak"|"fawry"|"ocash"|"cash", "due_days": number, "line_items": [{"item": string, "qty": number, "unit_price": number}], "subtotal": number, "total_amount": number}}',
      '',
      'Billing payload:',
      JSON.stringify(payload, null, 2),
    ].join('\n');
  } else if (agent.slug === 'payment-matcher') {
    taskPrompt = [
      'Reconcile this Sudanese payment receipt against the referenced invoice. If is_duplicate_ref is true or amounts/currencies mismatch, set risk_level="high" and verification_status="flagged". Return a valid JSON object with keys:',
      '{"reply_subject": string, "draft_body": string, "risk_level": "low"|"medium"|"high", "requires_human_signoff": true, "summary": string, "structured_data": {"confidence_score": number, "verification_status": "matched"|"flagged", "anomaly_flags": [string]}}',
      '',
      'Receipt & invoice payload:',
      JSON.stringify(payload, null, 2),
    ].join('\n');
  } else if (agent.slug === 'payment-reminder') {
    taskPrompt = [
      'Draft a polite Day-7 or firmer Day-14 payment reminder in the client language (EN/AR) with Sudanese settlement options. Return a valid JSON object with keys:',
      '{"reply_subject": string, "draft_body": string, "risk_level": "low"|"medium"|"high", "requires_human_signoff": true, "summary": string}',
      '',
      'Overdue/unpaid invoice payload:',
      JSON.stringify(payload, null, 2),
    ].join('\n');
  } else if (agent.slug === 'ticket-router') {
    taskPrompt = [
      'Triage this support ticket and draft an initial bilingual troubleshooting reply. Return a valid JSON object with keys:',
      '{"reply_subject": string, "draft_body": string, "risk_level": "low"|"medium"|"high", "requires_human_signoff": true, "summary": string, "structured_data": {"product": string, "urgency": "low"|"medium"|"high"|"critical", "category": string}}',
      '',
      'Support ticket payload:',
      JSON.stringify(payload, null, 2),
    ].join('\n');
  } else if (agent.slug === 'follow-up-agent') {
    taskPrompt = [
      'Draft a helpful Day-1, Day-3, or Day-7 follow-up message for this sent quote. Return a valid JSON object with keys:',
      '{"reply_subject": string, "draft_body": string, "risk_level": "low"|"medium"|"high", "requires_human_signoff": true, "summary": string}',
      '',
      'Unconverted quote payload:',
      JSON.stringify(payload, null, 2),
    ].join('\n');
  } else if (agent.slug === 'trend-researcher') {
    taskPrompt = [
      'Research Sudan & MENA IT/POS/EdTech trends and return structured topic briefs as a valid JSON object with keys:',
      '{"reply_subject": string, "draft_body": string, "risk_level": "low", "requires_human_signoff": false, "summary": string, "structured_data": {"campaign_name": string, "topics": [{"topic_title": string, "channel": "blog_wp"|"facebook"|"instagram"|"linkedin"|"whatsapp_broadcast"|"google_ads", "language": "en"|"ar"|"both", "seo_keywords": string, "angle": string}]}}',
      '',
      'Research scope:',
      JSON.stringify(payload, null, 2),
    ].join('\n');
  } else if (agent.slug === 'content-manager') {
    taskPrompt = [
      'Plan a weekly bilingual EN/AR content calendar from these topics. Return a valid JSON object with keys:',
      '{"reply_subject": string, "draft_body": string, "risk_level": "low", "requires_human_signoff": true, "summary": string, "structured_data": {"campaign_name": string, "items": [{"channel": "blog_wp"|"facebook"|"instagram"|"linkedin"|"whatsapp_broadcast"|"google_ads", "content_type": "blog_post"|"social_post"|"ad_copy", "language": "en"|"ar"|"both", "topic_title": string, "seo_keywords": string, "scheduled_date": "YYYY-MM-DD"}]}}',
      '',
      'Input topics:',
      JSON.stringify(payload, null, 2),
    ].join('\n');
  } else if (agent.slug === 'copywriter') {
    taskPrompt = [
      'Write a bilingual EN/AR SEO blog post or social post grounded in the Knowledge Base. Return a valid JSON object with keys:',
      '{"reply_subject": string, "draft_body": string, "risk_level": "low", "requires_human_signoff": true, "summary": string, "structured_data": {"topic_title": string, "seo_keywords": string, "channel": string, "language": "en"|"ar"|"both"}}',
      '',
      'Content brief:',
      JSON.stringify(payload, null, 2),
    ].join('\n');
  } else if (agent.slug === 'ad-writer') {
    taskPrompt = [
      'Write Meta, Google, or LinkedIn ad copy variations in EN/AR. Return a valid JSON object with keys:',
      '{"reply_subject": string, "draft_body": string, "risk_level": "low"|"medium", "requires_human_signoff": true, "summary": string, "structured_data": {"platform": string, "headline": string, "primary_text": string, "cta": string, "target_audience": string, "language": "en"|"ar"|"both"}}',
      '',
      'Ad brief:',
      JSON.stringify(payload, null, 2),
    ].join('\n');
  } else if (agent.slug === 'lead-capture') {
    taskPrompt = [
      'Qualify this incoming social DM / WhatsApp / landing lead and score buying intent. Return a valid JSON object with keys:',
      '{"reply_subject": string, "draft_body": string, "risk_level": "low", "requires_human_signoff": false, "summary": string, "structured_data": {"interested_product": string, "intent_score": "low"|"medium"|"high", "language": "en"|"ar"}}',
      '',
      'Social lead payload:',
      JSON.stringify(payload, null, 2),
    ].join('\n');
  } else if (agent.slug === 'project-tracker') {
    taskPrompt = [
      'Review this client rollout project and draft a concise progress update in EN/AR. Return a valid JSON object with keys:',
      '{"reply_subject": string, "draft_body": string, "risk_level": "low"|"medium"|"high", "requires_human_signoff": true, "summary": string, "structured_data": {"stage": string, "stalled_reasons": [string]}}',
      '',
      'Project payload:',
      JSON.stringify(payload, null, 2),
    ].join('\n');
  } else if (agent.slug === 'quality-check') {
    taskPrompt = [
      'Run a pre-delivery QA audit (SSL, backups, SpectraOps license, Bankak/Fawry/OCash, Arabic RTL UI). If any critical check fails, set qa_status="failed" and risk_level="high". Return a valid JSON object with keys:',
      '{"reply_subject": string, "draft_body": string, "risk_level": "low"|"medium"|"high", "requires_human_signoff": true, "summary": string, "structured_data": {"qa_status": "passed"|"failed", "blockers": [string]}}',
      '',
      'Deployment QA payload:',
      JSON.stringify(payload, null, 2),
    ].join('\n');
  } else if (agent.slug === 'sop-writer') {
    taskPrompt = [
      'Convert these technical notes into a structured bilingual EN/AR Standard Operating Procedure. Return a valid JSON object with keys:',
      '{"reply_subject": string, "draft_body": string, "risk_level": "low", "requires_human_signoff": true, "summary": string, "structured_data": {"title": string, "category": "sop", "lang": "en"|"ar"|"both", "content": string}}',
      '',
      'Technical notes:',
      JSON.stringify(payload, null, 2),
    ].join('\n');
  } else if (agent.slug === 'onboarding-agent') {
    taskPrompt = [
      'Generate a bilingual EN/AR client welcome kit, training schedule, and Day-1/Day-7 checklist. Return a valid JSON object with keys:',
      '{"reply_subject": string, "draft_body": string, "risk_level": "low", "requires_human_signoff": true, "summary": string}',
      '',
      'Project kickoff payload:',
      JSON.stringify(payload, null, 2),
    ].join('\n');
  } else {
    taskPrompt = `Execute task payload and return a valid JSON object:\n${JSON.stringify(payload, null, 2)}`;
  }

  return { compiledSystemPrompt, taskPrompt };
}

async function callGroqChat(model, compiledSystemPrompt, taskPrompt) {
  const res = await fetch(`${GROQ_BASE_URL}/chat/completions`, {
    method: 'POST',
    headers: {
      'Authorization': `Bearer ${GROQ_API_KEY}`,
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({
      model,
      messages: [
        { role: 'system', content: compiledSystemPrompt },
        { role: 'user', content: taskPrompt },
      ],
      temperature: 0.3,
      response_format: { type: 'json_object' },
    }),
  });

  const data = await res.json().catch(() => ({}));
  if (!res.ok) {
    const errMsg = data?.error?.message || `Groq HTTP ${res.status}`;
    throw new Error(errMsg);
  }
  return data;
}

let isProcessing = false;

async function pollOnce() {
  if (isProcessing) return;
  isProcessing = true;
  let claimed = null;
  try {
    claimed = await apiRequest('worker/next-task', 'GET');
    if (!claimed || !claimed.task || !claimed.task.id) {
      return;
    }

    const taskId = claimed.task.id;
    const agent = claimed.agent || {};
    const model = agent.model || DEFAULT_GROQ_MODEL;
    const { compiledSystemPrompt, taskPrompt } = buildPrompts(claimed);
    console.log(`[ai-worker] Claimed task #${taskId} (${agent.slug}, model=${model})`);

    const data = await callGroqChat(model, compiledSystemPrompt, taskPrompt);
    const rawText = String(data?.choices?.[0]?.message?.content || '').trim();
    let outputJson;
    try {
      outputJson = JSON.parse(rawText);
    } catch {
      outputJson = { draft_body: rawText, parse_warning: 'Fallback raw text' };
    }

    const inputTokens = Number(data?.usage?.prompt_tokens || 0);
    const outputTokens = Number(data?.usage?.completion_tokens || 0);
    const estimatedCostUsd = estimateCostUsd(model, inputTokens, outputTokens);

    const completionRes = await apiRequest(`worker/tasks/${taskId}/complete`, 'POST', {
      output_payload: outputJson,
      provider: 'groq',
      model,
      input_tokens: inputTokens,
      output_tokens: outputTokens,
      estimated_cost_usd: estimatedCostUsd,
    });

    console.log(`[ai-worker] Completed task #${taskId} -> status=${completionRes?.status}, tokens=${inputTokens + outputTokens}, cost=$${estimatedCostUsd}`);
  } catch (err) {
    console.error('[ai-worker] Poll/execution error:', err.message);
    if (claimed && claimed.task && claimed.task.id) {
      try {
        await apiRequest(`worker/tasks/${claimed.task.id}/fail`, 'POST', {
          error_message: err.message || 'Groq execution error',
        });
      } catch (failErr) {
        console.error('[ai-worker] Failed to report task failure:', failErr.message);
      }
    }
  } finally {
    isProcessing = false;
  }
}

async function sendHeartbeat() {
  try {
    await apiRequest('worker/heartbeat', 'POST', { active_agent_slugs: ACTIVE_SLUGS });
  } catch (err) {
    console.error('[ai-worker] Heartbeat error:', err.message);
  }
}

// Schedule daily 7:30 AM Morning Briefing
cron.schedule(
  BRIEFING_CRON,
  async () => {
    try {
      const res = await apiRequest('worker/trigger-briefing', 'POST', { trigger_source: 'cron_730am' });
      console.log(`[ai-worker] Scheduled morning briefing queued -> task_id=${res?.task_id}`);
    } catch (err) {
      console.error('[ai-worker] Failed to queue scheduled briefing:', err.message);
    }
  },
  BRIEFING_TZ ? { timezone: BRIEFING_TZ } : undefined
);

// Schedule daily 9:00 AM Collections & Quote Follow-Up Sweep
cron.schedule(
  COLLECTIONS_CRON,
  async () => {
    try {
      const res = await apiRequest('worker/run-collections-sweep', 'POST', {});
      console.log(`[ai-worker] Collections sweep -> reminders=${res?.reminders_queued || 0}, followups=${res?.followups_queued || 0}`);
    } catch (err) {
      console.error('[ai-worker] Failed to run collections sweep:', err.message);
    }
  },
  BRIEFING_TZ ? { timezone: BRIEFING_TZ } : undefined
);

// Schedule Mondays at 08:00 AM Marketing Trend & Content Sweep
cron.schedule(
  MARKETING_CRON,
  async () => {
    try {
      const res = await apiRequest('worker/run-marketing-sweep', 'POST', {});
      console.log(`[ai-worker] Marketing sweep queued -> task_id=${res?.task_id}`);
    } catch (err) {
      console.error('[ai-worker] Failed to run marketing sweep:', err.message);
    }
  },
  BRIEFING_TZ ? { timezone: BRIEFING_TZ } : undefined
);

// Schedule daily at 10:00 AM Delivery Project Check-In Sweep
cron.schedule(
  DELIVERY_CRON,
  async () => {
    try {
      const res = await apiRequest('worker/run-delivery-sweep', 'POST', {});
      console.log(`[ai-worker] Delivery sweep -> projects_queued=${res?.projects_queued || 0}`);
    } catch (err) {
      console.error('[ai-worker] Failed to run delivery sweep:', err.message);
    }
  },
  BRIEFING_TZ ? { timezone: BRIEFING_TZ } : undefined
);

// Schedule proactive Executive Commander heartbeat (every 4 hours by default)
cron.schedule(
  COMMANDER_HEARTBEAT_CRON,
  async () => {
    try {
      const res = await apiRequest('worker/commander-heartbeat', 'POST', {});
      console.log(`[ai-worker] Commander heartbeat -> alerts=${res?.alerts_count || 0}`);
    } catch (err) {
      console.error('[ai-worker] Failed commander heartbeat:', err.message);
    }
  },
  BRIEFING_TZ ? { timezone: BRIEFING_TZ } : undefined
);

console.log(`[ai-worker] Started (Groq). API=${SPECTRA_API_BASE}, poll=${WORKER_POLL_MS}ms, cron="${BRIEFING_CRON}"`);
await sendHeartbeat();
await pollOnce();

setInterval(sendHeartbeat, HEARTBEAT_MS);
setInterval(pollOnce, WORKER_POLL_MS);
