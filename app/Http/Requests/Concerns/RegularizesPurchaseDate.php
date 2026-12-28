<?php

namespace App\Http\Requests\Concerns;

use App\Support\BusinessTime;
use App\Support\RegularizationWindow;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Compra con fecha anterior a hoy = regularización (Art. 51.I RND 102100000011: la
 * fecha es la de la factura del proveedor). Exige purchases.regularize, motivo y la
 * misma ventana que las ventas. Hoy = flujo normal; futuro = rechazo.
 */
trait RegularizesPurchaseDate
{
    /** Fecha guardada antes de editar; si no cambia, editar no es regularizar. */
    protected function storedPurchaseDate(): ?string
    {
        return null;
    }

    public function isRegularization(): bool
    {
        $date = $this->input('purchase_date');

        if (! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return false;
        }

        return $date < BusinessTime::todayString() && $date !== $this->storedPurchaseDate();
    }

    public function authorize(): bool
    {
        return ! $this->isRegularization() || (bool) $this->user()?->can('purchases.regularize');
    }

    protected function regularizationRules(): array
    {
        if (! $this->isRegularization()) {
            return [];
        }

        return [
            'regularization_reason_id' => [
                'nullable', 'required_without:regularization_reason_new',
                Rule::exists('regularization_reasons', 'id')->where('is_active', true),
            ],
            'regularization_reason_new' => ['nullable', 'string', 'max:80'],
            'regularization_note' => ['nullable', 'string', 'max:255'],
        ];
    }

    protected function purchaseDateRules(): array
    {
        return ['required', 'date_format:Y-m-d', 'before_or_equal:' . BusinessTime::todayString()];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            if (! $this->isRegularization() || $v->errors()->has('purchase_date')) {
                return;
            }

            $error = RegularizationWindow::check(BusinessTime::startOfDay($this->input('purchase_date')));
            if ($error) {
                $v->errors()->add('purchase_date', $error);
            }
        });
    }

    protected function regularizationMessages(): array
    {
        return [
            'purchase_date.before_or_equal' => 'La fecha de compra no puede ser futura.',
            'regularization_reason_id.required_without' => 'La fecha es anterior a hoy: elegí o escribí el motivo.',
        ];
    }
}
