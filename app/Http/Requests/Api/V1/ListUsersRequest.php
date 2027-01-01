<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\UserPermission;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Query parameters for listing users.
 *
 * Only users granted the `manage-users` permission may list them. Page size is
 * capped so one request cannot load the whole table.
 */
class ListUsersRequest extends FormRequest
{
    /**
     * Page size used when the client does not send `per_page`.
     */
    public const DEFAULT_PER_PAGE = 15;

    /**
     * Largest page size a client may request.
     */
    public const MAX_PER_PAGE = 100;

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
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ];
    }

    /**
     * The validated page size, or the default when none was sent.
     */
    public function perPage(): int
    {
        return (int) $this->validated('per_page', self::DEFAULT_PER_PAGE);
    }
}
