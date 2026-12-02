<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Services/AiWorkforceService.php';
require_once dirname(__DIR__) . '/src/Services/AiWorkforceView.php';

use FleetHub\Services\AiWorkforceService;
use FleetHub\Services\AiWorkforceView;

$passed = 0;
$failed = 0;

function assertP2(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo " [PASS] {$label}\n";
    } else {
        $failed++;
        echo " [FAIL] {$label}\n";
    }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA foreign_keys = ON;');

$p1Sql = file_get_contents(dirname(__DIR__) . '/database/migrations/2026_11_phase1_ai_workforce_sqlite.sql');
$p2Sql = file_get_contents(dirname(__DIR__) . '/database/migrations/2026_12_phase2_ai_cfo_coo_sqlite.sql');
assertP2(is_string($p1Sql) && is_string($p2Sql), 'Loaded Phase 1 and Phase 2 SQLite migrations');
$pdo->exec((string)$p1Sql);
$pdo->exec((string)$p2Sql);

$service = new AiWorkforceService($pdo);

// 1. Verify all 8 agents exist
$agents = $pdo->query('SELECT slug, model FROM ai_agents')->fetchAll(PDO::FETCH_KEY_PAIR);
assertP2(count($agents) === 8, 'All 8 Phase 1 + Phase 2 Groq agents seeded');
assertP2(
    ($agents['invoicer'] ?? '') === 'qwen/qwen3.8-27b'
    && ($agents['payment-matcher'] ?? '') === 'openai/gpt-oss-120b'
    && ($agents['payment-reminder'] ?? '') === 'openai/gpt-oss-20b'
    && ($agents['ticket-router'] ?? '') === 'openai/gpt-oss-20b'
    && ($agents['follow-up-agent'] ?? '') === 'openai/gpt-oss-120b',
    'Phase 2 agents mapped to expected Groq models'
);

// 2. Quote approval -> convertToInvoice -> invoicer completion -> INV-2026-0001 -> approval marks sent
$lead = $service->enqueueLead([
    'name'         => 'Al-Nile Academy',
    'email'        => 'finance@alnile.edu.sd',
    'language'     => 'ar',
    'inquiry_type' => 'quote',
    'message'      => 'Need Prism EDU quote for 300 students',
]);
$c1 = $service->claimNextTask(); // speed-responder
$service->completeTask((int)$c1['task']['id'], [
    'output_payload' => ['reply_subject' => 'Re: Prism EDU', 'draft_body' => 'Received!'],
    'provider' => 'groq', 'model' => 'openai/gpt-oss-120b', 'input_tokens' => 100, 'output_tokens' => 50,
]);
$c2 = $service->claimNextTask(); // proposal-writer
$qComp = $service->completeTask((int)$c2['task']['id'], [
    'output_payload' => ['reply_subject' => 'Prism EDU Quote', 'draft_body' => 'Total: 500,000 SDG via Bankak'],
    'provider' => 'groq', 'model' => 'qwen/qwen3.8-27b', 'input_tokens' => 200, 'output_tokens' => 100,
]);
$service->decideApproval((int)$qComp['approval_id'], 'approved', null, 1);

$conv = $service->convertApprovalToInvoice((int)$qComp['approval_id']);
assertP2((int)$conv['task_id'] > 0, 'convertApprovalToInvoice queues invoicer task');

