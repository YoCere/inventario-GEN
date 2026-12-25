<?php

namespace Tests\Feature\Dashboard;

use App\Enums\PaymentMethod;
use App\Enums\SaleStatus;
use App\Livewire\Dashboard\Dashboard;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Selector de período de Inicio. El reloj queda en 2026-12-26 03:30 UTC, que en
 * La Paz (UTC-4) todavía es el 25 de diciembre a las 23:30: el día del negocio es el 25.
 */
class DashboardPeriodoTest extends TestCase
{
    use RefreshDatabase;

    private const NOW_UTC = '2026-12-26 03:30:00';

    /** Ventas en hora local del negocio, elegidas en las fronteras de cada período. */
    private const SALES = [
        'hoy_2315'        => '2026-12-25 23:15:00',
        'inicio_7_dias'   => '2026-12-19 00:00:00',
        'antes_7_dias'    => '2026-12-18 23:59:00',
        'inicio_mes'      => '2026-12-01 08:00:00',
        'fin_mes_pasado'  => '2026-11-30 22:00:00',
        'inicio_mes_pas.' => '2026-11-01 00:00:00',
        'inicio_anio'     => '2026-01-01 00:00:00',
        'anio_pasado'     => '2025-12-31 23:00:00',
    ];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Setting::set('business_timezone', 'America/La_Paz');
        Carbon::setTestNow(Carbon::parse(self::NOW_UTC, 'UTC'));

        $this->admin = $this->userWithRole('admin');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow(null);
        parent::tearDown();
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    private function sale(string $localDate, int $total = 10000): Sale
    {
        static $n = 0;
        $n++;

        return Sale::create([
            'invoice_number'  => 'INV.PER.' . str_pad((string) $n, 5, '0', STR_PAD_LEFT),
            'created_by'      => $this->admin->id,
            'sale_date'       => $localDate,
            'status'          => SaleStatus::COMPLETED,
            'payment_method'  => PaymentMethod::CASH,
            'source'          => 'pos',
            'subtotal'        => $total,
            'total_discount'  => 0,
            'total'           => $total,
            'cash_received'   => $total,
            'change'          => 0,
            'global_discount' => 0,
            'iva_amount'      => 0,
            'it_amount'       => 0,
            'wants_invoice'   => false,
        ]);
    }

    private function seedBoundarySales(): void
    {
        foreach (self::SALES as $date) {
            $this->sale($date);
        }
    }

    public static function presets(): array
    {
        return [
            'hoy'            => ['today', '25 de diciembre de 2026', 1],
            'ultimos 7 dias' => ['last_7_days', '19 al 25 de diciembre de 2026', 2],
            'este mes'       => ['this_month', '1 al 25 de diciembre de 2026', 4],
            'mes pasado'     => ['last_month', '1 al 30 de noviembre de 2026', 2],
            'este anio'      => ['this_year', '1 de enero al 25 de diciembre de 2026', 7],
        ];
    }

    #[DataProvider('presets')]
    public function test_cada_atajo_usa_el_rango_local_del_negocio(string $period, string $label, int $count): void
    {
        $this->seedBoundarySales();

        Livewire::actingAs($this->admin)->test(Dashboard::class)
            ->call('setPeriod', $period)
            ->assertSet('dateFilter', $period)
            ->assertSet('rangeLabel', $label)
            ->assertSet('stats.sales_count', $count)
            ->assertSet('stats.total_sales', (float) ($count * 10000))
            ->assertSeeText($label);
    }

    public function test_sin_parametros_se_ve_igual_que_antes(): void
    {
        $this->sale(self::SALES['hoy_2315']);

        Livewire::actingAs($this->admin)->test(Dashboard::class)
            ->assertSet('dateFilter', 'today')
            ->assertSet('customStartDate', null)
            ->assertSet('stats.sales_count', 1)
            ->assertSet('chartGrouping', 'day')
            ->assertCount('chartBars', 7)
            ->assertSeeText('Ventas de los últimos 7 días');
    }

    public function test_personalizado_valido_cuenta_solo_el_rango(): void
    {
        $this->seedBoundarySales();

        Livewire::actingAs($this->admin)->test(Dashboard::class)
            ->call('setPeriod', 'custom')
            ->set('customStartDate', '2026-11-30')
            ->set('customEndDate', '2026-12-01')
            ->assertHasNoErrors()
            ->assertSet('rangeLabel', '30 de noviembre al 1 de diciembre de 2026')
            ->assertSet('stats.sales_count', 2);
    }

