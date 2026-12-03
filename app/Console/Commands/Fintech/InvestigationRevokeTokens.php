<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Models\User;
use Illuminate\Console\Command;

/** FE-M11.1: revoke investigation service tokens (all, or one by id). Revocation takes effect on the next request. */
class InvestigationRevokeTokens extends Command
{
    protected $signature = 'fintech:investigation-revoke-tokens
        {--token-id= : Revoke only this token id}';

    protected $description = 'Revoke the Sanctum tokens of the AGIO investigation service identity';

    public function handle(): int
    {
        $user = User::query()->where('email', (string) config('fintech.investigation.service_email'))->first();

        if ($user === null) {
            $this->info('No investigation service identity exists. Nothing to revoke.');

            return self::SUCCESS;
        }

        $query = $user->tokens();

        if ($this->option('token-id') !== null && $this->option('token-id') !== '') {
            $query->whereKey((int) $this->option('token-id'));
        }

        $this->info('Revoked ' . $query->delete() . ' token(s).');

        return self::SUCCESS;
    }
}
