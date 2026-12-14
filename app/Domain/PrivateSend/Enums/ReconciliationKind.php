<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Enums;

enum ReconciliationKind: string
{
    case CreateUnknown = 'create_unknown';
    case StatusNotFound = 'status_not_found';
    case StatusUnmapped = 'status_unmapped';
    case ProviderRegression = 'provider_regression';
    case AmountMismatch = 'amount_mismatch';
    case PayoutEvidenceMissing = 'payout_evidence_missing';
    case StaleNoProgress = 'stale_no_progress';
    case DuplicatePayinAddress = 'duplicate_payin_address';
    case ProviderAuthFailure = 'provider_auth_failure';
}