    public function test_calendario_aplica_el_rango_en_un_solo_paso(): void
    {
        $this->seedBoundarySales();

        Livewire::actingAs($this->admin)->test(Dashboard::class)
            ->assertSee('Elegir fechas')
            ->assertDontSeeHtml('type="date"')
            ->call('applyCustomRange', '2026-11-30', '2026-12-01')
            ->assertSet('dateFilter', 'custom')
            ->assertHasNoErrors()
            ->assertSet('rangeLabel', '30 de noviembre al 1 de diciembre de 2026')
            ->assertSet('stats.sales_count', 2)
            ->call('applyCustomRange', '2026-12-01', '2026-11-30')
            ->assertHasErrors('customRange');
    }

    public function test_un_anio_exacto_es_valido(): void
    {
        $this->seedBoundarySales();

        Livewire::actingAs($this->admin)->test(Dashboard::class)
            ->call('setPeriod', 'custom')
            ->set('customStartDate', '2025-12-25')
            ->set('customEndDate', '2026-12-25')
            ->assertHasNoErrors()
            ->assertSet('stats.sales_count', 8)
            ->assertSet('chartGrouping', 'month');
    }

    public static function invalidRanges(): array
    {
        return [
            'desde posterior a hasta' => ['2026-12-10', '2026-12-01', 'no puede ser posterior'],
            'mas de un anio'          => ['2025-01-01', '2026-12-25', 'hasta 366 días'],
            'fecha futura'            => ['2026-12-20', '2026-12-26', 'fechas futuras'],
            'texto suelto'            => ['ayer', '2026-12-25', 'no es válida'],
            'fecha inexistente'       => ['2026-02-30', '2026-12-25', 'no es válida'],
        ];
    }

    #[DataProvider('invalidRanges')]
    public function test_personalizado_invalido_avisa_y_no_usa_el_rango(string $from, string $to, string $message): void
    {
        $this->seedBoundarySales();

        Livewire::actingAs($this->admin)->test(Dashboard::class)
            ->call('setPeriod', 'custom')
            ->set('customStartDate', $from)
            ->set('customEndDate', $to)
            ->assertHasErrors('customRange')
            ->assertSee($message)
            // Cae a "Hoy" y el texto lo dice: nunca cifras de un rango que no es el que se ve.
            ->assertSet('rangeLabel', '25 de diciembre de 2026')
            ->assertSet('stats.sales_count', 1)
            ->assertCount('chartBars', 7);
    }

    public function test_personalizado_de_un_dia_grafica_los_7_dias_hasta_ese_dia(): void
    {
        $this->seedBoundarySales();

        $bars = Livewire::actingAs($this->admin)->test(Dashboard::class)
            ->call('setPeriod', 'custom')
            ->set('customStartDate', '2026-12-01')
            ->set('customEndDate', '2026-12-01')
            ->assertSet('stats.sales_count', 1)
            ->assertSeeText('Ventas de los 7 días hasta el 1 de diciembre')
            ->get('chartBars');

        $this->assertSame(['2026-11-25', '2026-12-01'], [array_key_first($bars), array_key_last($bars)]);
    }

    public function test_elegir_personalizado_arranca_con_el_rango_que_se_veia(): void
    {
        Livewire::actingAs($this->admin)->test(Dashboard::class)
            ->call('setPeriod', 'this_month')
            ->call('setPeriod', 'custom')
            ->assertSet('customStartDate', '2026-12-01')
            ->assertSet('customEndDate', '2026-12-25')
            ->assertHasNoErrors()
            ->call('setPeriod', 'today')
            ->assertSet('customStartDate', null)
            ->assertSet('customEndDate', null);
    }

    public function test_el_periodo_se_lee_de_la_url(): void
    {
        $this->seedBoundarySales();

        Livewire::withQueryParams(['periodo' => 'custom', 'desde' => '2026-12-18', 'hasta' => '2026-12-19'])
            ->actingAs($this->admin)
            ->test(Dashboard::class)
            ->assertSet('dateFilter', 'custom')
            ->assertSet('stats.sales_count', 2);

        Livewire::withQueryParams(['periodo' => 'last_month'])
            ->actingAs($this->admin)
            ->test(Dashboard::class)
            ->assertSet('stats.sales_count', 2);
    }

