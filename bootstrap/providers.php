<?php

use App\Providers\AppServiceProvider;
use App\Providers\AuditServiceProvider;
use App\Providers\ComplianceServiceProvider;
use App\Providers\MonitoringServiceProvider;
use App\Providers\PrivateSendServiceProvider;
use App\Providers\ReconciliationServiceProvider;

$providers = [
    AppServiceProvider::class,
    AuditServiceProvider::class,
    MonitoringServiceProvider::class,
    ComplianceServiceProvider::class,
];

// FE-M08: Reconciliation engine is shadow-only. Register the provider only
// when the feature flag is explicitly enabled. This prevents any reconciliation
// code from binding or executing in production until the flag is turned on.
if (config('fintech.reconciliation.enabled', false)) {
    $providers[] = ReconciliationServiceProvider::class;
}

if (config('private_send.enabled', false)) {
    $providers[] = PrivateSendServiceProvider::class;
}

return $providers;
