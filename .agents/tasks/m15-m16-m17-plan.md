# Implementation Plan — M15, M16, M17
**Project:** AGIO PaymentExchange (Laravel 13, PHP 8.4, PostgreSQL, Redis, Docker Compose)  
**Worktree:** `e:\laravel\payments\PaymentExchange`  
**Gate file:** `.agents/tasks/m15-m16-m17-review.json` → `{"verdict": "APPROVED"}`

---

## Dependency Order

M15 must land first — it creates `OutboxEventFactory` and `OutboxPublisherService` that M17 wires into controllers.  
M16 is independent of M15/M17 (no shared code) but is second in the natural progression.  
M17 is last — migrations run last, model `$fillable` updates depend on the new columns, and `LoginAttempt` wiring references the M17 migration.

---

## M15 — Transactional Outbox + RabbitMQ Publisher

- [ ] 1. Install php-amqplib.
      Run `composer require php-amqplib/php-amqplib:^3.7` from `e:\laravel\payments\PaymentExchange`.
      Confirm `php-amqplib/php-amqplib` appears in `composer.json` require block and `vendor/phpamqplib` directory is created.
      Files: `composer.json`, `composer.lock`
      Verify: `php artisan test` — full suite still passes.

- [ ] 2. Add RabbitMQ service to docker-compose.yml.
      Insert after the closing of the `redis:` service block, before the `app:` service. Add `rabbitmq_data:` to the `volumes:` section. Add `rabbitmq: { condition: service_healthy }` to the `app:` service `depends_on:` block.
      
      Service to insert:
      ```yaml
        rabbitmq:
          image: rabbitmq:3.13-management-alpine
          container_name: payment-exchange-rabbitmq
          environment:
            RABBITMQ_DEFAULT_USER: ${RABBITMQ_USER:-agio}
            RABBITMQ_DEFAULT_PASS: ${RABBITMQ_PASS:-agio_secret}
            RABBITMQ_DEFAULT_VHOST: ${RABBITMQ_VHOST:-agio}
          ports:
            - "${RABBITMQ_PORT:-5672}:5672"
            - "${RABBITMQ_MGMT_PORT:-15672}:15672"
          volumes:
            - rabbitmq_data:/var/lib/rabbitmq
          healthcheck:
            test: ["CMD", "rabbitmq-diagnostics", "ping"]
            interval: 10s
            timeout: 10s
            retries: 10
          networks:
            - payment-exchange
      ```
      
      Add to `volumes:` section:
      ```yaml
        rabbitmq_data:
          driver: local
      ```
      
      Files: `docker-compose.yml`
      Verify: `docker compose config` — no YAML parse errors.

- [ ] 3. Add env vars to .env.example.
      Append a RabbitMQ block after the last existing block:
      ```
      # ── RabbitMQ ──────────────────────────────────────────────────────────────────
      RABBITMQ_HOST=127.0.0.1
      RABBITMQ_PORT=5672
      RABBITMQ_MGMT_PORT=15672
      RABBITMQ_USER=agio
      RABBITMQ_PASS=agio_secret
      RABBITMQ_VHOST=agio
      RABBITMQ_EXCHANGE=agio.events
      RABBITMQ_DLX=agio.dlx
      RABBITMQ_RETRY_EXCHANGE=agio.retry
      RABBITMQ_RETRY_TTL_MS=60000
      ```
      Files: `.env.example`
      Verify: file contains all 10 `RABBITMQ_*` variables.

- [ ] 4. Create config/rabbitmq.php.
      ```php
      <?php
      return [
          'host'               => env('RABBITMQ_HOST', '127.0.0.1'),
          'port'               => (int) env('RABBITMQ_PORT', 5672),
          'user'               => env('RABBITMQ_USER', 'agio'),
          'password'           => env('RABBITMQ_PASS', 'agio_secret'),
          'vhost'              => env('RABBITMQ_VHOST', 'agio'),
          'exchange'           => env('RABBITMQ_EXCHANGE', 'agio.events'),
          'dlx'                => env('RABBITMQ_DLX', 'agio.dlx'),
          'retry_exchange'     => env('RABBITMQ_RETRY_EXCHANGE', 'agio.retry'),
          'retry_ttl_ms'       => (int) env('RABBITMQ_RETRY_TTL_MS', 60000),
          'connection_timeout' => 5.0,
          'read_write_timeout' => 10.0,
          'heartbeat'          => 30,
          'queues' => [
              'investigation' => 'agio.investigation',
              'dead_letters'  => 'agio.dead_letters',
              'retry_60s'     => 'agio.retry.60s',
          ],
      ];
      ```
      Files: `config/rabbitmq.php`
      Verify: `php artisan config:show rabbitmq` — returns the config array without errors.

- [ ] 5. Create app/Exceptions/BrokerUnavailableException.php.
      Simple exception class:
      ```php
      <?php
      namespace App\Exceptions;
      class BrokerUnavailableException extends \RuntimeException {}
      ```
      Files: `app/Exceptions/BrokerUnavailableException.php`
      Verify: `php artisan test` — no autoload errors.

