<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\UserPermission;
use App\Rules\BcryptSafePassword;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Parameters for editing a user.
 *
 * Every field is optional and keeps its value when it is not sent. `roles`
 * replaces the user's current roles, `password` resets the password, and
 * `is_active` deactivates or reactivates the user.
 *
 * Only users granted the `manage-users` permission may edit users.
 */
class UpdateUserRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return Gate::allows(UserPermission::ManageUsers->value);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => [
                'sometimes', 'required', 'string', 'email', 'max:255',
                Rule::unique('users', 'email')->ignore($this->route('user')),
            ],
            'password' => ['sometimes', 'required', 'string', 'min:8', new BcryptSafePassword],
            'roles' => ['sometimes', 'required', 'array', 'list'],
            'roles.*' => ['string', 'distinct', Rule::exists('roles', 'name')->where('guard_name', 'web')],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ];
    }
}
