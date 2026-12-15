<?php

use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Horizon Domain
    |--------------------------------------------------------------------------
    | By default, Horizon will be available at /horizon. Set this to a custom
    | subdomain if needed (e.g. 'horizon.example.com').
    */
    'domain' => env('HORIZON_DOMAIN'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Path
    |--------------------------------------------------------------------------
    */
    'path' => env('HORIZON_PATH', 'horizon'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Connection
    |--------------------------------------------------------------------------
    */
    'use' => 'default',

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Prefix
    |--------------------------------------------------------------------------
    */
    'prefix' => env('HORIZON_PREFIX', Str::slug(env('APP_NAME', 'laravel'), '_').'_horizon:'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Route Middleware
    |--------------------------------------------------------------------------
    */
    'middleware' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Queue Wait Time Thresholds
    |--------------------------------------------------------------------------
    | Alert when a queue job has been waiting longer than these thresholds (seconds).
    */
    'waits' => [
        'redis:default' => 60,
        'redis:critical' => 30,
        'redis:high'     => 45,
        'redis:low'      => 120,
    ],

    /*
    |--------------------------------------------------------------------------
    | Job Trimming Times
    |--------------------------------------------------------------------------
    */
    'trim' => [
        'recent'        => 60,    // minutes
        'pending'       => 60,
        'completed'     => 60,
        'recent_failed' => 10080, // 1 week
        'failed'        => 10080,
        'monitored'     => 10080,
    ],

    /*
    |--------------------------------------------------------------------------
    | Silenced Jobs
    |--------------------------------------------------------------------------
    | Jobs listed here won't appear in the Horizon UI.
    */
    'silenced' => [
        // \App\Jobs\ExampleJob::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Metrics
    |--------------------------------------------------------------------------
    */
    'metrics' => [
        'trim_snapshots' => [
            'job'   => 24,
            'queue' => 24,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Fast Termination
    |--------------------------------------------------------------------------
    */
    'fast_termination' => false,

    /*
    |--------------------------------------------------------------------------
    | Memory Limit (MB)
    |--------------------------------------------------------------------------
    */
    'memory_limit' => 128,

    /*
    |--------------------------------------------------------------------------
    | Queue Worker Configuration
    |--------------------------------------------------------------------------
    | Defines the supervisor groups for your queue workers.
    | For an exchange platform the queues are:
    |   default  — general jobs
    |   critical — order state transitions, payouts (highest priority)
    |   high     — provider API calls, reconciliation alerts
    |   low      — sync jobs, email, notifications
    */
    'environments' => [

        'production' => [
            'supervisor-critical' => [
                'connection' => 'redis',
                'queue'      => ['critical'],
                'balance'    => 'auto',
                'processes'  => (int) env('HORIZON_CRITICAL_PROCESSES', 3),
                'tries'      => 3,
                'timeout'    => 60,
            ],
            'supervisor-high' => [
                'connection' => 'redis',
                'queue'      => ['high'],
                'balance'    => 'auto',
                'processes'  => (int) env('HORIZON_HIGH_PROCESSES', 2),
                'tries'      => 3,
                'timeout'    => 90,
            ],
            'supervisor-default' => [
                'connection' => 'redis',
                'queue'      => ['default'],
                'balance'    => 'auto',
                'processes'  => (int) env('HORIZON_DEFAULT_PROCESSES', 2),
                'tries'      => 3,
                'timeout'    => 60,
            ],
            'supervisor-low' => [
                'connection' => 'redis',
                'queue'      => ['low'],
                'balance'    => 'auto',
                'processes'  => (int) env('HORIZON_LOW_PROCESSES', 1),
                'tries'      => 3,
                'timeout'    => 120,
            ],
        ],

        'local' => [
            'supervisor-1' => [
                'connection' => 'redis',
                'queue'      => ['default', 'critical', 'high', 'low'],
                'balance'    => 'simple',
                'processes'  => 2,
                'tries'      => 3,
                'timeout'    => 60,
            ],
        ],
    ],

];
