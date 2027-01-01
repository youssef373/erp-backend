<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Parameters for creating a new permission.
 *
 * Only users granted the `manage-roles` permission may create permissions,
 * since permissions define what users can do across the system.
 */
class StorePermissionRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:255', 'unique:permissions,name'],
        ];
    }

    /**
     * Get the validated attributes, always on the `web` guard the app's users
     * are on. The permission package ignores records on any other guard.
     *
     * @return array{name: string, guard_name: string}
     */
    public function validatedData(): array
    {
        return [...$this->validated(), 'guard_name' => 'web'];
    }
}
