<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\Activitylog\Models\Activity;

class ActivityLogController extends Controller
{
    private const MASK = '[REDACTED]';

    /** Keys whose values are credentials or destination addresses. */
    private const SENSITIVE_KEY = '/password|secret|token|api_key|private_key|mnemonic|withdrawal_address|^address$/i';

    /** Values that look like crypto addresses (EVM, Tron, bech32/legacy Bitcoin). */
    private const ADDRESS_VALUE = '/^(0x[a-fA-F0-9]{40}|T[1-9A-HJ-NP-Za-km-z]{33}|(bc1|[13])[a-zA-HJ-NP-Z0-9]{25,62})$/';

    public function index(Request $request): JsonResponse
    {
        $logs = Activity::with('causer')
            ->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 50))
            ->through(fn (Activity $a) => [
                'id' => $a->id,
                'description' => $a->description,
                'causer' => $a->causer?->name,
                'subject_type' => class_basename($a->subject_type ?? ''),
                'subject_id' => $a->subject_id,
                'properties' => $this->mask($a->properties),
                'created_at' => $a->created_at,
            ]);

        return response()->json($logs);
    }

    /**
     * Mask credential keys and address-like values at read time (stored rows are not edited).
     */
    private function mask(mixed $value): mixed
    {
        if ($value instanceof \Illuminate\Support\Collection) {
            $value = $value->toArray();
        }

        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[$key] = (is_string($key) && preg_match(self::SENSITIVE_KEY, $key))
                    ? self::MASK
                    : $this->mask($item);
            }
            return $out;
        }

        if (is_string($value) && preg_match(self::ADDRESS_VALUE, $value)) {
            return self::MASK;
        }

        return $value;
    }
}
