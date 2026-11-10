<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

/**
 * VerifyTwoFactorRequest — exchanges a challenge token + TOTP code for a full
 * access token. Used by the unauthenticated verify endpoint.
 */
class VerifyTwoFactorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'challenge_token' => ['required', 'string', 'size:40'],
            'code'            => ['required', 'string', 'size:6', 'regex:/^\d{6}$/'],
        ];
    }
}
