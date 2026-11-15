<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

/**
 * DisableTwoFactorRequest — disables an active 2FA enrollment after
 * verifying the user's password and a TOTP or recovery code.
 */
class DisableTwoFactorRequest extends FormRequest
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
            'password' => ['required', 'string'],
            'code'     => ['required', 'string'],
            'type'     => ['sometimes', 'in:totp,recovery_code'],
        ];
    }
}
