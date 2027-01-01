<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Query parameters for listing the system-wide audit log.
 *
 * Only users the `view-audit-log` gate allows may list it. Page size is
 * capped so one request cannot load the whole table.
 */
class ListAuditEntriesRequest extends FormRequest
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
        return Gate::allows('view-audit-log');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $toRules = ['nullable', 'date_format:Y-m-d'];

        // Only compare with `from` when it was sent; otherwise the rule would
        // try to read "from" itself as a date and fail.
        if ($this->filled('from')) {
            $toRules[] = 'after_or_equal:from';
        }

        return [
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => $toRules,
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
