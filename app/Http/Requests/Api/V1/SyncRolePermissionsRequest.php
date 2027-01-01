<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\UserPermission;
use App\Enums\UserRole;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Parameters for syncing a role's permissions.
 *
 * The `permissions` array contains permission names to grant the role.
 * Any permissions not listed are revoked from the role, so an empty array
 * revokes them all. The admin role must always keep `manage-roles` and
 * `manage-users`; without them nobody could manage roles or users any more. No
 * other role can have `manage-users`, since only Admins manage users.
 *
 * Only users granted the `manage-roles` permission may sync permissions.
 */
class SyncRolePermissionsRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return Gate::allows('manage-roles');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'permissions' => ['present', 'array'],
            'permissions.*' => [
                'string',
                Rule::exists('permissions', 'name')->where('guard_name', $this->route('role')->guard_name),
            ],
        ];
    }

    /**
     * Get the checks that run after the validation rules.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $permissions = $this->input('permissions');

                if ($this->route('role')->name !== UserRole::Admin->value) {
                    if (in_array(UserPermission::ManageUsers->value, $permissions, true)) {
                        $validator->errors()->add('permissions', 'Only the admin role can have the manage-users permission.');
                    }

                    return;
                }

                foreach ([UserPermission::ManageRoles, UserPermission::ManageUsers] as $required) {
                    if (! in_array($required->value, $permissions, true)) {
                        $validator->errors()->add('permissions', "The admin role must keep the {$required->value} permission.");
                    }
                }
            },
        ];
    }
}
