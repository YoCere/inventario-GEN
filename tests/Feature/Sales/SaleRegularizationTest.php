<?php

namespace Tests\Feature\Sales;

use App\Jobs\SendTelegramMessage;
use App\Models\AccountingPeriod;
use App\Models\ActivityTiming;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\RegularizationReason;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\DashboardStatsService;
use App\Services\SaleService;
use App\Support\BusinessTime;
use Database\Seeders\ChartOfAccountSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/**
 * Regularizar = registrar HOY una venta que ocurrió antes (RND 102100000011).
 * Fecha de operación para caja/asiento/reportes; created_at = registro real; nunca factura.
 */
class SaleRegularizationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Product $product;
    private RegularizationReason $reason;

    protected function setUp(): void
    {
        parent::setUp();

        // 2026-12-15 16:00 UTC = 12:00 en La Paz.
        $this->travelToLocal('2026-12-15 12:00');

        $this->seed([RolesAndPermissionsSeeder::class, ChartOfAccountSeeder::class, SettingSeeder::class]);
        Setting::set('business_timezone', 'America/La_Paz');
        Setting::set('facturacion_activada', '0');

        foreach ([2026, 2027] as $year) {
            AccountingPeriod::create([
                'name' => (string) $year, 'start_date' => "{$year}-01-01", 'end_date' => "{$year}-12-31", 'status' => 'open',
            ]);
        }

        $this->admin = User::factory()->admin()->create();

        $warehouse = Warehouse::create(['name' => 'Almacén', 'code' => 'ALM']);
        $location = Location::create(['name' => 'Estante', 'code' => 'EST', 'warehouse_id' => $warehouse->id]);
        $this->product = Product::factory()->create(['selling_price' => 10000, 'purchase_price' => 6000, 'quantity' => 0]);
        ProductStock::create(['product_id' => $this->product->id, 'location_id' => $location->id, 'quantity' => 50]);
        $this->product->update(['quantity' => 50]);

        $this->reason = RegularizationReason::where('name', 'No se registró a tiempo')->firstOrFail();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow(null);
        parent::tearDown();
    }

    private function travelToLocal(string $local): void
    {
        Carbon::setTestNow(Carbon::parse($local, 'America/La_Paz')->utc());
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'regularizar' => 1,
            'operation_date' => '2026-12-10',
            'operation_time' => '18:30',
            'regularization_reason_id' => $this->reason->id,
            'regularization_note' => 'Se olvidó cargar',
            'payment_method' => 'cash',
            'status' => 'completed',
            'cash_received' => 30000,
            'global_discount' => 0,
            'items' => [['product_id' => $this->product->id, 'quantity' => 3, 'unit_price' => 10000, 'discount' => 0]],
        ], $overrides);
    }

    private function regularize(array $overrides = [], ?User $user = null)
    {
        return $this->actingAs($user ?? $this->admin)->postJson(route('sales.store'), $this->payload($overrides));
    }

    // ── Camino feliz ─────────────────────────────────────────────────────────

    public function test_regulariza_con_fecha_de_operacion_y_registro_de_hoy(): void
    {
        $this->regularize()->assertCreated();

        $sale = Sale::firstOrFail();
        $this->assertSame('2026-12-10 18:30:00', $sale->sale_date->toDateTimeString());
        $this->assertSame('2026-12-15 16:00:00', $sale->created_at->toDateTimeString());
        $this->assertSame('regularizacion', $sale->source);
        $this->assertSame($this->reason->id, $sale->regularization_reason_id);
        $this->assertSame('Se olvidó cargar', $sale->regularization_note);
        $this->assertFalse((bool) $sale->wants_invoice);
        $this->assertSame(47, $this->product->fresh()->quantity);

        $this->assertDatabaseHas('journal_entries', [
            'source_type' => Sale::class, 'source_id' => $sale->id, 'entry_date' => '2026-12-10 00:00:00',
        ]);
        $this->assertDatabaseHas('finance_transactions', [
            'reference_type' => Sale::class, 'reference_id' => $sale->id, 'transaction_date' => '2026-12-10 00:00:00',
        ]);

        $audit = AuditLog::where('action', 'venta.regularizada')->firstOrFail();
        $this->assertSame($sale->id, $audit->auditable_id);
        $this->assertSame('2026-12-10 18:30:00', $audit->new_values['fecha_operacion']);
        $this->assertSame('2026-12-15 12:00:00', $audit->new_values['fecha_registro']);
        $this->assertSame('No se registró a tiempo', $audit->new_values['motivo']);
        $this->assertSame('Se olvidó cargar', $audit->new_values['nota']);

        // El tiempo de cobro mide atención al cliente: una venta cargada días después no es eso.
        $this->assertSame(0, ActivityTiming::count());
    }

    public function test_sin_hora_queda_a_las_doce(): void
    {
        $this->regularize(['operation_time' => null])->assertCreated();

        $this->assertSame('2026-12-10 12:00:00', Sale::firstOrFail()->sale_date->toDateTimeString());
    }

    public function test_hoy_sin_hora_antes_del_mediodia_no_queda_en_el_futuro(): void
    {
        $this->travelToLocal('2026-12-15 09:00');

        $this->regularize(['operation_date' => '2026-12-15', 'operation_time' => null])->assertCreated();

        $this->assertSame('2026-12-15 09:00:00', Sale::firstOrFail()->sale_date->toDateTimeString());
    }

    public function test_motivo_nuevo_se_crea_y_el_duplicado_normalizado_se_reutiliza(): void
    {
        $before = RegularizationReason::count();

        $this->regularize([
            'regularization_reason_id' => null,
            'regularization_reason_new' => '  NO se registro   a TIEMPO ',
        ])->assertCreated();

        $this->assertSame($before, RegularizationReason::count());
        $this->assertSame($this->reason->id, Sale::firstOrFail()->regularization_reason_id);

        $this->regularize([
            'regularization_reason_id' => null,
            'regularization_reason_new' => 'Feria del domingo',
        ])->assertCreated();

        $this->assertSame($before + 1, RegularizationReason::count());
        $this->assertSame($this->admin->id, RegularizationReason::where('name', 'Feria del domingo')->value('created_by'));
    }

    public function test_motivo_obligatorio(): void
    {
        $this->regularize(['regularization_reason_id' => null])
            ->assertStatus(422)->assertJsonValidationErrors('regularization_reason_id');

        $this->assertSame(0, Sale::count());
    }

    public function test_nunca_pide_factura_aunque_la_facturacion_este_activa(): void
    {
        Setting::set('facturacion_activada', '1');
        $customer = Customer::factory()->create(['doc_type' => '4', 'doc_number' => '1234567']);

        $this->regularize(['customer_id' => $customer->id, 'wants_invoice' => 1])->assertCreated();

        $this->assertFalse((bool) Sale::firstOrFail()->wants_invoice);
    }

    public function test_una_venta_pasada_nunca_queda_como_pedido_pendiente(): void
    {
        $this->regularize(['status' => 'pending'])->assertCreated();

        $this->assertSame('completed', Sale::firstOrFail()->status->value);
    }

    // ── Reglas de fecha ──────────────────────────────────────────────────────

    public function test_fecha_futura_rechazada(): void
    {
        $this->regularize(['operation_date' => '2026-12-16'])->assertStatus(422)->assertJsonValidationErrors('operation_date');
        $this->regularize(['operation_date' => '2026-12-15', 'operation_time' => '13:00'])->assertStatus(422);

        $this->assertSame(0, Sale::count());
        $this->assertSame(50, $this->product->fresh()->quantity);
    }

    public function test_con_facturacion_el_mes_anterior_se_puede_hasta_el_dia_10(): void
    {
        Setting::set('facturacion_activada', '1');

        $this->travelToLocal('2027-01-10 12:00');
        $this->regularize(['operation_date' => '2026-12-31'])->assertCreated();

        $this->travelToLocal('2027-01-11 12:00');
        $this->regularize(['operation_date' => '2026-12-31'])
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'El registro de diciembre 2026 ya cerró (día 10). Consulta a tu contador: requiere rectificación (Art. 48 RND 102100000011).']);

        // El 11 el mes actual sigue abierto.
        $this->regularize(['operation_date' => '2027-01-02'])->assertCreated();

        $this->assertSame(2, Sale::count());
    }

    public function test_con_facturacion_dos_meses_atras_nunca(): void
    {
        Setting::set('facturacion_activada', '1');
        $this->travelToLocal('2027-01-05 12:00');

        $this->regularize(['operation_date' => '2026-11-30'])->assertStatus(422)->assertJsonValidationErrors('operation_date');
    }

    public function test_sin_facturacion_solo_manda_el_periodo_abierto(): void
    {
        $this->travelToLocal('2027-01-20 12:00');

        $this->regularize(['operation_date' => '2026-11-30'])->assertCreated();

        $this->assertSame('2026-11-30', Sale::firstOrFail()->sale_date->toDateString());
    }

    public function test_periodo_cerrado_rechaza_sin_efectos(): void
    {
        AccountingPeriod::where('name', '2026')->update(['status' => 'closed']);
        AccountingPeriod::create(['name' => 'Dic tarde', 'start_date' => '2026-12-14', 'end_date' => '2026-12-31', 'status' => 'open']);
        AccountingPeriod::where('name', '2026')->update(['end_date' => '2026-12-13']);

        $this->regularize()
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'El período contable 2026 está cerrado. Pide al contador reabrirlo o elige otra fecha.']);

        $this->assertSame(0, Sale::count());
        $this->assertSame(50, $this->product->fresh()->quantity);
        $this->assertDatabaseCount('journal_entries', 0);
        // Validar no cierra ni crea períodos.
        $this->assertSame(3, AccountingPeriod::count());
    }

    public function test_bordes_de_la_ventana_al_cambiar_de_anio(): void
    {
        Setting::set('facturacion_activada', '1');

        $this->travelToLocal('2027-01-01 00:30');
        $this->assertSame('2026-12-01', \App\Support\RegularizationWindow::earliestDate()->toDateString());

        $this->travelToLocal('2027-01-11 00:00');
        $this->assertSame('2027-01-01', \App\Support\RegularizationWindow::earliestDate()->toDateString());

        // 2027-01-11 03:00 UTC sigue siendo el 10 en La Paz: todavía vale diciembre.
        Carbon::setTestNow(Carbon::parse('2027-01-11 03:00:00', 'UTC'));
        $this->assertSame('2026-12-01', \App\Support\RegularizationWindow::earliestDate()->toDateString());

        Setting::set('facturacion_activada', '0');
        $this->assertNull(\App\Support\RegularizationWindow::earliestDate());
    }

    // ── Permisos y POS normal ────────────────────────────────────────────────

    public function test_staff_no_puede_regularizar(): void
    {
        $staff = User::factory()->staff()->create();

        $this->actingAs($staff)->get(route('sales.create', ['regularizar' => 1]))->assertForbidden();
        $this->regularize([], $staff)->assertForbidden();

        $this->assertSame(0, Sale::count());
    }

    public function test_pantalla_de_regularizar_para_admin(): void
    {
        $this->actingAs($this->admin)->get(route('sales.create', ['regularizar' => 1]))
            ->assertOk()
            ->assertSee('¿Cuándo fue la venta?')
            ->assertSee('Art. 32 RND 102100000011')
            ->assertSee('No se registró a tiempo');

        $this->actingAs($this->admin)->get(route('sales.index'))->assertSee('Regularizar venta');
        $this->actingAs(User::factory()->staff()->create())->get(route('sales.index'))->assertDontSee('Regularizar venta');
    }

    public function test_pos_normal_ignora_sale_date_del_cliente(): void
    {
        $this->actingAs($this->admin)->postJson(route('sales.store'), [
            'sale_date' => '2026-12-01 10:00:00',
            'payment_method' => 'cash',
            'cash_received' => 10000,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 10000, 'discount' => 0]],
        ])->assertCreated();

        $sale = Sale::firstOrFail();
        $this->assertSame('2026-12-15 12:00:00', $sale->sale_date->toDateTimeString());
        $this->assertSame('pos', $sale->source);
        $this->assertNull($sale->regularization_reason_id);
    }

    // ── Cancelación y reportes ───────────────────────────────────────────────

    public function test_cancelar_venta_regularizada_revierte_stock_y_asiento(): void
    {
        $this->regularize()->assertCreated();
        $sale = Sale::firstOrFail();

        app(SaleService::class)->cancelSale($sale, 'error');

        $this->assertSame(50, $this->product->fresh()->quantity);
        $this->assertDatabaseHas('journal_entries', ['source_type' => Sale::class, 'source_id' => $sale->id, 'status' => 'reversed']);
    }

    public function test_resumen_diario_cuenta_la_venta_en_el_dia_de_operacion(): void
    {
        Bus::fake();
        Setting::set('telegram_enabled', '1');
        Setting::set('telegram_notify_daily', '1');
        Setting::set('telegram_admin_chat_id', '123');

        $this->regularize()->assertCreated();

        // Hoy (día de registro) no hubo ventas.
        $this->artisan('telegram:daily-summary')->assertSuccessful();
        Bus::assertDispatched(SendTelegramMessage::class, fn ($job) => str_contains($this->jobText($job), 'Ventas: 0'));

        // El día de la operación sí.
        $this->travelToLocal('2026-12-10 21:00');
        $this->artisan('telegram:daily-summary')->assertSuccessful();
        Bus::assertDispatched(SendTelegramMessage::class, fn ($job) => str_contains($this->jobText($job), 'Ventas: 1 (300.00)'));
    }

    private function jobText(SendTelegramMessage $job): string
    {
        foreach ((new \ReflectionObject($job))->getProperties() as $prop) {
            $value = $prop->getValue($job);
            if (is_string($value) && str_contains($value, 'Resumen')) {
                return $value;
            }
        }

        return '';
    }

    public function test_bot_ventas_del_dia_usa_la_fecha_de_operacion(): void
    {
        $sent = [];
        $telegram = \Mockery::mock(\App\Services\Messaging\TelegramService::class);
        $telegram->shouldReceive('sendMessage')->andReturnUsing(function ($chatId, $msg) use (&$sent) {
            $sent[] = $msg; return [];
        });
        $this->app->instance(\App\Services\Messaging\TelegramService::class, $telegram);

        $this->regularize()->assertCreated();

        $handler = app(\App\Services\Telegram\BotHandler::class);
        $cmd = new \ReflectionMethod($handler, 'cmdSales');

        $cmd->invoke($handler, '1');
        $this->assertStringContainsString('Transacciones: 0', end($sent));

        $this->travelToLocal('2026-12-10 20:00');
        $cmd->invoke($handler, '1');
        $this->assertStringContainsString('Transacciones: 1', end($sent));
    }

    public function test_inicio_muestra_la_venta_regularizada_aunque_el_rango_pasado_este_en_cache(): void
    {
        $stats = app(DashboardStatsService::class);
        [$start, $end] = [BusinessTime::startOfDay('2026-12-10'), BusinessTime::endOfDay('2026-12-10')];

        $this->assertSame(0, (int) $stats->getSalesStats($start, $end, 'custom')['count']);

        $this->regularize()->assertCreated();

        $this->assertSame(1, (int) $stats->getSalesStats($start, $end, 'custom')['count']);
    }

    public function test_detalle_y_recibo_muestran_la_marca(): void
    {
        $this->regularize()->assertCreated();
        $sale = Sale::firstOrFail();

        foreach (['sales.show', 'sales.print'] as $route) {
            $this->actingAs($this->admin)->get(route($route, $sale))
                ->assertOk()
                ->assertSee('Regularizada el 15/12/2026')
                ->assertSee('ocurrió el 10/12/2026')
                ->assertSee('No se registró a tiempo');
        }
    }

    public function test_listado_muestra_badge_regularizada(): void
    {
        $this->regularize()->assertCreated();

        \Livewire\Livewire::actingAs($this->admin)->test(\App\Livewire\Sales\SalesTable::class)
            ->assertOk()
            ->assertSee('Regularizada');
    }

    // ── Migraciones ──────────────────────────────────────────────────────────

    public function test_migraciones_de_permisos_y_motivos_son_idempotentes(): void
    {
        foreach (['2026_12_28_100000_create_regularization_reasons_table', '2026_12_28_100200_add_regularize_permissions'] as $file) {
            $migration = require database_path("migrations/{$file}.php");
            $migration->up();
            $migration->up();
        }

        $this->assertSame(5, RegularizationReason::count());
        foreach (['admin', 'emprendedor', 'developer'] as $role) {
            $this->assertTrue(\Spatie\Permission\Models\Role::findByName($role)->hasPermissionTo('sales.regularize'));
            $this->assertTrue(\Spatie\Permission\Models\Role::findByName($role)->hasPermissionTo('purchases.regularize'));
        }
        $this->assertFalse(\Spatie\Permission\Models\Role::findByName('staff')->hasPermissionTo('sales.regularize'));
    }

    public function test_el_menu_lleva_a_regularizar_solo_a_quien_tiene_permiso(): void
    {
        $this->actingAs($this->admin)->get(route('dashboard'))
            ->assertSee(route('sales.regularize'), false);
        $this->actingAs($this->admin)->get(route('sales.regularize'))
            ->assertOk()->assertSee('Regularizar venta');

        $staff = User::factory()->create();
        $staff->assignRole('staff');
        $this->actingAs($staff)->get(route('dashboard'))
            ->assertDontSee(route('sales.regularize'), false);
        $this->actingAs($staff)->get(route('sales.regularize'))->assertForbidden();
    }
}
