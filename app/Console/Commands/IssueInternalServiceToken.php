<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('investigation:issue-token {--name=agio-investigation-service}')]
#[Description('Issue a Sanctum token with service:internal ability for the Python investigation service')]
class IssueInternalServiceToken extends Command
{
    public function handle(): int
    {
        $serviceUser = User::firstOrCreate(
            ['email' => 'service-investigation@internal.agio'],
            [
                'name'     => 'Investigation Service',
                'username' => 'investigation_service',
                'password' => Str::random(64),
                'status'   => 'active',
                'country'  => 'XX',  // placeholder — not a real user country
            ]
        );

        $token = $serviceUser->createToken($this->option('name'), ['service:internal']);

        $this->line('Token: ' . $token->plainTextToken);
        $this->warn('Store this token securely — it will not be shown again.');
        return 0;
    }
}
