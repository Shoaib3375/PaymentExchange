<?php

declare(strict_types=1);

namespace App\Services\IdentityDocuments;

/**
 * Gate for mutating identity-document tools. A mutating run needs ALL of:
 *   1. --execute
 *   2. --confirm=<token printed by the dry run for the same plan>
 *   3. config fintech.guest.identity_documents.tools_enabled = true (default false)
 * The token is an HMAC of the tool name and the plan counts, so a changed plan invalidates it.
 */
final class LegacyIdentityDocumentToolGate
{
    public function token(string $tool, array $plan): string
    {
        ksort($plan);

        return substr(hash_hmac('sha256', $tool.'|'.json_encode($plan), (string) config('app.key')), 0, 16);
    }

    /** @return string|null refusal reason, or null when the run may execute */
    public function refusal(string $tool, array $plan, bool $execute, ?string $confirm): ?string
    {
        if (! $execute) {
            return null;
        }
        if ($confirm === null || $confirm === '' || ! hash_equals($this->token($tool, $plan), $confirm)) {
            return 'Refused: --execute needs --confirm=<token> from a dry run of the same plan.';
        }
        if (! (bool) config('fintech.guest.identity_documents.tools_enabled', false)) {
            return 'Refused: fintech.guest.identity_documents.tools_enabled is false.';
        }

        return null;
    }
}
