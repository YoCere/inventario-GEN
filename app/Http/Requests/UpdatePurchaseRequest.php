<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use App\Http\Requests\Concerns\RegularizesPurchaseDate;
use Illuminate\Validation\Rule;

class UpdatePurchaseRequest extends FormRequest
{
    use RegularizesPurchaseDate;

    protected function storedPurchaseDate(): ?string
    {
        $purchase = $this->route('purchase');

        return $purchase instanceof \App\Models\Purchase ? $purchase->purchase_date?->toDateString() : null;
    }

    public function rules(): array
    {
        return [
            'supplier_id' => ['required', 'exists:suppliers,id'],
            'invoice_number' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('purchases', 'invoice_number')->ignore($this->route('purchase'))
            ],
            'purchase_date' => $this->purchaseDateRules(),
            'due_date' => ['nullable', 'date', 'after_or_equal:purchase_date'],
            'notes' => ['nullable', 'string'],
            // 'status' is preserved from existing record
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.selling_price' => ['nullable', 'numeric', 'min:0'],
            ...$this->regularizationRules(),
        ];
    }

    public function messages(): array
    {
        return [
            'items.required' => 'Favor agrega al menos un artículo.',
            'items.*.product_id.required' => 'El producto es requerido.',
            'items.*.quantity.min' => 'La cantidad debe ser al menos 1.',
            ...$this->regularizationMessages(),
        ];
    }
}
