@php use App\Services\Import\ImportRow; @endphp
<div class="space-y-6">
    @if($errores)
        <div class="rounded border border-red-300 bg-red-50 p-3 text-sm text-red-800" role="alert">
            @foreach($errores as $e)<div>{{ $e }}</div>@endforeach
        </div>
    @endif

    {{-- 1. Subir --}}
    @if($paso === 'subir')
        <div class="bg-card rounded-lg border p-6 space-y-4">
            <p class="text-sm text-muted-foreground">
                Subí un <b>Excel (.xlsx)</b>, <b>CSV</b> o el <b>JSON del inventario por audios</b>.
                <b>Recomendado: Excel (.xlsx) con la plantilla.</b> Nada se guarda hasta que revises y confirmes.
            </p>
            <a href="{{ route('products.import.template') }}" class="text-sm underline">Descargar plantilla de Excel</a>
            <input type="file" wire:model="archivo" accept=".xlsx,.csv,.json,.txt" class="block w-full text-sm">
            <div wire:loading wire:target="archivo" class="text-sm text-muted-foreground">Subiendo…</div>
            <x-input-error :messages="$errors->get('archivo')" />
            <x-primary-button wire:click="analizar" wire:loading.attr="disabled" wire:target="analizar,archivo">
                Revisar archivo
            </x-primary-button>
        </div>
    @endif

    {{-- 2. Revisar --}}
    @if($paso === 'revisar')
        @php
            $filasColl = collect($filas);
            $aumentosIncluidos = $filasColl->filter(fn ($f) => $f['incluir'] && $f['estado'] === ImportRow::AUMENTO)->count();
            $noSeImportan = $filasColl->filter(fn ($f) => ! $f['incluir'] && $f['estado'] !== ImportRow::EXISTE)->count();
        @endphp
        <div class="bg-card rounded-lg border p-4 space-y-3">
            <div class="flex flex-wrap items-center gap-3 text-sm">
                <span class="font-medium">{{ $nombreArchivo }}</span>
                <span>✅ {{ $paraCrear }} para crear</span>
                <span>➕ {{ $aumentosIncluidos }} aumentos</span>
                <span>⚠️ {{ $resumen[ImportRow::AVISO] ?? 0 }} con avisos</span>
                <span class="text-red-600">❌ {{ $resumen[ImportRow::ERROR] ?? 0 }} con errores</span>
                <span>⏭️ {{ $resumen[ImportRow::EXISTE] ?? 0 }} ya existen</span>
                @if($noSeImportan > 0)
                    <span class="text-amber-700">No se importan: {{ $noSeImportan }}</span>
                @endif
                <label class="ml-auto flex items-center gap-1">
                    <input type="checkbox" wire:model.live="soloProblemas"> Ver solo con problemas
                </label>
            </div>


            @if($soloProblemas && count($filas) > 200)
                <p class="text-sm text-amber-700">Mostrando solo filas con problemas ({{ count($filas) }} en total).</p>
            @endif

            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead>
                        <tr class="text-left text-muted-foreground">
                            <th class="p-2">Incluir</th><th class="p-2">Origen</th><th class="p-2">Nombre</th>
                            <th class="p-2">Categoría</th><th class="p-2">Se vende por</th>
                            <th class="p-2">Compra Bs</th><th class="p-2">Venta Bs</th>
                            <th class="p-2">Stock / +</th><th class="p-2">Mín.</th><th class="p-2">Estado</th>
                        </tr>
                    </thead>
                    <tbody>
                    @foreach($filas as $i => $f)
                        @continue($soloProblemas && $f['incluir'] && $f['mensajes'] === [] && in_array($f['estado'], [ImportRow::OK, ImportRow::AUMENTO], true))
                        <tr wire:key="fila-{{ $i }}" @class([
                            'border-t',
                            'bg-red-50' => $f['estado'] === ImportRow::ERROR,
                            'bg-amber-50' => $f['estado'] === ImportRow::AVISO,
                            'opacity-50' => ! $f['incluir'],
                        ])>
                            <td class="p-2"><input type="checkbox" wire:model="filas.{{ $i }}.incluir" wire:change="reanalizar"></td>
                            <td class="p-2 text-xs text-muted-foreground">{{ $f['ref'] }}</td>
                            <td class="p-2"><input class="w-56 rounded border px-1" wire:model="filas.{{ $i }}.nombre" wire:change="reanalizar"></td>
                            @if($f['accion'] === ImportRow::AUMENTAR)
                                <td class="p-2 text-xs" colspan="2">Aumento de stock</td>
                            @else
                                <td class="p-2"><input class="w-40 rounded border px-1" wire:model="filas.{{ $i }}.categoria" wire:change="reanalizar"></td>
                                <td class="p-2">
                                    <select class="rounded border px-1" wire:model="filas.{{ $i }}.unidad" wire:change="reanalizar">
                                        <option value="">(por defecto)</option>
                                        @foreach($unidades as $u)<option value="{{ $u->name }}">{{ $u->name }}</option>@endforeach
                                        @if($f['unidad'] && ! $unidades->contains('name', $f['unidad']))
                                            @php
                                                $reconocida = $unidades->firstWhere('id', $f['unit_id'] ?? null);
                                                $noExiste = collect($f['mensajes'])->contains(fn ($m) => str_starts_with($m, 'No hay una unidad'));
                                            @endphp
                                            <option value="{{ $f['unidad'] }}">{{ $f['unidad'].($reconocida ? ' → '.$reconocida->name : ($noExiste ? ' (no existe)' : '')) }}</option>
                                        @endif
                                    </select>
                                </td>
                            @endif
                            <td class="p-2"><input class="w-20 rounded border px-1" wire:model="filas.{{ $i }}.precio_compra" wire:change="reanalizar"></td>
                            <td class="p-2"><input class="w-20 rounded border px-1" wire:model="filas.{{ $i }}.precio_venta" wire:change="reanalizar"></td>
                            <td class="p-2">
                                @if($f['accion'] === ImportRow::AUMENTAR)
                                    <input class="w-16 rounded border px-1" wire:model="filas.{{ $i }}.incremento" wire:change="reanalizar">
                                @else
                                    <input class="w-16 rounded border px-1" wire:model="filas.{{ $i }}.stock" wire:change="reanalizar">
                                @endif
                            </td>
                            <td class="p-2">
                                @if($f['accion'] !== ImportRow::AUMENTAR)
                                    <input class="w-12 rounded border px-1" wire:model="filas.{{ $i }}.stock_minimo" wire:change="reanalizar">
                                @endif
                            </td>
                            <td class="p-2 text-xs">
                                @foreach($f['mensajes'] as $m)<div>{{ $m }}</div>@endforeach
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>

            <div class="flex flex-wrap gap-2">
                <x-secondary-button wire:click="empezarDeNuevo">Cambiar archivo</x-secondary-button>
                @if($hayErroresIncluidos)
                    <x-secondary-button wire:click="excluirConErrores">Excluir las filas con errores</x-secondary-button>
                @endif
                <x-primary-button wire:click="confirmar" wire:loading.attr="disabled" wire:target="confirmar"
                                  :disabled="$hayErroresIncluidos">
                    <span wire:loading.remove wire:target="confirmar">Confirmar importación</span>
                    <span wire:loading wire:target="confirmar">Importando…</span>
                </x-primary-button>
            </div>
        </div>
    @endif

    {{-- 3. Listo --}}
    @if($paso === 'listo')
        <div class="bg-card rounded-lg border p-6 space-y-3">
            <p class="font-medium">✅ Importación guardada.</p>
            <div class="flex gap-2">
                <a href="{{ route('products.index') }}"><x-primary-button type="button">Ver productos</x-primary-button></a>
                <x-secondary-button wire:click="empezarDeNuevo">Importar otro archivo</x-secondary-button>
            </div>
        </div>
    @endif

    {{-- Historial con deshacer --}}
    @if($lotes->isNotEmpty())
        <div class="bg-card rounded-lg border p-4">
            <h3 class="font-medium mb-2">Últimas importaciones</h3>
            <table class="min-w-full text-sm">
                @foreach($lotes as $l)
                    <tr class="border-t">
                        <td class="p-2">{{ $l->created_at->format('d/m/Y H:i') }}</td>
                        <td class="p-2">{{ $l->source_name }}</td>
                        <td class="p-2">{{ $l->user?->name }}</td>
                        <td class="p-2">{{ $l->summary['creados'] ?? 0 }} creados · {{ $l->summary['aumentos'] ?? 0 }} aumentos</td>
                        <td class="p-2">
                            @if($l->puedeDeshacerse())
                                <x-danger-button wire:click="deshacer({{ $l->id }})"
                                    wire:confirm="¿Deshacer esta importación? Se borran los productos creados y se revierten los aumentos.">
                                    Deshacer
                                </x-danger-button>
                            @else
                                <span class="text-muted-foreground">Deshecha {{ $l->undone_at?->format('d/m H:i') }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </table>
        </div>
    @endif
</div>
