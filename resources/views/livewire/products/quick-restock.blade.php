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
                    baseCost: {{ (int) $unitCost }},
                    costRaw: @js(number_format((int) $unitCost / 100, 2, '.', '')),
                    {{-- Precio de compra opcional: por defecto se usa el último; se abre solo si el producto no tiene. --}}
                    editingCost: {{ (int) $unitCost > 0 ? 'false' : 'true' }},
                    editCost() {
                        this.editingCost = true;
                        this.$nextTick(() => { const el = this.$refs.costBox.querySelector('input'); el.focus(); el.select(); });
                    },
                    keepCost() {
                        this.editingCost = false;
                        this.costRaw = (this.baseCost / 100).toFixed(2);
                        this.$wire.unitCost = this.baseCost;
                    },
                    {{-- Precio de venta opcional: cerrado = no se toca (el servidor recibe null o el mismo valor). --}}
                    baseSelling: {{ (int) $baseSelling }},
                    sellRaw: '',
                    editingSell: false,
                    armedKey: null,
                    editSell() {
                        this.editingSell = true;
                        if (this.baseSelling > 0) this.setSell(this.baseSelling);
                        this.$nextTick(() => this.$nextTick(() => { const el = this.$refs.sellBox.querySelector('input'); el.focus(); el.select(); }));
                    },
                    keepSell() {
                        this.editingSell = false;
                        this.sellRaw = '';
                        this.$wire.sellingPrice = null;
                    },
                    setSell(c) {
                        this.sellRaw = (c / 100).toFixed(2);
                        this.$wire.sellingPrice = c;
                    },
                    get sellCents() {
                        if (!this.editingSell) return this.baseSelling;
                        return MoneyInput.parseMoneyToCents(this.sellRaw) ?? 0;
                    },
                    {{-- Mismo cálculo que la columna Margen de la tabla: (venta − costo) / costo. --}}
                    get marginText() {
                        const m = this.sellCents - this.cents;
                        return this.fmt(m) + (this.cents > 0 ? ' (' + (Math.round(m / this.cents * 1000) / 10) + '%)' : '');
                    },
                    get belowCost() { return this.editingSell && this.sellCents > 0 && this.sellCents < this.cents; },
                    {{-- Sugerido: mantiene el margen % anterior si cambió el costo. Nunca se aplica solo. --}}
                    get suggested() {
                        if (!(this.baseSelling > 0 && this.baseCost > 0 && this.cents > 0 && this.cents !== this.baseCost)) return null;
                        const z = Math.round(this.baseSelling * this.cents / this.baseCost);
                        return z === this.sellCents ? null : z;
                    },
                    get armed() { return this.belowCost && this.armedKey === this.sellCents + '/' + this.cents; },
                    stock: {{ $currentStock }},
                    money: @js($money),
                    clamp(v) { v = parseInt(v, 10); return isNaN(v) ? 1 : Math.min(100000, Math.max(1, v)); },
                    add(n) { this.qty = this.clamp((parseInt(this.qty, 10) || 0) + n); },
                    {{-- Misma lectura que <x-currency-input> (coma o punto): una copia propia leía "12,50" como 1250. --}}
                    get cents() {
                        if (!this.editingCost) return this.baseCost;
                        return MoneyInput.parseMoneyToCents(this.costRaw) ?? 0;
                    },
                    fmt(cents) {
                        const [i, d] = (cents / 100).toFixed(2).split('.');
                        const s = i.replace(/\B(?=(\d{3})+(?!\d))/g, this.money.thousand) + this.money.decimal + d;
                        return this.money.left ? this.money.symbol + ' ' + s : s + ' ' + this.money.symbol;
                    },
                    busy: false,
                    confirm() {
                        if (this.busy) return;
                        {{-- Venta bajo costo no se bloquea: el primer toque solo avisa y pide «Confirmar igual». --}}
                        if (this.belowCost && !this.armed) { this.armedKey = this.sellCents + '/' + this.cents; return; }
                        this.busy = true;
                        this.qty = this.clamp(this.qty);
                        {{-- Se manda el costo leído del campo, así el total que ve el usuario es el que se guarda. --}}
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

                {{-- Precio de compra (opcional): resumen con «Cambiar»; el campo aparece solo si se pide. --}}
                <div class="space-y-2">
                    <div x-show="!editingCost" class="flex items-center justify-between gap-3 rounded-md border border-border px-3 py-2.5">
                        <div class="min-w-0">
                            <p class="text-xs text-muted-foreground">Precio de compra por unidad</p>
                            <p class="text-base font-semibold text-foreground tabular-nums" x-text="fmt(baseCost)"></p>
                        </div>
                        <button type="button" x-on:click="editCost()"
                                class="h-10 shrink-0 rounded-md border border-border bg-background px-3 text-sm font-medium text-primary hover:bg-muted active:scale-95 transition">
                            ¿Cambió? Editar
                        </button>
                    </div>

                    <div x-show="editingCost" x-cloak class="space-y-2 rounded-md border border-primary/40 bg-primary/5 p-3">
                        <div class="flex items-center justify-between gap-3">
                            <label class="text-sm font-medium text-foreground">Precio de compra por unidad</label>
                            <button type="button" x-show="baseCost > 0" x-on:click="keepCost()"
                                    class="text-sm font-medium text-muted-foreground underline-offset-2 hover:underline">
                                Usar el anterior
                            </button>
                        </div>
                        <div x-ref="costBox" x-on:input="costRaw = $event.target.value">
                            <x-currency-input wire:model="unitCost" class="h-11 text-base" />
                        </div>
                        <p x-show="baseCost > 0" class="text-xs text-muted-foreground">
                            Antes: <span class="tabular-nums" x-text="fmt(baseCost)"></span> · el nuevo queda como precio de compra del producto.
                        </p>
                        <p x-show="baseCost === 0" class="text-xs text-muted-foreground">Este producto aún no tiene precio de compra.</p>
                    </div>
                    @error('unitCost') <p class="text-sm text-destructive">{{ $message }}</p> @enderror

                    @if($this->canEditPrice)
                        {{-- Precio de venta (opcional): enlace discreto; la tarjeta se abre solo si se pide. --}}
                        <button type="button" x-show="!editingSell" x-on:click="editSell()"
                                class="flex min-h-10 w-full items-center justify-between gap-3 px-1 text-sm text-muted-foreground hover:text-foreground">
                            <span class="tabular-nums" x-text="baseSelling > 0 ? 'Venta: ' + fmt(baseSelling) : 'Sin precio de venta'"></span>
                            <span class="shrink-0 font-medium text-primary" x-text="baseSelling > 0 ? 'Cambiar venta ›' : 'Poner venta ›'">{{ $baseSelling > 0 ? 'Cambiar venta ›' : 'Poner venta ›' }}</span>
                        </button>

                        <div x-show="editingSell" x-cloak class="space-y-2 rounded-md border border-primary/40 bg-primary/5 p-3">
                            <div class="flex items-center justify-between gap-3">
                                <label class="text-sm font-medium text-foreground">Precio de venta por unidad</label>
                                <button type="button" x-on:click="keepSell()"
                                        class="h-10 px-1 text-sm font-medium text-muted-foreground underline-offset-2 hover:underline"
                                        x-text="baseSelling > 0 ? 'Usar el anterior' : 'Cancelar'"></button>
                            </div>
                            <div x-ref="sellBox" x-on:input="sellRaw = $event.target.value">
                                <x-currency-input wire:model="sellingPrice" class="h-11 text-base" />
                            </div>
                            <p x-show="baseSelling > 0" class="text-xs text-muted-foreground">
                                Antes: <span class="tabular-nums" x-text="fmt(baseSelling)"></span>
                            </p>
                            <p x-show="sellCents > 0" class="text-sm text-foreground">
                                Margen: <span class="font-semibold tabular-nums" x-text="marginText"></span>
                            </p>
                            <div x-show="suggested" class="flex items-center justify-between gap-3 text-sm text-muted-foreground">
                                <span>Sugerido <span class="font-medium text-foreground tabular-nums" x-text="fmt(suggested || 0)"></span> (mantiene tu margen)</span>
                                <button type="button" x-on:click="setSell(suggested)"
                                        class="h-10 shrink-0 rounded-md border border-border bg-background px-3 font-medium text-primary hover:bg-muted active:scale-95 transition">Usar</button>
                            </div>
                            <p x-show="belowCost" class="rounded-md bg-amber-100 px-2 py-1.5 text-sm text-amber-900 dark:bg-amber-500/15 dark:text-amber-200">
                                Vendes por debajo del costo (pierdes <span class="tabular-nums" x-text="fmt(cents - sellCents)"></span> por unidad)
                            </p>
                        </div>
                        @error('sellingPrice') <p class="text-sm text-destructive">{{ $message }}</p> @enderror
                    @endif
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
                        <span wire:loading.remove wire:target="save" x-text="armed ? 'Confirmar igual' : 'Confirmar'">Confirmar</span>
                        <span wire:loading wire:target="save">Guardando…</span>
                    </x-primary-button>
                </div>
            </div>
        @endif
    </x-modal>
</div>
