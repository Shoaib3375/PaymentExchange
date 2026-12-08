<?php

namespace Tests\Feature\Providers;

use App\Models\LiquidityProvider;
use App\Models\ProviderApiLog;
use App\Services\Providers\ProviderApiLogger;
use App\Services\Providers\ProviderResponseRedactor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * FE-M06: Sensitive field redaction tests.
 *
 * Verifies that API keys, tokens, and secrets are never present in
 * provider_api_logs (provider_responses table) after a provider call.
 *
 */
#[Group('m06')]
class SensitiveRedactionTest extends TestCase
{
    use DatabaseTransactions;

    private ProviderResponseRedactor $redactor;
    private ProviderApiLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->redactor = new ProviderResponseRedactor();
        $this->logger   = app(ProviderApiLogger::class);
    }

    /**
     * @test
     * API key in URL query param is redacted before storage.
     */
    public function test_api_key_in_url_is_redacted(): void
    {
        $url = 'https://api.simpleswap.io/v3/currencies?api_key=secret_key_123&other=value';

        $redacted = $this->redactor->redactUrl($url);

        $this->assertStringNotContainsString('secret_key_123', $redacted);
        $this->assertStringContainsString('[REDACTED]', $redacted);
        $this->assertStringContainsString('other=value', $redacted);
    }

    /**
     * @test
     * Authorization header value is redacted.
     */
    public function test_auth_header_is_redacted(): void
    {
        $headers = [
            'Authorization'       => 'Bearer eyJhbGciOiJSUzI1NiJ9.secret',
            'X-Api-Key'           => 'my-secret-api-key',
            'X-Api-Signature'     => 'abc123signature',
            'Content-Type'        => 'application/json',
            'Accept'              => 'application/json',
        ];

        $redacted = $this->redactor->redactHeaders($headers);

        $this->assertEquals('[REDACTED]', $redacted['Authorization']);
        $this->assertEquals('[REDACTED]', $redacted['X-Api-Key']);
        $this->assertEquals('[REDACTED]', $redacted['X-Api-Signature']);
        $this->assertEquals('application/json', $redacted['Content-Type']);
        $this->assertEquals('application/json', $redacted['Accept']);
    }

    /**
     * @test
     * Sensitive JSON body keys are redacted recursively.
     */
    public function test_sensitive_body_keys_are_redacted(): void
    {
        $body = json_encode([
            'api_key'  => 'my_api_key_value',
            'secret'   => 'my_secret_value',
            'fromCcy'  => 'BTC',
            'toCcy'    => 'USDT',
            'amount'   => '1.0',
            'nested'   => [
                'token'   => 'nested_token_value',
                'address' => 'bc1qxyz',
            ],
        ]);

        $result = $this->redactor->redactBody($body);

        $this->assertEquals('[REDACTED]', $result['api_key']);
        $this->assertEquals('[REDACTED]', $result['secret']);
        $this->assertEquals('BTC', $result['fromCcy']);
        $this->assertEquals('1.0', $result['amount']);
        $this->assertEquals('[REDACTED]', $result['nested']['token']);
        $this->assertEquals('bc1qxyz', $result['nested']['address']);
    }

    /**
     * @test
     * Non-JSON body is stored as a placeholder, not raw.
     */
    public function test_non_json_body_is_replaced_with_placeholder(): void
    {
        $body = 'this is not json {{invalid}';

        $result = $this->redactor->redactBody($body);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('_redacted', $result);
        $this->assertStringContainsString('REDACTED', $result['_redacted']);
    }

    /**
     * @test
     * Error message containing a 32+ hex run has the hex redacted.
     */
    public function test_error_message_hex_runs_are_redacted(): void
    {
        $message = 'API call failed: key=a3f8d2e1c9b4f7a0e5d2c8b1f4e7a3d9b0c5e2f7a1 not authorized';

        $redacted = $this->redactor->redactErrorMessage($message);

        $this->assertStringNotContainsString('a3f8d2e1c9b4f7a0e5d2c8b1f4e7a3d9b0c5e2f7a1', $redacted);
        $this->assertStringContainsString('[REDACTED]', $redacted);
    }

    /**
     * @test
     * ProviderApiLogger writes a log row that does not contain sensitive data.
     */
    public function test_logger_does_not_store_api_key_in_log_row(): void
    {
        $provider = LiquidityProvider::factory()->create([
            'identifier' => 'test-redact-' . uniqid(),
            'active'     => true,
            'status'     => 'production',
        ]);

        $logId = $this->logger->logRequest(
            providerId: $provider->id,
            operation:  'getExecutionStatus',
            method:     'GET',
            url:        'https://api.example.com/v1/status?api_key=VERY_SECRET_KEY&id=123',
            headers:    [
                'X-Api-Key'    => 'VERY_SECRET_API_KEY',
                'Content-Type' => 'application/json',
            ],
            body: json_encode(['api_key' => 'VERY_SECRET_KEY', 'id' => '123']),
        );

        $this->assertNotNull($logId);

        // Read the row directly from DB
        $log = ProviderApiLog::find($logId);
        $this->assertNotNull($log);

        // URL must not contain the secret
        $this->assertStringNotContainsString('VERY_SECRET_KEY', $log->endpoint_url ?? '');

        // Headers must not contain the secret
        $headers = $log->request_headers_redacted ?? [];
        $this->assertNotEquals('VERY_SECRET_API_KEY', $headers['X-Api-Key'] ?? null);
        $this->assertEquals('[REDACTED]', $headers['X-Api-Key'] ?? null);

        // Body must not contain the secret
        $body = $log->request_body_redacted ?? [];
        $this->assertNotEquals('VERY_SECRET_KEY', $body['api_key'] ?? null);
        $this->assertEquals('[REDACTED]', $body['api_key'] ?? null);
    }

    /**
     * @test
     * Response body logged via logResponse does not contain sensitive data.
     */
    public function test_logger_response_does_not_store_secrets(): void
    {
        $provider = LiquidityProvider::factory()->create([
            'identifier' => 'test-resp-redact-' . uniqid(),
            'active'     => true,
            'status'     => 'production',
        ]);

        $logId = $this->logger->logRequest(
            providerId: $provider->id,
            operation:  'getQuote',
            method:     'GET',
            url:        'https://api.example.com/v1/quote',
            headers:    [],
        );

        $responseBody = json_encode([
            'rate'    => '0.98',
            'secret'  => 'INTERNAL_SECRET_VALUE',
            'token'   => 'bearer_xyz_token',
            'toAmount' => '100.0',
        ]);

        $this->logger->logResponse(
            logId:           $logId,
            httpStatus:      200,
            latencyMs:       150,
            responseHeaders: [],
            responseBody:    $responseBody,
        );

        // logResponse() inserts a companion row with direction='response'.
        // The original outbound row ($logId) has no response_body_redacted.
        // Find the response row by provider + direction + operation.
        $log  = ProviderApiLog::where('provider_id', $provider->id)
            ->where('direction', 'response')
            ->where('operation', 'getQuote')
            ->latest('id')
            ->firstOrFail();
        $body = $log->response_body_redacted ?? [];

        $this->assertEquals('[REDACTED]', $body['secret'] ?? null);
        $this->assertEquals('[REDACTED]', $body['token'] ?? null);
        $this->assertEquals('0.98', $body['rate'] ?? null);
        $this->assertEquals('100.0', $body['toAmount'] ?? null);
    }

    /**
     * @test
     * ChangeNOW API key in x-changenow-api-key header is redacted.
     */
    public function test_changenow_header_is_redacted(): void
    {
        $headers = [
            'x-changenow-api-key' => 'actual-changenow-secret',
            'Content-Type'        => 'application/json',
        ];

        $redacted = $this->redactor->redactHeaders($headers);

        $this->assertEquals('[REDACTED]', $redacted['x-changenow-api-key']);
        $this->assertEquals('application/json', $redacted['Content-Type']);
    }
}
