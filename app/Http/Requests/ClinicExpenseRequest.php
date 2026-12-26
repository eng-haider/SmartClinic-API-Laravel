<?php

namespace App\Http\Requests;

use App\Http\Helpers\OwnDataOnly;
use Illuminate\Foundation\Http\FormRequest;

class ClinicExpenseRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Expenses belong to the clinic, not to a doctor. The exception: while the clinic
     * shows each doctor only their own data, a doctor's new expense is kept under
     * their name, or they could not see it. A doctor_id sent by the client is ignored.
     */
    protected function prepareForValidation(): void
    {
        $this->merge(['doctor_id' => OwnDataOnly::doctorId($this->user())]);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = [
            'name' => 'required|string|max:255',
            'quantity' => 'nullable|integer|min:1',
            'clinic_expense_category_id' => 'nullable|exists:clinic_expense_categories,id',
            'date' => 'required|date',
            'price' => 'required|numeric|min:0',
            'is_paid' => 'nullable|boolean',
            'doctor_id' => 'nullable|exists:users,id',
        ];

        // For updates, make some fields optional
        if ($this->isMethod('PUT') || $this->isMethod('PATCH')) {
            $rules['name'] = 'sometimes|required|string|max:255';
            $rules['date'] = 'sometimes|required|date';
            $rules['price'] = 'sometimes|required|numeric|min:0';
            // Editing never changes whose expense it is
            unset($rules['doctor_id']);
        }

        return $rules;
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Expense name is required',
            'name.string' => 'Expense name must be a string',
            'name.max' => 'Expense name must not exceed 255 characters',
            'quantity.integer' => 'Quantity must be an integer',
            'quantity.min' => 'Quantity must be at least 1',
            'clinic_expense_category_id.exists' => 'The selected expense category does not exist',
            'date.required' => 'Date is required',
            'date.date' => 'Date must be a valid date',
            'price.required' => 'Price is required',
            'price.numeric' => 'Price must be a number',
            'price.min' => 'Price must be at least 0',
            'is_paid.boolean' => 'Is paid must be a boolean',
            'doctor_id.exists' => 'The selected doctor does not exist',
        ];
    }
}
