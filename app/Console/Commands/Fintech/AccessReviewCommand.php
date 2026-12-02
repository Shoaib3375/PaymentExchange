<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * fintech:access-review — FE-M09b
 *
 * Generates a read-only report of users with elevated roles.
 * Elevated roles are all roles except 'auditor' and 'support_operator'.
 *
 * Options:
 *   --output=PATH  Write report to a file instead of (or in addition to) stdout.
 */
class AccessReviewCommand extends Command
{
    protected $signature = 'fintech:access-review
                            {--output= : Optional file path to write the report to}';

    protected $description = 'Report users with elevated roles — read-only governance review (FE-M09b).';

    private const EXCLUDED_ROLES = ['auditor', 'support_operator'];

    public function handle(): int
    {
        $lines = [];

        $users = User::with('roles', 'permissions')->get();

        $elevated = $users->filter(function (User $user) {
            $roles = $user->roles->pluck('name');
            return $roles->reject(fn ($role) => in_array($role, self::EXCLUDED_ROLES, true))->isNotEmpty();
        });

        $lines[] = sprintf('Access Review — %s', now()->toIso8601String());
        $lines[] = sprintf('Elevated users: %d', $elevated->count());
        $lines[] = str_repeat('-', 80);

        foreach ($elevated as $user) {
            $roles       = $user->roles->pluck('name')->sort()->implode(', ');
            $permissions = $user->permissions->count() + $user->roles->sum(fn ($r) => $r->permissions->count());
            $lastLogin   = $user->last_login_at ?? $user->last_seen_at ?? 'unknown';

            $line = sprintf(
                'id=%-6d  email=%-40s  roles=[%s]  perm_count=%d  last_login=%s',
                $user->id,
                $user->email,
                $roles,
                $permissions,
                $lastLogin,
            );

            $lines[] = $line;
            $this->line($line);
        }

        if ($outputPath = $this->option('output')) {
            File::put($outputPath, implode("\n", $lines) . "\n");
            $this->info("Report written to {$outputPath}");
        }

        return 0;
    }
}
