<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Services/SocialMediaService.php';
require_once dirname(__DIR__) . '/src/Services/CloudWorkerService.php';
require_once dirname(__DIR__) . '/src/Services/CommanderToolRegistry.php';
require_once dirname(__DIR__) . '/src/Services/AiWorkforceView.php';

use FleetHub\Services\SocialMediaService;
use FleetHub\Services\CloudWorkerService;
use FleetHub\Services\CommanderToolRegistry;
use FleetHub\Services\AiWorkforceView;

$passed = 0;
$failed = 0;

function assertS3(bool $cond, string $label): void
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

foreach ([
    '2026_11_phase1_ai_workforce_sqlite.sql',
    '2026_12_phase2_ai_cfo_coo_sqlite.sql',
    '2026_12_phase3_4_ai_cmo_coo_sqlite.sql',
    '2026_12_phase5_executive_commander_sqlite.sql',
    '2026_12_step1_cloud_worker_247_sqlite.sql',
    '2026_12_step2_mobile_commander_sqlite.sql',
    '2026_12_step3_social_media_engine_sqlite.sql',
    '2026_12_step7_email_and_all_social_sqlite.sql',
] as $mig) {
    $pdo->exec((string)file_get_contents(dirname(__DIR__) . '/database/migrations/' . $mig));
}
require_once dirname(__DIR__) . '/src/Database.php';
// Ensure SQLite CHECK constraint upgrade runs cleanly
$ref = new ReflectionMethod(FleetHub\Database::class, 'ensureStep7Channels');
$ref->setAccessible(true);
$ref->invoke(null, $pdo, 'sqlite');

// 1. Policies seeded
$pols = (int)$pdo->query("SELECT COUNT(*) FROM ai_commander_policies WHERE tool_name IN ('publish_social_post','schedule_social_campaign','sync_social_engagement')")->fetchColumn();
assertS3($pols === 3, 'Seeded 3 social media Commander policies');

// 2. Connect encrypted Facebook & LinkedIn sandbox accounts
$soc = new SocialMediaService($pdo);
$fb = $soc->connectAccount([
    'platform'            => 'facebook',
    'account_name'        => 'Algale Tech Trading Official',
    'account_external_id' => '10099887766',
    'access_token'        => 'sandbox_fb_page_token_12345',
]);
$li = $soc->connectAccount([
    'platform'            => 'linkedin',
    'account_name'        => 'Algale Tech LinkedIn',
    'account_external_id' => '99887766',
    'access_token'        => 'sandbox_li_org_token_67890',
]);
assertS3(!empty($fb['ok']) && !empty($li['ok']), 'Connected Facebook and LinkedIn accounts with encrypted tokens');

$rawEnc = (string)$pdo->query("SELECT access_token_enc FROM ai_social_accounts WHERE id = " . (int)$fb['account_id'])->fetchColumn();
assertS3(!str_contains($rawEnc, 'sandbox_fb_page_token_12345') && $soc->decryptToken($rawEnc) === 'sandbox_fb_page_token_12345', 'Access token encrypted at rest and decrypts cleanly');

// 3. Immediate sandbox publish via Commander tool
$reg = new CommanderToolRegistry($pdo);
$pub = $reg->executeTool('publish_social_post', [
    'platform' => 'facebook',
    'language' => 'bilingual',
    'caption'  => 'VendPulse POS for Port Sudan Supermarkets — بيع بدون انترنت مع دعم بنكك.',
]);
assertS3(!empty($pub['ok']) && !empty($pub['dry_run']) && ($pub['status'] ?? '') === 'published', 'publish_social_post published in sandbox mode with external_post_id');

// 4. Schedule campaign + CloudWorkerService::runDueSchedules() auto-publishes due post
$sched = $reg->executeTool('schedule_social_campaign', [
    'platform'      => 'linkedin',
    'language'      => 'en',
    'caption'       => 'ArcNav Maritime Port Agency Platform — Port Sudan.',
    'scheduled_for' => '2020-01-01 00:00:00',
]);
assertS3(!empty($sched['ok']) && ($sched['status'] ?? '') === 'scheduled', 'schedule_social_campaign persisted scheduled post');

$cw = new CloudWorkerService($pdo, fn($m, $t, $mod, $j) => ['model' => $mod, 'usage' => [], 'choices' => [['message' => ['role' => 'assistant', 'content' => 'ok']]]]);
$cwRes = $cw->runDueSchedules();
$liStatus = (string)$pdo->query("SELECT status FROM ai_social_posts WHERE id = " . (int)$sched['post_id'])->fetchColumn();
assertS3($liStatus === 'published', 'CloudWorkerService::runDueSchedules() auto-published due scheduled LinkedIn post');