$invClaim = $service->claimNextTask();
assertP2($invClaim !== null && $invClaim['agent']['slug'] === 'invoicer', 'Claimed invoicer task');
$invComp = $service->completeTask((int)$invClaim['task']['id'], [
    'output_payload' => [
        'reply_subject'   => 'Invoice INV-2026-0001',
        'draft_body'      => 'Please pay 500,000 SDG via Bankak.',
        'summary'         => 'Prism EDU 300 students',
        'structured_data' => [
            'language'        => 'ar',
            'currency'        => 'SDG',
            'payment_channel' => 'bankak',
            'due_days'        => 14,
            'line_items'      => [['item' => 'Prism EDU License', 'qty' => 1, 'unit_price' => 500000]],
            'subtotal'        => 500000,
            'total_amount'    => 500000,
        ],
    ],
    'provider' => 'groq', 'model' => 'qwen/qwen3.8-27b', 'input_tokens' => 250, 'output_tokens' => 120,
]);
assertP2(preg_match('/^INV-\d{4}-0001$/', (string)($invComp['invoice_number'] ?? '')) === 1, 'Invoicer created sequential INV-YYYY-0001');
$invRow = $pdo->query("SELECT * FROM ai_invoices WHERE id = " . (int)$invComp['invoice_id'])->fetch(PDO::FETCH_ASSOC);
assertP2($invRow['status'] === 'draft' && (float)$invRow['total_amount'] === 500000.0, 'Invoice saved as draft with total 500000');

$service->decideApproval((int)$invComp['approval_id'], 'approved', null, 1);
$invStatusAfter = $pdo->query("SELECT status FROM ai_invoices WHERE id = " . (int)$invComp['invoice_id'])->fetchColumn();
assertP2($invStatusAfter === 'sent', 'Approving send_invoice updates invoice status to sent');

// 3. Payment receipt (Bankak) -> payment-matcher -> approval updates invoice to paid
$rcpt1 = $service->submitPaymentReceipt([
    'invoice_number'  => $invRow['invoice_number'],
    'payment_channel' => 'bankak',
    'transaction_ref' => 'BNK-778899',
    'sender_name'     => 'Al-Nile Academy',
    'amount_claimed'  => 500000,
    'currency'        => 'SDG',
]);
assertP2($rcpt1['is_duplicate_ref'] === false && (int)$rcpt1['receipt_id'] > 0, 'First Bankak receipt accepted without duplicate flag');

$pmClaim = $service->claimNextTask();
assertP2($pmClaim !== null && $pmClaim['agent']['slug'] === 'payment-matcher', 'Claimed payment-matcher task');
$pmComp = $service->completeTask((int)$pmClaim['task']['id'], [
    'output_payload' => [
        'reply_subject'   => 'Verify Bankak BNK-778899',
        'draft_body'      => 'Exact 500,000 SDG match for ' . $invRow['invoice_number'],
        'risk_level'      => 'low',
        'structured_data' => ['confidence_score' => 98, 'verification_status' => 'matched', 'anomaly_flags' => []],
    ],
    'provider' => 'groq', 'model' => 'openai/gpt-oss-120b', 'input_tokens' => 150, 'output_tokens' => 70,
]);
$service->decideApproval((int)$pmComp['approval_id'], 'approved', null, 1);
$paidInv = $pdo->query("SELECT status, amount_paid FROM ai_invoices WHERE id = " . (int)$invComp['invoice_id'])->fetch(PDO::FETCH_ASSOC);
assertP2($paidInv['status'] === 'paid' && (float)$paidInv['amount_paid'] === 500000.0, 'Approving verify_payment marks invoice paid and updates amount_paid');

