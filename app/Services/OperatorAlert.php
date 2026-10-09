<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Centralised operator alerting service.
 *
 * Sends critical operational events to:
 *   1. Laravel log (always)
 *   2. Slack webhook (when LOG_SLACK_WEBHOOK_URL is configured)
 *   3. Sentry (when sentry/sentry-laravel is installed)
 *
 * Deduplication:
 *   Repeated alerts with the same fingerprint are suppressed for
 *   ALERT_DEDUP_TTL_SECONDS (default 300s / 5 minutes) to prevent
 *   Slack floods during sustained provider outages.
 *
 * Usage:
 *   app(OperatorAlert::class)->critical('provider.circuit_opened', [
 *       'provider'      => 'changelly',
 *       'failure_count' => 5,
 *   ]);
 */
class OperatorAlert
{
    private const DEDUP_PREFIX = 'operator_alert_dedup:';

    // ── Public API ────────────────────────────────────────────────────────────

    public function critical(string $event, array $context = []): void
    {
        $this->dispatch('CRITICAL', $event, $context);
    }

    public function warning(string $event, array $context = []): void
    {
        $this->dispatch('WARNING', $event, $context);
    }

    public function info(string $event, array $context = []): void
    {
        // INFO events go to log only — never to Slack
        Log::info($event, $context);
    }

    public function resolved(string $event, array $context = []): void
    {
        // Clear dedup lock so the next occurrence fires a fresh alert
        $fingerprint = $context['fingerprint'] ?? $event;
        Cache::forget(self::DEDUP_PREFIX . md5($fingerprint));

        $this->sendSlack('✅ RESOLVED', $event, $context);
        Log::info("operator.resolved: {$event}", $context);
    }

    // ── Internal ──────────────────────────────────────────────────────────────

    private function dispatch(string $level, string $event, array $context): void
    {
        // Always log
        $logMethod = strtolower($level) === 'critical' ? 'critical' : 'warning';
        Log::$logMethod($event, $context);

        // Sentry capture
        if (class_exists(\Sentry\SentrySdk::class)) {
            \Sentry\withScope(function (\Sentry\State\Scope $scope) use ($level, $event, $context): void {
                $scope->setLevel($level === 'CRITICAL' ? \Sentry\Severity::error() : \Sentry\Severity::warning());
                foreach ($context as $key => $value) {
                    if (is_scalar($value)) {
                        $scope->setTag($key, (string) $value);
                    }
                }
                \Sentry\captureMessage("[{$level}] {$event}");
            });
        }

        // Slack — with deduplication (atomic add prevents duplicate sends under concurrency)
        $fingerprint = $context['fingerprint'] ?? $event;
        $dedupKey    = self::DEDUP_PREFIX . md5($fingerprint);
        // Allow per-alert TTL override via context['dedup_ttl'], fallback to global config
        $dedupTtl    = (int) ($context['dedup_ttl'] ?? config('services.alerts.dedup_ttl', env('ALERT_DEDUP_TTL_SECONDS', 300)));

        // Cache::add() is atomic (SET NX) — only the first concurrent caller wins
        if (Cache::add($dedupKey, true, $dedupTtl)) {
            $emoji = $level === 'CRITICAL' ? '🚨' : '⚠️';
            $this->sendSlack("{$emoji} {$level}", $event, $context);
        }
    }

    private function sendSlack(string $header, string $event, array $context): void
    {
        $webhookUrl = config('logging.channels.slack.url') ?? env('LOG_SLACK_WEBHOOK_URL');
        $botToken   = env('SLACK_BOT_TOKEN');
        $channel    = env('SLACK_ALERT_CHANNEL', '#exchange-alerts');

        if (! $webhookUrl && ! $botToken) {
            return;
        }

        // Build Block Kit message
        $fields = [];
        foreach ($context as $key => $value) {
            if ($key === 'fingerprint') continue;
            if ($key === 'dedup_ttl') continue;
            if (is_scalar($value)) {
                $fields[] = "*{$key}:* " . htmlspecialchars((string) $value, ENT_QUOTES);
            }
        }

        $text    = "{$header} — `{$event}`";
        $details = $fields ? implode("\n", $fields) : '_no context_';

        $blocks = [
            [
                'type' => 'section',
                'text' => ['type' => 'mrkdwn', 'text' => $text],
            ],
            [
                'type' => 'section',
                'text' => ['type' => 'mrkdwn', 'text' => $details],
            ],
            [
                'type' => 'context',
                'elements' => [[
                    'type' => 'mrkdwn',
                    'text' => '_' . config('app.name') . ' · ' . app()->environment() . ' · ' . now()->toIso8601String() . '_',
                ]],
            ],
        ];

        try {
            if ($botToken) {
                // Bot Token method — most reliable, works with any channel
                Http::timeout(5)
                    ->withToken($botToken)
                    ->post('https://slack.com/api/chat.postMessage', [
                        'channel' => $channel,
                        'text'    => $text,
                        'blocks'  => $blocks,
                    ]);
            } else {
                // Incoming Webhook method
                Http::timeout(5)->post($webhookUrl, ['blocks' => $blocks]);
            }
        } catch (\Throwable) {
            Log::warning('OperatorAlert: Slack delivery failed', ['event' => $event]);
        }
    }
}
