<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Body parameters for creating or updating a business setting.
 *
 * The `type` declares how the `value` is cast when read back. The setting
 * may optionally be scoped to a supplier or a product.
 */
class UpdateBusinessSettingRequest extends FormRequest
{
    /**
     * The allowed setting value types.
     *
     * @var list<string>
     */
    public const TYPES = ['integer', 'decimal', 'boolean', 'string'];

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return Gate::allows('edit-business-settings');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'value' => ['required', 'string'],
            'type' => ['required', 'string', 'in:'.implode(',', self::TYPES)],
            'supplier_id' => ['sometimes', 'integer', 'min:1', 'exists:suppliers,id'],
            'product_id' => ['sometimes', 'integer', 'min:1', 'exists:products,id'],
        ];
    }

    /**
     * After validation, ensure a setting is scoped to at most one entity.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $supplierId = $this->validated('supplier_id', null);
            $productId = $this->validated('product_id', null);

            if ($supplierId !== null && $productId !== null) {
                $validator->errors()->add(
                    'supplier_id',
                    'A setting cannot be scoped to both a supplier and a product.'
                );
            }
        });
    }
}
