<?php

namespace App\Models;

/**
 * ProviderResponse — alias for ProviderApiLog.
 *
 * FE-M06: Section 2 — Provider API Logs.
 *
 * The design doc names this model ProviderResponse. The implementation uses
 * ProviderApiLog as the primary name (pointing at the provider_responses table).
 * This alias class allows design-doc references to App\Models\ProviderResponse
 * to resolve without renaming the existing model.
 */
class ProviderResponse extends ProviderApiLog
{
    // Fully inherits from ProviderApiLog which maps to the provider_responses table.
}
