<?php

declare(strict_types=1);

namespace App\Http\Requests\PrivateSend;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class CreateTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['recipient_address', 'recipient_extra_id', 'refund_address', 'refund_extra_id'] as $key) {
            $value = $this->input($key);
            if (is_string($value)) {
                $trimmed = trim($value);
                $this->merge([$key => $trimmed === '' ? null : $trimmed]);
            }
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $address = ['string', 'max:128', 'regex:/^[\x21-\x7E]+$/'];
        $extra = ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/'];

        return [
            'quote_id' => ['required', 'string', 'uuid'],
            'recipient_address' => array_merge(['required'], $address),
            'recipient_extra_id' => $extra,
            'refund_address' => array_merge(['nullable'], $address),
            'refund_extra_id' => $extra,
            'acknowledge_fee' => ['sometimes', 'boolean'],
            'acknowledge_terms' => ['required', 'accepted'],
        ];
    }

    /** Validation failures never echo input values (an address would be echoed by some default messages). */
    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'code' => 'PRIVATE_SEND_VALIDATION_FAILED',
            'message' => 'The request is not valid.',
            'errors' => array_map(fn () => ['Invalid value.'], $validator->errors()->toArray()),
            'request_id' => $this->header('X-Request-ID'),
        ], 422));
    }
}
