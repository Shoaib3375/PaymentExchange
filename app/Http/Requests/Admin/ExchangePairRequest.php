<?php

namespace App\Http\Requests\Admin;

use App\Models\ExchangePair;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Shared form request for admin exchange pair store and update.
 *
 * On store  : sell_currency_id + buy_currency_id are required and must not
 *             already exist as a pair in the same direction.
 * On update : the currency IDs are forbidden — a pair's direction is immutable.
 *             All other fields are optional (PATCH semantics).
 */
class ExchangePairRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // gate is handled by the 'admin' middleware on the route group
    }

    public function rules(): array
    {
        $isStore = $this->isMethod('POST');

        /** @var ExchangePair|null $pair */
        $pair = $this->route('pair');

        return [
            // ── Currency IDs — only on store ──────────────────────────────
            'sell_currency_id' => $isStore
                ? ['required', 'integer', 'exists:currencies,id',
                   Rule::unique('exchange_pairs')->where(function ($query) {
                       // Enforce unique (sell, buy) direction
                       return $query->where('buy_currency_id', $this->input('buy_currency_id'));
                   })]
                : ['prohibited'],  // direction is immutable after creation

            'buy_currency_id' => $isStore
                ? ['required', 'integer', 'exists:currencies,id',
                   'different:sell_currency_id']
                : ['prohibited'],

            // ── Availability ──────────────────────────────────────────────
            'is_available'   => ['sometimes', 'boolean'],
            'is_featured'    => ['sometimes', 'boolean'],

            // ── Admin override ────────────────────────────────────────────
            // When true, the sync job will NOT overwrite is_available for
            // this pair. Required to be true whenever an admin manually sets
            // is_available, so the sync job can't flip it back.
            'admin_override' => ['sometimes', 'boolean'],

            // ── Display / meta ────────────────────────────────────────────
            'estimated_rate'  => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'popularity_score'=> ['sometimes', 'integer', 'min:0'],
            'notes'           => ['sometimes', 'nullable', 'string', 'max:1000'],

            // ── Provider list (sync job normally manages this, but admin
            //    can seed it on a manual pair) ────────────────────────────
            'providers_supporting' => ['sometimes', 'nullable', 'array'],
            'providers_supporting.*'=> ['string', 'in:changenow,changelly,simpleswap,sandbox'],
        ];
    }

    public function messages(): array
    {
        return [
            'sell_currency_id.unique'    => 'This sell → buy pair already exists. Use the existing pair record instead.',
            'buy_currency_id.different'  => 'Sell and buy currencies must be different.',
            'sell_currency_id.prohibited'=> 'The currency direction cannot be changed after a pair is created.',
            'buy_currency_id.prohibited' => 'The currency direction cannot be changed after a pair is created.',
        ];
    }

    /**
     * Strip null values on PATCH so we only update what was sent.
     */
    public function validated($key = null, $default = null): array
    {
        $data = parent::validated($key, $default);

        if ($this->isMethod('PATCH')) {
            // Only keep keys that were explicitly present in the request body
            $data = array_filter($data, fn($v) => $v !== null || $this->has(
                array_search($v, $data, true)
            ));
        }

        return $data;
    }
}
