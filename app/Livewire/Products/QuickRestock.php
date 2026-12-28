<?php

namespace App\Livewire\Products;

use App\Exceptions\PurchaseException;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\PurchaseService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Botón «+» de la lista de Productos: registra que llegó mercadería como una
 * compra nueva (ver PurchaseService::quickRestock).
 */
class QuickRestock extends Component
{
    #[Locked]
    public ?int $productId = null;
    #[Locked]
    public string $productName = '';
    #[Locked]
    public int $currentStock = 0;

    public $quantity = 1;
    /** Costo unitario en centavos. */
    public $unitCost = 0;
    public $supplierId = null;
    /** Precio de venta nuevo en centavos; null = no tocar el del producto. */
    public $sellingPrice = null;
    #[Locked]
    public int $baseSelling = 0;

    /** Cambia en cada apertura para re-inicializar el estado Alpine del panel. */
    #[Locked]
    public int $openSeq = 0;

    #[On('quick-restock')]
    public function open(int $product, PurchaseService $service): void
    {
        $this->authorizeRestock();

        $model = Product::findOrFail($product);

        $this->resetValidation();
        $this->productId = $model->id;
        $this->productName = $model->name;
        $this->currentStock = (int) $model->quantity;
        $this->quantity = 1;
        $this->unitCost = (int) $model->purchase_price;
        $this->baseSelling = (int) $model->selling_price;
        $this->sellingPrice = null;
        $this->supplierId = $service->defaultRestockSupplierId($model);
        $this->openSeq++;
        unset($this->suppliers);

        $this->dispatch('open-modal', name: 'quick-restock-modal');
    }

    public function save(PurchaseService $service): void
    {
        $this->authorizeRestock();

        $data = $this->validate([
            'productId'  => 'required|integer|exists:products,id',
            'quantity'   => 'required|integer|min:1|max:100000',
            'unitCost'   => 'required|integer|min:1',
            'supplierId' => 'required|integer|exists:suppliers,id,deleted_at,NULL',
            'sellingPrice' => 'nullable|integer|min:1',
        ], [
            'quantity.*'   => 'La cantidad debe ser un número entero entre 1 y 100.000.',
            'unitCost.*'   => 'El costo por unidad debe ser mayor a 0.',
            'supplierId.*' => 'Elige un proveedor.',
            'sellingPrice.*' => 'El precio de venta debe ser mayor a 0.',
        ]);

        $selling = $data['sellingPrice'] ?? null;
        // Cambiar el precio de venta es editar el producto: se exige en el servidor, no solo se oculta.
        abort_if($selling !== null && !$this->canEditPrice(), 403);
        $selling = ($selling !== null && (int) $selling !== $this->baseSelling) ? (int) $selling : null;

        try {
            $purchase = $service->quickRestock(
                Product::findOrFail($data['productId']),
                (int) $data['quantity'],
                (int) $data['unitCost'],
                (int) auth()->id(),
                (int) $data['supplierId'],
                $selling,
            );
        } catch (PurchaseException $e) {
            $this->dispatch('toast', message: $e->getMessage(), type: 'error');
            return;
        } catch (\Throwable $e) {
            report($e);
            $this->dispatch('toast', message: 'No se pudo registrar la reposición: ' . $e->getMessage(), type: 'error');
            return;
        }

        $newStock = (int) Product::whereKey($data['productId'])->value('quantity');

        $this->dispatch('close-modal', name: 'quick-restock-modal');
        $this->dispatch('pg:eventRefresh-product-table');
        $this->dispatch('toast', type: 'success', message: sprintf(
            '+%d %s · stock %d → %d · compra %s por %s',
            $data['quantity'],
            $this->productName,
            $this->currentStock,
            $newStock,
            $purchase->invoice_number,
            format_money($purchase->total),
        ) . ($selling !== null ? ' · venta ' . format_money($this->baseSelling) . ' → ' . format_money($selling) : ''));

        $this->productId = null;
    }

    #[Computed]
    public function suppliers()
    {
        return Supplier::orderBy('name')->get(['id', 'name']);
    }

    #[Computed]
    public function canEditPrice(): bool
    {
        return (bool) auth()->user()?->can('products.manage');
    }

    private function authorizeRestock(): void
    {
        abort_unless(auth()->user()?->can('purchases.manage'), 403);
    }

    public function render()
    {
        return view('livewire.products.quick-restock');
    }
}
