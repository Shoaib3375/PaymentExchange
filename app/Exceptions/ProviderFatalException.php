<?php

namespace App\Exceptions;

/**
 * Thrown when a provider returns a fatal / non-retryable error.
 * Examples: unsupported pair, account suspended, compliance rejection.
 *
 * The order should be moved to FAILED; do NOT retry automatically.
 */
class ProviderFatalException extends ProviderException {}
