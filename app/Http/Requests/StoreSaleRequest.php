<?php

namespace App\Http\Requests;

use App\Enums\SaleStatus;
use App\Enums\PaymentMethod;
use App\Support\BusinessTime;
use App\Support\RegularizationWindow;
use Illuminate\Validation\Rule;
use Illuminate\Foundation\Http\FormRequest;

class StoreSaleRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        // Regularizar (venta con fecha pasada) mueve caja y libro de días ya vividos:
        // permiso propio, re-chequeado aquí y no solo ocultando el botón.
        return ! $this->isRegularization() || (bool) $this->user()?->can('sales.regularize');
    }

    public function isRegularization(): bool
    {
        return $this->boolean('regularizar');
    }

    /**
     * Fecha y hora de la operación de una regularización (hora local del negocio).
     * Sin hora -> 12:00, salvo que hoy todavía no sean las 12 (no puede quedar en el futuro).
     */
    public function operationDate(): \Illuminate\Support\Carbon
    {
        $date = (string) $this->input('operation_date');
        $time = $this->input('operation_time');

        if (filled($time)) {
            return BusinessTime::parse("{$date} {$time}");
        }

        $noon = BusinessTime::parse("{$date} 12:00");

        return $noon->greaterThan(BusinessTime::now()) && $noon->isSameDay(BusinessTime::now())
            ? BusinessTime::now()->startOfMinute()
            : $noon;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'customer_id' => ['nullable', 'exists:customers,id'],
            // Sin 'sale_date' a propósito: la fecha la pone el servidor (SaleData::fromArray).
            // Aceptarla dejaba antedatar una venta sin marca; para eso está regularizar.
            'payment_method' => ['required', Rule::enum(PaymentMethod::class)],
            'status' => ['nullable', Rule::enum(SaleStatus::class)],
            'notes' => ['nullable', 'string'],
            'cash_received' => ['nullable', 'numeric', 'min:0'],
            'change' => ['nullable', 'numeric', 'min:0'],
            'global_discount' => ['nullable', 'numeric', 'min:0'],
            'wants_invoice' => ['nullable', 'boolean'],

            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],

            'regularizar' => ['nullable', 'boolean'],
            'operation_date' => ['exclude_unless:regularizar,1,true', 'required', 'date_format:Y-m-d'],
            'operation_time' => ['exclude_unless:regularizar,1,true', 'nullable', 'date_format:H:i'],
            'regularization_reason_id' => [
                'exclude_unless:regularizar,1,true', 'nullable', 'required_without:regularization_reason_new',
                Rule::exists('regularization_reasons', 'id')->where('is_active', true),
            ],
            'regularization_reason_new' => ['exclude_unless:regularizar,1,true', 'nullable', 'string', 'max:80'],
            'regularization_note' => ['exclude_unless:regularizar,1,true', 'nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.*.product_id.exists' => 'El producto seleccionado no existe.',
            'items.*.quantity.min' => 'La cantidad debe ser al menos 1.',
            'items.*.unit_price.min' => 'El precio unitario debe ser al menos 0.',
            'items.*.discount.min' => 'El descuento debe ser al menos 0.',
            'operation_date.required' => '¿Cuándo fue la venta? Elegí la fecha.',
            'regularization_reason_id.required_without' => 'Elegí o escribí el motivo.',
        ];
    }

    public function withValidator(\Illuminate\Validation\Validator $validator): void
    {
        $validator->after(function ($v) {
            if ($this->isRegularization()) {
                // La regularización nunca factura (Art. 32 RND 102100000011): no se valida cliente.
                if (! $v->errors()->has('operation_date') && ! $v->errors()->has('operation_time')) {
                    $error = RegularizationWindow::check($this->operationDate());
                    if ($error) {
                        $v->errors()->add('operation_date', $error);
                    }
                }

                return;
            }

            if (! $this->boolean('wants_invoice')) {
                return;
            }
            $customer = $this->input('customer_id')
                ? \App\Models\Customer::find($this->input('customer_id'))
                : null;

            if (! $customer || ! $customer->hasBillingIdentity()) {
                $v->errors()->add('wants_invoice', 'Para factura, elegí un cliente con NIT/CI cargado.');
            }
        });
    }
}
