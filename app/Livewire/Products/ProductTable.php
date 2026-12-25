<?php

namespace App\Livewire\Products;

use App\Support\Ui\Tone;
use App\Models\Product;
use App\Services\ProductService;
use App\Exceptions\ProductException;
use Illuminate\Database\Eloquent\Builder;
use PowerComponents\LivewirePowerGrid\Button;
use PowerComponents\LivewirePowerGrid\Column;
use PowerComponents\LivewirePowerGrid\Facades\Filter;
use PowerComponents\LivewirePowerGrid\Facades\Rule;
use PowerComponents\LivewirePowerGrid\PowerGridFields;
use PowerComponents\LivewirePowerGrid\Facades\PowerGrid;
use PowerComponents\LivewirePowerGrid\Traits\WithExport;
use PowerComponents\LivewirePowerGrid\PowerGridComponent;
use PowerComponents\LivewirePowerGrid\Components\SetUp\Exportable;

final class ProductTable extends PowerGridComponent
{
    use WithExport;

    public string $tableName = 'product-table';
    public string $sortField = 'created_at';
    public string $sortDirection = 'desc';

    /** Toggle: solo productos sin precio de venta (selling_price <= 0). */
    public bool $onlyMissingPrice = false;
    /** Toggle: solo productos sin imágenes. */
    public bool $onlyMissingPhoto = false;

    /** Edición masiva de precios sobre las filas seleccionadas (checkbox). */
    public string $bulkTarget = 'selling';   // selling | purchase
    public string $bulkMode = 'set';          // set | inc_pct | dec_pct | inc_amt | dec_amt
    public $bulkValue = null;

    public function boot(): void
    {
        config(['livewire-powergrid.filter' => 'outside']);
    }

    public function setUp(): array
    {
        $this->showCheckBox();

        return [
            PowerGrid::exportable('product_export_' . now()->format('Y_m_d'))
                ->type(Exportable::TYPE_XLS, Exportable::TYPE_CSV),

            PowerGrid::header()
                ->showSearchInput()
                ->includeViewOnTop('livewire.products.product-table-toggles'),

            PowerGrid::footer()
                ->showPerPage(perPage: 10, perPageValues: [10, 25, 50, 100])
                ->showRecordCount(),
        ];
    }

    public function datasource(): Builder
    {
        $query = Product::query()
            ->with(['category', 'unit']);

        if ($this->onlyMissingPrice) {
            $query->where('selling_price', '<=', 0);
        }
        if ($this->onlyMissingPhoto) {
            $query->whereDoesntHave('images');
        }

        return $query;
    }

    public function fields(): PowerGridFields
    {
        return PowerGrid::fields()
            ->add('id')
            ->add('sku')
            ->add('name')
            ->add('name_formatted', function (Product $model) {
                return $model->is_active ? $model->name : '(DESCONTINUADO) ' . $model->name;
            })
            ->add('description')
            ->add('category_slug', fn(Product $model) => $model->category ? $model->category->slug : '-')
            ->add('category_name', fn(Product $model) => $model->category ? $model->category->name : '-')
            // El nombre ("Unidad", "Docena", "Kilogramo"), no el símbolo: "pza" o
            // "doc" no le dicen nada a quien mira la lista.
            ->add('unit_name', fn(Product $model) => $model->unit ? $model->unit->name : '-')
            ->add('purchase_price_formatted', fn(Product $model) => format_money($model->purchase_price))
            ->add('selling_price_formatted', fn(Product $model) => format_money($model->selling_price))
            ->add('margin_formatted', function(Product $model) {
                // Calculate margin
                $margin = $model->selling_price - $model->purchase_price;
                $percentage = $model->purchase_price > 0 ? ($margin / $model->purchase_price) * 100 : 0;

                // El color dice si el margen ayuda o no: verde gana, rojo pierde.
                $tone = $margin > 0 ? Tone::SUCCESS : ($margin < 0 ? Tone::DANGER : Tone::NEUTRAL);

                return '<span class="' . Tone::text($tone) . '">' . format_money($margin) . '</span>'
                    . ' <span class="text-xs text-muted-foreground">(' . round($percentage, 1) . '%)</span>';
            })
            ->add('quantity')
            // Cantidad + botón «+» (reponer). Va en esta columna y no en Acciones para no
            // ensanchar la fila en celular; el panel lo abre Products\QuickRestock.
            ->add('quantity_cell', function (Product $model) {
                $qty = '<span class="tabular-nums">' . (int) $model->quantity . '</span>';
                if (! $this->canRestock()) {
                    return $qty;
                }

                return '<div x-data class="flex items-center justify-center gap-1.5">' . $qty
                    . '<button type="button" x-on:click="$dispatch(\'quick-restock\', { product: ' . (int) $model->id . ' })"'
                    . ' title="Llegó mercadería: sumar stock" aria-label="Sumar stock de ' . e($model->name) . '"'
                    . ' class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-full border border-emerald-300 bg-emerald-50 text-lg font-bold leading-none text-emerald-700 hover:bg-emerald-100 active:scale-95 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300">+</button>'
                    . '</div>';
            })
            ->add('min_stock')
            ->add('locations_label', function (Product $model) {
                $stocks = $model->stocks()->with('location.warehouse')->where('quantity', '>', 0)->get();
                if ($stocks->isEmpty()) return '<span class="text-gray-400 text-xs">—</span>';
                if ($stocks->count() === 1) {
                    $loc = $stocks->first()->location;
                    return '<span class="text-xs">' . e($loc?->warehouse?->name) . ' › ' . e($loc?->name) . '</span>';
                }
                return '<span class="text-xs text-muted-foreground">' . $stocks->count() . ' ubicaciones</span>';
            })
            ->add('is_active_label', function(Product $model) {
                return $model->is_active
                    ? '<div class="flex items-center justify-center text-green-500"><svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="w-6 h-6"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" /></svg></div>'
                    : '<div class="flex items-center justify-center text-red-500"><svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="w-6 h-6"><path stroke-linecap="round" stroke-linejoin="round" d="m9.75 9.75 4.5 4.5m0-4.5-4.5 4.5M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" /></svg></div>';
            })
            ->add('is_active_export', fn(Product $model) => $model->is_active ? 'true' : 'false')
            ->add('created_at')
            ->add('created_at_formatted', fn(Product $model) => $model->created_at->format('d/m/Y H:i'));
    }

