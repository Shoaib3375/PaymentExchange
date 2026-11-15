<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

/**
 * SetupTwoFactorRequest — initiates 2FA enrollment.
 *
 * No request body is required; the auth:sanctum middleware validates
 * the user's session before this request reaches the controller.
 */
class SetupTwoFactorRequest extends FormRequest
{
    /**
     * Authorization is handled by the auth:sanctum middleware.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * No body fields required for setup initiation.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
