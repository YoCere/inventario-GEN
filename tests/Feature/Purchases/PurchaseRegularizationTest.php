<?php

namespace Tests\Feature\Purchases;

use App\Enums\PurchaseStatus;
use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\RegularizationReason;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Compra con fecha pasada = regularización (fecha de la factura del proveedor, Art. 51.I
 * RND 102100000011): permiso propio, motivo y misma ventana que las ventas.
 */
class PurchaseRegularizationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Supplier $supplier;
    private Product $product;
    private RegularizationReason $reason;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00', 'America/La_Paz')->utc());

        $this->seed([RolesAndPermissionsSeeder::class, SettingSeeder::class]);
        Setting::set('business_timezone', 'America/La_Paz');
        Setting::set('facturacion_activada', '0');
        AccountingPeriod::create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open']);

        $this->admin = User::factory()->admin()->create();
        $this->supplier = Supplier::factory()->create();
        $this->product = Product::factory()->create();
        $this->reason = RegularizationReason::where('name', 'Factura del proveedor llegó después')->firstOrFail();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow(null);
        parent::tearDown();
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'supplier_id' => $this->supplier->id,
            'purchase_date' => '2026-12-10',
            'regularization_reason_id' => $this->reason->id,
            'regularization_note' => 'Factura F-77',
            'items' => [['product_id' => $this->product->id, 'quantity' => 2, 'unit_price' => 5000, 'selling_price' => null]],
        ], $overrides);
    }

    public function test_compra_con_fecha_pasada_queda_regularizada_y_auditada(): void
    {
        $this->actingAs($this->admin)->post(route('purchases.store'), $this->payload())
            ->assertSessionHasNoErrors()->assertRedirect()->assertSessionMissing("error");

        $purchase = Purchase::firstOrFail();
        $this->assertSame('2026-12-10', $purchase->purchase_date->toDateString());
        $this->assertSame($this->reason->id, $purchase->regularization_reason_id);
        $this->assertSame('Factura F-77', $purchase->regularization_note);

        $audit = AuditLog::where('action', 'compra.regularizada')->firstOrFail();
        $this->assertSame($purchase->id, $audit->auditable_id);
        $this->assertSame('2026-12-10', $audit->new_values['fecha_operacion']);
        $this->assertSame('Factura del proveedor llegó después', $audit->new_values['motivo']);
    }

    public function test_compra_con_fecha_de_hoy_no_pide_motivo(): void
    {
        $this->actingAs($this->admin)->post(route('purchases.store'), $this->payload([
            'purchase_date' => '2026-12-15', 'regularization_reason_id' => null, 'regularization_note' => null,
        ]))->assertSessionHasNoErrors();

        $purchase = Purchase::firstOrFail();
        $this->assertNull($purchase->regularization_reason_id);
        $this->assertSame(0, AuditLog::where('action', 'compra.regularizada')->count());
    }

    public function test_fecha_pasada_sin_motivo_rechazada(): void
    {
        $this->actingAs($this->admin)->post(route('purchases.store'), $this->payload(['regularization_reason_id' => null]))
            ->assertSessionHasErrors('regularization_reason_id');

        $this->assertSame(0, Purchase::count());
    }

    public function test_motivo_nuevo_en_linea(): void
    {
        $this->actingAs($this->admin)->post(route('purchases.store'), $this->payload([
            'regularization_reason_id' => null, 'regularization_reason_new' => 'Compra en feria',
        ]))->assertSessionHasNoErrors();

        $this->assertSame('Compra en feria', Purchase::firstOrFail()->regularizationReason->name);
    }

    public function test_fecha_futura_rechazada(): void
    {
        $this->actingAs($this->admin)->post(route('purchases.store'), $this->payload(['purchase_date' => '2026-12-16']))
            ->assertSessionHasErrors('purchase_date');

        $this->assertSame(0, Purchase::count());
    }

    public function test_staff_no_puede_cargar_compra_con_fecha_pasada(): void
    {
        $staff = User::factory()->staff()->create();
        $staff->givePermissionTo('purchases.manage');

        $this->actingAs($staff)->post(route('purchases.store'), $this->payload())->assertForbidden();

        $this->assertSame(0, Purchase::count());
    }

    public function test_ventana_del_dia_10_con_facturacion(): void
    {
        Setting::set('facturacion_activada', '1');
        Carbon::setTestNow(Carbon::parse('2027-01-11 12:00', 'America/La_Paz')->utc());
        AccountingPeriod::create(['name' => '2027', 'start_date' => '2027-01-01', 'end_date' => '2027-12-31', 'status' => 'open']);

        $this->actingAs($this->admin)->post(route('purchases.store'), $this->payload(['purchase_date' => '2026-12-31']))
            ->assertSessionHasErrors(['purchase_date' => 'El registro de diciembre 2026 ya cerró (día 10). Consulta a tu contador: requiere rectificación (Art. 48 RND 102100000011).']);

        $this->assertSame(0, Purchase::count());
    }

    public function test_periodo_cerrado_rechazado(): void
    {
        AccountingPeriod::query()->update(['status' => 'closed']);

        $this->actingAs($this->admin)->post(route('purchases.store'), $this->payload())
            ->assertSessionHasErrors(['purchase_date' => 'El período contable 2026 está cerrado. Pide al contador reabrirlo o elige otra fecha.']);
    }

    public function test_editar_sin_cambiar_la_fecha_no_exige_regularizar(): void
    {
        $purchase = Purchase::create([
            'supplier_id' => $this->supplier->id, 'purchase_date' => '2026-11-20',
            'status' => PurchaseStatus::DRAFT, 'created_by' => $this->admin->id, 'total' => 0,
        ]);
        $staff = User::factory()->staff()->create();
        $staff->givePermissionTo('purchases.manage');

        $this->actingAs($staff)->put(route('purchases.update', $purchase), $this->payload([
            'purchase_date' => '2026-11-20', 'regularization_reason_id' => null, 'notes' => 'cambio',
        ]))->assertSessionHasNoErrors();

        $this->assertSame('cambio', $purchase->fresh()->notes);
    }

    public function test_editar_moviendo_la_fecha_al_pasado_es_regularizar(): void
    {
        $purchase = Purchase::create([
            'supplier_id' => $this->supplier->id, 'purchase_date' => '2026-12-15',
            'status' => PurchaseStatus::DRAFT, 'created_by' => $this->admin->id, 'total' => 0,
        ]);
        $staff = User::factory()->staff()->create();
        $staff->givePermissionTo('purchases.manage');

        $this->actingAs($staff)->put(route('purchases.update', $purchase), $this->payload())->assertForbidden();

        $this->actingAs($this->admin)->put(route('purchases.update', $purchase), $this->payload())->assertSessionHasNoErrors();
        $this->assertSame($this->reason->id, $purchase->fresh()->regularization_reason_id);
        $this->assertSame(1, AuditLog::where('action', 'compra.regularizada')->count());
    }

    public function test_detalle_y_listado_muestran_la_marca(): void
    {
        $this->actingAs($this->admin)->post(route('purchases.store'), $this->payload())->assertSessionHasNoErrors();
        $purchase = Purchase::firstOrFail();

        $this->actingAs($this->admin)->get(route('purchases.show', $purchase))
            ->assertOk()
            ->assertSee('Regularizada el 15/12/2026')
            ->assertSee('ocurrió el 10/12/2026');

        \Livewire\Livewire::actingAs($this->admin)->test(\App\Livewire\Purchases\PurchaseTable::class)
            ->assertOk()
            ->assertSee('Regularizada');

        $this->actingAs($this->admin)->get(route('purchases.create'))->assertOk()->assertSee('Factura del proveedor llegó después');
    }
}