// 5. Sync engagement + convert inquiry into ai_marketing_leads
$sync = $soc->syncEngagement(null, [
    ['platform' => 'facebook', 'sender_name' => 'Port Sudan Market', 'sender_handle' => '@psmarket', 'message' => 'How much is VendPulse POS for 3 branches?'],
]);
assertS3(($sync['posts_synced'] ?? 0) === 2 && ($sync['leads_captured'] ?? 0) === 1, 'syncEngagement updated post metrics and captured social inquiry lead');
$leadsCount = (int)$pdo->query("SELECT COUNT(*) FROM ai_marketing_leads WHERE lead_name = 'Port Sudan Market'")->fetchColumn();
assertS3($leadsCount === 1, 'Social inquiry persisted in ai_marketing_leads');

// 6. X, WhatsApp, Telegram sandbox publishing + YouTube ready_optional + getChannelReadiness
$xAcc = $soc->connectAccount(['platform' => 'x', 'account_name' => 'Algale X', 'account_external_id' => 'algaletech', 'access_token' => 'sandbox_x_tok']);
$waAcc = $soc->connectAccount(['platform' => 'whatsapp', 'account_name' => 'Algale WhatsApp', 'account_external_id' => '249912469842', 'access_token' => 'sandbox_wa_tok']);
$tgAcc = $soc->connectAccount(['platform' => 'telegram', 'account_name' => 'Algale Telegram', 'account_external_id' => '@algaletech', 'access_token' => 'sandbox_tg_tok']);
$ytAcc = $soc->connectAccount(['platform' => 'youtube', 'account_name' => 'Algale YouTube', 'account_external_id' => 'UC_ALGALETECH', 'access_token' => '', 'status' => 'ready_optional']);

$xPub = $reg->executeTool('publish_social_post', ['platform' => 'x', 'caption' => 'SpectraOps Friday is live.']);
$waPub = $reg->executeTool('publish_social_post', ['platform' => 'whatsapp', 'caption' => 'VendPulse POS update ready.']);
$tgPub = $reg->executeTool('publish_social_post', ['platform' => 'telegram', 'caption' => 'ArcNav Maritime update.']);
$readiness = $reg->executeTool('get_channel_readiness', []);

assertS3(!empty($xPub['ok']) && !empty($waPub['ok']) && !empty($tgPub['ok']), 'X, WhatsApp Business, and Telegram published cleanly in sandbox mode');
assertS3(($ytAcc['status'] ?? '') === 'ready_optional' && ($readiness['channels']['email_info_algaletech']['account'] ?? '') === 'info@algaletech.com', 'YouTube stays ready_optional and get_channel_readiness reports info@algaletech.com');

// 7. Render Growth UI cleanly with zero inline handlers
$html = AiWorkforceView::renderGrowth([], [], ['drafted_content' => 0, 'awaiting_signoff' => 0, 'total_leads' => 1, 'handed_off_leads' => 0], true, 'csrf_tok', $soc->listAccounts(), $soc->listPosts());
assertS3(str_contains($html, 'Outbound Social Posts Ledger') && str_contains($html, 'Connected Social Channels') && !preg_match('/\son[a-z]+\s*=/i', $html), 'renderGrowth renders social channels and posts ledger with zero inline handlers');

// 8. Connections & Integrations Hub: safe .env update (temp file) & renderConnections
$tmpEnv = tempnam(sys_get_temp_dir(), 'so_env_');
file_put_contents($tmpEnv, "DB_CONNECTION=sqlite\nIMAP_HOST=old.host\n");
$envRes = $soc->updateEnvSettings([
    'IMAP_HOST'    => 'mail.algaletech.com',
    'IMAP_PASS'    => '',
    'UNKNOWN_KEY'  => 'should_ignore',
], $tmpEnv);
$envContent = (string)file_get_contents($tmpEnv);
@unlink($tmpEnv);
assertS3(
    $envRes['updated_keys'] === ['IMAP_HOST']
    && str_contains($envContent, 'DB_CONNECTION=sqlite')
    && str_contains($envContent, 'IMAP_HOST=mail.algaletech.com')
    && !str_contains($envContent, 'UNKNOWN_KEY'),
    'updateEnvSettings updates only whitelisted non-empty keys and preserves existing .env lines'
);

$appConns = $pdo->query("SELECT * FROM ai_app_connections ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
$connHtml = AiWorkforceView::renderConnections($readiness, $soc->listAccounts(), $appConns, ['GROQ_API_KEY' => true], true, 'csrf_tok', 'http://localhost:8080/SPECTRAOPS/public');
assertS3(
    str_contains($connHtml, 'info@algaletech.com')
    && str_contains($connHtml, 'Official Social Media Channels')
    && str_contains($connHtml, 'data-copy="#wh-meta"')
    && !preg_match('/\son[a-z]+\s*=/i', $connHtml),
    'renderConnections renders email, social channels, bridges, and webhooks with zero inline handlers'
);

echo "\nStep 3 Social Media Tests: {$passed} Passed, {$failed} Failed\n";
exit($failed > 0 ? 1 : 0);
