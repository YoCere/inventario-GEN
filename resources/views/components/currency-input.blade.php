@props(['disabled' => false])

{{--
    model = centavos (int) sincronizado con Livewire; display = lo que el usuario ve/escribe.
    Mientras el campo tiene foco nunca se reescribe lo escrito: solo se formatea a 2 decimales
    al salir (blur). Parseo/formato en resources/js/money-input.js (window.MoneyInput).
--}}
<div x-data="{
    model: @entangle($attributes->wire('model')),
    display: '',
    focused: false,
    init() {
        this.display = MoneyInput.centsToDisplay(this.model);
        this.$watch('model', value => {
            if (!this.focused) this.display = MoneyInput.centsToDisplay(value);
        });
    },
    onInput(event) {
        this.model = MoneyInput.parseMoneyToCents(event.target.value) ?? 0;
    },
    onBlur() {
        this.focused = false;
        if (this.display.trim() !== '') this.display = MoneyInput.centsToDisplay(this.model);
    }
}"
class="w-full"
>
    <input
        {{ $disabled ? 'disabled' : '' }}
        {!! $attributes->whereDoesntStartWith('wire:model')->merge(['class' => 'flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background file:border-0 file:bg-transparent file:text-sm file:font-medium placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50']) !!}
        type="text"
        inputmode="decimal"
        autocomplete="off"
        x-model="display"
        @focus="focused = true"
        @input="onInput($event)"
        @blur="onBlur()"
        placeholder="0.00"
    />
    <p class="mt-1 text-xs text-muted-foreground">Para centavos usa punto o coma: 12.50</p>
</div>
