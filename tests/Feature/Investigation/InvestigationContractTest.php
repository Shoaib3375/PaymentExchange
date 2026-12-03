<?php

declare(strict_types=1);

namespace Tests\Feature\Investigation;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * FE-M11.2: response shapes match the versioned JSON schemas in docs/fintech/investigation/schemas/v1,
 * amounts are decimal strings, and no secret or PII field names leak.
 */
class InvestigationContractTest extends TestCase
{
    use InvestigationFixtures;
    use RefreshDatabase;

    private const SCHEMA_DIR = __DIR__ . '/../../../docs/fintech/investigation/schemas/v1/';

    /** endpoint path => schema file */
    private const MAP = [
        'ledger/journals'      => 'ledger-journal',
        'wallet-movements'     => 'wallet-movement',
        'wallet-holds'         => 'reservation',
        'workflows'            => 'workflow',
        'webhook-evidence'     => 'webhook-evidence',
        'provider-records'     => 'provider-record',
        'reconciliation/runs'  => 'reconciliation-run',
        'reconciliation/cases' => 'reconciliation-case',
        'audit-events'         => 'audit-event',
        'approval-events'      => 'approval-event',
        'permission-changes'   => 'permission-change',
        'outbox-events'        => 'outbox-event',
    ];

    private const FORBIDDEN_KEYS = [
        'password', 'token', 'secret', 'api_key', 'apikey', 'authorization', 'signature', 'raw_body', 'payload',
        'headers', 'email', 'phone', 'address', 'ip', 'ip_address', 'source_ip', 'received_ip', 'name', 'description',
        'note', 'reason', 'metadata', 'context', 'evidence', 'before_state', 'after_state', 'last_error', 'idempotency_key',
        'guest_email', 'guest_token_hash', 'national_id_number', 'refund_address',
    ];

