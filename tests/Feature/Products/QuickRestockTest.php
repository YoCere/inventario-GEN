<?php

namespace Tests\Feature\Products;

use App\Enums\JournalEntryStatus;
use App\Enums\PurchaseStatus;
use App\Exceptions\PurchaseException;
use App\Livewire\Products\ProductTable;
use App\Livewire\Products\QuickRestock;
use App\Models\JournalEntry;
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Supplier;
use App\Models\User;
use App\Services\KardexService;
use App\Services\PurchaseService;
use App\Support\BusinessTime;
use Database\Seeders\AccountingPeriodSeeder;
use Database\Seeders\ChartOfAccountSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class QuickRestockTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([AccountingPeriodSeeder::class, ChartOfAccountSeeder::class, SettingSeeder::class]);
        $this->admin = User::factory()->admin()->create();
    }

    private function product(int $stock = 12, int $cost = 500): Product
    {
        $p = Product::factory()->create(['quantity' => $stock, 'purchase_price' => $cost]);
        ProductStock::create(['product_id' => $p->id, 'location_id' => Location::default()->id, 'quantity' => $stock]);

        return $p;
    }

    public function test_reposicion_crea_compra_auditable_con_stock_kardex_y_asiento(): void
    {
        $this->actingAs($this->admin);
        $p = $this->product(12, 500);

        Livewire::test(QuickRestock::class)
            ->call('open', $p->id)
            ->set('quantity', 10)
            ->set('unitCost', 650)
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('pg:eventRefresh-product-table')
            ->assertDispatched('toast', type: 'success');

        $this->assertSame(22, $p->fresh()->quantity);
        $this->assertSame(650, $p->fresh()->purchase_price, 'respeta la actualización del costo como una compra normal');

        $purchase = Purchase::sole();
        $this->assertSame(PurchaseStatus::PAID, $purchase->status);
        $this->assertSame(BusinessTime::todayString(), $purchase->purchase_date->toDateString());
        $this->assertMatchesRegularExpression('/^REP-\d{8}-0001$/', $purchase->invoice_number);
        $this->assertSame(PurchaseService::RESTOCK_NOTE, $purchase->notes);
        $this->assertSame($this->admin->id, $purchase->created_by);
        $this->assertSame(6500, $purchase->total);
        $this->assertSame('cash', $purchase->payment_method);
        $this->assertSame(10, $purchase->items()->sole()->quantity);

        // Kardex: la entrada aparece con la referencia de la compra
        $k = app(KardexService::class)->build($p->id, BusinessTime::todayString(), BusinessTime::todayString());
        $this->assertSame(10, $k['totals']['entry_qty']);
        $this->assertSame($purchase->invoice_number, collect($k['rows'])->last()['reference']);

        // Asiento posteado y cuadrado
        $entry = JournalEntry::where('source_type', Purchase::class)->where('source_id', $purchase->id)->sole();
        $this->assertSame(JournalEntryStatus::Posted, $entry->status);
        $this->assertSame(6500, (int) $entry->lines->sum('debit_amount'));
        $this->assertSame(6500, (int) $entry->lines->sum('credit_amount'));
    }

    public function test_referencias_correlativas_y_cancelar_revierte_todo(): void
    {
        $p = $this->product(5);
        $service = app(PurchaseService::class);

        $a = $service->quickRestock($p, 2, 100, $this->admin->id);
        $b = $service->quickRestock($p, 3, 100, $this->admin->id);
        $this->assertStringEndsWith('-0001', $a->invoice_number);
        $this->assertStringEndsWith('-0002', $b->invoice_number);
        $this->assertSame(10, $p->fresh()->quantity);

        $this->actingAs($this->admin);
        $service->cancelPurchase($b);
        $this->assertSame(7, $p->fresh()->quantity);
        $original = JournalEntry::where('source_type', Purchase::class)->where('source_id', $b->id)->whereNull('reversed_entry_id')->sole();
        $this->assertTrue(JournalEntry::where('reversed_entry_id', $original->id)->exists(), 'cancelar revierte el asiento');
    }

    public function test_precio_de_compra_es_opcional_y_se_abre_si_el_producto_no_tiene(): void
    {
        $this->actingAs($this->admin);

        $conPrecio = Livewire::test(QuickRestock::class)->call('open', $this->product(cost: 1250)->id);
        $conPrecio->assertSet('unitCost', 1250)
            ->assertSee('¿Cambió? Editar')
            ->assertSeeHtml('editingCost: false');

        Livewire::test(QuickRestock::class)->call('open', $this->product(cost: 0)->id)
            ->assertSeeHtml('editingCost: true')
            ->assertSee('Este producto aún no tiene precio de compra.');

        // Sin tocar el precio se compra al anterior.
        $conPrecio->set('quantity', 2)->call('save')->assertHasNoErrors();
        $this->assertSame(2500, Purchase::latest('id')->first()->total);
    }

    public function test_sin_permiso_de_compras_recibe_403(): void
    {
        $p = $this->product();
        $this->actingAs(User::factory()->staff()->create());

        Livewire::test(QuickRestock::class)->call('open', $p->id)->assertForbidden();
        Livewire::test(QuickRestock::class)->call('save')->assertForbidden();

        $this->assertSame(0, Purchase::count());
    }

    public function test_valida_cantidad_y_costo_en_servidor(): void
    {
        $this->actingAs($this->admin);
        $p = $this->product();

        foreach ([0, 100001, 'abc', 1.5] as $bad) {
            Livewire::test(QuickRestock::class)
                ->call('open', $p->id)
                ->set('quantity', $bad)
                ->call('save')
                ->assertHasErrors('quantity');
        }

        foreach ([-1, 0] as $badCost) {
            Livewire::test(QuickRestock::class)
                ->call('open', $p->id)
                ->set('unitCost', $badCost)
                ->call('save')
                ->assertHasErrors('unitCost');
        }

        $this->assertSame(0, Purchase::count());

        $this->expectException(PurchaseException::class);
        app(PurchaseService::class)->quickRestock($p, 0, 100, $this->admin->id);
    }

    public function test_proveedor_por_defecto_es_el_ultimo_usado(): void
    {
        $this->actingAs($this->admin);
        $p = $this->product();
        $viejo = Supplier::factory()->create();
        $ultimo = Supplier::factory()->create();

        foreach ([$viejo, $ultimo] as $i => $s) {
            $purchase = Purchase::create([
                'invoice_number' => 'F-' . $i, 'supplier_id' => $s->id, 'purchase_date' => now(),
                'status' => PurchaseStatus::RECEIVED, 'created_by' => $this->admin->id, 'total' => 100,
            ]);
            PurchaseItem::create(['purchase_id' => $purchase->id, 'product_id' => $p->id, 'quantity' => 1, 'unit_price' => 100, 'subtotal' => 100]);
        }

        Livewire::test(QuickRestock::class)
            ->call('open', $p->id)
            ->assertSet('supplierId', $ultimo->id)
            ->assertSet('unitCost', 500)
            ->assertSet('quantity', 1);
    }

    public function test_producto_nunca_comprado_usa_proveedor_general_una_sola_vez(): void
    {
        $p = $this->product();
        $q = $this->product();
        $service = app(PurchaseService::class);

        $service->quickRestock($p, 1, 100, $this->admin->id);
        $service->quickRestock($q, 1, 100, $this->admin->id);

        $this->assertSame(1, Supplier::where('name', PurchaseService::GENERIC_SUPPLIER)->count());
        $this->assertSame(
            [PurchaseService::GENERIC_SUPPLIER],
            Purchase::with('supplier')->get()->pluck('supplier.name')->unique()->values()->all()
        );
    }

    public function test_proveedor_elegido_se_respeta(): void
    {
        $this->actingAs($this->admin);
        $p = $this->product();
        $s = Supplier::factory()->create();

        Livewire::test(QuickRestock::class)
            ->call('open', $p->id)
            ->set('supplierId', $s->id)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame($s->id, Purchase::sole()->supplier_id);
    }

    public function test_flujo_normal_sigue_exigiendo_factura_y_comprobante(): void
    {
        $p = $this->product();
        $purchase = Purchase::create([
            'invoice_number' => null, 'supplier_id' => Supplier::factory()->create()->id, 'purchase_date' => now(),
            'status' => PurchaseStatus::ORDERED, 'created_by' => $this->admin->id, 'total' => 100,
        ]);
        PurchaseItem::create(['purchase_id' => $purchase->id, 'product_id' => $p->id, 'quantity' => 1, 'unit_price' => 100, 'subtotal' => 100]);
        $service = app(PurchaseService::class);

        try {
            $service->markAsReceived($purchase);
            $this->fail('Debió exigir número de factura');
        } catch (PurchaseException $e) {
            $this->assertStringContainsString('factura', $e->getMessage());
        }

        $purchase->update(['invoice_number' => 'F-1']);
        try {
            $service->markAsReceived($purchase->fresh());
            $this->fail('Debió exigir comprobante');
        } catch (PurchaseException $e) {
            $this->assertStringContainsString('Comprobante', $e->getMessage());
        }

        $this->assertSame(12, $p->fresh()->quantity);
        $this->assertSame(PurchaseStatus::ORDERED, $purchase->fresh()->status);

        // Con todo, el flujo normal sigue recibiendo igual que antes
        $purchase->update(['proof_image' => 'proofs/x.png']);
        $service->markAsReceived($purchase->fresh());
        $this->assertSame(13, $p->fresh()->quantity);
        $this->assertSame(PurchaseStatus::RECEIVED, $purchase->fresh()->status);
    }

    public function test_tabla_muestra_boton_mas_solo_con_permiso(): void
    {
        $this->product();

        $this->actingAs($this->admin);
        Livewire::test(ProductTable::class)->assertOk()->assertSeeHtml("quick-restock");

        $this->actingAs(User::factory()->staff()->create());
        Livewire::test(ProductTable::class)->assertOk()->assertDontSeeHtml("quick-restock");
    }
}