    public function test_url_manipulada_vuelve_a_hoy(): void
    {
        $this->seedBoundarySales();

        // Un período que no está en el selector (o que no existe) no se acepta, y las
        // fechas sueltas sin "Personalizado" se descartan.
        foreach (['cualquiera', 'yesterday'] as $period) {
            Livewire::withQueryParams(['periodo' => $period, 'desde' => '2026-01-01', 'hasta' => '2026-12-25'])
                ->actingAs($this->admin)
                ->test(Dashboard::class)
                ->assertSet('dateFilter', 'today')
                ->assertSet('customStartDate', null)
                ->assertSet('stats.sales_count', 1);
        }
    }

    public static function allPeriods(): array
    {
        return array_map(fn ($p) => [$p], ['today', 'last_7_days', 'this_month', 'last_month', 'this_year', 'custom']);
    }

    #[DataProvider('allPeriods')]
    public function test_staff_no_ve_ganancia_ni_caja_en_ningun_periodo(string $period): void
    {
        $this->seedBoundarySales();

        $component = Livewire::actingAs($this->userWithRole('staff'))->test(Dashboard::class)
            ->call('setPeriod', $period)
            ->assertSeeText('Vendiste')
            ->assertDontSeeText('Ganaste')
            ->assertDontSeeText('Movimiento de caja');

        $this->assertArrayNotHasKey('income', $component->get('stats'));
    }

    #[DataProvider('allPeriods')]
    public function test_emprendedor_ve_ganancia_pero_no_caja_en_ningun_periodo(string $period): void
    {
        $component = Livewire::actingAs($this->userWithRole('emprendedor'))->test(Dashboard::class)
            ->call('setPeriod', $period)
            ->assertSeeText('Ganaste')
            ->assertDontSeeText('Movimiento de caja');

        $this->assertArrayNotHasKey('income', $component->get('stats'));
    }

    public function test_grafico_agrupa_por_dia_semana_o_mes_segun_el_largo(): void
    {
        $this->seedBoundarySales();

        $component = Livewire::actingAs($this->admin)->test(Dashboard::class)
            ->call('setPeriod', 'last_month')
            ->assertSet('chartGrouping', 'day')
            ->assertCount('chartBars', 30)
            ->assertSeeText('Ventas por día');

        // ~2 meses: por semana (lunes a domingo, recortadas al rango).
        $component->call('setPeriod', 'custom')
            ->set('customStartDate', '2026-10-27')
            ->set('customEndDate', '2026-12-25')
            ->assertSet('chartGrouping', 'week')
            ->assertSeeText('Ventas por semana');
        $weeks = $component->get('chartBars');
        $this->assertSame('2026-10-27', array_key_first($weeks), 'La primera semana se recorta al inicio del rango.');
        $this->assertArrayHasKey('2026-11-30', $weeks, 'Las semanas arrancan en lunes.');
        $this->assertSame(20000.0, $weeks['2026-11-30']['total'], 'Semana del 30/11: 30/11 y 1/12.');
        $this->assertTrue(end($weeks)['is_current']);

        // Un año: por mes, y las barras suman lo mismo que la cifra del período.
        $component->call('setPeriod', 'this_year')
            ->assertSet('chartGrouping', 'month')
            ->assertCount('chartBars', 12)
            ->assertSeeText('Ventas por mes');
        $months = $component->get('chartBars');
        $this->assertSame(40000.0, $months['2026-12-01']['total']);
        $this->assertSame('Dic', $months['2026-12-01']['label']);
        $this->assertSame(70000.0, array_sum(array_column($months, 'total')));
    }

    public function test_un_anio_no_dispara_una_consulta_por_dia(): void
    {
        $this->seedBoundarySales();
        $component = Livewire::actingAs($this->admin)->test(Dashboard::class);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $component->call('setPeriod', 'this_year');
        $salesQueries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'sale_date'));
        DB::disableQueryLog();

        // Cifras (2) + serie del gráfico (1), sin importar cuántos días tenga el rango.
        $this->assertLessThanOrEqual(3, $salesQueries->count());
    }
}
