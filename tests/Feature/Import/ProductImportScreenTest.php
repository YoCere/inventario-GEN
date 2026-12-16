<?php

namespace Tests\Feature\Import;

use App\Livewire\Products\ProductImport;
use App\Models\Category;
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductImportBatch;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ProductImportScreenTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $w = Warehouse::create(['name' => 'Almacén', 'code' => 'ALM', 'is_default' => true]);
        Location::create(['name' => 'Tienda', 'code' => 'TDA', 'warehouse_id' => $w->id, 'is_default' => true]);
        Unit::create(['name' => 'Unidad', 'symbol' => 'u']);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
    }

    private function archivoJson(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('inv.json', json_encode(['productos_nuevos' => [
            ['numero_audio' => 1, 'nombre' => 'Cinto A', 'categoria' => 'Cintos', 'precio_compra' => 75, 'precio_venta' => 140, 'stock' => 10, 'stock_minimo' => 2, 'unidad_medida' => 'unidades'],
            ['numero_audio' => 2, 'nombre' => 'Cinto B', 'categoria' => 'Cintos', 'precio_compra' => 75, 'precio_venta' => 'mucho', 'stock' => 10, 'stock_minimo' => 2, 'unidad_medida' => 'unidades'],
        ]]));
    }

    public function test_la_pagina_exige_permiso(): void
    {
        $this->actingAs(User::factory()->create())->get(route('products.import'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('products.import'))->assertOk();
    }

    public function test_subir_muestra_vista_previa_y_bloquea_si_hay_errores(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(ProductImport::class)
            ->set('archivo', $this->archivoJson())
            ->call('analizar')
            ->assertSet('paso', 'revisar')
            ->assertCount('filas', 2)
            ->assertSet('filas.0.nombre', 'Cinto A')
            ->assertSee('precio de venta')
            ->call('confirmar')
            ->assertSee('Hay filas con errores');

        $this->assertSame(0, Product::count());
    }

    public function test_corregir_en_la_tabla_y_confirmar_crea_y_permite_deshacer(): void
    {
        $this->actingAs($this->admin);
        $c = Livewire::test(ProductImport::class)
            ->set('archivo', $this->archivoJson())
            ->call('analizar')
            ->set('filas.1.precio_venta', '150')
            ->call('reanalizar')
            ->call('confirmar')
            ->assertSet('paso', 'listo');

        $this->assertSame(2, Product::count());
        $lote = ProductImportBatch::sole();

        $c->call('deshacer', $lote->id);

        $this->assertSame(0, Product::count());
    }

    private function jsonUnidad(string $unidad, $venta = 140): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('inv.json', json_encode(['productos_nuevos' => [
            ['numero_audio' => 1, 'nombre' => 'Cinto A', 'categoria' => 'Cintos', 'precio_compra' => 75, 'precio_venta' => $venta, 'stock' => 10, 'stock_minimo' => 2, 'unidad_medida' => $unidad],
        ]]));
    }

    public function test_la_unidad_reconocida_se_muestra_sin_decir_que_no_existe(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(ProductImport::class)
            ->set('archivo', $this->jsonUnidad('unidades'))
            ->call('analizar')
            ->assertSee('unidades → Unidad')
            ->assertDontSee('(no existe)');
    }

    public function test_una_unidad_que_no_existe_lo_dice(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(ProductImport::class)
            ->set('archivo', $this->jsonUnidad('toneladas'))
            ->call('analizar')
            ->assertSee('toneladas (no existe)');
    }

    public function test_una_fila_con_error_de_precio_no_dice_que_la_unidad_no_existe(): void
    {
        $this->actingAs($this->admin);
        Livewire::test(ProductImport::class)
            ->set('archivo', $this->jsonUnidad('unidades', 'mucho'))
            ->call('analizar')
            ->assertSee('precio de venta')
            ->assertDontSee('(no existe)');
    }

    private function jsonAltasYAumentos(array $altas, array $aumentos): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('inv.json', json_encode([
            'productos_nuevos' => $altas,
            'actualizaciones_productos_existentes' => $aumentos,
        ]));
    }

    private function alta(int $n, string $nombre, $venta = 140): array
    {
        return ['numero_audio' => $n, 'nombre' => $nombre, 'categoria' => 'Cintos', 'precio_compra' => 75, 'precio_venta' => $venta, 'stock' => 10, 'stock_minimo' => 2, 'unidad_medida' => 'unidades'];
    }

    public function test_el_aumento_de_un_alta_corregida_y_vuelta_a_marcar_no_se_cuenta_si_sigue_desmarcado(): void
    {
        $this->actingAs($this->admin);
        Category::factory()->create(['name' => 'Cintos']);
        Product::factory()->create(['name' => 'Correa']);

        Livewire::test(ProductImport::class)
            ->set('archivo', $this->jsonAltasYAumentos(
                [$this->alta(1, 'NUEVO', 'mucho')],
                [['nombre' => 'NUEVO', 'incremento_stock' => 5], ['nombre' => 'Correa', 'incremento_stock' => 2]],
            ))
            ->call('analizar')
            ->call('excluirConErrores')
            ->set('filas.0.precio_venta', '150')
            ->set('filas.0.incluir', true)
            ->call('reanalizar')
            ->assertSet('filas.0.estado', 'ok')
            ->assertSet('filas.1.estado', 'aumento')
            ->assertSet('filas.1.incluir', false)
            ->assertSee('➕ 1 aumentos')
            ->assertDontSee('➕ 2 aumentos')
            ->assertSee('No se importan: 1');
    }

    public function test_ver_solo_con_problemas_no_esconde_filas_desmarcadas_ni_aumentos_con_aviso(): void
    {
        $this->actingAs($this->admin);
        Category::factory()->create(['name' => 'Cintos']);
        Product::factory()->create(['name' => 'Correa']);
        Product::factory()->create(['name' => 'Hebilla']);
        Product::factory()->create(['name' => 'Bota']);

        Livewire::test(ProductImport::class)
            ->set('archivo', $this->jsonAltasYAumentos(
                [$this->alta(1, 'Cinto Ok'), $this->alta(2, 'Cinto Dos')],
                [
                    ['nombre' => 'Correa', 'incremento_stock' => 2],     // aumento incluido y sin avisos
                    ['nombre' => 'Hebilla', 'incremento_stock' => 3],    // se desmarca
                    ['nombre' => 'Bota', 'incremento_stock' => '1.000'], // aumento con aviso
                ],
            ))
            ->call('analizar')
            ->set('filas.1.incluir', false)
            ->set('filas.3.incluir', false)
            ->call('reanalizar')
            ->set('soloProblemas', true)
            ->assertDontSee('audio #1')   // alta correcta e incluida
            ->assertDontSee('aumento 1')  // aumento correcto e incluido
            ->assertSee('audio #2')       // alta desmarcada
            ->assertSee('aumento 2')      // aumento desmarcado
            ->assertSee('aumento 3')      // aumento con aviso
            ->assertSee('No se importan: 2');
    }

    public function test_descargar_plantilla(): void
    {
        $this->actingAs($this->admin)->get(route('products.import.template'))
            ->assertOk()
            ->assertDownload('plantilla-productos.xlsx');
    }
}