    public function columns(): array
    {
        return [
            Column::action('Accion'),

            Column::make('ID', 'id')
                ->hidden()
                ->visibleInExport(false),

            Column::make('SKU', 'sku')
                ->searchable()
                ->headerAttribute('hidden md:table-cell')
                ->bodyAttribute('hidden md:table-cell'),

            Column::make('Nombre', 'name_formatted', 'name')
                ->sortable()
                ->searchable()
                ->visibleInExport(false),

            Column::make('Nombre', 'name')
                ->hidden()
                ->visibleInExport(true),

            Column::make('Categoria', 'category_name', 'category_id')
                ->sortable()
                ->searchable()
                ->visibleInExport(false),

            Column::make('Categoria', 'category_slug', 'category_id')
                ->hidden()
                ->visibleInExport(true),

            Column::make('Se vende por', 'unit_name', 'unit_id')
                ->sortable()
                ->searchable(),

            Column::make('Precio compra', 'purchase_price_formatted', 'purchase_price')
                ->sortable()
                ->bodyAttribute('text-right'),

            Column::make('Precio venta', 'selling_price_formatted', 'selling_price')
                ->sortable()
                ->bodyAttribute('text-right'),

            Column::make('Margen', 'margin_formatted')
                ->headerAttribute('hidden md:table-cell')
                ->bodyAttribute('text-right hidden md:table-cell')
                ->visibleInExport(false),

            Column::make('Cantidad', 'quantity_cell', 'quantity')
                ->sortable()
                ->bodyAttribute('text-center')
                ->visibleInExport(false),

            Column::make('Cantidad', 'quantity')
                ->hidden()
                ->visibleInExport(true),

            Column::make('Ubicación', 'locations_label')
                ->headerAttribute('hidden md:table-cell')
                ->bodyAttribute('hidden md:table-cell')
                ->visibleInExport(false),

            Column::make('Stock minimo', 'min_stock')
                ->sortable()
                ->headerAttribute('hidden md:table-cell')
                ->bodyAttribute('text-center hidden md:table-cell'),

            Column::make('Estado', 'is_active_label', 'is_active')
                ->sortable()
                ->headerAttribute('text-center hidden md:table-cell')
                ->bodyAttribute('text-center hidden md:table-cell')
                ->visibleInExport(false),

            Column::make('Estado', 'is_active_export', 'is_active')
                ->hidden()
                ->visibleInExport(true),

            // Exports
            Column::make('Descripcion', 'description')
                ->hidden()
                ->visibleInExport(true),

            Column::make('Creado el', 'created_at_formatted', 'created_at')
                ->hidden()
                ->visibleInExport(true),
        ];
    }

    public function filters(): array
    {
        return [
            Filter::multiSelectAsync('category_name', 'category_id')
                ->url(route('ajax.categories.search'))
                ->method('POST')
                ->optionValue('value')
                ->optionLabel('text'),

            Filter::multiSelectAsync('unit_name', 'unit_id')
                ->url(route('ajax.units.search'))
                ->method('POST')
                ->optionValue('value')
                ->optionLabel('text'),

            Filter::multiSelect('is_active_label', 'is_active')
                ->dataSource(collect([
                    ['value' => 1, 'text' => 'Activo'],
                    ['value' => 0, 'text' => 'Inactivo'],
                ]))
                ->optionValue('value')
                ->optionLabel('text'),
        ];
    }