- [ ] 6. Create app/Services/OutboxPublisherService.php.
      This service wraps php-amqplib. Key design choices:
      - Uses `AMQPStreamConnection` (synchronous, no need for async here — we batch publish and use `wait_for_pending_acks`).
      - Calls `$channel->confirm_select()` immediately after opening the channel.
      - `declareTopology()` runs on first connect: declares all 3 exchanges (agio.events topic, agio.dlx direct, agio.retry topic) and all 3 queues (agio.investigation, agio.dead_letters, agio.retry.60s) with correct arguments (x-dead-letter-exchange, x-message-ttl).
      - `publish(array $envelope)`: publishes single message to agio.events using `$envelope['event_type']` as routing key, then calls `wait_for_pending_acks(10.0)`. Throws `\RuntimeException` on NACK.
      - `publishBatch(array $envelopes)`: publishes all without waiting per message, then calls `wait_for_pending_acks(30.0)` once.
      - `disconnect()`: closes channel and connection safely in finally.
      - Constructor failure (`AMQPStreamConnection` throws) is caught and re-thrown as `BrokerUnavailableException`.
      - Messages use `delivery_mode = AMQPMessage::DELIVERY_MODE_PERSISTENT` and `content_type = application/json`.
      
      ```php
      <?php
      namespace App\Services;
      
      use App\Exceptions\BrokerUnavailableException;
      use PhpAmqpLib\Connection\AMQPStreamConnection;
      use PhpAmqpLib\Channel\AMQPChannel;
      use PhpAmqpLib\Message\AMQPMessage;
      use PhpAmqpLib\Wire\AMQPTable;
      use Illuminate\Support\Facades\Log;
      
      class OutboxPublisherService
      {
          private ?AMQPStreamConnection $connection = null;
          private ?AMQPChannel $channel = null;
      
          public function connect(): void
          {
              try {
                  $cfg = config('rabbitmq');
                  $this->connection = new AMQPStreamConnection(
                      $cfg['host'], $cfg['port'], $cfg['user'], $cfg['password'], $cfg['vhost'],
                      false, 'AMQPLAIN', null, 'en_US',
                      $cfg['connection_timeout'], $cfg['read_write_timeout'],
                      null, false, $cfg['heartbeat']
                  );
                  $this->channel = $this->connection->channel();
                  $this->channel->confirm_select();
                  $this->declareTopology();
              } catch (\Throwable $e) {
                  throw new BrokerUnavailableException('RabbitMQ unavailable: ' . $e->getMessage(), 0, $e);
              }
          }
      
          private function declareTopology(): void
          {
              $cfg = config('rabbitmq');
              // Exchanges
              $this->channel->exchange_declare($cfg['exchange'],       'topic',  false, true, false);
              $this->channel->exchange_declare($cfg['dlx'],            'direct', false, true, false);
              $this->channel->exchange_declare($cfg['retry_exchange'],  'topic',  false, true, false);
      
              // agio.investigation — binds to main exchange, dead-letters to DLX on failure
              $this->channel->queue_declare(
                  $cfg['queues']['investigation'], false, true, false, false, false,
                  new AMQPTable(['x-dead-letter-exchange' => $cfg['dlx']])
              );
              $this->channel->queue_bind($cfg['queues']['investigation'], $cfg['exchange'], '#');
      
              // agio.dead_letters
              $this->channel->queue_declare($cfg['queues']['dead_letters'], false, true, false, false);
              $this->channel->queue_bind($cfg['queues']['dead_letters'], $cfg['dlx'], '#');
      
              // agio.retry.60s — TTL queue that dead-letters back to main exchange
              $this->channel->queue_declare(
                  $cfg['queues']['retry_60s'], false, true, false, false, false,
                  new AMQPTable([
                      'x-message-ttl'          => $cfg['retry_ttl_ms'],
                      'x-dead-letter-exchange' => $cfg['exchange'],
                  ])
              );
              $this->channel->queue_bind($cfg['queues']['retry_60s'], $cfg['retry_exchange'], '#');
          }
      
          public function publish(array $envelope): void
          {
              $msg = new AMQPMessage(json_encode($envelope), [
                  'content_type'  => 'application/json',
                  'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
              ]);
              $nacked = false;
              $this->channel->set_nack_handler(function () use (&$nacked) { $nacked = true; });
              $this->channel->basic_publish($msg, config('rabbitmq.exchange'), $envelope['event_type']);
              $this->channel->wait_for_pending_acks(10.0);
              if ($nacked) {
                  throw new \RuntimeException("Broker NACKed event {$envelope['event_id']}");
              }
          }
      
          public function publishBatch(array $envelopes): void
          {
              $nacked = false;
              $this->channel->set_nack_handler(function () use (&$nacked) { $nacked = true; });
              foreach ($envelopes as $envelope) {
                  $msg = new AMQPMessage(json_encode($envelope), [
                      'content_type'  => 'application/json',
                      'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                  ]);
                  $this->channel->basic_publish($msg, config('rabbitmq.exchange'), $envelope['event_type']);
              }
              $this->channel->wait_for_pending_acks(30.0);
              if ($nacked) {
                  throw new \RuntimeException('Broker NACKed one or more events in batch');
              }
          }
      
          public function disconnect(): void
          {
              try {
                  $this->channel?->close();
                  $this->connection?->close();
              } catch (\Throwable) {
                  // best effort
              } finally {
                  $this->channel    = null;
                  $this->connection = null;
              }
          }
      }
      ```
      Files: `app/Services/OutboxPublisherService.php`
      Verify: `php artisan test` — no syntax/autoload errors.

