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
    private function purchasesOnlyUser(): User
    {
        $u = User::factory()->create();
        $u->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('purchases.manage', 'web'));

        return $u;
    }

    private function sellingAudits(Product $p)
    {
        return \App\Models\AuditLog::where('action', 'producto.precio_actualizado_por_compra')
            ->where('auditable_id', $p->id)->get()
            ->filter(fn ($a) => array_key_exists('selling_price', (array) $a->new_values));
    }

    public function test_venta_null_no_cambia_precio_de_venta_ni_audita(): void
    {
        $this->actingAs($this->admin);
        $p = $this->product(cost: 500);
        $p->update(['selling_price' => 2200]);

        Livewire::test(QuickRestock::class)
            ->call('open', $p->id)
            ->assertSet('sellingPrice', null)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(2200, $p->fresh()->selling_price);
        $this->assertNull(PurchaseItem::sole()->selling_price);
        $this->assertCount(0, $this->sellingAudits($p));
    }

    public function test_venta_nueva_actualiza_producto_item_y_audita_con_referencia(): void
    {
        $this->actingAs($this->admin);
        $p = $this->product(cost: 500);
        $p->update(['selling_price' => 2200]);

        Livewire::test(QuickRestock::class)
            ->call('open', $p->id)
            ->set('sellingPrice', 2500)
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('toast', fn ($name, $params) => ($params['type'] ?? null) === 'success'
                && str_contains($params['message'], 'venta ' . format_money(2200) . ' → ' . format_money(2500)));

        $this->assertSame(2500, $p->fresh()->selling_price);
        $this->assertSame(2500, PurchaseItem::sole()->selling_price);
        $audit = $this->sellingAudits($p)->sole();
        $this->assertSame(2200, (int) $audit->old_values['selling_price']);
        $this->assertSame(2500, (int) $audit->new_values['selling_price']);
        $this->assertMatchesRegularExpression('/^REP-\d{8}-0001$/', $audit->new_values['purchase_invoice']);
    }

    public function test_venta_invalida_da_error_y_no_crea_compra(): void
    {
        $this->actingAs($this->admin);
        $p = $this->product();

        foreach ([0, -5, 'abc'] as $bad) {
            Livewire::test(QuickRestock::class)
                ->call('open', $p->id)
                ->set('sellingPrice', $bad)
                ->call('save')
                ->assertHasErrors('sellingPrice');
        }
        $this->assertSame(0, Purchase::count());

        foreach ([0, -5] as $bad) {
            try {
                app(PurchaseService::class)->quickRestock($p, 1, 100, $this->admin->id, null, $bad);
                $this->fail('Debió rechazar venta ' . $bad);
            } catch (PurchaseException) {
            }
        }
        $this->assertSame(0, Purchase::count());
    }

    public function test_sin_permiso_de_productos_no_puede_cambiar_venta(): void
    {
        $p = $this->product(cost: 500);
        $p->update(['selling_price' => 2200]);
        $this->actingAs($this->purchasesOnlyUser());

        Livewire::test(QuickRestock::class)
            ->call('open', $p->id)
            ->assertDontSee('Cambiar venta')
            ->set('sellingPrice', 2500)
            ->call('save')
            ->assertForbidden();
        $this->assertSame(0, Purchase::count());
        $this->assertSame(2200, $p->fresh()->selling_price);

        Livewire::test(QuickRestock::class)->call('open', $p->id)->call('save')->assertHasNoErrors();
        $this->assertSame(1, Purchase::count());
    }

    public function test_enlace_de_venta_solo_con_permiso_de_productos(): void
    {
        $this->actingAs($this->admin);
        $p = $this->product(cost: 500);
        $p->update(['selling_price' => 2200]);
        Livewire::test(QuickRestock::class)->call('open', $p->id)->assertSee('Cambiar venta');

        $sin = $this->product(cost: 500);
        $sin->update(['selling_price' => 0]);
        Livewire::test(QuickRestock::class)->call('open', $sin->id)->assertSee('Poner venta');
    }

    public function test_venta_por_debajo_del_costo_se_guarda(): void
    {
        $this->actingAs($this->admin);
        $p = $this->product(cost: 500);

        Livewire::test(QuickRestock::class)
            ->call('open', $p->id)
            ->set('sellingPrice', 300)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(300, $p->fresh()->selling_price);
    }

    public function test_si_falla_la_compra_no_cambia_ningun_precio(): void
    {
        $p = $this->product(cost: 500);
        $p->update(['selling_price' => 2200]);

        // Falla al pagar, después de recibir y cambiar precios: todo debe deshacerse.
        $this->mock(\App\Services\FinanceTransactionService::class)
            ->shouldReceive('recordExpenseFromPurchase')->andThrow(new \RuntimeException('boom'));

        try {
            app(PurchaseService::class)->quickRestock($p, 3, 650, $this->admin->id, null, 2500);
            $this->fail('Debió fallar');
        } catch (\Throwable) {
        }

        $fresh = $p->fresh();
        $this->assertSame([2200, 500, 12], [$fresh->selling_price, $fresh->purchase_price, $fresh->quantity]);
        $this->assertSame(0, Purchase::count());
        $this->assertCount(0, $this->sellingAudits($p));
    }
}