    public function actions(Product $row): array
    {
        $canManage = auth()->user()->can('products.manage');

        $actions = [
            Button::add('view')
                ->slot('<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="w-4 h-4"><path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 0 1 0-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178Z" /><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" /></svg>')
                ->class('border border-border bg-background text-foreground hover:bg-muted p-2 rounded-md flex items-center justify-center')
                ->dispatch('show-product', ['product' => $row->id])
                ->tooltip('Ver producto'),
        ];

        if ($canManage) {
            $actions[] = Button::add('edit')
                ->slot('<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="w-4 h-4"><path stroke-linecap="round" stroke-linejoin="round" d="m16.862 4.487 1.687-1.688a1.875 1.875 0 1 1 2.652 2.652L10.582 16.07a4.5 4.5 0 0 1-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 0 1 1.13-1.897l8.932-8.931Zm0 0L19.5 7.125M18 14v4.75A2.25 2.25 0 0 1 15.75 21H5.25A2.25 2.25 0 0 1 3 18.75V8.25A2.25 2.25 0 0 1 5.25 6H10" /></svg>')
                ->class('border border-border bg-background text-foreground hover:bg-muted p-2 rounded-md flex items-center justify-center')
                ->dispatch('edit-product', ['product' => $row->id])
                ->tooltip('Editar producto');

            $actions[] = Button::add('delete')
                ->slot('<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="w-4 h-4"><path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" /></svg>')
                ->class('border border-rose-200 text-rose-600 hover:bg-rose-50 dark:border-rose-900 dark:text-rose-400 dark:hover:bg-rose-950/40 p-2 rounded-md flex items-center justify-center')
                ->dispatch('open-delete-modal', [
                    'component' => 'products.product-table',
                    'method' => 'delete',
                    'params' => ['rowId' => $row->id],
                    'title' => 'Eliminar producto?',
                    'description' => "Seguro que deseas eliminar el producto '{$row->name}'? Esta accion no se puede deshacer.",
                ])
                ->tooltip('Eliminar producto');
        }

        return $actions;
    }

    private ?bool $canRestock = null;

    private function canRestock(): bool
    {
        return $this->canRestock ??= (bool) auth()->user()?->can('purchases.manage');
    }

    /**
     * Resalta en amarillo las filas de productos sin precio de venta,
     * para que el responsable vea cuáles faltan completar.
     */
    public function actionRules($row): array
    {
        return [
            Rule::rows()
                ->when(fn ($product) => (int) $product->selling_price <= 0)
                ->setAttribute('class', '!bg-amber-50 dark:!bg-amber-950/30'),
        ];
    }

    /**
     * Edición masiva de precios sobre los productos seleccionados (checkbox).
     * Modos: fijar exacto, subir/bajar por % o por monto. Precios en céntimos.
     */
    public function applyBulkPrice(): void
    {
        abort_if(! auth()->user()->can('products.manage'), 403);

        $ids = $this->checkboxValues;
        if (empty($ids)) {
            $this->dispatch('toast', message: 'Selecciona al menos un producto.', type: 'info');
            return;
        }

        $value = (float) $this->bulkValue;
        if ($value < 0) {
            $value = 0;
        }

        $field = $this->bulkTarget === 'purchase' ? 'purchase_price' : 'selling_price';

        $updated = 0;
        foreach (Product::whereIn('id', $ids)->get() as $product) {
            $current = (int) $product->{$field};

            $new = match ($this->bulkMode) {
                'inc_pct' => (int) round($current * (1 + $value / 100)),
                'dec_pct' => (int) round($current * (1 - $value / 100)),
                'inc_amt' => $current + (int) round($value * 100),
                'dec_amt' => $current - (int) round($value * 100),
                default   => (int) round($value * 100), // set
            };

            $product->{$field} = max(0, $new);
            $product->save();
            $updated++;
        }

        $this->checkboxValues = [];
        $this->checkboxAll = false;
        $this->bulkValue = null;

        $label = $field === 'purchase_price' ? 'compra' : 'venta';
        $this->dispatch('toast', message: "Precio de {$label} actualizado en {$updated} producto(s).", type: 'success');
        $this->dispatch('pg:eventRefresh-' . $this->tableName);
    }

    #[\Livewire\Attributes\On('delete')]
    public function delete($rowId, ProductService $service): void
    {
        abort_if(! auth()->user()->can('products.manage'), 403);

        $product = Product::find($rowId);

        if ($product) {
            try {
                $service->deleteProduct($product);
                $this->dispatch('toast', message: 'Producto eliminado correctamente.', type: 'success');
            } catch (\Exception $e) {
                $message = $e instanceof ProductException
                    ? $e->getMessage()
                    : 'No se pudo eliminar el producto: ' . $e->getMessage();

                $this->dispatch('toast', message: $message, type: 'error');
            }
        }
    }
}
