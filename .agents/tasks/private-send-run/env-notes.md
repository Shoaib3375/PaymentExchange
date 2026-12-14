# Private Send worktree environment notes

- Worktree: e:/laravel/payments/PaymentExchange/.worktrees/private-send, branch feature/private-send
- Base: b2c2dd6bd87d68ef34e5bde20cff5612eca52bc5 (branch fintechEngineeringIntegration). `.worktrees` added to .git/info/exclude.
- Installed: `composer install --ignore-platform-req=ext-pcntl --ignore-platform-req=ext-posix` (local PHP lacks pcntl, needed only by laravel/horizon; Horizon commands cannot run locally). `npm ci` in frontend/ done.
- Local PHP has bcmath and pdo_pgsql.

## Database
- Tracked `.env.testing` points at host `db`, DB `paymentexchange_test`; tracked `phpunit.xml` forces `paymentexchange_test`. That DB is shared with other workflows, so do NOT use it.
- Created throwaway DB `agio_private_send_scratch` on the docker `payment-exchange-db-primary` container (host 127.0.0.1:5436, user dbuser). Dev Postgres instance, but this DB is isolated and empty of other data. Base migrations already applied to it.
- Untracked `phpunit.private-send.xml` (in worktree root, never commit) is a copy of phpunit.xml with DB_DATABASE=agio_private_send_scratch, DB_HOST=127.0.0.1, DB_PORT=5436.
  - PHPUnit: `php vendor/bin/phpunit -c phpunit.private-send.xml --group private-send`
  - Artisan: set env vars first (real env vars beat .env files):
    `$env:DB_HOST='127.0.0.1'; $env:DB_PORT='5436'; $env:DB_DATABASE='agio_private_send_scratch'; php artisan migrate --env=testing --force`
- Tracked .env.testing was not modified (it is tracked, so an untracked override file was not possible).

## Can / cannot run
- Can: php -l, pint, PHPUnit against scratch DB, migrate/rollback on scratch DB, route:list, jest, eslint, next build.
- Cannot: Horizon/pcntl-dependent commands locally; any real ChangeNOW call (no key, not permitted).
- Note: other workflows' docker containers (app, db) are running; do not restart them.