- [ ] 7. Create app/Services/OutboxEventFactory.php.
      Static factory — builds the full broker-independent event envelope array. Each method builds the standard envelope shape and fills the `data` field with event-specific fields. All amounts are `(string)`. All timestamps use `now()->toIso8601ZuluString()`. event_id and correlation_id are `(string) Str::uuid()`. causation_id is null. entity.type and entity.id are set appropriately per event.
      
      Namespace: `App\Services`. Use imports: `App\Models\{Order, WithdrawRequest, KycDocument, RiskCase, User}`, `Illuminate\Support\Str`.
      
      Private static helper `envelope(string $eventType, string $entityType, string $entityId, array $data): array`:
      ```php
      return [
          'event_id'       => (string) Str::uuid(),
          'event_type'     => $eventType,
          'event_version'  => '1.0',
          'occurred_at'    => now()->toIso8601ZuluString(),
          'producer'       => 'agio-paymentexchange',
          'correlation_id' => (string) Str::uuid(),
          'causation_id'   => null,
          'entity'         => ['type' => $entityType, 'id' => $entityId],
          'data'           => $data,
      ];
      ```
      
      Methods (13 total — see FEAT-001.json Step 7 for full field lists per event). Key ones:
      - `orderCreated(Order $order)` → data includes order_uuid, user_id, sell_amount (string), sell_currency_code (from loadMissing relation or null), buy_amount (string), buy_currency_code, provider_id, status.
      - `orderStatusChanged(Order $order, string $fromStatus, string $toStatus, string $actorType, ?int $actorId, ?string $reason)` → data includes order_uuid, user_id, from_status, to_status, actor_type, actor_id, reason.
      - `depositDetected/Confirmed/Mismatch` → data includes order_uuid, tx_hash, network, currency, amounts.
      - `payoutVerified` → data includes order_uuid, tx_hash.
      - `withdrawalSubmitted/Approved/Rejected` → data includes reference, user_id, amount (string), currency_code.
      - `kycApproved/Rejected` → data includes user_id, document_type, reviewed_by / rejection_reason.
      - `riskCaseOpened` → entity is 'risk_case' / case->uuid, data includes case_uuid, user_id, order_id, reason, severity.
      - `userLoginSucceeded/Failed` — NEVER include passwords. loginFailed uses email as entity id.
      
      Files: `app/Services/OutboxEventFactory.php`
      Verify: `php artisan test` — no errors.

- [ ] 8. Rewrite app/Console/Commands/PublishOutboxEvents.php.
      Keep `#[Signature('app:publish-outbox-events')]` and `#[Description('Publish pending outbox events to RabbitMQ')]`.
      
      New `handle(OutboxPublisherService $publisher)` logic:
      1. Fetch batch inside `DB::transaction` with `lockForUpdate()`:
         ```php
         $events = DB::transaction(fn() =>
             OutboxEvent::whereNull('published_at')
                 ->where('attempts', '<', 5)
                 ->orderBy('created_at')
                 ->limit(100)
                 ->lockForUpdate()
                 ->get()
         );
         ```
         If empty, log info and return 0.
      2. Try `$publisher->connect()`. Catch `BrokerUnavailableException` → log warning, return 1.
      3. Try/finally for disconnect:
         ```php
         try {
             $envelopes = $events->pluck('payload')->toArray();
             $publisher->publishBatch($envelopes);
             // Mark all published
             DB::transaction(function () use ($events) {
                 foreach ($events as $event) {
                     $event->update(['published_at' => now(), 'attempts' => $event->attempts + 1]);
                 }
             });
             $this->info("Published {$events->count()} events.");
             return 0;
         } catch (\Throwable $e) {
             Log::error("PublishOutboxEvents: batch failed — {$e->getMessage()}");
             DB::transaction(function () use ($events, $e) {
                 foreach ($events as $event) {
                     $event->update(['attempts' => $event->attempts + 1, 'last_error' => $e->getMessage()]);
                 }
             });
             return 1;
         } finally {
             $publisher->disconnect();
         }
         ```
      
      Files: `app/Console/Commands/PublishOutboxEvents.php`
      Verify: `php artisan app:publish-outbox-events` — exits 0 or logs warning (broker unavailable) and exits 1, never crashes.

- [ ] 9. Schedule the command in routes/console.php.
      Append after the last `Schedule::` statement in `routes/console.php`:
      ```php
      Schedule::command('app:publish-outbox-events')
          ->everyMinute()
          ->withoutOverlapping(1)
          ->runInBackground();
      ```
      Files: `routes/console.php`
      Verify: `php artisan schedule:list` — shows `app:publish-outbox-events` running every minute.

- [ ] 10. Wire OutboxEvent::create() into OrderService::createFromQuote().
      In `app/Services/OrderService.php`, inside the `DB::transaction` closure, after the line:
      ```php
      $this->recordEvent($order, null, 'awaiting_deposit', 'system', null, 'Order created from accepted quote.');
      ```
      Insert:
      ```php
      \App\Models\OutboxEvent::create([
          'event_id'   => (string) \Illuminate\Support\Str::uuid(),
          'event_type' => 'order.created',
          'payload'    => \App\Services\OutboxEventFactory::orderCreated($order),
      ]);
      ```
      No `return` exists before the outer return $order — insert before the closing `}` of the transaction closure.
      
      Files: `app/Services/OrderService.php`
      Verify: `php artisan test --filter=OrderServiceTest` — existing tests pass; `php artisan test --filter=OutboxEventTest` — test 1 passes.

