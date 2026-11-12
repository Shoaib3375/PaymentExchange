<?php

return [
    'host'           => env('RABBITMQ_HOST', '127.0.0.1'),
    'port'           => (int) env('RABBITMQ_PORT', 5672),
    'user'           => env('RABBITMQ_USER', 'agio'),
    'password'       => env('RABBITMQ_PASS', 'agio_secret'),
    'vhost'          => env('RABBITMQ_VHOST', 'agio'),
    'exchange'       => env('RABBITMQ_EXCHANGE', 'agio.events'),
    'dlx'            => env('RABBITMQ_DLX', 'agio.dlx'),
    'retry_exchange' => env('RABBITMQ_RETRY_EXCHANGE', 'agio.retry'),
    'retry_ttl_ms'   => (int) env('RABBITMQ_RETRY_TTL_MS', 60000),
    'connection_timeout' => 5.0,
    'read_write_timeout' => 10.0,
    'heartbeat'          => 30,
    'queues' => [
        'investigation' => 'agio.investigation',
        'dead_letters'  => 'agio.dead_letters',
        'retry_60s'     => 'agio.retry.60s',
    ],
];
