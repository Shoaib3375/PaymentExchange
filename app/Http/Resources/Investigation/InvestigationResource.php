<?php

declare(strict_types=1);

namespace App\Http\Resources\Investigation;

use App\Domain\Investigation\OpaqueId;
use Illuminate\Http\Request;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Base of every investigation API resource (FE-M11.2).
 *
 * Every resource carries a stable identifier (id), a nullable correlation_id and the optional
 * READ-ONLY investigation_ref linkage field. Laravel never stores or accepts investigation
 * findings: writing a finding back is out of scope and would need a separately authorized
 * interface (human review stays outside the Python service).
 */
abstract class InvestigationResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function withCommon(array $data, ?string $correlationId, ?string $investigationRef = null): array
    {
        $ref = $investigationRef !== null && preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $investigationRef) === 1
            ? $investigationRef
            : null;

        return ['id' => $data['id']] + array_diff_key($data, ['id' => true]) + [
            'correlation_id'    => $correlationId,
            'investigation_ref' => $ref,
        ];
    }
}