- [ ] 11. Wire OutboxEvent::create() into OrderService::transition().
      In the `DB::transaction` closure in `transition()`, after the line:
      ```php
      $this->recordEvent($locked, $fromStatus, $newStatus, $actorType, $actorId, $reason, $metadata);
      ```
      Insert:
      ```php
      \App\Models\OutboxEvent::create([
          'event_id'   => (string) \Illuminate\Support\Str::uuid(),
          'event_type' => 'order.status_changed',
          'payload'    => \App\Services\OutboxEventFactory::orderStatusChanged(
              $locked, $fromStatus, $newStatus, $actorType, $actorId, $reason
          ),
      ]);
      ```
      
      Files: `app/Services/OrderService.php`
      Verify: `php artisan test --filter=OrderServiceTest` — passes; `php artisan test --filter=OutboxEventTest` — test 2 passes.

- [ ] 12. Wire OutboxEvent::create() into ScreeningService::openRiskCase().
      In `app/Services/ScreeningService.php`, inside the `DB::transaction` closure, after the line:
      ```php
      Log::warning("ScreeningService: risk case #{$case->uuid} opened for user #{$user->id} — {$reason}");
      ```
      Insert:
      ```php
      \App\Models\OutboxEvent::create([
          'event_id'   => (string) \Illuminate\Support\Str::uuid(),
          'event_type' => 'risk_case.opened',
          'payload'    => \App\Services\OutboxEventFactory::riskCaseOpened($case),
      ]);
      ```
      
      Files: `app/Services/ScreeningService.php`
      Verify: `php artisan test` — full suite passes; test 3 in OutboxEventTest passes.

- [ ] 13. Wire outbox events into Admin\WithdrawRequestController::approve() and reject().
      In `app/Http/Controllers/Api/Admin/WithdrawRequestController.php`:
      
      **approve()** — inside the existing `DB::transaction` closure, after `$withdrawRequest->update([..., 'approved_at' => now()])`:
      ```php
      \App\Models\OutboxEvent::create([
          'event_id'   => (string) \Illuminate\Support\Str::uuid(),
          'event_type' => 'withdrawal.approved',
          'payload'    => \App\Services\OutboxEventFactory::withdrawalApproved(
              $withdrawRequest, auth()->id()
          ),
      ]);
      ```
      
      **reject()** — inside the existing `DB::transaction` closure, after `$withdrawRequest->update([..., 'approved_at' => now()])`:
      ```php
      \App\Models\OutboxEvent::create([
          'event_id'   => (string) \Illuminate\Support\Str::uuid(),
          'event_type' => 'withdrawal.rejected',
          'payload'    => \App\Services\OutboxEventFactory::withdrawalRejected(
              $withdrawRequest, $request->admin_notes
          ),
      ]);
      ```
      
      Files: `app/Http/Controllers/Api/Admin/WithdrawRequestController.php`
      Verify: `php artisan test` — passes.

- [ ] 14. Fix WalletWithdrawalController::submitWithdrawal() — add DB::transaction + lockForUpdate + outbox.
      In `app/Http/Controllers/Api/WalletWithdrawalController.php`:
      
      Keep all validation and fee calculation code BEFORE the transaction. Replace the section starting from `// Get user's wallet for this currency` (the standalone `$wallet = Wallet::where(...)->firstOrFail()`) through the end of `WithdrawRequest::create([...])` with:
      ```php
      $withdrawRequest = DB::transaction(function () use ($user, $currency, $request, $amount, $totalFee, $netAmount) {
          $wallet = Wallet::where('user_id', $user->id)
              ->where('currency_id', $currency->id)
              ->where('status', 'active')
              ->lockForUpdate()
              ->firstOrFail();
      
          if (bccomp($amount, $wallet->balance, 8) > 0) {
              throw ValidationException::withMessages(['amount' => 'Insufficient balance']);
          }
      
          $wr = WithdrawRequest::create([
              'reference'          => WithdrawRequest::generateReference(),
              'user_id'            => $user->id,
              'currency_id'        => $currency->id,
              'amount'             => $amount,
              'fee_amount'         => $totalFee,
              'net_amount'         => $netAmount,
              'withdrawal_address' => $request->withdrawal_address,
              'withdrawal_details' => $request->withdrawal_details,
              'note'               => $request->note,
              'status'             => 'pending',
          ]);
      
          \App\Models\OutboxEvent::create([
              'event_id'   => (string) \Illuminate\Support\Str::uuid(),
              'event_type' => 'withdrawal.submitted',
              'payload'    => \App\Services\OutboxEventFactory::withdrawalSubmitted($wr),
          ]);
      
          return $wr;
      });
      ```
      
      Add at top: `use Illuminate\Support\Facades\DB; use Illuminate\Support\Str;`
      
      Files: `app/Http/Controllers/Api/WalletWithdrawalController.php`
      Verify: `php artisan test` — passes; test 5 in OutboxEventTest passes.

