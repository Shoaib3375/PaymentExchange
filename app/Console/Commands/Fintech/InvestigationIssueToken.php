<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Domain\Investigation\InvestigationServiceIdentity;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * FE-M11.1: mint a Sanctum token for the AGIO investigation service.
 *
 * The token holds ONLY the ability service:investigation:read and always has an expiry. The plain
 * text value is printed once to the terminal and is never logged or stored. Use --rotate to
 * revoke every earlier token of the service identity right after the new one is created.
 */
class InvestigationIssueToken extends Command
{
    protected $signature = 'fintech:investigation-issue-token
        {--name=agio-investigation : Token label (not secret)}
        {--expires-days= : Lifetime in days (default fintech.investigation.token_ttl_days)}
        {--rotate : Revoke all earlier tokens of the service identity after issuing the new one}';

    protected $description = 'Issue a read-only Sanctum token (ability service:investigation:read) for the AGIO investigation service';

    public function handle(): int
    {
        $max  = (int) config('fintech.investigation.max_token_ttl_days', 365);
        $days = $this->option('expires-days');
        $days = $days === null || $days === '' ? (int) config('fintech.investigation.token_ttl_days', 30) : (int) $days;

        if ($days < 1 || $days > $max) {
            $this->error("--expires-days must be between 1 and {$max}.");

            return self::FAILURE;
        }

        try {
            $user = InvestigationServiceIdentity::ensure();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $previousIds = $user->tokens()->pluck('id')->all();
        $expiresAt   = now()->addDays($days);
        $token       = $user->createToken(
            substr((string) $this->option('name'), 0, 100),
            [(string) config('fintech.investigation.ability')],
            $expiresAt,
        );

        if ($this->option('rotate') && $previousIds !== []) {
            $user->tokens()->whereIn('id', $previousIds)->delete();
            $this->info('Revoked ' . count($previousIds) . ' earlier token(s).');
        }

        $this->info('Token id: ' . $token->accessToken->getKey() . ', expires ' . $expiresAt->toIso8601String());
        $this->line('Token: ' . $token->plainTextToken);
        $this->warn('Store this token in the investigation service secret store now. It is shown once and cannot be recovered.');

        return self::SUCCESS;
    }
}