// 4. Duplicate transaction_ref flagging
$rcptDup = $service->submitPaymentReceipt([
    'invoice_number'  => $invRow['invoice_number'],
    'payment_channel' => 'bankak',
    'transaction_ref' => 'BNK-778899',
    'sender_name'     => 'Duplicate Test',
    'amount_claimed'  => 500000,
    'currency'        => 'SDG',
]);
assertP2($rcptDup['is_duplicate_ref'] === true, 'Duplicate Bankak transaction_ref detected on submission');
$dupClaim = $service->claimNextTask();
$dupComp = $service->completeTask((int)$dupClaim['task']['id'], [
    'output_payload' => [
        'reply_subject'   => 'Duplicate Ref Alert',
        'draft_body'      => 'Flagged duplicate Bankak ref BNK-778899.',
        'risk_level'      => 'medium',
        'structured_data' => ['confidence_score' => 20, 'verification_status' => 'flagged', 'anomaly_flags' => ['duplicate_transaction_ref']],
    ],
    'provider' => 'groq', 'model' => 'openai/gpt-oss-120b', 'input_tokens' => 150, 'output_tokens' => 60,
]);
$dupRisk = $pdo->query("SELECT risk_level FROM ai_approvals WHERE id = " . (int)$dupComp['approval_id'])->fetchColumn();
$dupRcptStatus = $pdo->query("SELECT verification_status FROM ai_payment_receipts WHERE id = " . (int)$rcptDup['receipt_id'])->fetchColumn();
assertP2($dupRisk === 'high' && $dupRcptStatus === 'flagged', 'Duplicate receipt forces high-risk approval and flagged status');

// 5. Support ticket routing (VendPulse)
$tkt = $service->enqueueSupportTicket([
    'product'      => 'VendPulse',
    'client_name'  => 'Port Sudan Mart',
    'client_email' => 'pos@psmart.sd',
    'language'     => 'en',
    'subject'      => 'Receipt printer offline',
    'description'  => 'Thermal printer not responding after Windows update.',
]);
assertP2((int)$tkt['task_id'] > 0, 'Support ticket queued for ticket-router');
$tClaim = $service->claimNextTask();
assertP2($tClaim !== null && $tClaim['agent']['slug'] === 'ticket-router', 'Claimed ticket-router task');
$tComp = $service->completeTask((int)$tClaim['task']['id'], [
    'output_payload' => [
        'reply_subject'   => 'Re: Receipt printer offline',
        'draft_body'      => 'Please check USB COM port in VendPulse Settings.',
        'structured_data' => ['product' => 'VendPulse', 'urgency' => 'high', 'category' => 'hardware'],
    ],
    'provider' => 'groq', 'model' => 'openai/gpt-oss-20b', 'input_tokens' => 120, 'output_tokens' => 60,
]);
$tAction = $pdo->query("SELECT action_type FROM ai_approvals WHERE id = " . (int)$tComp['approval_id'])->fetchColumn();
assertP2($tAction === 'send_ticket_reply', 'Ticket router creates send_ticket_reply approval');

// 6. Collections sweep (backdate an unpaid invoice & unconverted quote)
$pdo->exec("INSERT INTO ai_invoices (invoice_number, client_name, language, currency, line_items, subtotal, total_amount, amount_paid, payment_channel, status, due_date, last_reminder_stage, created_at) VALUES ('INV-2026-0099', 'Overdue Co', 'en', 'USD', '[]', 200, 200, 0, 'cash', 'sent', '2026-11-10', 0, datetime('now', '-8 days'))");
$sweep = $service->runCollectionsSweep();
assertP2($sweep['reminders_queued'] >= 1, 'Collections sweep queues Day-7 payment reminder');

// 7. Render Finance & Ledger view cleanly
$invs = $pdo->query('SELECT * FROM ai_invoices ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
$rcpts = $pdo->query('SELECT r.*, i.invoice_number FROM ai_payment_receipts r LEFT JOIN ai_invoices i ON r.invoice_id = i.id ORDER BY r.id DESC')->fetchAll(PDO::FETCH_ASSOC);
$htmlFin = AiWorkforceView::renderFinance($invs, $rcpts, ['open_sdg' => 0, 'open_usd' => 200, 'pending_receipts' => 1, 'overdue_count' => 1, 'collected_sdg' => 500000, 'collected_usd' => 0], true, 'csrf_tok');
assertP2(str_contains($htmlFin, 'Invoices Ledger') && str_contains($htmlFin, 'BNK-778899') && !preg_match('/\bonclick\s*=/i', $htmlFin), 'renderFinance renders cleanly with no inline handlers');

echo "\nTotal: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
