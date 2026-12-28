@props(['model', 'operationDate'])
{{-- Marca de venta/compra registrada tarde. created_at es instante UTC; la fecha de operación ya es local. --}}
@if($model->regularization_reason_id)
    <p {{ $attributes->merge(['class' => 'text-sm text-amber-900 bg-amber-50 border border-amber-200 rounded-md px-3 py-2']) }}>
        Regularizada el {{ $model->created_at->copy()->setTimezone(\App\Support\BusinessTime::timezone())->format('d/m/Y H:i') }}
        · ocurrió el {{ \Illuminate\Support\Carbon::parse($operationDate)->format('d/m/Y') }}
        · {{ $model->regularizationReason?->name ?? 'Sin motivo' }}
        @if($model->regularization_note)
            <span class="block text-xs text-amber-800">{{ $model->regularization_note }}</span>
        @endif
    </p>
@endif
