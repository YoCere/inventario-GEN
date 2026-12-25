<?php

namespace Tests\Feature\Products;

use App\Livewire\Products\ProductTable;
use App\Livewire\Settings\SettingsPage;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Unit;
use App\Models\User;
use App\Services\Telegram\UnidadDeVenta;
use App\Settings\ProductIntakeFields;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\StarterCatalogSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * "Unidad" es la forma en que se vende un producto: por unidad, por docena,
 * por kilo. El catálogo de fábrica traía "Pieza" y la pantalla decía
 * "Unidad: pza", así que la palabra significaba dos cosas a la vez.
 *
 * Ahora el campo se llama "Se vende por", la opción de fábrica se llama
 * "Unidad" (misma fila que la vieja "Pieza": mismo id y símbolo pza, que es lo
 * que usa la factura) y Ajustes elige la forma por defecto de una lista real.
 */
class SeVendePorTest extends TestCase
{
    use RefreshDatabase;

    private function migracion(): object
    {
        return require database_path('migrations/2026_12_25_100000_rename_pieza_unit_to_unidad.php');
    }

    // ── Migración ────────────────────────────────────────────────────────────

    public function test_la_migracion_renombra_pieza_sin_tocar_id_simbolo_ni_codigo_sin(): void
    {
        $pieza = Unit::create(['name' => 'Pieza', 'symbol' => 'pza', 'sin_code' => '58']);
        $producto = Product::factory()->create(['unit_id' => $pieza->id]);

        $this->migracion()->up();
        $this->migracion()->up(); // dos veces: no hace nada nuevo

        $unidad = Unit::find($pieza->id);
        $this->assertSame('Unidad', $unidad->name);
        $this->assertSame('pza', $unidad->symbol);
        $this->assertSame('58', $unidad->sin_code);
        $this->assertSame($pieza->id, $producto->fresh()->unit_id);
        $this->assertSame(0, Unit::where('name', 'Pieza')->count());
    }

    public function test_si_ya_existe_una_unidad_propia_la_migracion_no_toca_nada(): void
    {
        Unit::create(['name' => 'Pieza', 'symbol' => 'pza']);
        Unit::create(['name' => 'Unidad', 'symbol' => 'u']);

        $this->migracion()->up();

        $this->assertSame('pza', Unit::where('name', 'Pieza')->value('symbol'));
        $this->assertSame('u', Unit::where('name', 'Unidad')->value('symbol'));
    }

    public function test_la_migracion_se_puede_revertir(): void
    {
        Unit::create(['name' => 'Pieza', 'symbol' => 'pza']);

        $this->migracion()->up();
        $this->migracion()->down();

        $this->assertSame('pza', Unit::where('name', 'Pieza')->value('symbol'));
        $this->assertNull(Unit::where('name', 'Unidad')->first());
    }

    // ── Seeders ──────────────────────────────────────────────────────────────

    public function test_una_instalacion_nueva_trae_unidad_y_no_pieza(): void
    {
        $this->seed(UnitSeeder::class);
        $this->seed(UnitSeeder::class); // idempotente

        $this->assertSame('pza', Unit::where('name', 'Unidad')->value('symbol'));
        $this->assertNull(Unit::where('name', 'Pieza')->first());
        $this->assertSame(10, Unit::count());
    }

    /** Una instancia que conservó "Pieza" (porque ya tenía "Unidad") no revienta al sembrar. */
    public function test_los_seeders_respetan_lo_que_ya_hay_sin_chocar_con_nombres_o_simbolos(): void
    {
        Unit::create(['name' => 'Pieza', 'symbol' => 'pza']);
        Unit::create(['name' => 'Unidad', 'symbol' => 'u']);

        $this->seed(UnitSeeder::class);
        $seeder = new StarterCatalogSeeder();
        $seeder->rubro = 'tienda';
        $seeder->run();

        $this->assertSame('pza', Unit::where('name', 'Pieza')->value('symbol'));
        $this->assertSame('u', Unit::where('name', 'Unidad')->value('symbol'));
        $this->assertSame(1, Unit::where('symbol', 'pza')->count());
    }

    // ── Valor por defecto de Ajustes ─────────────────────────────────────────

    public function test_el_valor_de_fabrica_de_ajustes_es_una_unidad_real_sin_warning(): void
    {
        $this->seed(UnitSeeder::class);
        Log::spy();

        $unidad = app(UnidadDeVenta::class)->porDefecto();

        $this->assertSame('Unidad', $unidad->name);
        $this->assertSame('Unidad', ProductIntakeFields::porDefecto('unidad'));
        Log::shouldNotHaveReceived('warning');
    }

    public function test_ajustes_ofrece_un_desplegable_con_las_formas_de_venta_reales(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(UnitSeeder::class);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole('emprendedor');

        Livewire::actingAs($user)->test(SettingsPage::class)
            ->call('goTo', 'productos')
            ->assertSeeText('Se vende por, si no se pregunta')
            ->assertSee('<option value="Docena">Docena</option>', false)
            ->set('values.intake_default_unidad', 'Docena')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('Docena', Setting::get('intake_default_unidad'));
        $this->assertSame('Docena', app(UnidadDeVenta::class)->porDefecto()->name);
    }

    /** Lo que se guardó cuando era texto libre se sigue mostrando y sigue siendo válido. */
    public function test_un_texto_guardado_antes_se_respeta(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(UnitSeeder::class);
        Setting::set('intake_default_unidad', 'Kilo');
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole('emprendedor');

        Livewire::actingAs($user)->test(SettingsPage::class)
            ->call('goTo', 'productos')
            ->assertSee('<option value="Kilo">Kilo</option>', false)
            ->call('save')
            ->assertHasNoErrors()
            ->set('values.intake_default_unidad', 'Inventada')
            ->call('save')
            ->assertHasErrors('values.intake_default_unidad');

        $this->assertSame('Kilogramo', app(UnidadDeVenta::class)->porDefecto()->name);
    }

    // ── Pantallas ────────────────────────────────────────────────────────────

    public function test_la_lista_de_productos_dice_se_vende_por_con_el_nombre(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $docena = Unit::create(['name' => 'Docena', 'symbol' => 'doc']);
        Product::factory()->create(['unit_id' => $docena->id]);

        Livewire::test(ProductTable::class)
            ->assertOk()
            ->assertSee('Se vende por')
            ->assertSee('Docena');
    }

    // ── Bot ──────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: string, 1: string}> */
    public static function dichos(): array
    {
        return [
            'por unidad' => ['por unidad', 'Unidad'],
            'se vende por unidad' => ['se vende por unidad', 'Unidad'],
            'por pieza (como antes)' => ['por pieza', 'Unidad'],
            'por docena' => ['por docena', 'Docena'],
            'por kilo' => ['por kilo', 'Kilogramo'],
            'por litro' => ['por litro', 'Litro'],
        ];
    }

    /** @dataProvider dichos */
    public function test_el_bot_entiende_la_forma_de_venta_con_el_catalogo_de_fabrica(string $dicho, string $esperada): void
    {
        $this->seed(UnitSeeder::class);

        $this->assertSame($esperada, app(UnidadDeVenta::class)->buscar($dicho)?->name);
    }
}