- [ ] 15. Fix KycController::approve() and reject() — wrap in DB::transaction + wire outbox.
      In `app/Http/Controllers/Api/Admin/KycController.php`:
      
      **approve()** — wrap the body from `$kycDocument->update([...])` through `Mail::to(...)->queue(...)` in `DB::transaction(function () use ($kycDocument, $request) { ... })`. Add after the Mail line inside the transaction:
      ```php
      \App\Models\OutboxEvent::create([
          'event_id'   => (string) \Illuminate\Support\Str::uuid(),
          'event_type' => 'kyc.approved',
          'payload'    => \App\Services\OutboxEventFactory::kycApproved($kycDocument, $request->user()->id),
      ]);
      ```
      Move the `activity()->performedOn(...)` call to AFTER the transaction closes.
      
      **reject()** — same pattern. Wrap `$kycDocument->update([...])` through `Mail::to(...)->queue(...)` in `DB::transaction`. Add after the Mail line:
      ```php
      \App\Models\OutboxEvent::create([
          'event_id'   => (string) \Illuminate\Support\Str::uuid(),
          'event_type' => 'kyc.rejected',
          'payload'    => \App\Services\OutboxEventFactory::kycRejected($kycDocument, $data['rejection_reason']),
      ]);
      ```
      Move `activity()->performedOn(...)` to after the transaction.
      Add: `use Illuminate\Support\Facades\DB; use Illuminate\Support\Str;`
      
      Files: `app/Http/Controllers/Api/Admin/KycController.php`
      Verify: `php artisan test` — passes.

- [ ] 16. Wire best-effort login events in AuthController::login().
      In `app/Http/Controllers/Api/AuthController.php`:
      
      **Invalid credentials path** — before `throw ValidationException::withMessages(['login' => ['Invalid credentials.']])`:
      ```php
      try {
          \App\Models\OutboxEvent::create([
              'event_id'   => (string) \Illuminate\Support\Str::uuid(),
              'event_type' => 'user.login.failed',
              'payload'    => \App\Services\OutboxEventFactory::userLoginFailed(
                  $credentials['login'], $request->ip() ?? '0.0.0.0', 'invalid_credentials'
              ),
          ]);
      } catch (\Throwable $e) {
          Log::warning('OutboxEvent: login.failed record failed — ' . $e->getMessage());
      }
      ```
      
      **Account not active path** — before `throw ValidationException::withMessages(['login' => ['Account is not active.']])`:
      ```php
      try {
          \App\Models\OutboxEvent::create([
              'event_id'   => (string) \Illuminate\Support\Str::uuid(),
              'event_type' => 'user.login.failed',
              'payload'    => \App\Services\OutboxEventFactory::userLoginFailed(
                  $credentials['login'], $request->ip() ?? '0.0.0.0', 'account_inactive'
              ),
          ]);
      } catch (\Throwable $e) {
          Log::warning('OutboxEvent: login.failed (inactive) record failed — ' . $e->getMessage());
      }
      ```
      
      **Successful login path** — after `$this->trackSession($user, $request)`:
      ```php
      try {
          \App\Models\OutboxEvent::create([
              'event_id'   => (string) \Illuminate\Support\Str::uuid(),
              'event_type' => 'user.login.succeeded',
              'payload'    => \App\Services\OutboxEventFactory::userLoginSucceeded(
                  $user, $request->ip() ?? '0.0.0.0'
              ),
          ]);
      } catch (\Throwable $e) {
          Log::warning('OutboxEvent: login.succeeded record failed — ' . $e->getMessage());
      }
      ```
      
      Files: `app/Http/Controllers/Api/AuthController.php`
      Verify: `php artisan test` — passes; test 4 in OutboxEventTest passes.

- [ ] 17. Create tests/Feature/OutboxEventTest.php with 6 tests.
      Use `RefreshDatabase` trait. Follow the setup pattern from `tests/Feature/SwapLifecycleTest.php` (factory-based user/currency/etc creation). Tests:
      
      1. `test_order_creation_creates_outbox_event` — create an order via OrderService::createFromQuote(), assert OutboxEvent where event_type='order.created' exists and payload.entity.id matches $order->uuid.
      2. `test_order_transition_creates_outbox_event` — transition an order via OrderService::transition(), assert OutboxEvent where event_type='order.status_changed' exists.
      3. `test_risk_case_opened_creates_outbox_event` — call ScreeningService::openRiskCase(), assert OutboxEvent where event_type='risk_case.opened' exists.
      4. `test_successful_login_creates_outbox_event` — POST /api/v1/auth/login with valid credentials, assert OutboxEvent where event_type='user.login.succeeded' exists.
      5. `test_withdrawal_submission_creates_outbox_event` — POST /api/v1/withdrawal/withdraw with valid wallet/currency, assert OutboxEvent where event_type='withdrawal.submitted' exists.
      6. `test_outbox_event_not_created_on_transaction_rollback` — wrap an OutboxEvent::create() in a manually rolled-back DB::transaction, assert the event count is 0 (confirms transactional atomicity).
      
      Files: `tests/Feature/OutboxEventTest.php`
      Verify: `php artisan test --filter=OutboxEventTest` — all 6 tests pass.

---

## M16 — Internal Investigation API

