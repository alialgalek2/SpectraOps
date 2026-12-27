<?php
declare(strict_types=1);

namespace FleetHub\Services;

use PDO;
use RuntimeException;

require_once __DIR__ . '/AiDispatchService.php';
require_once __DIR__ . '/MobileCommanderController.php';

class AiWorkforceService
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function enqueueLead(array $payload): array
    {
        $name = trim((string)($payload['name'] ?? ''));
        $email = trim((string)($payload['email'] ?? ''));
        $phone = trim((string)($payload['phone'] ?? ''));
        $language = strtolower(trim((string)($payload['language'] ?? 'en')));
        if (!in_array($language, ['en', 'ar'], true)) {
            $language = 'en';
        }
        $inquiryType = strtolower(trim((string)($payload['inquiry_type'] ?? 'general')));
        if (!in_array($inquiryType, ['general', 'quote'], true)) {
            $inquiryType = 'general';
        }
        $message = trim((string)($payload['message'] ?? ''));
        if ($name === '' && $email === '' && $message === '') {
            throw new RuntimeException('Lead payload must include at least name, email, or message.', 400);
        }

        $speedId = $this->getAgentIdBySlug('speed-responder');
        if ($speedId <= 0) {
            throw new RuntimeException('speed-responder agent is not registered.', 500);
        }

        $cleanInput = [
            'name'            => $name,
            'email'           => $email,
            'phone'           => $phone,
            'language'        => $language,
            'inquiry_type'    => $inquiryType,
            'message'         => $message,
            'requested_items' => is_array($payload['requested_items'] ?? null) ? $payload['requested_items'] : [],
        ];
        $jsonInput = json_encode($cleanInput, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $now = $this->nowExpr();
        $ins = $this->pdo->prepare("
            INSERT INTO ai_tasks (agent_id, parent_task_id, trigger_source, input_payload, status, created_at)
            VALUES (?, NULL, 'website_lead', ?, 'queued', {$now})
        ");
        $ins->execute([$speedId, $jsonInput]);
        $firstTaskId = (int)$this->pdo->lastInsertId();

        $chainedTaskId = null;
        if ($inquiryType === 'quote') {
            $proposalId = $this->getAgentIdBySlug('proposal-writer');
            if ($proposalId > 0) {
                $ins2 = $this->pdo->prepare("
                    INSERT INTO ai_tasks (agent_id, parent_task_id, trigger_source, input_payload, status, created_at)
                    VALUES (?, ?, 'agent_handoff', ?, 'queued', {$now})
                ");
                $ins2->execute([$proposalId, $firstTaskId, $jsonInput]);
                $chainedTaskId = (int)$this->pdo->lastInsertId();
            }
        }

        return [
            'task_id'         => $firstTaskId,
            'chained_task_id' => $chainedTaskId,
            'inquiry_type'    => $inquiryType,
        ];
    }

    public function claimNextTask(): ?array
    {
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $now = $this->nowExpr();

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->pdo->beginTransaction();
            try {
                if ($driver === 'mysql') {
                    // Use FOR UPDATE SKIP LOCKED on MySQL 8+ (fallback to FOR UPDATE on older MariaDB)
                    $sql = "
                        SELECT t.id, t.agent_id, t.parent_task_id, t.trigger_source, t.input_payload, t.created_at,
                               a.slug, a.name, a.department, a.model, a.system_prompt, a.requires_approval, a.daily_token_limit
                        FROM ai_tasks t
                        JOIN ai_agents a ON t.agent_id = a.id
                        WHERE t.status = 'queued' AND a.status = 'active'
                        ORDER BY t.id ASC
                        LIMIT 1
                    ";
                    try {
                        $stmt = $this->pdo->query($sql . " FOR UPDATE SKIP LOCKED");
                    } catch (\Throwable) {
                        $stmt = $this->pdo->query($sql . " FOR UPDATE");
                    }
                } else {
                    $stmt = $this->pdo->query("
                        SELECT t.id, t.agent_id, t.parent_task_id, t.trigger_source, t.input_payload, t.created_at,
                               a.slug, a.name, a.department, a.model, a.system_prompt, a.requires_approval, a.daily_token_limit
                        FROM ai_tasks t
                        JOIN ai_agents a ON t.agent_id = a.id
                        WHERE t.status = 'queued' AND a.status = 'active'
                        ORDER BY t.id ASC
                        LIMIT 1
                    ");
                }

                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$row) {
                    $this->pdo->commit();
                    return null;
                }

                $taskId = (int)$row['id'];
                $agentId = (int)$row['agent_id'];
                $dailyLimit = (int)$row['daily_token_limit'];

                // Check today's token spend for this agent
                $todayTokens = $this->getTodayAgentTokens($agentId);
                if ($dailyLimit > 0 && $todayTokens >= $dailyLimit) {
                    $this->pdo->prepare("
                        UPDATE ai_tasks
                        SET status = 'failed', error_message = 'Daily token budget exceeded', completed_at = {$now}
                        WHERE id = ?
                    ")->execute([$taskId]);
                    $this->pdo->commit();
                    continue;
                }

                $this->pdo->prepare("UPDATE ai_tasks SET status = 'processing', started_at = {$now} WHERE id = ?")
                    ->execute([$taskId]);
                $this->pdo->commit();

                $kb = $this->pdo->query("
                    SELECT id, category, title, content, lang
                    FROM ai_knowledge_base
                    WHERE is_active = 1
                    ORDER BY category ASC, id ASC
                ")->fetchAll(PDO::FETCH_ASSOC);

                return [
                    'task' => [
                        'id'             => $taskId,
                        'agent_id'       => $agentId,
                        'parent_task_id' => $row['parent_task_id'] ? (int)$row['parent_task_id'] : null,
                        'trigger_source' => $row['trigger_source'],
                        'input_payload'  => json_decode((string)$row['input_payload'], true) ?: [],
                        'created_at'     => $row['created_at'],
                    ],
                    'agent' => [
                        'id'                => $agentId,
                        'slug'              => $row['slug'],
                        'name'              => $row['name'],
                        'department'        => $row['department'],
                        'model'             => $row['model'],
                        'system_prompt'     => $row['system_prompt'],
                        'requires_approval' => (int)$row['requires_approval'],
                        'daily_token_limit' => $dailyLimit,
                    ],
                    'knowledge_base' => $kb,
                ];
            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $e;
            }
        }

        return null;
    }

    public function completeTask(int $taskId, array $data): array
    {
        $stmt = $this->pdo->prepare("
            SELECT t.*, a.slug, a.model AS agent_model, a.requires_approval
            FROM ai_tasks t
            JOIN ai_agents a ON t.agent_id = a.id
            WHERE t.id = ? LIMIT 1
        ");
        $stmt->execute([$taskId]);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$task) {
            throw new RuntimeException("Task #{$taskId} not found.", 404);
        }

        $now = $this->nowExpr();
        $agentId = (int)$task['agent_id'];
        $outputPayload = is_array($data['output_payload'] ?? null) ? $data['output_payload'] : [];
        $inputTokens = max(0, (int)($data['input_tokens'] ?? 0));
        $outputTokens = max(0, (int)($data['output_tokens'] ?? 0));
        $costUsd = max(0.0, (float)($data['estimated_cost_usd'] ?? 0.0));
        $modelUsed = trim((string)($data['model'] ?? $task['agent_model']));
        $provider = trim((string)($data['provider'] ?? 'groq'));
        if ($provider === '') {
            $provider = 'groq';
        }

        // Record Groq spend log
        $this->pdo->prepare("
            INSERT INTO ai_spend_logs (task_id, agent_id, provider, model, input_tokens, output_tokens, estimated_cost_usd, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, {$now})
        ")->execute([$taskId, $agentId, $provider, $modelUsed, $inputTokens, $outputTokens, $costUsd]);

        $outputJson = json_encode($outputPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        // Handle Morning Reporter briefing upsert
        if ($task['slug'] === 'morning-reporter') {
            $today = gmdate('Y-m-d');
            $cameIn = json_encode($outputPayload['what_came_in'] ?? [], JSON_UNESCAPED_UNICODE);
            $wentOut = json_encode($outputPayload['what_went_out'] ?? [], JSON_UNESCAPED_UNICODE);
            $needsYes = json_encode($outputPayload['needs_your_yes'] ?? [], JSON_UNESCAPED_UNICODE);
            $rawMd = (string)($outputPayload['raw_markdown'] ?? ($outputPayload['draft_body'] ?? ''));

            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $this->pdo->prepare("
                    INSERT INTO ai_briefings (briefing_date, what_came_in, what_went_out, needs_your_yes, raw_markdown, is_read, created_at)
                    VALUES (?, ?, ?, ?, ?, 0, {$now})
                    ON CONFLICT(briefing_date) DO UPDATE SET
                        what_came_in = excluded.what_came_in,
                        what_went_out = excluded.what_went_out,
                        needs_your_yes = excluded.needs_your_yes,
                        raw_markdown = excluded.raw_markdown,
                        is_read = 0
                ")->execute([$today, $cameIn, $wentOut, $needsYes, $rawMd]);
            } else {
                $this->pdo->prepare("
                    INSERT INTO ai_briefings (briefing_date, what_came_in, what_went_out, needs_your_yes, raw_markdown, is_read, created_at)
                    VALUES (?, ?, ?, ?, ?, 0, {$now})
                    ON DUPLICATE KEY UPDATE
                        what_came_in = VALUES(what_came_in),
                        what_went_out = VALUES(what_went_out),
                        needs_your_yes = VALUES(needs_your_yes),
                        raw_markdown = VALUES(raw_markdown),
                        is_read = 0
                ")->execute([$today, $cameIn, $wentOut, $needsYes, $rawMd]);
            }

            $this->pdo->prepare("
                UPDATE ai_tasks SET output_payload = ?, status = 'completed', completed_at = {$now} WHERE id = ?
            ")->execute([$outputJson, $taskId]);

            return ['task_id' => $taskId, 'status' => 'completed', 'briefing_date' => $today];
        }

        $needsSignoff = ((int)$task['requires_approval'] === 1) || !empty($data['requires_human_signoff']);
        $inputArr = json_decode((string)$task['input_payload'], true) ?: [];
        $extraReturn = [];

        // Phase 2: Invoicer creates a draft invoice row in ai_invoices
        if ($task['slug'] === 'invoicer') {
            $sData = is_array($outputPayload['structured_data'] ?? null) ? $outputPayload['structured_data'] : [];
            $invNum = $this->generateNextInvoiceNumber();
            $lang = strtolower((string)($sData['language'] ?? ($inputArr['language'] ?? 'ar')));
            if (!in_array($lang, ['en', 'ar'], true)) {
                $lang = 'ar';
            }
            $curr = strtoupper((string)($sData['currency'] ?? ($inputArr['currency'] ?? 'SDG')));
            if (!in_array($curr, ['SDG', 'USD'], true)) {
                $curr = 'SDG';
            }
            $channel = strtolower((string)($sData['payment_channel'] ?? ($inputArr['payment_channel'] ?? 'bankak')));
            if (!in_array($channel, ['bankak', 'fawry', 'ocash', 'cash', 'mixed'], true)) {
                $channel = 'bankak';
            }
            $items = is_array($sData['line_items'] ?? null) ? $sData['line_items'] : ($inputArr['line_items'] ?? []);
            $subtotal = (float)($sData['subtotal'] ?? ($inputArr['subtotal'] ?? ($inputArr['total_amount'] ?? 0)));
            $total = (float)($sData['total_amount'] ?? ($subtotal > 0 ? $subtotal : ($inputArr['total_amount'] ?? 0)));
            $dueDays = max(1, (int)($sData['due_days'] ?? ($inputArr['due_days'] ?? 14)));
            $dueDate = gmdate('Y-m-d', strtotime("+{$dueDays} days"));
            $sourceAppId = !empty($inputArr['source_approval_id']) ? (int)$inputArr['source_approval_id'] : null;

            $this->pdo->prepare("
                INSERT INTO ai_invoices
                (invoice_number, source_approval_id, client_name, client_email, client_phone, language, currency, line_items, subtotal, total_amount, amount_paid, payment_channel, status, due_date, notes, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, 'draft', ?, ?, {$now}, {$now})
            ")->execute([
                $invNum,
                $sourceAppId,
                substr((string)($inputArr['client_name'] ?? 'Valued Client'), 0, 160),
                substr((string)($inputArr['client_email'] ?? ''), 0, 160) ?: null,
                substr((string)($inputArr['client_phone'] ?? ''), 0, 60) ?: null,
                $lang,
                $curr,
                json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $subtotal,
                $total,
                $channel,
                $dueDate,
                (string)($outputPayload['summary'] ?? ''),
            ]);
            $invId = (int)$this->pdo->lastInsertId();
            $outputPayload['invoice_id'] = $invId;
            $outputPayload['invoice_number'] = $invNum;
            $outputJson = json_encode($outputPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $extraReturn['invoice_id'] = $invId;
            $extraReturn['invoice_number'] = $invNum;
        }

        // Phase 2: Payment Matcher updates ai_payment_receipts & escalates high risk on anomalies
        if ($task['slug'] === 'payment-matcher') {
            $sData = is_array($outputPayload['structured_data'] ?? null) ? $outputPayload['structured_data'] : [];
            $receiptId = (int)($inputArr['receipt_id'] ?? 0);
            $isDup = !empty($inputArr['is_duplicate_ref']);
            $flags = is_array($sData['anomaly_flags'] ?? null) ? $sData['anomaly_flags'] : [];
            if ($isDup && !in_array('duplicate_transaction_ref', $flags, true)) {
                $flags[] = 'duplicate_transaction_ref';
            }
            $conf = isset($sData['confidence_score']) ? (float)$sData['confidence_score'] : ($isDup ? 25.0 : 90.0);
            $vStatus = ($isDup || !empty($flags) || ($sData['verification_status'] ?? '') === 'flagged') ? 'flagged' : 'matched';
            if ($vStatus === 'flagged') {
                $outputPayload['risk_level'] = 'high';
            }
            if ($receiptId > 0) {
                $this->pdo->prepare("
                    UPDATE ai_payment_receipts
                    SET confidence_score = ?, anomaly_flags = ?, verification_status = ?
                    WHERE id = ?
                ")->execute([$conf, json_encode($flags, JSON_UNESCAPED_UNICODE), $vStatus, $receiptId]);
            }
            $extraReturn['receipt_id'] = $receiptId;
            $extraReturn['verification_status'] = $vStatus;
        }

        // Phase 3: Lead Capture qualifies social/DM lead and hands medium/high leads to CRO speed-responder
        if ($task['slug'] === 'lead-capture') {
            $sData = is_array($outputPayload['structured_data'] ?? null) ? $outputPayload['structured_data'] : [];
            $leadId = (int)($inputArr['marketing_lead_id'] ?? 0);
            $intent = strtolower((string)($sData['intent_score'] ?? 'medium'));
            if (!in_array($intent, ['low', 'medium', 'high'], true)) {
                $intent = 'medium';
            }
            $product = trim((string)($sData['interested_product'] ?? ''));
            $handoffTaskId = null;

            if (in_array($intent, ['medium', 'high'], true)) {
                $speedId = $this->getAgentIdBySlug('speed-responder');
                if ($speedId > 0) {
                    $handoffPayload = [
                        'name'         => $inputArr['lead_name'] ?? 'Social Lead',
                        'email'        => $inputArr['email'] ?? '',
                        'phone'        => $inputArr['phone'] ?? '',
                        'language'     => $sData['language'] ?? ($inputArr['language'] ?? 'ar'),
                        'inquiry_type' => ($intent === 'high') ? 'quote' : 'general',
                        'message'      => ($inputArr['raw_message'] ?? '') . ($product !== '' ? "\n[Product: {$product}]" : ''),
                    ];
                    $this->pdo->prepare("
                        INSERT INTO ai_tasks (agent_id, parent_task_id, trigger_source, input_payload, status, created_at)
                        VALUES (?, ?, 'agent_handoff', ?, 'queued', {$now})
                    ")->execute([$speedId, $taskId, json_encode($handoffPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
                    $handoffTaskId = (int)$this->pdo->lastInsertId();
                }
            }

            if ($leadId > 0) {
                $newLeadStatus = $handoffTaskId ? 'handed_off' : 'qualified';
                $this->pdo->prepare("
                    UPDATE ai_marketing_leads
                    SET interested_product = ?, intent_score = ?, handed_off_task_id = ?, status = ?
                    WHERE id = ?
                ")->execute([$product ?: null, $intent, $handoffTaskId, $newLeadStatus, $leadId]);
            }
            $extraReturn['marketing_lead_id'] = $leadId;
            $extraReturn['intent_score'] = $intent;
            $extraReturn['handed_off_task_id'] = $handoffTaskId;
        }

        // Phase 3: Trend Researcher feeds structured topic briefs into Content Manager
        if ($task['slug'] === 'trend-researcher') {
            $sData = is_array($outputPayload['structured_data'] ?? null) ? $outputPayload['structured_data'] : [];
            $topics = is_array($sData['topics'] ?? null) ? $sData['topics'] : [];
            $cmId = $this->getAgentIdBySlug('content-manager');
            if ($cmId > 0 && !empty($topics)) {
                $cmPayload = [
                    'campaign_name' => $sData['campaign_name'] ?? ('Weekly Trends ' . gmdate('Y-m-d')),
                    'topics'        => $topics,
                ];
                $this->pdo->prepare("
                    INSERT INTO ai_tasks (agent_id, parent_task_id, trigger_source, input_payload, status, created_at)
                    VALUES (?, ?, 'agent_handoff', ?, 'queued', {$now})
                ")->execute([$cmId, $taskId, json_encode($cmPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
                $extraReturn['chained_content_manager_task_id'] = (int)$this->pdo->lastInsertId();
            }
        }

        // Phase 3: Content Manager populates ai_content_calendar and chains copywriter / ad-writer
        if ($task['slug'] === 'content-manager') {
            $sData = is_array($outputPayload['structured_data'] ?? null) ? $outputPayload['structured_data'] : [];
            $campName = trim((string)($sData['campaign_name'] ?? ($inputArr['campaign_name'] ?? ('Campaign ' . gmdate('Y-m-d')))));
            $items = is_array($sData['items'] ?? null) ? $sData['items'] : [];
            $chainedIds = [];
            foreach ($items as $item) {
                if (!is_array($item) || empty($item['topic_title'])) {
                    continue;
                }
                $ch = in_array(($item['channel'] ?? 'blog_wp'), ['blog_wp', 'facebook', 'instagram', 'linkedin', 'whatsapp_broadcast', 'google_ads'], true)
                    ? (string)$item['channel'] : 'blog_wp';
                $ct = in_array(($item['content_type'] ?? 'blog_post'), ['blog_post', 'social_post', 'ad_copy', 'trend_brief'], true)
                    ? (string)$item['content_type'] : 'blog_post';
                $lg = in_array(($item['language'] ?? 'both'), ['en', 'ar', 'both'], true)
                    ? (string)$item['language'] : 'both';
                $sched = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($item['scheduled_date'] ?? ''))
                    ? (string)$item['scheduled_date'] : gmdate('Y-m-d', strtotime('+2 days'));

                $this->pdo->prepare("
                    INSERT INTO ai_content_calendar
                    (task_id, campaign_name, channel, content_type, language, topic_title, seo_keywords, scheduled_date, status, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'planned', {$now}, {$now})
                ")->execute([
                    $taskId, substr($campName, 0, 160), $ch, $ct, $lg,
                    substr((string)$item['topic_title'], 0, 220),
                    substr((string)($item['seo_keywords'] ?? ''), 0, 255) ?: null,
                    $sched,
                ]);
                $calId = (int)$this->pdo->lastInsertId();

                $targetSlug = ($ct === 'ad_copy' || $ch === 'google_ads') ? 'ad-writer' : 'copywriter';
                $writerId = $this->getAgentIdBySlug($targetSlug);
                if ($writerId > 0) {
                    $writerPayload = [
                        'calendar_id'   => $calId,
                        'campaign_name' => $campName,
                        'channel'       => $ch,
                        'content_type'  => $ct,
                        'language'      => $lg,
                        'topic_title'   => (string)$item['topic_title'],
                        'seo_keywords'  => (string)($item['seo_keywords'] ?? ''),
                    ];
                    $this->pdo->prepare("
                        INSERT INTO ai_tasks (agent_id, parent_task_id, trigger_source, input_payload, status, created_at)
                        VALUES (?, ?, 'agent_handoff', ?, 'queued', {$now})
                    ")->execute([$writerId, $taskId, json_encode($writerPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
                    $chainedIds[] = (int)$this->pdo->lastInsertId();
                }
            }
            $extraReturn['chained_writer_tasks'] = $chainedIds;
        }

        // Phase 3: Copywriter / Ad Writer updates ai_content_calendar
        $calendarIdToLink = 0;
        if (in_array($task['slug'], ['copywriter', 'ad-writer'], true)) {
            $calId = (int)($inputArr['calendar_id'] ?? 0);
            $draftBody = (string)($outputPayload['draft_body'] ?? '');
            if ($calId > 0) {
                $this->pdo->prepare("
                    UPDATE ai_content_calendar
                    SET task_id = ?, body_draft = ?, status = 'awaiting_approval', updated_at = {$now}
                    WHERE id = ?
                ")->execute([$taskId, $draftBody, $calId]);
                $calendarIdToLink = $calId;
            } else {
                $sData = is_array($outputPayload['structured_data'] ?? null) ? $outputPayload['structured_data'] : [];
                $ch = in_array(($sData['channel'] ?? ($inputArr['channel'] ?? 'blog_wp')), ['blog_wp', 'facebook', 'instagram', 'linkedin', 'whatsapp_broadcast', 'google_ads'], true)
                    ? (string)($sData['channel'] ?? ($inputArr['channel'] ?? 'blog_wp')) : 'blog_wp';
                $ct = ($task['slug'] === 'ad-writer') ? 'ad_copy' : 'blog_post';
                $lg = in_array(($sData['language'] ?? ($inputArr['language'] ?? 'both')), ['en', 'ar', 'both'], true)
                    ? (string)($sData['language'] ?? ($inputArr['language'] ?? 'both')) : 'both';
                $this->pdo->prepare("
                    INSERT INTO ai_content_calendar
                    (task_id, campaign_name, channel, content_type, language, topic_title, seo_keywords, body_draft, scheduled_date, status, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'awaiting_approval', {$now}, {$now})
                ")->execute([
                    $taskId,
                    substr((string)($inputArr['campaign_name'] ?? 'Manual Campaign'), 0, 160),
                    $ch, $ct, $lg,
                    substr((string)($sData['topic_title'] ?? ($inputArr['topic_title'] ?? ($outputPayload['reply_subject'] ?? 'Draft Content'))), 0, 220),
                    substr((string)($sData['seo_keywords'] ?? ($inputArr['seo_keywords'] ?? '')), 0, 255) ?: null,
                    $draftBody,
                    gmdate('Y-m-d'),
                ]);
                $calendarIdToLink = (int)$this->pdo->lastInsertId();
            }
            $extraReturn['calendar_id'] = $calendarIdToLink;
        }

        // Phase 4: Quality Check updates ai_delivery_projects QA status & forces high risk on failure
        if ($task['slug'] === 'quality-check') {
            $sData = is_array($outputPayload['structured_data'] ?? null) ? $outputPayload['structured_data'] : [];
            $projId = (int)($inputArr['project_id'] ?? 0);
            $qaStatus = strtolower((string)($sData['qa_status'] ?? 'passed'));
            if (!in_array($qaStatus, ['passed', 'failed'], true)) {
                $qaStatus = 'passed';
            }
            if ($qaStatus === 'failed') {
                $outputPayload['risk_level'] = 'high';
            }
            $qaNotes = (string)($outputPayload['summary'] ?? ($outputPayload['draft_body'] ?? ''));
            if ($projId > 0) {
                $this->pdo->prepare("
                    UPDATE ai_delivery_projects
                    SET qa_status = ?, qa_notes = ?, stage = ?, updated_at = {$now}
                    WHERE id = ?
                ")->execute([$qaStatus, $qaNotes, ($qaStatus === 'failed' ? 'stalled' : 'qa_audit'), $projId]);
            }
            $extraReturn['project_id'] = $projId;
            $extraReturn['qa_status'] = $qaStatus;
        }

        // Phase 4: Project Tracker / Onboarding Agent updates last_checkin_at
        if (in_array($task['slug'], ['project-tracker', 'onboarding-agent'], true) && !empty($inputArr['project_id'])) {
            $this->pdo->prepare("UPDATE ai_delivery_projects SET last_checkin_at = {$now}, updated_at = {$now} WHERE id = ?")
                ->execute([(int)$inputArr['project_id']]);
        }

        if ($needsSignoff) {
            $meta = is_array($data['approval_meta'] ?? null) ? $data['approval_meta'] : [];

            $defaultAction = match ($task['slug']) {
                'proposal-writer'  => 'send_quote',
                'invoicer'         => 'send_invoice',
                'payment-matcher'  => 'verify_payment',
                'payment-reminder' => 'send_reminder',
                'ticket-router'    => 'send_ticket_reply',
                'follow-up-agent'  => 'send_followup',
                'content-manager', 'copywriter' => 'publish_content',
                'ad-writer'        => 'launch_ad',
                'project-tracker'  => 'send_project_update',
                'quality-check'    => 'approve_qa_release',
                'sop-writer'       => 'publish_sop',
                'onboarding-agent' => 'send_onboarding',
                default            => 'send_email',
            };
            $actionType = (string)($meta['action_type'] ?? $defaultAction);
            $allowedActions = [
                'send_email', 'send_quote', 'refund', 'budget_override', 'publish_briefing',
                'send_invoice', 'verify_payment', 'send_reminder', 'send_ticket_reply', 'send_followup',
                'publish_content', 'launch_ad', 'send_project_update', 'approve_qa_release', 'publish_sop', 'send_onboarding',
            ];
            if (!in_array($actionType, $allowedActions, true)) {
                $actionType = $defaultAction;
            }

            $risk = strtolower((string)($meta['risk_level'] ?? ($outputPayload['risk_level'] ?? 'medium')));
            if (!in_array($risk, ['low', 'medium', 'high'], true)) {
                $risk = 'medium';
            }

            $recipient = (string)($meta['recipient_info'] ?? ($inputArr['email'] ?? ($inputArr['client_email'] ?? ($inputArr['phone'] ?? ($inputArr['transaction_ref'] ?? '')))));
            $subject = (string)($meta['subject_summary'] ?? ($outputPayload['reply_subject'] ?? ($outputPayload['summary'] ?? 'Draft response')));
            $draftBody = (string)($outputPayload['draft_body'] ?? json_encode($outputPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            $this->pdo->prepare("
                INSERT INTO ai_approvals (task_id, agent_id, action_type, risk_level, recipient_info, subject_summary, draft_content, decision, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', {$now})
            ")->execute([$taskId, $agentId, $actionType, $risk, substr($recipient, 0, 255), substr($subject, 0, 255), $draftBody]);
            $newApprovalId = (int)$this->pdo->lastInsertId();

            MobileCommanderController::pushAlert(
                $this->pdo,
                $risk === 'high' ? 'critical' : 'warning',
                'approval_required',
                "Approval Required: {$subject}",
                "{$task['slug']} ({$actionType}) awaiting sign-off.",
                'approvals',
                $newApprovalId
            );

            if ($calendarIdToLink > 0) {
                $this->pdo->prepare("UPDATE ai_content_calendar SET approval_id = ? WHERE id = ?")
                    ->execute([$newApprovalId, $calendarIdToLink]);
            }

            $this->pdo->prepare("
                UPDATE ai_tasks SET output_payload = ?, status = 'awaiting_approval', completed_at = {$now} WHERE id = ?
            ")->execute([$outputJson, $taskId]);
            $this->resolveTaskErrorLogs($taskId);

            return array_merge(['task_id' => $taskId, 'status' => 'awaiting_approval', 'approval_id' => $newApprovalId], $extraReturn);
        }

        $this->pdo->prepare("
            UPDATE ai_tasks SET output_payload = ?, status = 'completed', completed_at = {$now} WHERE id = ?
        ")->execute([$outputJson, $taskId]);
        $this->resolveTaskErrorLogs($taskId);

        return array_merge(['task_id' => $taskId, 'status' => 'completed'], $extraReturn);
    }

    private function resolveTaskErrorLogs(int $taskId): void
    {
        try {
            $now = $this->nowExpr();
            $this->pdo->prepare("
                UPDATE central_error_logs
                SET status = 'resolved', resolved = 1, resolved_at = {$now}
                WHERE status = 'open' AND error_message LIKE ?
            ")->execute(["[AI Workforce Task #{$taskId}]%"]);
        } catch (\Throwable) {
            // Non-fatal
        }
    }

    public function failTask(int $taskId, string $errorMessage): void
    {
        $now = $this->nowExpr();
        $this->pdo->prepare("
            UPDATE ai_tasks SET status = 'failed', error_message = ?, completed_at = {$now} WHERE id = ?
        ")->execute([$errorMessage, $taskId]);

        // Surface failure in SpectraOps error telemetry if a deployment exists
        try {
            $depId = (int)($this->pdo->query("SELECT id FROM central_deployments ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 0);
            if ($depId > 0) {
                $hash = substr(hash('sha256', "ai_task_fail:{$taskId}:{$errorMessage}"), 0, 32);
                $this->pdo->prepare("
                    INSERT INTO central_error_logs
                    (deployment_id, error_hash, error_level, error_message, file_path, occurrences, first_seen_at, last_seen_at, occurred_at, status, created_at)
                    VALUES (?, ?, 'ERROR', ?, 'ai-worker/index.js', 1, {$now}, {$now}, {$now}, 'open', {$now})
                ")->execute([$depId, $hash, "[AI Workforce Task #{$taskId}] " . substr($errorMessage, 0, 500)]);
            }
        } catch (\Throwable) {
            // Non-fatal
        }
    }

    public function recordHeartbeat(array $activeSlugs = []): int
    {
        $now = $this->nowExpr();
        if (empty($activeSlugs)) {
            $stmt = $this->pdo->prepare("UPDATE ai_agents SET last_heartbeat_at = {$now} WHERE status = 'active'");
            $stmt->execute();
            return $stmt->rowCount();
        }
        $placeholders = implode(',', array_fill(0, count($activeSlugs), '?'));
        $stmt = $this->pdo->prepare("UPDATE ai_agents SET last_heartbeat_at = {$now} WHERE slug IN ({$placeholders})");
        $stmt->execute(array_values($activeSlugs));
        return $stmt->rowCount();
    }

    public function decideApproval(int $approvalId, string $decision, ?string $editedContent, int $userId): array
    {
        if (!in_array($decision, ['approved', 'rejected'], true)) {
            throw new RuntimeException('Decision must be approved or rejected.', 400);
        }

        $stmt = $this->pdo->prepare("SELECT * FROM ai_approvals WHERE id = ? LIMIT 1");
        $stmt->execute([$approvalId]);
        $app = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$app) {
            throw new RuntimeException("Approval #{$approvalId} not found.", 404);
        }

        $now = $this->nowExpr();
        $edited = ($editedContent !== null && trim($editedContent) !== '') ? $editedContent : null;

        $this->pdo->prepare("
            UPDATE ai_approvals
            SET decision = ?, edited_content = COALESCE(?, edited_content), decided_by = ?, decided_at = {$now}
            WHERE id = ?
        ")->execute([$decision, $edited, $userId, $approvalId]);

        $newTaskStatus = ($decision === 'approved') ? 'completed' : 'failed';
        $this->pdo->prepare("UPDATE ai_tasks SET status = ?, completed_at = {$now} WHERE id = ?")
            ->execute([$newTaskStatus, (int)$app['task_id']]);

        $dispatchRes = null;
        if ($decision === 'approved') {
            $app['edited_content'] = $edited ?? $app['edited_content'];
            $dispatcher = new AiDispatchService();
            $dispatchRes = $dispatcher->dispatch($app);

            // Phase 2 side-effects on approval
            $taskStmt = $this->pdo->prepare("SELECT input_payload, output_payload FROM ai_tasks WHERE id = ? LIMIT 1");
            $taskStmt->execute([(int)$app['task_id']]);
            $taskRow = $taskStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $tIn = json_decode((string)($taskRow['input_payload'] ?? ''), true) ?: [];
            $tOut = json_decode((string)($taskRow['output_payload'] ?? ''), true) ?: [];

            if (($app['action_type'] ?? '') === 'send_invoice') {
                $invId = (int)($tOut['invoice_id'] ?? 0);
                if ($invId > 0) {
                    $this->pdo->prepare("UPDATE ai_invoices SET status = 'sent', updated_at = {$now} WHERE id = ? AND status = 'draft'")
                        ->execute([$invId]);
                }
            } elseif (($app['action_type'] ?? '') === 'verify_payment') {
                $rcptId = (int)($tIn['receipt_id'] ?? 0);
                if ($rcptId > 0) {
                    $rStmt = $this->pdo->prepare("SELECT * FROM ai_payment_receipts WHERE id = ? LIMIT 1");
                    $rStmt->execute([$rcptId]);
                    $rcpt = $rStmt->fetch(PDO::FETCH_ASSOC);
                    if ($rcpt) {
                        $this->pdo->prepare("
                            UPDATE ai_payment_receipts
                            SET verification_status = 'matched', verified_by = ?, verified_at = {$now}
                            WHERE id = ?
                        ")->execute([$userId, $rcptId]);

                        if (!empty($rcpt['invoice_id'])) {
                            $invId = (int)$rcpt['invoice_id'];
                            $invStmt = $this->pdo->prepare("SELECT total_amount, amount_paid FROM ai_invoices WHERE id = ? LIMIT 1");
                            $invStmt->execute([$invId]);
                            $inv = $invStmt->fetch(PDO::FETCH_ASSOC);
                            if ($inv) {
                                $newPaid = round((float)$inv['amount_paid'] + (float)$rcpt['amount_claimed'], 2);
                                $newStatus = ($newPaid >= (float)$inv['total_amount']) ? 'paid' : 'partially_paid';
                                $this->pdo->prepare("
                                    UPDATE ai_invoices
                                    SET amount_paid = ?, status = ?, updated_at = {$now}
                                    WHERE id = ?
                                ")->execute([$newPaid, $newStatus, $invId]);
                            }
                        }
                    }
                }
            } elseif (($app['action_type'] ?? '') === 'send_reminder' && !empty($tIn['invoice_id']) && !empty($tIn['reminder_stage'])) {
                $this->pdo->prepare("UPDATE ai_invoices SET last_reminder_stage = ?, updated_at = {$now} WHERE id = ? AND last_reminder_stage < ?")
                    ->execute([(int)$tIn['reminder_stage'], (int)$tIn['invoice_id'], (int)$tIn['reminder_stage']]);
            } elseif (in_array(($app['action_type'] ?? ''), ['publish_content', 'launch_ad'], true)) {
                $this->pdo->prepare("UPDATE ai_content_calendar SET status = 'approved', updated_at = {$now} WHERE approval_id = ? OR task_id = ?")
                    ->execute([$approvalId, (int)$app['task_id']]);
            } elseif (($app['action_type'] ?? '') === 'publish_sop') {
                $sData = is_array($tOut['structured_data'] ?? null) ? $tOut['structured_data'] : [];
                $sopTitle = trim((string)($sData['title'] ?? ($app['subject_summary'] ?? 'Operational SOP')));
                $sopLang = in_array(($sData['lang'] ?? 'both'), ['en', 'ar', 'both'], true) ? (string)$sData['lang'] : 'both';
                $sopBody = trim((string)($edited ?? ($sData['content'] ?? $app['draft_content'])));
                if ($sopTitle !== '' && $sopBody !== '') {
                    $this->pdo->prepare("
                        INSERT INTO ai_knowledge_base (category, title, content, lang, is_active, created_at, updated_at)
                        VALUES ('sop', ?, ?, ?, 1, {$now}, {$now})
                    ")->execute([substr($sopTitle, 0, 180), $sopBody, $sopLang]);
                }
            } elseif (($app['action_type'] ?? '') === 'approve_qa_release' && !empty($tIn['project_id'])) {
                $pId = (int)$tIn['project_id'];
                $curStage = (string)$this->pdo->query("SELECT stage FROM ai_delivery_projects WHERE id = {$pId}")->fetchColumn();
                $nextStage = ($curStage === 'training') ? 'live' : 'training';
                $this->pdo->prepare("UPDATE ai_delivery_projects SET stage = ?, qa_status = 'passed', updated_at = {$now} WHERE id = ?")
                    ->execute([$nextStage, $pId]);
            }
        } elseif ($decision === 'rejected' && ($app['action_type'] ?? '') === 'verify_payment') {
            $taskStmt = $this->pdo->prepare("SELECT input_payload FROM ai_tasks WHERE id = ? LIMIT 1");
            $taskStmt->execute([(int)$app['task_id']]);
            $tIn = json_decode((string)($taskStmt->fetchColumn() ?: ''), true) ?: [];
            $rcptId = (int)($tIn['receipt_id'] ?? 0);
            if ($rcptId > 0) {
                $this->pdo->prepare("UPDATE ai_payment_receipts SET verification_status = 'rejected', verified_by = ?, verified_at = {$now} WHERE id = ?")
                    ->execute([$userId, $rcptId]);
            }
        } elseif ($decision === 'rejected' && in_array(($app['action_type'] ?? ''), ['publish_content', 'launch_ad'], true)) {
            $this->pdo->prepare("UPDATE ai_content_calendar SET status = 'rejected', updated_at = {$now} WHERE approval_id = ? OR task_id = ?")
                ->execute([$approvalId, (int)$app['task_id']]);
        }

        return [
            'approval_id' => $approvalId,
            'decision'    => $decision,
            'task_status' => $newTaskStatus,
            'dispatch'    => $dispatchRes,
        ];
    }

    public function toggleAgent(int $agentId): array
    {
        $stmt = $this->pdo->prepare("SELECT id, slug, status FROM ai_agents WHERE id = ? LIMIT 1");
        $stmt->execute([$agentId]);
        $agent = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$agent) {
            throw new RuntimeException("Agent #{$agentId} not found.", 404);
        }

        $next = ($agent['status'] === 'active') ? 'paused' : 'active';
        $this->pdo->prepare("UPDATE ai_agents SET status = ? WHERE id = ?")->execute([$next, $agentId]);

        return ['id' => $agentId, 'slug' => $agent['slug'], 'status' => $next];
    }

    public function triggerBriefing(string $source = 'manual'): int
    {
        $agentId = $this->getAgentIdBySlug('morning-reporter');
        if ($agentId <= 0) {
            throw new RuntimeException('morning-reporter agent is not registered.', 500);
        }

        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $since = $driver === 'sqlite' ? "datetime('now', '-1 day')" : "DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)";

        $leadsCount = (int)$this->pdo->query("SELECT COUNT(*) FROM ai_tasks WHERE trigger_source = 'website_lead' AND created_at >= {$since}")->fetchColumn();
        $completedCount = (int)$this->pdo->query("SELECT COUNT(*) FROM ai_tasks WHERE status = 'completed' AND created_at >= {$since}")->fetchColumn();
        $pendingApprovals = (int)$this->pdo->query("SELECT COUNT(*) FROM ai_approvals WHERE decision = 'pending'")->fetchColumn();
        $spendRow = $this->pdo->query("SELECT COALESCE(SUM(input_tokens + output_tokens), 0) AS toks, COALESCE(SUM(estimated_cost_usd), 0) AS usd FROM ai_spend_logs WHERE created_at >= {$since}")->fetch(PDO::FETCH_ASSOC);

        $summaryPayload = [
            'window'            => 'last_24_hours',
            'generated_at_utc'  => gmdate('c'),
            'leads_received'    => $leadsCount,
            'tasks_completed'   => $completedCount,
            'pending_approvals' => $pendingApprovals,
            'tokens_used_24h'   => (int)($spendRow['toks'] ?? 0),
            'cost_usd_24h'      => round((float)($spendRow['usd'] ?? 0), 5),
        ];

        $trig = in_array($source, ['cron_briefing', 'manual'], true) ? $source : 'manual';
        $now = $this->nowExpr();
        $this->pdo->prepare("
            INSERT INTO ai_tasks (agent_id, parent_task_id, trigger_source, input_payload, status, created_at)
            VALUES (?, NULL, ?, ?, 'queued', {$now})
        ")->execute([$agentId, $trig, json_encode($summaryPayload, JSON_UNESCAPED_SLASHES)]);

        return (int)$this->pdo->lastInsertId();
    }

    // =========================================================================
    // Phase 2: AI CFO, Collections & Operations Pod Methods
    // =========================================================================

    public function submitPaymentReceipt(array $payload): array
    {
        $channel = strtolower(trim((string)($payload['payment_channel'] ?? 'bankak')));
        if (!in_array($channel, ['bankak', 'fawry', 'ocash', 'cash'], true)) {
            throw new RuntimeException('Invalid payment_channel. Must be bankak, fawry, ocash, or cash.', 400);
        }
        $txRef = trim((string)($payload['transaction_ref'] ?? ''));
        if ($txRef === '') {
            throw new RuntimeException('transaction_ref is required.', 400);
        }
        $amountClaimed = (float)($payload['amount_claimed'] ?? 0);
        if ($amountClaimed <= 0) {
            throw new RuntimeException('amount_claimed must be greater than 0.', 400);
        }
        $currency = strtoupper(trim((string)($payload['currency'] ?? 'SDG')));
        if (!in_array($currency, ['SDG', 'USD'], true)) {
            $currency = 'SDG';
        }
        $senderName = trim((string)($payload['sender_name'] ?? ''));

        // Locate invoice by id or invoice_number
        $invoice = null;
        if (!empty($payload['invoice_id'])) {
            $st = $this->pdo->prepare("SELECT * FROM ai_invoices WHERE id = ? LIMIT 1");
            $st->execute([(int)$payload['invoice_id']]);
            $invoice = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        } elseif (!empty($payload['invoice_number'])) {
            $st = $this->pdo->prepare("SELECT * FROM ai_invoices WHERE invoice_number = ? LIMIT 1");
            $st->execute([trim((string)$payload['invoice_number'])]);
            $invoice = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }

        // Check duplicate (payment_channel, transaction_ref)
        $dupStmt = $this->pdo->prepare("
            SELECT id FROM ai_payment_receipts
            WHERE payment_channel = ? AND transaction_ref = ?
            ORDER BY id ASC
        ");
        $dupStmt->execute([$channel, $txRef]);
        $dupIds = $dupStmt->fetchAll(PDO::FETCH_COLUMN);
        $isDuplicate = count($dupIds) > 0;

        $now = $this->nowExpr();
        $invId = $invoice ? (int)$invoice['id'] : null;
        $this->pdo->prepare("
            INSERT INTO ai_payment_receipts
            (invoice_id, task_id, payment_channel, transaction_ref, sender_name, amount_claimed, currency, verification_status, created_at)
            VALUES (?, NULL, ?, ?, ?, ?, ?, 'pending', {$now})
        ")->execute([$invId, $channel, substr($txRef, 0, 120), substr($senderName, 0, 160) ?: null, $amountClaimed, $currency]);
        $receiptId = (int)$this->pdo->lastInsertId();

        $agentId = $this->getAgentIdBySlug('payment-matcher');
        if ($agentId <= 0) {
            throw new RuntimeException('payment-matcher agent is not registered.', 500);
        }

        $taskInput = [
            'receipt_id'            => $receiptId,
            'invoice_id'            => $invId,
            'invoice_number'        => $invoice['invoice_number'] ?? ($payload['invoice_number'] ?? null),
            'invoice_client'        => $invoice['client_name'] ?? null,
            'invoice_total'         => $invoice ? (float)$invoice['total_amount'] : null,
            'invoice_amount_paid'   => $invoice ? (float)$invoice['amount_paid'] : null,
            'invoice_currency'      => $invoice['currency'] ?? null,
            'payment_channel'       => $channel,
            'transaction_ref'       => $txRef,
            'sender_name'           => $senderName,
            'amount_claimed'        => $amountClaimed,
            'currency'              => $currency,
            'is_duplicate_ref'      => $isDuplicate,
            'duplicate_receipt_ids' => array_map('intval', $dupIds),
        ];

        $this->pdo->prepare("
            INSERT INTO ai_tasks (agent_id, parent_task_id, trigger_source, input_payload, status, created_at)
            VALUES (?, NULL, 'payment_receipt', ?, 'queued', {$now})
        ")->execute([$agentId, json_encode($taskInput, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        $taskId = (int)$this->pdo->lastInsertId();

        $this->pdo->prepare("UPDATE ai_payment_receipts SET task_id = ? WHERE id = ?")->execute([$taskId, $receiptId]);

        return [
            'receipt_id'       => $receiptId,
            'task_id'          => $taskId,
            'invoice_id'       => $invId,
            'is_duplicate_ref' => $isDuplicate,
        ];
    }

    public function enqueueSupportTicket(array $payload): array
    {
        $product = trim((string)($payload['product'] ?? 'algaletech.com'));
        $clientName = trim((string)($payload['client_name'] ?? 'Customer'));
        $clientEmail = trim((string)($payload['client_email'] ?? ''));
        $language = strtolower(trim((string)($payload['language'] ?? 'en')));
        if (!in_array($language, ['en', 'ar'], true)) {
            $language = 'en';
        }
        $subject = trim((string)($payload['subject'] ?? 'Support Request'));
        $description = trim((string)($payload['description'] ?? ''));
        if ($description === '' && $subject === 'Support Request') {
            throw new RuntimeException('Ticket subject or description is required.', 400);
        }

        $agentId = $this->getAgentIdBySlug('ticket-router');
        if ($agentId <= 0) {
            throw new RuntimeException('ticket-router agent is not registered.', 500);
        }

        $now = $this->nowExpr();
        $taskInput = [
            'product'      => $product,
            'client_name'  => $clientName,
            'client_email' => $clientEmail,
            'language'     => $language,
            'subject'      => $subject,
            'description'  => $description,
        ];

        $this->pdo->prepare("
            INSERT INTO ai_tasks (agent_id, parent_task_id, trigger_source, input_payload, status, created_at)
            VALUES (?, NULL, 'support_ticket', ?, 'queued', {$now})
        ")->execute([$agentId, json_encode($taskInput, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        $taskId = (int)$this->pdo->lastInsertId();

        return ['task_id' => $taskId, 'product' => $product];
    }

    public function convertApprovalToInvoice(int $approvalId): array
    {
        $st = $this->pdo->prepare("
            SELECT ap.*, t.input_payload AS task_input
            FROM ai_approvals ap
            JOIN ai_tasks t ON ap.task_id = t.id
            WHERE ap.id = ? LIMIT 1
        ");
        $st->execute([$approvalId]);
        $app = $st->fetch(PDO::FETCH_ASSOC);
        if (!$app) {
            throw new RuntimeException("Approval #{$approvalId} not found.", 404);
        }

        $invoicerId = $this->getAgentIdBySlug('invoicer');
        if ($invoicerId <= 0) {
            throw new RuntimeException('invoicer agent is not registered.', 500);
        }

        $origIn = json_decode((string)($app['task_input'] ?? ''), true) ?: [];
        $quoteBody = (string)(!empty($app['edited_content']) ? $app['edited_content'] : $app['draft_content']);
        $payload = [
            'source_approval_id' => $approvalId,
            'client_name'        => (string)($origIn['name'] ?? ($origIn['client_name'] ?? 'Valued Client')),
            'client_email'       => (string)($origIn['email'] ?? ($app['recipient_info'] ?? '')),
            'client_phone'       => (string)($origIn['phone'] ?? ''),
            'language'           => (string)($origIn['language'] ?? 'ar'),
            'currency'           => (string)($origIn['currency'] ?? 'SDG'),
            'payment_channel'    => 'bankak',
            'quote_summary'      => (string)$app['subject_summary'],
            'quote_content'      => $quoteBody,
        ];

        $now = $this->nowExpr();
        $this->pdo->prepare("
            INSERT INTO ai_tasks (agent_id, parent_task_id, trigger_source, input_payload, status, created_at)
            VALUES (?, ?, 'quote_conversion', ?, 'queued', {$now})
        ")->execute([$invoicerId, (int)$app['task_id'], json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);

        return ['task_id' => (int)$this->pdo->lastInsertId(), 'approval_id' => $approvalId];
    }

    public function createManualInvoice(array $payload): array
    {
        $clientName = trim((string)($payload['client_name'] ?? ''));
        if ($clientName === '') {
            throw new RuntimeException('client_name is required.', 400);
        }
        $clientEmail = trim((string)($payload['client_email'] ?? ''));
        $clientPhone = trim((string)($payload['client_phone'] ?? ''));
        $language = in_array(($payload['language'] ?? 'ar'), ['en', 'ar'], true) ? (string)$payload['language'] : 'ar';
        $currency = in_array(strtoupper((string)($payload['currency'] ?? 'SDG')), ['SDG', 'USD'], true)
            ? strtoupper((string)$payload['currency']) : 'SDG';
        $channel = in_array(strtolower((string)($payload['payment_channel'] ?? 'bankak')), ['bankak', 'fawry', 'ocash', 'cash', 'mixed'], true)
            ? strtolower((string)$payload['payment_channel']) : 'bankak';
        $amount = max(0.0, (float)($payload['total_amount'] ?? 0));
        $notes = trim((string)($payload['notes'] ?? ''));
        $mode = (string)($payload['mode'] ?? 'ai');

        if ($mode === 'direct') {
            $invNum = $this->generateNextInvoiceNumber();
            $dueDays = max(1, (int)($payload['due_days'] ?? 14));
            $dueDate = gmdate('Y-m-d', strtotime("+{$dueDays} days"));
            $items = is_array($payload['line_items'] ?? null) ? $payload['line_items'] : [
                ['item' => $notes !== '' ? $notes : 'Software & Services', 'qty' => 1, 'unit_price' => $amount],
            ];
            $now = $this->nowExpr();
            $this->pdo->prepare("
                INSERT INTO ai_invoices
                (invoice_number, source_approval_id, client_name, client_email, client_phone, language, currency, line_items, subtotal, total_amount, amount_paid, payment_channel, status, due_date, notes, created_at, updated_at)
                VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, 'draft', ?, ?, {$now}, {$now})
            ")->execute([
                $invNum, substr($clientName, 0, 160), substr($clientEmail, 0, 160) ?: null,
                substr($clientPhone, 0, 60) ?: null, $language, $currency,
                json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $amount, $amount, $channel, $dueDate, $notes,
            ]);
            return ['invoice_id' => (int)$this->pdo->lastInsertId(), 'invoice_number' => $invNum, 'mode' => 'direct'];
        }

        $invoicerId = $this->getAgentIdBySlug('invoicer');
        if ($invoicerId <= 0) {
            throw new RuntimeException('invoicer agent is not registered.', 500);
        }
        $now = $this->nowExpr();
        $taskIn = [
            'client_name'     => $clientName,
            'client_email'    => $clientEmail,
            'client_phone'    => $clientPhone,
            'language'        => $language,
            'currency'        => $currency,
            'payment_channel' => $channel,
            'total_amount'    => $amount,
            'notes'           => $notes,
        ];
        $this->pdo->prepare("
            INSERT INTO ai_tasks (agent_id, parent_task_id, trigger_source, input_payload, status, created_at)
            VALUES (?, NULL, 'manual', ?, 'queued', {$now})
        ")->execute([$invoicerId, json_encode($taskIn, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);

        return ['task_id' => (int)$this->pdo->lastInsertId(), 'mode' => 'ai'];
    }

    public function runCollectionsSweep(): array
    {
        $now = $this->nowExpr();
        $remindersQueued = 0;
        $followupsQueued = 0;

        $remAgentId = $this->getAgentIdBySlug('payment-reminder');
        if ($remAgentId > 0) {
            $invoices = $this->pdo->query("
                SELECT * FROM ai_invoices
                WHERE status IN ('sent', 'partially_paid', 'overdue')
            ")->fetchAll(PDO::FETCH_ASSOC);

            foreach ($invoices as $inv) {
                $createdTs = strtotime((string)$inv['created_at']) ?: time();
                $ageDays = (int)floor((time() - $createdTs) / 86400);
                $lastStage = (int)$inv['last_reminder_stage'];
                $targetStage = 0;
                if ($ageDays >= 14 && $lastStage < 14) {
                    $targetStage = 14;
                } elseif ($ageDays >= 7 && $lastStage < 7) {
                    $targetStage = 7;
                }
                if ($targetStage <= 0) {
                    continue;
                }

                $payload = [
                    'invoice_id'      => (int)$inv['id'],
                    'invoice_number'  => $inv['invoice_number'],
                    'client_name'     => $inv['client_name'],
                    'client_email'    => $inv['client_email'],
                    'client_phone'    => $inv['client_phone'],
                    'language'        => $inv['language'],
                    'currency'        => $inv['currency'],
                    'balance_due'     => round((float)$inv['total_amount'] - (float)$inv['amount_paid'], 2),
                    'due_date'        => $inv['due_date'],
                    'payment_channel' => $inv['payment_channel'],
                    'reminder_stage'  => $targetStage,
                ];
                $this->pdo->prepare("
                    INSERT INTO ai_tasks (agent_id, parent_task_id, trigger_source, input_payload, status, created_at)
                    VALUES (?, NULL, 'cron_collections', ?, 'queued', {$now})
                ")->execute([$remAgentId, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
                $remindersQueued++;
            }
        }

        $fuAgentId = $this->getAgentIdBySlug('follow-up-agent');
        if ($fuAgentId > 0) {
            $quotes = $this->pdo->query("
                SELECT ap.id AS approval_id, ap.task_id, ap.recipient_info, ap.subject_summary, ap.decided_at, t.input_payload
                FROM ai_approvals ap
                JOIN ai_agents ag ON ap.agent_id = ag.id
                JOIN ai_tasks t ON ap.task_id = t.id
                LEFT JOIN ai_invoices inv ON inv.source_approval_id = ap.id
                WHERE ag.slug = 'proposal-writer'
                  AND ap.decision = 'approved'
                  AND inv.id IS NULL
            ")->fetchAll(PDO::FETCH_ASSOC);

            foreach ($quotes as $q) {
                $decidedTs = strtotime((string)$q['decided_at']) ?: time();
                $hoursOld = (int)floor((time() - $decidedTs) / 3600);
                if ($hoursOld < 24) {
                    continue;
                }
                $stage = $hoursOld >= 168 ? 7 : ($hoursOld >= 72 ? 3 : 1);
                $qIn = json_decode((string)$q['input_payload'], true) ?: [];
                $payload = [
                    'source_approval_id' => (int)$q['approval_id'],
                    'client_name'        => $qIn['name'] ?? 'Valued Client',
                    'client_email'       => $q['recipient_info'] ?? ($qIn['email'] ?? ''),
                    'language'           => $qIn['language'] ?? 'en',
                    'quote_subject'      => $q['subject_summary'],
                    'followup_day'       => $stage,
                ];
                $this->pdo->prepare("
                    INSERT INTO ai_tasks (agent_id, parent_task_id, trigger_source, input_payload, status, created_at)
                    VALUES (?, ?, 'cron_collections', ?, 'queued', {$now})
                ")->execute([$fuAgentId, (int)$q['task_id'], json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
                $followupsQueued++;
            }
        }

        return ['reminders_queued' => $remindersQueued, 'followups_queued' => $followupsQueued];
    }

    private function generateNextInvoiceNumber(): string
    {
        $year = gmdate('Y');
        $prefix = "INV-{$year}-";
        $st = $this->pdo->prepare("SELECT invoice_number FROM ai_invoices WHERE invoice_number LIKE ? ORDER BY id DESC LIMIT 1");
        $st->execute([$prefix . '%']);
        $last = (string)($st->fetchColumn() ?: '');
        $seq = 1;
        if ($last !== '' && preg_match('/-(\d+)$/', $last, $m)) {
            $seq = ((int)$m[1]) + 1;
        }
        return sprintf('%s%04d', $prefix, $seq);
    }

    // =========================================================================
    // Phases 3 & 4: AI CMO (Growth & Content) + AI COO (Delivery & SOPs)
    // =========================================================================

    public function submitSocialLead(array $payload): array
    {
        $channel = strtolower(trim((string)($payload['source_channel'] ?? 'facebook_dm')));
        if (!in_array($channel, ['facebook_dm', 'instagram_dm', 'whatsapp', 'website_landing', 'referral'], true)) {
            $channel = 'facebook_dm';
        }
        $leadName = trim((string)($payload['lead_name'] ?? 'Social Prospect'));
        $rawMsg = trim((string)($payload['raw_message'] ?? ''));
        if ($rawMsg === '') {
            throw new RuntimeException('raw_message is required.', 400);
        }
        $lang = strtolower(trim((string)($payload['language'] ?? 'ar')));
        if (!in_array($lang, ['en', 'ar'], true)) {
            $lang = 'ar';
        }
        $handle = trim((string)($payload['external_handle'] ?? ''));
        $phone = trim((string)($payload['phone'] ?? ''));
        $email = trim((string)($payload['email'] ?? ''));

        $now = $this->nowExpr();
        $this->pdo->prepare("
            INSERT INTO ai_marketing_leads
            (source_channel, external_handle, lead_name, phone, email, language, raw_message, intent_score, status, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'medium', 'new', {$now})
        ")->execute([$channel, $handle ?: null, substr($leadName, 0, 160), $phone ?: null, $email ?: null, $lang, $rawMsg]);
        $leadId = (int)$this->pdo->lastInsertId();

        $agentId = $this->getAgentIdBySlug('lead-capture');
        if ($agentId <= 0) {
            throw new RuntimeException('lead-capture agent is not registered.', 500);
        }

        $taskInput = [
            'marketing_lead_id' => $leadId,
            'source_channel'    => $channel,
            'external_handle'   => $handle,
            'lead_name'         => $leadName,
            'phone'             => $phone,
            'email'             => $email,
            'language'          => $lang,
            'raw_message'       => $rawMsg,
        ];
        $this->pdo->prepare("
            INSERT INTO ai_tasks (agent_id, parent_task_id, trigger_source, input_payload, status, created_at)
            VALUES (?, NULL, 'social_dm', ?, 'queued', {$now})
        ")->execute([$agentId, json_encode($taskInput, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);

        return ['marketing_lead_id' => $leadId, 'task_id' => (int)$this->pdo->lastInsertId()];
    }

    public function runMarketingSweep(): array
    {
        $trId = $this->getAgentIdBySlug('trend-researcher');
        if ($trId <= 0) {
            throw new RuntimeException('trend-researcher agent is not registered.', 500);
        }
        $now = $this->nowExpr();
        $payload = [
            'week_of'  => gmdate('Y-m-d'),
            'region'   => 'Sudan & MENA',
            'products' => ['Prism EDU', 'VendPulse', 'BeamStock', 'ArcNav', 'IT Infrastructure'],
        ];
        $this->pdo->prepare("
            INSERT INTO ai_tasks (agent_id, parent_task_id, trigger_source, input_payload, status, created_at)
            VALUES (?, NULL, 'cron_marketing', ?, 'queued', {$now})
        ")->execute([$trId, json_encode($payload, JSON_UNESCAPED_SLASHES)]);

        return ['task_id' => (int)$this->pdo->lastInsertId()];
    }

    public function runDeliverySweep(): array
    {
        $ptId = $this->getAgentIdBySlug('project-tracker');
        if ($ptId <= 0) {
            throw new RuntimeException('project-tracker agent is not registered.', 500);
        }
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $cutoff = $driver === 'sqlite' ? "datetime('now', '-2 days')" : "DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 DAY)";
        $projects = $this->pdo->query("
            SELECT * FROM ai_delivery_projects
            WHERE stage IN ('onboarding', 'configuration', 'stalled')
              AND (last_checkin_at IS NULL OR last_checkin_at <= {$cutoff})
        ")->fetchAll(PDO::FETCH_ASSOC);

        $now = $this->nowExpr();
        $queued = 0;
        foreach ($projects as $p) {
            $payload = [
                'project_id'       => (int)$p['id'],
                'project_code'     => $p['project_code'],
                'client_name'      => $p['client_name'],
                'client_email'     => $p['client_email'],
                'product_name'     => $p['product_name'],
                'language'         => $p['language'],
                'stage'            => $p['stage'],
                'milestones'       => json_decode((string)$p['milestones_json'], true) ?: [],
                'target_golive_date' => $p['target_golive_date'],
            ];
            $this->pdo->prepare("
                INSERT INTO ai_tasks (agent_id, parent_task_id, trigger_source, input_payload, status, created_at)
                VALUES (?, NULL, 'cron_delivery', ?, 'queued', {$now})
            ")->execute([$ptId, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            $queued++;
        }

        return ['projects_queued' => $queued];
    }

    public function createContentRequest(array $payload): array
    {
        $topic = trim((string)($payload['topic_title'] ?? ''));
        if ($topic === '') {
            throw new RuntimeException('topic_title is required.', 400);
        }
        $campaign = trim((string)($payload['campaign_name'] ?? 'Manual Campaign'));
        $channel = in_array(($payload['channel'] ?? 'blog_wp'), ['blog_wp', 'facebook', 'instagram', 'linkedin', 'whatsapp_broadcast', 'google_ads'], true)
            ? (string)$payload['channel'] : 'blog_wp';
        $contentType = in_array(($payload['content_type'] ?? 'blog_post'), ['blog_post', 'social_post', 'ad_copy', 'trend_brief'], true)
            ? (string)$payload['content_type'] : 'blog_post';
        $lang = in_array(($payload['language'] ?? 'both'), ['en', 'ar', 'both'], true)
            ? (string)$payload['language'] : 'both';
        $keywords = trim((string)($payload['seo_keywords'] ?? ''));
        $sched = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($payload['scheduled_date'] ?? ''))
            ? (string)$payload['scheduled_date'] : gmdate('Y-m-d');

        $now = $this->nowExpr();
        $this->pdo->prepare("
            INSERT INTO ai_content_calendar
            (campaign_name, channel, content_type, language, topic_title, seo_keywords, scheduled_date, status, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'planned', {$now}, {$now})
        ")->execute([substr($campaign, 0, 160), $channel, $contentType, $lang, substr($topic, 0, 220), $keywords ?: null, $sched]);
        $calId = (int)$this->pdo->lastInsertId();

        $slug = ($contentType === 'ad_copy' || $channel === 'google_ads') ? 'ad-writer' : 'copywriter';
        $agentId = $this->getAgentIdBySlug($slug);
        if ($agentId <= 0) {
            throw new RuntimeException("{$slug} agent is not registered.", 500);
        }
        $taskInput = [
            'calendar_id'   => $calId,
            'campaign_name' => $campaign,
            'channel'       => $channel,
            'content_type'  => $contentType,
            'language'      => $lang,
            'topic_title'   => $topic,
            'seo_keywords'  => $keywords,
        ];
        $this->pdo->prepare("
            INSERT INTO ai_tasks (agent_id, parent_task_id, trigger_source, input_payload, status, created_at)
            VALUES (?, NULL, 'manual', ?, 'queued', {$now})
        ")->execute([$agentId, json_encode($taskInput, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);

        return ['calendar_id' => $calId, 'task_id' => (int)$this->pdo->lastInsertId(), 'agent_slug' => $slug];
    }

    public function createDeliveryProject(array $payload): array
    {
        $clientName = trim((string)($payload['client_name'] ?? ''));
        if ($clientName === '') {
            throw new RuntimeException('client_name is required.', 400);
        }
        $product = trim((string)($payload['product_name'] ?? 'Prism EDU'));
        $lang = in_array(($payload['language'] ?? 'ar'), ['en', 'ar'], true) ? (string)$payload['language'] : 'ar';
        $golive = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($payload['target_golive_date'] ?? ''))
            ? (string)$payload['target_golive_date'] : gmdate('Y-m-d', strtotime('+14 days'));

        $year = gmdate('Y');
        $prefix = "PRJ-{$year}-";
        $st = $this->pdo->prepare("SELECT project_code FROM ai_delivery_projects WHERE project_code LIKE ? ORDER BY id DESC LIMIT 1");
        $st->execute([$prefix . '%']);
        $last = (string)($st->fetchColumn() ?: '');
        $seq = ($last !== '' && preg_match('/-(\d+)$/', $last, $m)) ? ((int)$m[1]) + 1 : 1;
        $projCode = sprintf('%s%04d', $prefix, $seq);

        $milestones = [
            ['name' => 'Kickoff & Welcome Kit', 'done' => false],
            ['name' => 'Server, SSL & SpectraOps License', 'done' => false],
            ['name' => 'Pre-Delivery QA Audit', 'done' => false],
            ['name' => 'Staff Training & Go-Live', 'done' => false],
        ];
        $now = $this->nowExpr();
        $this->pdo->prepare("
            INSERT INTO ai_delivery_projects
            (project_code, invoice_id, client_name, client_email, client_phone, product_name, language, stage, milestones_json, qa_status, target_golive_date, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'onboarding', ?, 'pending', ?, {$now}, {$now})
        ")->execute([
            $projCode,
            !empty($payload['invoice_id']) ? (int)$payload['invoice_id'] : null,
            substr($clientName, 0, 160),
            substr(trim((string)($payload['client_email'] ?? '')), 0, 160) ?: null,
            substr(trim((string)($payload['client_phone'] ?? '')), 0, 60) ?: null,
            substr($product, 0, 120),
            $lang,
            json_encode($milestones, JSON_UNESCAPED_UNICODE),
            $golive,
        ]);
        $projId = (int)$this->pdo->lastInsertId();

        $onbTaskId = null;
        $onbId = $this->getAgentIdBySlug('onboarding-agent');
        if ($onbId > 0) {
            $onbPayload = [
                'project_id'         => $projId,
                'project_code'       => $projCode,
                'client_name'        => $clientName,
                'client_email'       => trim((string)($payload['client_email'] ?? '')),
                'product_name'       => $product,
                'language'           => $lang,
                'target_golive_date' => $golive,
            ];
            $this->pdo->prepare("
                INSERT INTO ai_tasks (agent_id, parent_task_id, trigger_source, input_payload, status, created_at)
                VALUES (?, NULL, 'manual', ?, 'queued', {$now})
            ")->execute([$onbId, json_encode($onbPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            $onbTaskId = (int)$this->pdo->lastInsertId();
        }

        return ['project_id' => $projId, 'project_code' => $projCode, 'onboarding_task_id' => $onbTaskId];
    }

    public function runProjectQa(int $projectId): array
    {
        $st = $this->pdo->prepare("SELECT * FROM ai_delivery_projects WHERE id = ? LIMIT 1");
        $st->execute([$projectId]);
        $proj = $st->fetch(PDO::FETCH_ASSOC);
        if (!$proj) {
            throw new RuntimeException("Project #{$projectId} not found.", 404);
        }
        $qaId = $this->getAgentIdBySlug('quality-check');
        if ($qaId <= 0) {
            throw new RuntimeException('quality-check agent is not registered.', 500);
        }
        $now = $this->nowExpr();
        $payload = [
            'project_id'   => $projectId,
            'project_code' => $proj['project_code'],
            'client_name'  => $proj['client_name'],
            'client_email' => $proj['client_email'],
            'product_name' => $proj['product_name'],
            'language'     => $proj['language'],
            'checklist'    => ['SSL/HTTPS', 'Automated Backups', 'SpectraOps License', 'Sudanese Payment (Bankak/Fawry/OCash)', 'Arabic RTL UI'],
        ];
        $this->pdo->prepare("
            INSERT INTO ai_tasks (agent_id, parent_task_id, trigger_source, input_payload, status, created_at)
            VALUES (?, NULL, 'qa_audit', ?, 'queued', {$now})
        ")->execute([$qaId, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);

        return ['project_id' => $projectId, 'task_id' => (int)$this->pdo->lastInsertId()];
    }

    public function generateSop(array $payload): array
    {
        $notes = trim((string)($payload['notes'] ?? ''));
        $title = trim((string)($payload['title'] ?? ''));
        if ($notes === '' && $title === '') {
            throw new RuntimeException('SOP title or technical notes are required.', 400);
        }
        $sopId = $this->getAgentIdBySlug('sop-writer');
        if ($sopId <= 0) {
            throw new RuntimeException('sop-writer agent is not registered.', 500);
        }
        $now = $this->nowExpr();
        $taskInput = [
            'title'    => $title,
            'notes'    => $notes,
            'language' => in_array(($payload['language'] ?? 'both'), ['en', 'ar', 'both'], true) ? (string)$payload['language'] : 'both',
        ];
        $this->pdo->prepare("
            INSERT INTO ai_tasks (agent_id, parent_task_id, trigger_source, input_payload, status, created_at)
            VALUES (?, NULL, 'sop_generation', ?, 'queued', {$now})
        ")->execute([$sopId, json_encode($taskInput, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);

        return ['task_id' => (int)$this->pdo->lastInsertId()];
    }

    public function getTodayAgentTokens(int $agentId): int
    {
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $dateFilter = $driver === 'sqlite' ? "date(created_at) = date('now')" : "DATE(created_at) = CURDATE()";
        $stmt = $this->pdo->prepare("
            SELECT COALESCE(SUM(input_tokens + output_tokens), 0)
            FROM ai_spend_logs
            WHERE agent_id = ? AND {$dateFilter}
        ");
        $stmt->execute([$agentId]);
        return (int)$stmt->fetchColumn();
    }

    private function getAgentIdBySlug(string $slug): int
    {
        $stmt = $this->pdo->prepare("SELECT id FROM ai_agents WHERE slug = ? LIMIT 1");
        $stmt->execute([$slug]);
        return (int)($stmt->fetchColumn() ?: 0);
    }

    private function nowExpr(): string
    {
        return ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
    }
}
