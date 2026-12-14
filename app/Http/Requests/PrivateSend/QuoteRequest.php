<?php

declare(strict_types=1);

namespace App\Http\Requests\PrivateSend;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class QuoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['asset', 'network'] as $key) {
            if (is_string($this->input($key))) {
                $this->merge([$key => strtoupper(trim($this->input($key)))]);
            }
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'asset' => ['required', 'string', 'regex:/^[A-Z0-9]{2,12}$/'],
            'network' => ['required', 'string', 'regex:/^[A-Z0-9]{2,12}$/'],
            // A JSON string, never a number: strict decimal, at most 8 places.
            'receive_amount' => ['required', 'string', 'regex:/^(0|[1-9][0-9]{0,17})(\.[0-9]{1,8})?$/'],
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'code' => 'PRIVATE_SEND_VALIDATION_FAILED',
            'message' => 'The request is not valid.',
            'errors' => $validator->errors()->toArray(),
            'request_id' => $this->header('X-Request-ID'),
        ], 422));
    }
}