- [ ] 18. Create app/Http/Middleware/VerifyInternalServiceToken.php.
      Authenticates Sanctum personal access tokens that have the `service:internal` ability. Returns 401 JSON for missing/invalid token, 403 JSON for valid token without the ability. On success sets `auth()->setUser($token->tokenable)`.
      ```php
      <?php
      namespace App\Http\Middleware;
      
      use Closure;
      use Illuminate\Http\Request;
      use Laravel\Sanctum\PersonalAccessToken;
      
      class VerifyInternalServiceToken
      {
          public function handle(Request $request, Closure $next)
          {
              $bearerToken = $request->bearerToken();
              if (! $bearerToken) {
                  return response()->json(['code' => 'UNAUTHORIZED', 'message' => 'Missing service token.'], 401);
              }
              $token = PersonalAccessToken::findToken($bearerToken);
              if (! $token) {
                  return response()->json(['code' => 'UNAUTHORIZED', 'message' => 'Invalid service token.'], 401);
              }
              if (! $token->can('service:internal')) {
                  return response()->json(['code' => 'FORBIDDEN', 'message' => 'Token does not have the required ability.'], 403);
              }
              auth()->setUser($token->tokenable);
              return $next($request);
          }
      }
      ```
      Files: `app/Http/Middleware/VerifyInternalServiceToken.php`
      Verify: `php artisan test` — no autoload errors.

- [ ] 19. Register 'auth.internal' alias in bootstrap/app.php.
      Inside the `withMiddleware()` callback, add to the existing `$middleware->alias([...])` block (after the last existing entry):
      ```php
      'auth.internal' => \App\Http\Middleware\VerifyInternalServiceToken::class,
      ```
      Files: `bootstrap/app.php`
      Verify: `php artisan route:list` — no errors; `php artisan test` — passes.

- [ ] 20. Create app/Console/Commands/IssueInternalServiceToken.php.
      ```php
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
                  ]
              );
      
              $token = $serviceUser->createToken($this->option('name'), ['service:internal']);
      
              $this->line('Token: ' . $token->plainTextToken);
              $this->warn('Store this token securely — it will not be shown again.');
              return 0;
          }
      }
      ```
      Files: `app/Console/Commands/IssueInternalServiceToken.php`
      Verify: `php artisan investigation:issue-token` — exits 0 and prints a token string.

- [ ] 21. Create app/Http/Resources/Internal/InternalOrderResource.php and InternalUserProfileResource.php.
      These are lean JsonResource subclasses that shape the response for the internal API.
      
      **InternalOrderResource** — `namespace App\Http\Resources\Internal` — includes: transaction_id ($this->uuid), user_id, sell_amount (string), buy_amount (string), fee_amount (string), rate (string), sell_currency (from loaded relation code), buy_currency, status, risk_status, reconciliation_status, destination_address, deposit_address, deposit_txid, deposit_confirmations, settlement_txid, provider_id, provider_execution_id, idempotency_key, created_from_ip (null until M17), all datetime fields as ISO 8601 Zulu strings. NEVER expose password/token fields.
      
      **InternalUserProfileResource** — `namespace App\Http\Resources\Internal` — includes: id, status, kyc_status, country, email_verified_at (ISO Zulu), two_factor_enabled_at (ISO Zulu), account_type (null until M17), phone_verified_at (null until M17), created_at (ISO Zulu). NEVER expose: password, remember_token, two_factor_secret, tokens.
      
      Files: `app/Http/Resources/Internal/InternalOrderResource.php`, `app/Http/Resources/Internal/InternalUserProfileResource.php`
      Verify: `php artisan test` — no errors.

- [ ] 22. Create app/Http/Controllers/Api/Internal/InternalInvestigationController.php.
      Namespace: `App\Http\Controllers\Api\Internal`. All 20 public methods. All return `JsonResponse`. Read-only GET only. No writes. Load models using `findOrFail` / `firstOrFail` for 404 safety.
      
      Grouped by area:
      - **userProfile(int $id)**: find User, return via `new InternalUserProfileResource($user)`.
      - **userActivity(int $id)**: return user_sessions + activity_log entries for this user (causer_id = $id) + empty login_attempts array (LoginAttempt model added in M17; use `class_exists(LoginAttempt::class)` guard or just return `[]` for now).
      - **userRiskSummary(int $id)**: return risk_cases, screening_results, flagged orders.
      - **orderDetail(string $uuid)**: load order with relations, return via `new InternalOrderResource($order)`.
      - **orderTimeline(string $uuid)**: return `order_events` array ordered by `created_at`.
      - **orderBlockchain(string $uuid)**: return blockchain_deposits and blockchain_payouts.
      - **orderProvider(string $uuid)**: return provider_executions and provider quotes.
      - **orderLedger(string $uuid)**: return journal_entries with postings.
      - **userOrders(int $id, Request $request)**: paginated with optional status/date/currency filters.
      - **userWallets(int $id)**: wallets with currency.
      - **userLedger(int $id)**: ledger accounts.
      - **journalEntry(string $uuid)**: journal entry with postings.
      - **depositDetail(int $id)**: DepositRequest with user/currency.
      - **withdrawalDetail(int $id)**: WithdrawRequest with user/currency.
      - **blockchainDepositDetail(int $id)**: BlockchainDeposit with order.
      - **riskCaseDetail(string $uuid)**: RiskCase with screening results.
      - **userCompliance(int $id)**: risk_cases + screening_results.
      - **orderReconciliation(string $uuid)**: reconciliation cases + recovery actions.
      - **providerDetail(string $identifier)**: LiquidityProvider fields: identifier, name, status, circuit_state, risk_rating, on_time_rate.
      - **providerExecutions(string $identifier, Request $request)**: paginated ProviderExecution with optional status/date filters.
      
      Files: `app/Http/Controllers/Api/Internal/InternalInvestigationController.php`
      Verify: `php artisan test` — no errors; `php artisan route:list` — 20 internal routes present.

