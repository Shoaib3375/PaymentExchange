<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Internal\Investigation;

use App\Domain\Investigation\OpaqueId;
use App\Http\Controllers\Controller;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * FE-M11.1: base class of every read-only endpoint of the investigation API.
 *
 * Contract:
 *   - GET only. Controllers read through the query builder and never write. The single write
 *     of the whole API is the request audit row inside AuditInvestigationRequest.
 *   - Cursor pagination (limit 1..max_page_size, default default_page_size).
 *   - Explicit filter allow-list per endpoint. Unknown query parameters are rejected (422).
 *   - Whitelisted resource output only. Amounts are decimal strings. Ids are opaque or uuid.
 *   - Guest Exchange rows are excluded by each endpoint's query (GuestExclusion).
 */
abstract class InvestigationController extends Controller
{
    protected const SCHEMA_VERSION = 'v1';

    /** @return class-string<\Illuminate\Http\Resources\Json\JsonResource> */
    abstract protected function resourceClass(): string;

    /** Base query with whitelisted select list and guest exclusion applied. */
    abstract protected function query(): Builder;

    /** Order the query. Must be a total, stable order for cursor pagination. */
    abstract protected function order(Builder $query): Builder;

    /** Qualified created/occurred column used by the from/to filters. */
    abstract protected function dateColumn(): string;

    /**
     * Endpoint filter allow-list: name => ['rules' => validation rules, 'apply' => fn(Builder, string)].
     *
     * @return array<string, array{rules: mixed, apply: callable}>
     */
    protected function filters(): array
    {
        return [];
    }

    /** Fetch one record (with child collections when the detail view has them) or null. */
    abstract protected function find(string $id): ?object;

    public function index(Request $request): JsonResponse
    {
        $filters = $this->filters();
        $max     = (int) config('fintech.investigation.max_page_size', 200);
        $default = (int) config('fintech.investigation.default_page_size', 50);
        $query   = $request->query();

        $unknown = array_diff(array_keys($query), ['limit', 'cursor', 'from', 'to'], array_keys($filters));

        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'query' => ['Unsupported query parameter(s): ' . implode(', ', array_map(fn ($k) => substr((string) $k, 0, 40), $unknown))],
            ]);
        }

        $rules = [
            'limit'  => ['sometimes', 'integer', 'min:1', 'max:' . $max],
            'cursor' => ['sometimes', 'string', 'max:2000'],
            'from'   => ['sometimes', 'date'],
            'to'     => ['sometimes', 'date', 'after_or_equal:from'],
        ];

        foreach ($filters as $name => $filter) {
            $own = is_string($filter['rules']) ? explode('|', $filter['rules']) : (array) $filter['rules'];
            $rules[$name] = array_merge(['sometimes'], $own);
        }

        Validator::make($query, $rules)->validate();

        $builder = $this->query();

        foreach ($filters as $name => $filter) {
            if (array_key_exists($name, $query)) {
                ($filter['apply'])($builder, (string) $query[$name]);
            }
        }

        if (isset($query['from'])) {
            $builder->where($this->dateColumn(), '>=', $query['from']);
        }

        if (isset($query['to'])) {
            $builder->where($this->dateColumn(), '<=', $query['to']);
        }

        $limit = (int) ($query['limit'] ?? $default);
        $page  = $this->order($builder)->cursorPaginate($limit);
        $class = $this->resourceClass();

        return response()->json([
            'data' => $class::collection(collect($page->items()))->resolve($request),
            'meta' => $this->meta($request) + [
                'per_page'    => $limit,
                'has_more'    => $page->hasMorePages(),
                'next_cursor' => $page->nextCursor()?->encode(),
            ],
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $row = $this->find($id);

        if ($row === null) {
            return response()->json([
                'code'    => 'NOT_FOUND',
                'message' => 'Record not found.',
                'meta'    => $this->meta($request),
            ], 404);
        }

        $class = $this->resourceClass();

        return response()->json([
            'data' => (new $class($row))->resolve($request),
            'meta' => $this->meta($request),
        ]);
    }

    /** @return array<string, mixed> */
    protected function meta(Request $request): array
    {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'correlation_id' => $request->attributes->get('investigation.correlation_id'),
            'generated_at'   => now()->utc()->toIso8601ZuluString(),
        ];
    }

    /**
     * Left join orders as "ro" when a polymorphic reference points at an order, so the resource
     * can expose the order uuid instead of an internal id. Columns are endpoint constants.
     */
    protected function joinReferenceOrder(Builder $query, string $typeColumn, string $idColumn): Builder
    {
        return $query->leftJoin('orders as ro', function ($join) use ($typeColumn, $idColumn): void {
            $join->whereRaw("right(lower(coalesce({$typeColumn}::text, '')), 5) = 'order'")
                ->whereRaw("ro.id::text = {$idColumn}::text");
        })->addSelect('ro.uuid as reference_order_uuid');
    }

    /** SQL expression: SHA-256 hex of a text expression (null stays null). */
    protected static function sha(string $expression): string
    {
        return "encode(sha256(convert_to({$expression}, 'UTF8')), 'hex')";
    }

    // ── Filter builders ──────────────────────────────────────────────────────

    /** @return array{rules: mixed, apply: callable} */
    protected function eq(string $column, string $rule = 'string|max:128'): array
    {
        return ['rules' => $rule, 'apply' => fn (Builder $q, string $v) => $q->where($column, $v)];
    }

    /** @return array{rules: mixed, apply: callable} */
    protected function eqBool(string $column): array
    {
        return [
            'rules' => 'in:true,false,1,0',
            'apply' => fn (Builder $q, string $v) => $q->where($column, in_array($v, ['true', '1'], true)),
        ];
    }

    /** @return array{rules: mixed, apply: callable} */
    protected function opaque(string $column, string $type): array
    {
        return [
            'rules' => ['string', 'max:64', function (string $attribute, mixed $value, \Closure $fail) use ($type): void {
                if (OpaqueId::decode($type, (string) $value) === null) {
                    $fail("The {$attribute} is not a valid identifier.");
                }
            }],
            'apply' => fn (Builder $q, string $v) => $q->where($column, OpaqueId::decode($type, $v)),
        ];
    }

    /** @return array{rules: mixed, apply: callable} */
    protected function correlation(string $column): array
    {
        return ['rules' => ['string', 'regex:/^[A-Za-z0-9._:-]{1,64}$/'], 'apply' => fn (Builder $q, string $v) => $q->where($column, $v)];
    }
}
