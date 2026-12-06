<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class CaseCategoryRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $caseCategoryId = $this->route('case_category');

        return [
            'name' => 'required|string|max:255',
            'category_type' => 'required|in:dental,beauty,general',
            'is_orthodontic' => 'nullable|boolean',
            'is_implant' => 'nullable|boolean',
            // Inactive categories are hidden when picking one for a new case;
            // cases that already use them keep them. Omit to leave unchanged.
            'is_active' => 'sometimes|boolean',
            'department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')->whereNull('deleted_at')],
            'order' => 'nullable|integer|min:0',
            'item_cost' => 'nullable|integer|min:0',
            'without_detect_tooth' => 'nullable|boolean',
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Category name is required',
            'name.string' => 'Category name must be a string',
            'name.max' => 'Category name must not exceed 255 characters',
            'category_type.required' => 'Category type is required',
            'category_type.in' => 'Category type must be dental, beauty, or general',
            'is_orthodontic.boolean' => 'Orthodontic flag must be true or false',
            'is_implant.boolean' => 'Implant flag must be true or false',
            'is_active.boolean' => 'Active flag must be true or false',
            'department_id.exists' => 'Selected department does not exist',
            'order.integer' => 'Order must be an integer',
            'order.min' => 'Order must be at least 0',
            'item_cost.integer' => 'Item cost must be an integer',
            'item_cost.min' => 'Item cost must be at least 0',
            'without_detect_tooth.boolean' => 'Tooth detection flag must be true or false',
        ];
    }
}