    /** @var array<string,string> */
    private array $h;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInvestigation();
        $this->seedInvestigationData();
        $this->h = $this->bearer($this->investigationToken());
    }

    private function schema(string $name): array
    {
        $file = self::SCHEMA_DIR . $name . '.schema.json';
        $this->assertFileExists($file);

        return json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_every_endpoint_has_a_schema_and_list_and_detail_conform(): void
    {
        foreach (self::MAP as $path => $schemaName) {
            $schema = $this->schema($schemaName);
            $list   = $this->getJson($this->base() . $path, $this->h)->assertOk();

            $this->assertNotEmpty($list->json('data'), "{$path} returned no rows to validate");

            foreach ($list->json('data') as $i => $item) {
                $this->assertSame([], MiniJsonSchema::validate($item, $schema), "{$path} list item {$i}");
            }

            $detail = $this->getJson($this->base() . $path . '/' . $list->json('data.0.id'), $this->h)->assertOk();
            $this->assertSame([], MiniJsonSchema::validate($detail->json('data'), $schema), "{$path} detail");
        }
    }

    public function test_journal_entries_conform_to_the_entry_schema(): void
    {
        $id = $this->getJson($this->base() . 'ledger/journals', $this->h)->json('data.0.id');
        $entries = $this->getJson($this->base() . "ledger/journals/{$id}", $this->h)->json('data.entries');
        $schema = $this->schema('ledger-entry');

        $this->assertCount(2, $entries);
        foreach ($entries as $entry) {
            $this->assertSame([], MiniJsonSchema::validate($entry, $schema));
        }
    }

    public function test_investigation_reference_schema_is_read_only_and_matches_the_field(): void
    {
        $ref = $this->schema('investigation-reference');

        $this->assertTrue($ref['x-read-only']);
        $this->assertSame([], MiniJsonSchema::validate('INV-2026-0001', $ref));
        $this->assertSame([], MiniJsonSchema::validate(null, $ref));
        $this->assertNotSame([], MiniJsonSchema::validate('has spaces and <script>', $ref));
    }

    public function test_every_schema_is_closed_and_carries_id_correlation_and_reference(): void
    {
        foreach (array_unique(array_values(self::MAP)) as $name) {
            $schema = $this->schema($name);

            $this->assertFalse($schema['additionalProperties'], "{$name} must be closed");
            foreach (['id', 'correlation_id', 'investigation_ref'] as $field) {
                $this->assertContains($field, $schema['required'], "{$name} requires {$field}");
            }
            $this->assertSame(
                $this->schema('investigation-reference')['pattern'],
                $schema['properties']['investigation_ref']['pattern'],
            );
        }
    }

    public function test_schemas_reject_unexpected_and_wrongly_typed_fields(): void
    {
        $item = $this->getJson($this->base() . 'wallet-movements', $this->h)->json('data.0');
        $schema = $this->schema('wallet-movement');

        $this->assertSame([], MiniJsonSchema::validate($item, $schema));
        $this->assertNotSame([], MiniJsonSchema::validate($item + ['raw_body' => 'x'], $schema));
        $this->assertNotSame([], MiniJsonSchema::validate(['amount' => 5.5] + $item, $schema));
        $this->assertNotSame([], MiniJsonSchema::validate(['amount' => '1e5'] + $item, $schema));
    }

    public function test_amounts_are_decimal_strings_and_no_float_is_emitted(): void
    {
        $amountKeys = ['amount', 'balance_after', 'settled_amount', 'debit', 'credit', 'total_debit', 'total_credit',
            'expected_amount', 'actual_amount', 'difference_amount', 'amount_a', 'amount_b'];

        foreach (self::MAP as $path => $schemaName) {
            $list = $this->getJson($this->base() . $path, $this->h)->assertOk();
            $this->walk($list->json('data'), function (string $key, mixed $value) use ($amountKeys, $path): void {
                $this->assertIsNotFloat($value, "{$path}.{$key} is a float");
                if (in_array($key, $amountKeys, true) && $value !== null) {
                    $this->assertIsString($value, "{$path}.{$key} must be a decimal string");
                    $this->assertMatchesRegularExpression('/^-?\d+(\.\d+)?$/', $value);
                }
            });
        }

        $id = $this->getJson($this->base() . 'ledger/journals', $this->h)->json('data.0.id');
        $this->walk($this->getJson($this->base() . "ledger/journals/{$id}", $this->h)->json('data.entries'), function (string $key, mixed $value): void {
            $this->assertIsNotFloat($value);
            if (in_array($key, ['debit', 'credit'], true)) {
                $this->assertIsString($value);
            }
        });
    }

    public function test_no_forbidden_field_name_appears_in_any_response(): void
    {
        foreach (self::MAP as $path => $schemaName) {
            $list = $this->getJson($this->base() . $path, $this->h)->assertOk();
            $detail = $this->getJson($this->base() . $path . '/' . $list->json('data.0.id'), $this->h)->json('data');

            foreach ([$list->json('data'), [$detail]] as $payload) {
                $this->walk($payload, function (string $key) use ($path): void {
                    $this->assertNotContains(strtolower($key), self::FORBIDDEN_KEYS, "{$path} leaks field {$key}");
                });
            }
        }
    }

    public function test_every_resource_carries_a_stable_identifier_and_correlation_field(): void
    {
        foreach (self::MAP as $path => $schemaName) {
            $row = $this->getJson($this->base() . $path, $this->h)->json('data.0');
            $again = $this->getJson($this->base() . $path, $this->h)->json('data.0');

            $this->assertNotEmpty($row['id']);
            $this->assertSame($row['id'], $again['id'], "{$path} id is not stable");
            $this->assertArrayHasKey('correlation_id', $row);
            $this->assertArrayHasKey('investigation_ref', $row);
        }
    }

    private function walk(mixed $value, callable $visit): void
    {
        if (! is_array($value)) {
            return;
        }

        foreach ($value as $key => $child) {
            if (is_string($key)) {
                $visit($key, $child);
            }
            $this->walk($child, $visit);
        }
    }
}
