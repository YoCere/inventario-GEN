<x-app-layout title="Sales">
    <x-slot name="header">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <h2 class="font-semibold text-xl text-foreground leading-tight">
                {{ __('Ventas') }}
            </h2>
            <div class="flex flex-wrap items-center gap-2">
            @can('sales.regularize')
                {{-- Venta que ya ocurrió y no se cargó a tiempo (queda marcada y sin factura). --}}
                <x-secondary-button href="{{ route('sales.create', ['regularizar' => 1]) }}">
                    {{ __('Regularizar venta') }}
                </x-secondary-button>
            @endcan
            <x-primary-button
                x-data
                x-on:click="window.location.href = '{{ route('sales.create') }}'"
            >
                <x-heroicon-o-plus class="w-4 h-4 mr-2" />
                {{ __('Crear una venta') }}
            </x-primary-button>
            </div>
        </div>
    </x-slot>

    <div class="py-4">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <livewire:sales.sales-table />
        </div>
    </div>

    <livewire:components.delete-modal />
</x-app-layout>