- [ ] 23. Add internal route group to routes/api.php.
      At the end of `routes/api.php`, after the closing of the `Route::prefix('v1')...` group, add:
      ```php
      use App\Http\Controllers\Api\Internal\InternalInvestigationController;
      
      Route::prefix('internal/investigation/v1')
          ->middleware(['throttle:api', 'auth.internal'])
          ->group(function () {
              Route::get('users/{id}/profile',              [InternalInvestigationController::class, 'userProfile']);
              Route::get('users/{id}/activity',             [InternalInvestigationController::class, 'userActivity']);
              Route::get('users/{id}/risk-summary',         [InternalInvestigationController::class, 'userRiskSummary']);
              Route::get('users/{id}/orders',               [InternalInvestigationController::class, 'userOrders']);
              Route::get('users/{id}/wallets',              [InternalInvestigationController::class, 'userWallets']);
              Route::get('users/{id}/ledger',               [InternalInvestigationController::class, 'userLedger']);
              Route::get('users/{id}/compliance',           [InternalInvestigationController::class, 'userCompliance']);
              Route::get('orders/{uuid}',                   [InternalInvestigationController::class, 'orderDetail']);
              Route::get('orders/{uuid}/timeline',          [InternalInvestigationController::class, 'orderTimeline']);
              Route::get('orders/{uuid}/blockchain',        [InternalInvestigationController::class, 'orderBlockchain']);
              Route::get('orders/{uuid}/provider',          [InternalInvestigationController::class, 'orderProvider']);
              Route::get('orders/{uuid}/ledger',            [InternalInvestigationController::class, 'orderLedger']);
              Route::get('orders/{uuid}/reconciliation',    [InternalInvestigationController::class, 'orderReconciliation']);
              Route::get('ledger/journal/{uuid}',           [InternalInvestigationController::class, 'journalEntry']);
              Route::get('deposits/{id}',                   [InternalInvestigationController::class, 'depositDetail']);
              Route::get('withdrawals/{id}',                [InternalInvestigationController::class, 'withdrawalDetail']);
              Route::get('blockchain/deposits/{id}',        [InternalInvestigationController::class, 'blockchainDepositDetail']);
              Route::get('risk-cases/{uuid}',               [InternalInvestigationController::class, 'riskCaseDetail']);
              Route::get('providers/{identifier}',          [InternalInvestigationController::class, 'providerDetail']);
              Route::get('providers/{identifier}/executions', [InternalInvestigationController::class, 'providerExecutions']);
          });
      ```
      Files: `routes/api.php`
      Verify: `php artisan route:list | Select-String internal/investigation` — 20 routes listed.

---

## M17 — Missing Data Collection

- [ ] 24. Create 6 migration files.
      All in `database/migrations/` with timestamps `2026_11_12_000001` through `2026_11_12_000006`:
      
      **2026_11_12_000001** — `add_created_from_ip_to_orders_table.php`:
      `$table->string('created_from_ip')->nullable()->after('idempotency_key');`
      
      **2026_11_12_000002** — `add_blockchain_fields_to_blockchain_deposits_table.php`:
      `$table->string('from_address')->nullable()->after('deposit_address');`
      `$table->unsignedBigInteger('block_number')->nullable()->after('from_address');`
      
      **2026_11_12_000003** — `add_block_number_to_blockchain_payouts_table.php`:
      `$table->unsignedBigInteger('block_number')->nullable()->after('raw_data');`
      
      **2026_11_12_000004** — `add_failure_reason_to_provider_executions_table.php`:
      `$table->string('failure_reason')->nullable()->after('executed_at');`
      
      **2026_11_12_000005** — `add_account_fields_to_users_table.php`:
      `$table->timestamp('phone_verified_at')->nullable()->after('phone');`
      `$table->enum('account_type', ['individual', 'business'])->default('individual')->after('status');`
      
      **2026_11_12_000006** — `create_login_attempts_table.php`:
      `id()`, `string('email')`, `string('ip_address')->nullable()`, `text('user_agent')->nullable()`, `string('failure_reason')->nullable()`, `timestamp('attempted_at')`, `timestamps()`.
      Indexes: `['email', 'attempted_at']`, `'ip_address'`.
      
      Files: 6 files in `database/migrations/`
      Verify: `php artisan migrate:status` — 6 new migrations listed as pending (or run them).

- [ ] 25. Run migrations.
      ```
      php artisan migrate
      ```
      Confirm all 6 M17 migrations run without error.
      Verify: `php artisan migrate:status` — all 6 show `Ran`.

