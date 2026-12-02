<?php
declare(strict_types=1);

namespace FleetHub\Services;

/**
 * Outbound dispatch hook for approved AI Workforce drafts (emails & quotes).
 * Uses SMTP / webhook configuration from .env and always records an audit log entry.
 */
class AiDispatchService
{
    public function dispatch(array $approval): array
    {
        $actionType = (string)($approval['action_type'] ?? 'send_email');
        $recipient = trim((string)($approval['recipient_info'] ?? ''));
        $subject = trim((string)($approval['subject_summary'] ?? 'Algale Tech Trading'));
        $body = trim((string)($approval['edited_content'] ?? '') !== '' ? $approval['edited_content'] : ($approval['draft_content'] ?? ''));

        $logDir = dirname(__DIR__, 2) . '/storage/logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }

        $dispatchedVia = 'logged';
        $smtpHost = trim((string)(getenv('SMTP_HOST') ?: ''));
        $webhookUrl = trim((string)(getenv('AI_DISPATCH_WEBHOOK_URL') ?: ''));

        if ($webhookUrl !== '' && function_exists('curl_init')) {
            $ch = curl_init($webhookUrl);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_POSTFIELDS => json_encode([
                    'approval_id' => (int)($approval['id'] ?? 0),
                    'action_type' => $actionType,
                    'recipient'   => $recipient,
                    'subject'     => $subject,
                    'body'        => $body,
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]);
            @curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            unset($ch);
            if ($code >= 200 && $code < 300) {
                $dispatchedVia = 'webhook';
            }
        } elseif ($smtpHost !== '' && $smtpHost !== 'smtp.mailgun.org' && $recipient !== '' && filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            $from = trim((string)(getenv('SMTP_FROM') ?: 'noreply@algaletech.com'));
            $headers = "From: {$from}\r\nContent-Type: text/plain; charset=UTF-8\r\n";
            if (@mail($recipient, $subject, $body, $headers)) {
                $dispatchedVia = 'mail';
            }
        }

        $entry = sprintf(
            "[%s] approval_id=%d action=%s recipient=%s via=%s subject=%s\n",
            gmdate('c'),
            (int)($approval['id'] ?? 0),
            $actionType,
            $recipient !== '' ? $recipient : 'none',
            $dispatchedVia,
            $subject
        );
        @file_put_contents($logDir . '/ai_dispatch.log', $entry, FILE_APPEND | LOCK_EX);

        return [
            'ok'  => true,
            'via' => $dispatchedVia,
        ];
    }
}
