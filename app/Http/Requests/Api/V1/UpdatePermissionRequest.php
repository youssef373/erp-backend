<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Parameters for updating an existing permission.
 *
 * Only users granted the `manage-roles` permission may modify permissions:
 * access is checked by permission name, so a rename changes what it grants.
 */
class UpdatePermissionRequest extends FormRequest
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
        $id = $this->route('permission')->getKey();

        return [
            'name' => ['sometimes', 'string', 'max:255', 'unique:permissions,name,'.$id],
        ];
    }
}
