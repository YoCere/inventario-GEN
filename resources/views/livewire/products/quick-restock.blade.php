<div>
    <x-modal name="quick-restock-modal" maxWidth="md">
        @if($productId)
            @php
                $money = [
                    'symbol' => \App\Models\Setting::get('currency_symbol', 'Bs'),
                    'left' => \App\Models\Setting::get('currency_position', 'right') === 'left',
                    'thousand' => \App\Models\Setting::get('currency_thousand_separator', '.'),
                    'decimal' => \App\Models\Setting::get('currency_decimal_separator', ','),
                ];
            @endphp
            <div
                wire:key="quick-restock-{{ $productId }}-{{ $openSeq }}"
                x-data="{
                    qty: {{ (int) $quantity }},
                    costRaw: @js(number_format((int) $unitCost / 100, 2, '.', '')),
                    stock: {{ $currentStock }},
                    money: @js($money),
                    clamp(v) { v = parseInt(v, 10); return isNaN(v) ? 1 : Math.min(100000, Math.max(1, v)); },
                    add(n) { this.qty = this.clamp((parseInt(this.qty, 10) || 0) + n); },
                    get cents() {
                        const n = parseFloat(String(this.costRaw || '').replace(/[^0-9.]/g, '')) || 0;
                        return Math.round(n * 100);
                    },
                    fmt(cents) {
                        const [i, d] = (cents / 100).toFixed(2).split('.');
                        const s = i.replace(/\B(?=(\d{3})+(?!\d))/g, this.money.thousand) + this.money.decimal + d;
                        return this.money.left ? this.money.symbol + ' ' + s : s + ' ' + this.money.symbol;
                    },
                    busy: false,
                    confirm() {
                        if (this.busy) return;
                        this.busy = true;
                        this.qty = this.clamp(this.qty);
                        {{-- Se lee el costo del campo al confirmar: x-currency-input sincroniza con 500 ms de retraso
                             y un toque rápido en Confirmar mandaría el costo viejo. --}}
                        this.$wire.quantity = this.qty;
                        this.$wire.unitCost = this.cents;
                        this.$wire.save().finally(() => this.busy = false);
                    },
                }"
                class="p-5 sm:p-6 space-y-5"
            >
                <div>
                    <h3 class="text-lg font-semibold text-foreground">Llegó mercadería</h3>
                    <p class="text-sm text-muted-foreground">
                        <span class="font-medium text-foreground">{{ $productName }}</span>
                        · stock actual {{ $currentStock }}
                    </p>
                </div>

                {{-- Cantidad: − [campo] + --}}
                <div class="space-y-2">
                    <label for="restock-qty" class="text-sm font-medium text-foreground">Cantidad que llegó</label>
                    <div class="flex items-stretch gap-2">
                        <button type="button" x-on:click="add(-1)" :disabled="qty <= 1"
                                class="h-12 w-12 shrink-0 rounded-md border border-border bg-background text-2xl font-semibold text-foreground hover:bg-muted active:scale-95 transition disabled:opacity-40"
                                aria-label="Restar uno">−</button>
                        <input id="restock-qty" type="number" inputmode="numeric" pattern="[0-9]*" min="1" max="100000" step="1"
                               x-model="qty" x-on:blur="qty = clamp(qty)" x-on:focus="$event.target.select()"
                               x-on:keydown.enter.prevent="confirm()"
                               class="h-12 min-w-0 flex-1 rounded-md border border-input bg-background text-center text-xl font-semibold text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring" />
                        <button type="button" x-on:click="add(1)"
                                class="h-12 w-12 shrink-0 rounded-md border border-border bg-background text-2xl font-semibold text-foreground hover:bg-muted active:scale-95 transition"
                                aria-label="Sumar uno">+</button>
                    </div>
                    <div class="flex gap-2">
                        @foreach([5, 10, 12, 24] as $step)
                            <button type="button" x-on:click="add({{ $step }})"
                                    class="h-11 flex-1 rounded-md border border-border bg-muted/40 text-sm font-medium text-foreground hover:bg-muted active:scale-95 transition">+{{ $step }}</button>
                        @endforeach
                    </div>
                    @error('quantity') <p class="text-sm text-destructive">{{ $message }}</p> @enderror
                </div>

                {{-- Costo unitario --}}
                <div class="space-y-2" x-on:input="costRaw = $event.target.value">
                    <label class="text-sm font-medium text-foreground">Costo por unidad</label>
                    <x-currency-input wire:model="unitCost" class="h-11 text-base" />
                    @error('unitCost') <p class="text-sm text-destructive">{{ $message }}</p> @enderror
                </div>

                {{-- Proveedor --}}
                <div class="space-y-2">
                    <label for="restock-supplier" class="text-sm font-medium text-foreground">Proveedor</label>
                    <select id="restock-supplier" wire:model="supplierId"
                            class="h-11 w-full rounded-md border border-input bg-background px-3 text-base text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                        @foreach($this->suppliers as $supplier)
                            <option value="{{ $supplier->id }}">{{ $supplier->name }}</option>
                        @endforeach
                    </select>
                    @error('supplierId') <p class="text-sm text-destructive">{{ $message }}</p> @enderror
                </div>

                {{-- Vista previa --}}
                <div class="rounded-md bg-muted/50 p-3 text-sm space-y-1">
                    <div class="flex justify-between gap-3">
                        <span class="text-muted-foreground">Stock</span>
                        <span class="font-semibold text-foreground tabular-nums">
                            <span x-text="stock"></span> → <span x-text="stock + clamp(qty)"></span>
                        </span>
                    </div>
                    <div class="flex justify-between gap-3">
                        <span class="text-muted-foreground">Total de la compra</span>
                        <span class="font-semibold text-foreground tabular-nums" x-text="fmt(clamp(qty) * cents)"></span>
                    </div>
                    <p class="pt-1 text-xs text-muted-foreground">Se registra como compra pagada al contado, con fecha y hora de hoy.</p>
                </div>

                <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <x-secondary-button type="button" x-on:click="$dispatch('close-modal', { name: 'quick-restock-modal' })" class="h-11 justify-center">
                        Cancelar
                    </x-secondary-button>
                    <x-primary-button type="button" x-on:click="confirm()" x-bind:disabled="busy" wire:loading.attr="disabled" wire:target="save" class="h-11 justify-center">
                        <span wire:loading.remove wire:target="save">Confirmar</span>
                        <span wire:loading wire:target="save">Guardando…</span>
                    </x-primary-button>
                </div>
            </div>
        @endif
    </x-modal>
</div>
