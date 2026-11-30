<?php

return [
    'relay' => [
        'batch_size'                 => env('OUTBOX_RELAY_BATCH_SIZE', 100),
        'dead_letter_alert_threshold' => env('OUTBOX_DEAD_LETTER_ALERT_THRESHOLD', 3),
    ],
    'relay_staleness_threshold_seconds' => env('OUTBOX_STALENESS_THRESHOLD_SECONDS', 300),
    'audit' => [
        'enabled' => env('FINTECH_AUDIT_ENABLED', false),
    ],
    'consumer' => [
        'default_max_retries' => env('OUTBOX_CONSUMER_MAX_RETRIES', 5),
    ],
];
