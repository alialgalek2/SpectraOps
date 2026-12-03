<?php
declare(strict_types=1);

namespace FleetHub\Services;

use PDO;
use RuntimeException;

require_once __DIR__ . '/AiWorkforceService.php';

/**
 * Company Social Media Publishing, Scheduling & Engagement Engine:
 * - Encrypted token storage (AES-256-CBC)
 * - Native cURL publishers for Facebook Page, Instagram Business, LinkedIn Company Page
 * - Safe sandbox_ dry-run mode for local dev & automated tests
 */
class SocialMediaService
{
    private PDO $pdo;

    public const PLATFORMS = ['facebook', 'instagram', 'linkedin', 'x', 'whatsapp', 'telegram', 'youtube'];

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function encryptToken(string $plain): string
    {
        $key = $this->cryptoKey();
        $iv = random_bytes(16);
        $cipher = openssl_encrypt($plain, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
        if ($cipher === false) {
            throw new RuntimeException('Failed to encrypt social access token.');
        }
        return base64_encode($iv . $cipher);
    }

    public function decryptToken(string $encoded): string
    {
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) <= 16) {
            return '';
        }
        $iv = substr($raw, 0, 16);
        $cipher = substr($raw, 16);
        $plain = openssl_decrypt($cipher, 'AES-256-CBC', $this->cryptoKey(), OPENSSL_RAW_DATA, $iv);
        return is_string($plain) ? $plain : '';
    }

    public function connectAccount(array $input): array
    {
        $platform = strtolower(trim((string)($input['platform'] ?? '')));
        if (!in_array($platform, self::PLATFORMS, true)) {
            throw new RuntimeException('Unsupported platform: ' . $platform, 400);
        }
        $name = trim((string)($input['account_name'] ?? ''));
        $extId = trim((string)($input['account_external_id'] ?? ''));
        $token = trim((string)($input['access_token'] ?? ''));
        $rawStatus = (string)($input['status'] ?? '');
        $status = in_array($rawStatus, ['connected', 'ready_optional', 'disconnected'], true)
            ? $rawStatus : ($platform === 'youtube' && $token === '' ? 'ready_optional' : 'connected');
        if ($name === '' || $extId === '' || ($token === '' && $status !== 'ready_optional')) {
            throw new RuntimeException('account_name, account_external_id, and access_token are required.', 400);
        }

        $enc = $this->encryptToken($token !== '' ? $token : 'unconfigured');
        $now = $this->nowExpr();
        $st = $this->pdo->prepare("SELECT id FROM ai_social_accounts WHERE platform = ? AND account_external_id = ? LIMIT 1");
        $st->execute([$platform, $extId]);
        $existingId = (int)($st->fetchColumn() ?: 0);

        if ($existingId > 0) {
            $this->pdo->prepare("
                UPDATE ai_social_accounts
                SET account_name = ?, access_token_enc = ?, status = ?, updated_at = {$now}
                WHERE id = ?
            ")->execute([substr($name, 0, 140), $enc, $status, $existingId]);
            return ['ok' => true, 'account_id' => $existingId, 'platform' => $platform, 'status' => $status];
        }

        $this->pdo->prepare("
            INSERT INTO ai_social_accounts (platform, account_name, account_external_id, access_token_enc, status, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, {$now}, {$now})
        ")->execute([$platform, substr($name, 0, 140), substr($extId, 0, 120), $enc, $status]);

        return ['ok' => true, 'account_id' => (int)$this->pdo->lastInsertId(), 'platform' => $platform, 'status' => $status];
    }

    public function disconnectAccount(int $accountId): array
    {
        $now = $this->nowExpr();
        $this->pdo->prepare("UPDATE ai_social_accounts SET status = 'disconnected', updated_at = {$now} WHERE id = ?")->execute([$accountId]);
        return ['ok' => true, 'account_id' => $accountId, 'status' => 'disconnected'];
    }

    public function listAccounts(): array
    {
        return $this->pdo->query("
            SELECT id, platform, account_name, account_external_id, token_expires_at, status, last_synced_at, created_at
            FROM ai_social_accounts
            ORDER BY id DESC
        ")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function listPosts(int $limit = 40): array
    {
        $limit = max(1, min(100, $limit));
        return $this->pdo->query("
            SELECT p.*, a.account_name
            FROM ai_social_posts p
            JOIN ai_social_accounts a ON p.account_id = a.id
            ORDER BY p.id DESC
            LIMIT {$limit}
        ")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function createOrPublishPost(array $input): array
    {
        $platform = strtolower(trim((string)($input['platform'] ?? 'facebook')));
        $caption = trim((string)($input['caption'] ?? ''));
        if ($caption === '') {
            throw new RuntimeException('Post caption is required.', 400);
        }

        $accId = (int)($input['account_id'] ?? 0);
        if ($accId > 0) {
            $st = $this->pdo->prepare("SELECT * FROM ai_social_accounts WHERE id = ? AND status = 'connected' LIMIT 1");
            $st->execute([$accId]);
            $account = $st->fetch(PDO::FETCH_ASSOC);
        } else {
            $st = $this->pdo->prepare("SELECT * FROM ai_social_accounts WHERE platform = ? AND status = 'connected' ORDER BY id DESC LIMIT 1");
            $st->execute([$platform]);
            $account = $st->fetch(PDO::FETCH_ASSOC);
        }

        if (!$account) {
            throw new RuntimeException("No connected {$platform} account found. Connect one in Growth & Content.", 400);
        }

        $rawLang = (string)($input['language'] ?? 'bilingual');
        $lang = in_array($rawLang, ['en', 'ar', 'bilingual'], true) ? $rawLang : 'bilingual';
        $mediaUrl = trim((string)($input['media_url'] ?? '')) ?: null;
        $schedFor = trim((string)($input['scheduled_for'] ?? '')) ?: null;
        $calId = !empty($input['calendar_id']) ? (int)$input['calendar_id'] : null;
        $publishNow = !empty($input['publish_now']) && $schedFor === null;
        $status = $schedFor !== null ? 'scheduled' : 'draft';
        $now = $this->nowExpr();

        $this->pdo->prepare("
            INSERT INTO ai_social_posts (calendar_id, account_id, platform, language, caption, media_url, scheduled_for, status, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, {$now})
        ")->execute([$calId, (int)$account['id'], $account['platform'], $lang, $caption, $mediaUrl, $schedFor, $status]);
        $postId = (int)$this->pdo->lastInsertId();

        if ($publishNow) {
            return $this->publishPostById($postId);
        }

        return ['ok' => true, 'post_id' => $postId, 'platform' => $account['platform'], 'status' => $status, 'scheduled_for' => $schedFor];
    }

    public function publishPostById(int $postId): array
    {
        $st = $this->pdo->prepare("
            SELECT p.*, a.account_external_id, a.access_token_enc, a.status AS acc_status
            FROM ai_social_posts p
            JOIN ai_social_accounts a ON p.account_id = a.id
            WHERE p.id = ?
            LIMIT 1
        ");
        $st->execute([$postId]);
        $post = $st->fetch(PDO::FETCH_ASSOC);
        if (!$post) {
            return ['ok' => false, 'error' => "Social post #{$postId} not found."];
        }

        $token = $this->decryptToken((string)$post['access_token_enc']);
        if ($token === '' || $post['acc_status'] !== 'connected') {
            $this->markFailed($postId, 'Account disconnected or missing token.');
            return ['ok' => false, 'error' => 'Account disconnected or missing token.'];
        }

        $platform = (string)$post['platform'];
        $extAccount = (string)$post['account_external_id'];
        $caption = (string)$post['caption'];
        $mediaUrl = trim((string)($post['media_url'] ?? ''));

        try {
            if (str_starts_with($token, 'sandbox_')) {
                $extPostId = 'sbx_' . $platform . '_' . $postId . '_' . substr(bin2hex(random_bytes(3)), 0, 6);
                $extUrl = match ($platform) {
                    'facebook'  => "https://facebook.com/{$extPostId}",
                    'instagram' => "https://instagram.com/p/{$extPostId}",
                    'x'         => "https://x.com/i/web/status/{$extPostId}",
                    'whatsapp'  => "https://wa.me/{$extAccount}",
                    'telegram'  => "https://t.me/" . ltrim($extAccount, '@'),
                    'youtube'   => "https://youtube.com/watch?v={$extPostId}",
                    default     => "https://linkedin.com/feed/update/{$extPostId}",
                };
                $res = ['ok' => true, 'dry_run' => true, 'external_post_id' => $extPostId, 'external_post_url' => $extUrl];
            } elseif ($platform === 'youtube') {
                if ($post['acc_status'] === 'ready_optional') {
                    throw new RuntimeException('YouTube channel is in ready_optional state. Enable it when ready to publish.');
                }
                $apiRes = $this->httpGetJson('https://www.googleapis.com/youtube/v3/channels?part=snippet&mine=true', ['Authorization: Bearer ' . $token]);
                $chId = (string)($apiRes['items'][0]['id'] ?? $extAccount);
                $res = ['ok' => true, 'dry_run' => false, 'external_post_id' => $chId, 'external_post_url' => "https://youtube.com/channel/{$chId}"];
            } elseif ($platform === 'x') {
                $apiRes = $this->httpPostJson('https://api.x.com/2/tweets', ['text' => mb_substr($caption, 0, 280)], ['Authorization: Bearer ' . $token]);
                $extPostId = (string)($apiRes['data']['id'] ?? '');
                $res = ['ok' => true, 'dry_run' => false, 'external_post_id' => $extPostId, 'external_post_url' => "https://x.com/i/web/status/{$extPostId}"];
            } elseif ($platform === 'whatsapp') {
                $to = trim((string)(getenv('WHATSAPP_DEFAULT_TO') ?: $extAccount));
                $phoneId = trim((string)(getenv('WHATSAPP_PHONE_NUMBER_ID') ?: $extAccount));
                $apiRes = $this->httpPostJson("https://graph.facebook.com/v21.0/{$phoneId}/messages", [
                    'messaging_product' => 'whatsapp',
                    'to'                => $to,
                    'type'              => 'text',
                    'text'              => ['body' => $caption],
                ], ['Authorization: Bearer ' . $token]);
                $extPostId = (string)($apiRes['messages'][0]['id'] ?? '');
                $res = ['ok' => true, 'dry_run' => false, 'external_post_id' => $extPostId, 'external_post_url' => "https://wa.me/{$to}"];
            } elseif ($platform === 'telegram') {
                $apiRes = $this->httpPostJson("https://api.telegram.org/bot{$token}/sendMessage", [
                    'chat_id' => $extAccount,
                    'text'    => mb_substr($caption, 0, 4096),
                ], []);
                $extPostId = (string)($apiRes['result']['message_id'] ?? '');
                $res = ['ok' => true, 'dry_run' => false, 'external_post_id' => $extPostId, 'external_post_url' => "https://t.me/" . ltrim($extAccount, '@')];
            } elseif ($platform === 'facebook') {
                $endpoint = $mediaUrl !== ''
                    ? "https://graph.facebook.com/v21.0/{$extAccount}/photos"
                    : "https://graph.facebook.com/v21.0/{$extAccount}/feed";
                $params = $mediaUrl !== ''
                    ? ['url' => $mediaUrl, 'caption' => $caption, 'access_token' => $token]
                    : ['message' => $caption, 'access_token' => $token];
                $apiRes = $this->httpPostForm($endpoint, $params);
                $extPostId = (string)($apiRes['id'] ?? $apiRes['post_id'] ?? '');
                $res = ['ok' => true, 'dry_run' => false, 'external_post_id' => $extPostId, 'external_post_url' => "https://facebook.com/{$extPostId}"];
            } elseif ($platform === 'instagram') {
                if ($mediaUrl === '' || !preg_match('#^https://#i', $mediaUrl)) {
                    throw new RuntimeException('Instagram Business posts require a public HTTPS media_url.');
                }
                $cRes = $this->httpPostForm("https://graph.facebook.com/v21.0/{$extAccount}/media", [
                    'image_url'    => $mediaUrl,
                    'caption'      => $caption,
                    'access_token' => $token,
                ]);
                $creationId = (string)($cRes['id'] ?? '');
                if ($creationId === '') {
                    throw new RuntimeException('Instagram media container creation failed.');
                }
                $pRes = $this->httpPostForm("https://graph.facebook.com/v21.0/{$extAccount}/media_publish", [
                    'creation_id'  => $creationId,
                    'access_token' => $token,
                ]);
                $extPostId = (string)($pRes['id'] ?? $creationId);
                $res = ['ok' => true, 'dry_run' => false, 'external_post_id' => $extPostId, 'external_post_url' => "https://instagram.com/p/{$extPostId}"];
            } else {
                // LinkedIn Company Page
                $author = str_starts_with($extAccount, 'urn:li:') ? $extAccount : "urn:li:organization:{$extAccount}";
                $liPayload = [
                    'author'       => $author,
                    'commentary'   => $caption,
                    'visibility'   => 'PUBLIC',
                    'distribution' => ['feedDistribution' => 'MAIN_FEED'],
                    'lifecycleState' => 'PUBLISHED',
                ];
                $apiRes = $this->httpPostJson('https://api.linkedin.com/rest/posts', $liPayload, [
                    'Authorization: Bearer ' . $token,
                    'LinkedIn-Version: 202405',
                    'X-Restli-Protocol-Version: 2.0.0',
                ]);
                $extPostId = (string)($apiRes['id'] ?? 'urn:li:share:' . $postId);
                $res = ['ok' => true, 'dry_run' => false, 'external_post_id' => $extPostId, 'external_post_url' => "https://www.linkedin.com/feed/update/{$extPostId}"];
            }

            $now = $this->nowExpr();
            $this->pdo->prepare("
                UPDATE ai_social_posts
                SET status = 'published', external_post_id = ?, external_post_url = ?, error_message = NULL, published_at = {$now}
                WHERE id = ?
            ")->execute([$res['external_post_id'], $res['external_post_url'], $postId]);

            if (!empty($post['calendar_id'])) {
                $this->pdo->prepare("UPDATE ai_content_calendar SET status = 'published', updated_at = {$now} WHERE id = ?")
                    ->execute([(int)$post['calendar_id']]);
            }

            return array_merge($res, ['post_id' => $postId, 'platform' => $platform, 'status' => 'published']);
        } catch (\Throwable $e) {
            $this->markFailed($postId, $e->getMessage());
            return ['ok' => false, 'post_id' => $postId, 'error' => $e->getMessage()];
        }
    }

    public function publishDueScheduledPosts(): array
    {
        $now = $this->nowExpr();
        $rows = $this->pdo->query("
            SELECT id FROM ai_social_posts
            WHERE status = 'scheduled' AND scheduled_for IS NOT NULL AND scheduled_for <= {$now}
            ORDER BY id ASC
            LIMIT 10
        ")->fetchAll(PDO::FETCH_ASSOC);

        $published = [];
        foreach ($rows as $r) {
            $res = $this->publishPostById((int)$r['id']);
            if (!empty($res['ok'])) {
                $published[] = (int)$r['id'];
            }
        }
        return ['ok' => true, 'published_count' => count($published), 'published_ids' => $published];
    }

    public function syncEngagement(?int $accountId = null, array $inquiries = []): array
    {
        $sql = "SELECT p.id, p.platform, p.external_post_id, a.access_token_enc FROM ai_social_posts p JOIN ai_social_accounts a ON p.account_id = a.id WHERE p.status = 'published'";
        $params = [];
        if ($accountId !== null && $accountId > 0) {
            $sql .= " AND p.account_id = ?";
            $params[] = $accountId;
        }
        $sql .= " ORDER BY p.id DESC LIMIT 15";
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        $posts = $st->fetchAll(PDO::FETCH_ASSOC);

        $synced = 0;
        $now = $this->nowExpr();
        foreach ($posts as $p) {
            $tok = $this->decryptToken((string)$p['access_token_enc']);
            if (str_starts_with($tok, 'sandbox_')) {
                $this->pdo->prepare("UPDATE ai_social_posts SET likes_count = likes_count + 3, comments_count = comments_count + 1 WHERE id = ?")
                    ->execute([(int)$p['id']]);
                $synced++;
            }
        }

        if ($accountId !== null && $accountId > 0) {
            $this->pdo->prepare("UPDATE ai_social_accounts SET last_synced_at = {$now} WHERE id = ?")->execute([$accountId]);
        } else {
            $this->pdo->exec("UPDATE ai_social_accounts SET last_synced_at = {$now} WHERE status = 'connected'");
        }

        $leadsCreated = 0;
        if (!empty($inquiries)) {
            $aiSvc = new AiWorkforceService($this->pdo);
            foreach ($inquiries as $inq) {
                $msg = trim((string)($inq['raw_message'] ?? $inq['message'] ?? ''));
                if ($msg === '') continue;
                $plat = strtolower((string)($inq['platform'] ?? 'facebook'));
                $channel = $plat === 'instagram' ? 'instagram_dm' : 'facebook_dm';
                $aiSvc->submitSocialLead([
                    'source_channel'  => (string)($inq['source_channel'] ?? $channel),
                    'lead_name'       => (string)($inq['lead_name'] ?? $inq['sender_name'] ?? 'Social Prospect'),
                    'external_handle' => (string)($inq['external_handle'] ?? $inq['sender_handle'] ?? ''),
                    'raw_message'     => $msg,
                    'language'        => (string)($inq['language'] ?? 'en'),
                ]);
                $leadsCreated++;
            }
        }

        return ['ok' => true, 'posts_synced' => $synced, 'leads_captured' => $leadsCreated];
    }

    public function getChannelReadiness(): array
    {
        $accounts = $this->listAccounts();
        $byPlat = [];
        foreach ($accounts as $a) {
            $byPlat[$a['platform']] = $a['status'];
        }
        $imapOk = trim((string)(getenv('IMAP_HOST') ?: '')) !== '' && trim((string)(getenv('IMAP_PASS') ?: '')) !== '';
        $smtpOk = trim((string)(getenv('SMTP_HOST') ?: '')) !== '' && trim((string)(getenv('SMTP_PASS') ?: '')) !== '' && trim((string)(getenv('SMTP_PASS') ?: '')) !== 'YOUR_SMTP_PASSWORD';
        $cpanelOk = trim((string)(getenv('CPANEL_HOST') ?: '')) !== '' && trim((string)(getenv('CPANEL_API_TOKEN') ?: '')) !== '';

        $channels = [
            'email_info_algaletech' => [
                'account'  => 'info@algaletech.com',
                'imap'     => $imapOk ? 'configured' : 'missing_imap_credentials',
                'smtp'     => $smtpOk ? 'configured' : 'missing_smtp_credentials',
                'cpanel'   => $cpanelOk ? 'configured' : 'optional_cpanel_api_not_set',
            ],
        ];
        foreach (self::PLATFORMS as $p) {
            $channels[$p] = [
                'status' => $byPlat[$p] ?? ($p === 'youtube' ? 'ready_optional' : 'not_connected'),
            ];
        }
        return ['ok' => true, 'channels' => $channels];
    }

    /**
     * Safely update whitelisted keys in .env without touching unrelated settings.
     * Blank values are skipped so existing secrets are preserved.
     */
    public function updateEnvSettings(array $pairs, ?string $envPath = null): array
    {
        $allowed = [
            'IMAP_HOST', 'IMAP_PORT', 'IMAP_USER', 'IMAP_PASS',
            'SMTP_HOST', 'SMTP_PORT', 'SMTP_USER', 'SMTP_PASS', 'SMTP_FROM',
            'CPANEL_HOST', 'CPANEL_USER', 'CPANEL_API_TOKEN',
            'GROQ_API_KEY', 'OPENROUTER_API_KEY',
            'TELEGRAM_BOT_TOKEN', 'TELEGRAM_WEBHOOK_SECRET',
            'META_WEBHOOK_VERIFY_TOKEN', 'WHATSAPP_PHONE_NUMBER_ID', 'WHATSAPP_ACCESS_TOKEN',
            'COMPOSIO_API_KEY', 'WPVIBE_WEBHOOK_URL',
        ];
        $path = $envPath ?? (dirname(__DIR__, 2) . '/.env');
        $lines = is_file($path) ? (file($path, FILE_IGNORE_NEW_LINES) ?: []) : [];
        $updated = [];

        foreach ($pairs as $k => $v) {
            if (!in_array($k, $allowed, true)) {
                continue;
            }
            $val = str_replace(["\r", "\n"], '', trim((string)$v));
            if ($val === '') {
                continue;
            }
            $needsQuotes = preg_match('/[\s#"\'\\\\]/', $val) === 1;
            $formatted = $needsQuotes ? '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $val) . '"' : $val;
            $lineStr = "{$k}={$formatted}";
            $found = false;
            foreach ($lines as $idx => $line) {
                if (preg_match('/^\s*' . preg_quote($k, '/') . '\s*=/', $line)) {
                    $lines[$idx] = $lineStr;
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $lines[] = $lineStr;
            }
            putenv("{$k}={$val}");
            $_ENV[$k] = $val;
            $updated[] = $k;
        }

        if (!empty($updated)) {
            $dir = dirname($path);
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            if (@file_put_contents($path, implode("\n", $lines) . "\n", LOCK_EX) === false) {
                throw new RuntimeException('Failed to write .env file. Check file permissions.');
            }
        }
        return ['ok' => true, 'updated_keys' => $updated];
    }

    public function testEmailConnection(): array
    {
        $imapHost = trim((string)(getenv('IMAP_HOST') ?: ''));
        $imapPort = (int)(getenv('IMAP_PORT') ?: 993);
        $imapPass = trim((string)(getenv('IMAP_PASS') ?: ''));
        $smtpHost = trim((string)(getenv('SMTP_HOST') ?: ''));
        $smtpPort = (int)(getenv('SMTP_PORT') ?: 587);
        $cpHost   = trim((string)(getenv('CPANEL_HOST') ?: ''));
        $cpUser   = trim((string)(getenv('CPANEL_USER') ?: ''));
        $cpTok    = trim((string)(getenv('CPANEL_API_TOKEN') ?: ''));

        $results = ['imap' => 'not_configured', 'smtp' => 'not_configured', 'cpanel' => 'not_configured'];

        if ($imapHost !== '' && $imapPass !== '') {
            if (function_exists('imap_open')) {
                $mbox = @imap_open("{{$imapHost}:{$imapPort}/imap/ssl}INBOX", 'info@algaletech.com', $imapPass, OP_HALFOPEN, 1);
                if ($mbox) {
                    @imap_close($mbox);
                    $results['imap'] = 'ok';
                } else {
                    $results['imap'] = 'failed: ' . (string)imap_last_error();
                }
            } else {
                $sock = @fsockopen(($imapPort === 993 ? 'ssl://' : '') . $imapHost, $imapPort, $en, $es, 4);
                $results['imap'] = $sock ? 'tcp_ok (php-imap ext missing)' : "failed: {$es}";
                if ($sock) @fclose($sock);
            }
        }

        if ($smtpHost !== '') {
            $sock = @fsockopen(($smtpPort === 465 ? 'ssl://' : '') . $smtpHost, $smtpPort, $en, $es, 4);
            $results['smtp'] = $sock ? 'ok' : "failed: {$es}";
            if ($sock) @fclose($sock);
        }

        if ($cpHost !== '' && $cpUser !== '' && $cpTok !== '' && function_exists('curl_init')) {
            $ch = curl_init("https://{$cpHost}:2083/execute/Email/list_pops?regex=" . rawurlencode('info@algaletech.com'));
            $cpOpts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 6,
                CURLOPT_HTTPHEADER     => ["Authorization: cpanel {$cpUser}:{$cpTok}"],
            ];
            if (!ini_get('curl.cainfo')) {
                foreach (['C:\\xampp\\apache\\bin\\curl-ca-bundle.crt', 'C:\\xampp\\php\\extras\\ssl\\cacert.pem', '/etc/ssl/certs/ca-certificates.crt'] as $ca) {
                    if (is_file($ca)) { $cpOpts[CURLOPT_CAINFO] = $ca; break; }
                }
            }
            curl_setopt_array($ch, $cpOpts);
            $raw = @curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            unset($ch);
            $results['cpanel'] = ($code >= 200 && $code < 300 && str_contains((string)$raw, 'info')) ? 'ok' : "http_{$code}";
        }

        $now = $this->nowExpr();
        $enabled = ($results['imap'] === 'ok' || $results['smtp'] === 'ok') ? 1 : 0;
        $this->pdo->prepare("UPDATE ai_app_connections SET is_enabled = ?, last_checked_at = {$now}, updated_at = {$now} WHERE provider = 'corporate_email_imap_smtp'")
            ->execute([$enabled]);

        return ['ok' => true, 'results' => $results];
    }

    private function httpGetJson(string $url, array $headers): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => $headers,
        ]);
        $raw = @curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);
        $decoded = json_decode((string)$raw, true);
        if ($code < 200 || $code >= 300) {
            throw new RuntimeException((string)($decoded['error']['message'] ?? "HTTP {$code}"));
        }
        return is_array($decoded) ? $decoded : [];
    }

    private function markFailed(int $postId, string $err): void
    {
        $this->pdo->prepare("UPDATE ai_social_posts SET status = 'failed', error_message = ? WHERE id = ?")
            ->execute([mb_substr($err, 0, 500), $postId]);
    }

    private function httpPostForm(string $url, array $params): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_POSTFIELDS     => http_build_query($params),
        ]);
        $raw = @curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);
        $decoded = json_decode((string)$raw, true);
        if ($code < 200 || $code >= 300) {
            $msg = $decoded['error']['message'] ?? "HTTP {$code}";
            throw new RuntimeException((string)$msg);
        }
        return is_array($decoded) ? $decoded : [];
    }

    private function httpPostJson(string $url, array $payload, array $headers): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_HTTPHEADER     => array_merge(['Content-Type: application/json'], $headers),
            CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $raw = @curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);
        $decoded = json_decode((string)$raw, true);
        if ($code < 200 || $code >= 300) {
            $msg = $decoded['message'] ?? "HTTP {$code}";
            throw new RuntimeException((string)$msg);
        }
        return is_array($decoded) ? $decoded : [];
    }

    private function cryptoKey(): string
    {
        $secret = trim((string)(getenv('APP_KEY') ?: getenv('SPECTRA_WORKER_KEY') ?: 'spectraops_dev_social_key'));
        return hash('sha256', $secret, true);
    }

    private function nowExpr(): string
    {
        return ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
    }
}