- [ ] 26. Update $fillable in 5 models + create LoginAttempt model.
      
      **app/Models/Order.php** — add `'created_from_ip'` after `'idempotency_key'` in `$fillable`.
      
      **app/Models/BlockchainDeposit.php** — add `'from_address'` and `'block_number'` after `'deposit_address'` in `$fillable`.
      
      **app/Models/BlockchainPayout.php** — add `'block_number'` after `'raw_data'` in `$fillable`.
      
      **app/Models/ProviderExecution.php** — add `'failure_reason'` after `'executed_at'` in `$fillable`.
      
      **app/Models/User.php** — add `'phone_verified_at'` after `'phone'` and `'account_type'` after `'status'` in `$fillable`. Also add cast for `'phone_verified_at' => 'datetime'` in `casts()`.
      
      **app/Models/LoginAttempt.php** — create new model:
      ```php
      <?php
      namespace App\Models;
      
      use Illuminate\Database\Eloquent\Model;
      
      class LoginAttempt extends Model
      {
          protected $fillable = [
              'email', 'ip_address', 'user_agent', 'failure_reason', 'attempted_at',
          ];
      
          protected function casts(): array
          {
              return ['attempted_at' => 'datetime'];
          }
      }
      ```
      
      Files: `app/Models/Order.php`, `app/Models/BlockchainDeposit.php`, `app/Models/BlockchainPayout.php`, `app/Models/ProviderExecution.php`, `app/Models/User.php`, `app/Models/LoginAttempt.php`
      Verify: `php artisan test` — passes.

- [ ] 27. Wire created_from_ip into OrderController::store().
      In `app/Http/Controllers/Api/OrderController.php`, in `store()`, after the validation call and before the `createFromQuote()` call, add:
      ```php
      $data['created_from_ip'] = $request->ip();
      ```
      Then in `app/Services/OrderService.php`, in `createFromQuote()`, inside the `DB::transaction` closure in the `Order::create([...])` call, add:
      ```php
      'created_from_ip' => $data['created_from_ip'] ?? null,
      ```
      after `'idempotency_key' => $data['idempotency_key'] ?? null,`.
      
      Files: `app/Http/Controllers/Api/OrderController.php`, `app/Services/OrderService.php`
      Verify: `php artisan test` — passes. Creating an order via POST /api/v1/orders sets `created_from_ip` on the order record.

- [ ] 28. Wire from_address and block_number into RecordBlockchainDeposit job.
      In `app/Jobs/RecordBlockchainDeposit.php`, inside the `DB::transaction` closure where `$deposit->fill([...])` is called (after `'raw_data' => $this->rawData`), add:
      ```php
      'from_address' => $this->rawData['fromAddress'] ?? $this->rawData['from_address'] ?? null,
      'block_number' => isset($this->rawData['blockNumber'])
          ? (int) $this->rawData['blockNumber']
          : (isset($this->rawData['block_number']) ? (int) $this->rawData['block_number'] : null),
      ```
      
      Files: `app/Jobs/RecordBlockchainDeposit.php`
      Verify: `php artisan test` — Blockchain test suite passes.

- [ ] 29. Wire login_attempts recording in AuthController::login().
      In `app/Http/Controllers/Api/AuthController.php`, record all login attempts (successful and failed) using `LoginAttempt::create()` wrapped in `try/catch`. All three paths (invalid credentials, inactive account, success) need a LoginAttempt record. `failure_reason` is null for success.
      
      Add `use App\Models\LoginAttempt;` to imports.
      
      See step 16 for the exact insertion points and code — login attempt recording can be placed alongside (or combined with) the OutboxEvent recording added in M15 step 16. They are independent try/catch blocks.
      
      Files: `app/Http/Controllers/Api/AuthController.php`
      Verify: `php artisan test` — passes. POST /api/v1/auth/login with bad credentials creates a LoginAttempt row with failure_reason='invalid_credentials'.

- [ ] 30. Final full test run.
      Run `php artisan test` — all tests pass. No regressions from M15/M16/M17.
      
      Files: (none — verification only)
      Verify: `php artisan test` — green.

---

## Notes for the implementer

**On the lockForUpdate in WalletWithdrawalController:** The existing code had a gap — it fetched the wallet outside a transaction, then checked balance, then created the WithdrawRequest. Under concurrent requests a double-spend was possible. Step 14 fixes this by putting the wallet fetch, balance check, and WithdrawRequest creation all in one `DB::transaction` with `lockForUpdate()`.

**On KycController activity() placement:** Spatie's `activity()` macro internally starts its own DB query. Placing it inside a rolled-back transaction would lose the log entry. That is why the `activity()->performedOn(...)` call is moved to AFTER the transaction closes in step 15.

**On OutboxEventFactory and null sellCurrency:** In `orderCreated()`, the Order model is freshly created and may not have the `sellCurrency` relation loaded. Use `$order->sellCurrency?->code` with the null-safe operator to avoid errors if the relation isn't eager-loaded.

**On the internal route prefix:** The internal routes are `Route::prefix('internal/investigation/v1')`, not `Route::prefix('v1/internal/...')`. They are separate from the customer-facing `v1` prefix. The full path is `/api/internal/investigation/v1/...`.

**On FEAT-003 step 17 (LoginAttempt in userActivity):** This step updates the FEAT-002 controller. If FEAT-002 has already been implemented when FEAT-003 runs, the coder just needs to update the `userActivity()` method to actually query `LoginAttempt` instead of returning `[]`.
