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
        if (!in_array($platform, ['facebook', 'instagram', 'linkedin'], true)) {
            throw new RuntimeException('Platform must be facebook, instagram, or linkedin.', 400);
        }
        $name = trim((string)($input['account_name'] ?? ''));
        $extId = trim((string)($input['account_external_id'] ?? ''));
        $token = trim((string)($input['access_token'] ?? ''));
        if ($name === '' || $extId === '' || $token === '') {
            throw new RuntimeException('account_name, account_external_id, and access_token are required.', 400);
        }

        $enc = $this->encryptToken($token);
        $now = $this->nowExpr();
        $st = $this->pdo->prepare("SELECT id FROM ai_social_accounts WHERE platform = ? AND account_external_id = ? LIMIT 1");
        $st->execute([$platform, $extId]);
        $existingId = (int)($st->fetchColumn() ?: 0);

        if ($existingId > 0) {
            $this->pdo->prepare("
                UPDATE ai_social_accounts
                SET account_name = ?, access_token_enc = ?, status = 'connected', updated_at = {$now}
                WHERE id = ?
            ")->execute([substr($name, 0, 140), $enc, $existingId]);
            return ['ok' => true, 'account_id' => $existingId, 'platform' => $platform, 'status' => 'connected'];
        }

        $this->pdo->prepare("
            INSERT INTO ai_social_accounts (platform, account_name, account_external_id, access_token_enc, status, created_at, updated_at)
            VALUES (?, ?, ?, ?, 'connected', {$now}, {$now})
        ")->execute([$platform, substr($name, 0, 140), substr($extId, 0, 120), $enc]);

        return ['ok' => true, 'account_id' => (int)$this->pdo->lastInsertId(), 'platform' => $platform, 'status' => 'connected'];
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

        $lang = in_array(($input['language'] ?? 'bilingual'), ['en', 'ar', 'bilingual'], true) ? (string)$input['language'] : 'bilingual';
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
                    default     => "https://linkedin.com/feed/update/{$extPostId}",
                };
                $res = ['ok' => true, 'dry_run' => true, 'external_post_id' => $extPostId, 'external_post_url' => $extUrl];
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
