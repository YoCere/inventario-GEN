<?php

namespace Tests\Feature\Import;

use App\Livewire\Products\ProductImport;
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductImportBatch;
use App\Models\ProductStock;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Import\ImportRow;
use App\Services\Import\ProductImportService;
use App\Services\ProductService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Errores claros en vez de pantalla de error. */
class ProductImportErroresTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Warehouse $almacen;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->almacen = Warehouse::create(['name' => 'Almacén', 'code' => 'ALM', 'is_default' => true]);
        Location::create(['name' => 'Tienda', 'code' => 'TDA', 'warehouse_id' => $this->almacen->id, 'is_default' => true]);
        Unit::create(['name' => 'Unidad', 'symbol' => 'u']);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->actingAs($this->admin);
    }

    private function analizar(array $filas): array
    {
        return app(ProductImportService::class)->analyze(array_map(fn ($f) => ImportRow::make($f), $filas));
    }

    private function jsonDe(array $filas): UploadedFile
    {
        $nuevos = array_map(fn ($f) => ['nombre' => $f['nombre'], 'categoria' => $f['categoria'], 'precio_compra' => $f['precio_compra'],
            'precio_venta' => $f['precio_venta'], 'stock' => $f['stock'], 'stock_minimo' => $f['stock_minimo'], 'unidad_medida' => $f['unidad']], $filas);

        return UploadedFile::fake()->createWithContent('inv.json', json_encode(['productos_nuevos' => $nuevos]));
    }

    private function crear(string $nombre, array $extra = []): array
    {
        return array_merge(['nombre' => $nombre, 'categoria' => 'Cintos', 'precio_compra' => 50, 'precio_venta' => 100,
            'stock' => 5, 'stock_minimo' => 1, 'unidad' => 'unidades'], $extra);
    }

    public function test_aumento_de_producto_con_varias_ubicaciones_es_error_claro(): void
    {
        $p = Product::factory()->create(['name' => 'Cinto A']);
        $otra = Location::create(['name' => 'Depósito', 'code' => 'DEP', 'warehouse_id' => $this->almacen->id]);
        ProductStock::create(['product_id' => $p->id, 'location_id' => Location::default()->id, 'quantity' => 3]);
        ProductStock::create(['product_id' => $p->id, 'location_id' => $otra->id, 'quantity' => 2]);

        $filas = $this->analizar([['accion' => ImportRow::AUMENTAR, 'nombre' => 'Cinto A', 'incremento' => 4]]);

        $this->assertSame(ImportRow::ERROR, $filas[0]['estado']);
        $this->assertStringContainsString('Tiene stock en varias ubicaciones', implode(' ', $filas[0]['mensajes']));
    }

    public function test_nombre_y_categoria_largos_son_error(): void
    {
        $filas = $this->analizar([
            $this->crear(str_repeat('a', 300)),
            $this->crear('Ok', ['categoria' => str_repeat('c', 300)]),
        ]);

        $this->assertSame(ImportRow::ERROR, $filas[0]['estado']);
        $this->assertStringContainsString('255', implode(' ', $filas[0]['mensajes']));
        $this->assertSame(ImportRow::ERROR, $filas[1]['estado']);
        $this->assertStringContainsString('255', implode(' ', $filas[1]['mensajes']));
    }

    public function test_numeros_enormes_son_error(): void
    {
        $filas = $this->analizar([
            $this->crear('A', ['precio_venta' => 10000001]),
            $this->crear('B', ['stock' => 1000001]),
            $this->crear('C', ['stock_minimo' => 1000001]),
        ]);

        foreach ($filas as $f) {
            $this->assertSame(ImportRow::ERROR, $f['estado'], $f['nombre']);
        }
    }

    public function test_aumento_enorme_es_error(): void
    {
        Product::factory()->create(['name' => 'Cinto A']);
        $filas = $this->analizar([['accion' => ImportRow::AUMENTAR, 'nombre' => 'Cinto A', 'incremento' => 1000001]]);

        $this->assertSame(ImportRow::ERROR, $filas[0]['estado']);
    }

    public function test_confirmar_con_falla_inesperada_muestra_mensaje_y_no_revienta(): void
    {
        $this->mock(ProductService::class, fn ($m) => $m->shouldReceive('createProduct')->andThrow(new \RuntimeException('se cayó la base')));

        Livewire::test(ProductImport::class)
            ->set('archivo', $this->jsonDe([$this->crear('Cinto A')]))
            ->call('analizar')
            ->call('confirmar')
            ->assertSet('paso', 'revisar')
            ->assertSee('No se pudo guardar')
            ->assertSee('se cayó la base');

        $this->assertSame(0, Product::count());
    }

    public function test_deshacer_bloqueado_desde_el_paso_subir_muestra_el_motivo(): void
    {
        $service = app(ProductImportService::class);
        $lote = $service->apply($this->analizar([$this->crear('Cinto A')]), $this->admin, 'x');
        Product::sole()->update(['quantity' => 99]);

        Livewire::test(ProductImport::class)
            ->assertSet('paso', 'subir')
            ->call('deshacer', $lote->id)
            ->assertSee('No se puede deshacer')
            ->assertSee('cambió de stock');

        $this->assertSame(ProductImportBatch::APLICADO, $lote->fresh()->status);
    }

    public function test_deshacer_con_falla_inesperada_muestra_mensaje(): void
    {
        $service = app(ProductImportService::class);
        $lote = $service->apply($this->analizar([$this->crear('Cinto A')]), $this->admin, 'x');
        $this->mock(ProductService::class, fn ($m) => $m->shouldReceive('deleteProduct')->andThrow(new \RuntimeException('boom')));

        Livewire::test(ProductImport::class)
            ->call('deshacer', $lote->id)
            ->assertSee('No se pudo deshacer');
    }

    public function test_deshacer_el_lote_recien_importado_vuelve_al_paso_subir(): void
    {
        $c = Livewire::test(ProductImport::class)
            ->set('archivo', $this->jsonDe([$this->crear('Cinto A')]))
            ->call('analizar')
            ->call('confirmar')
            ->assertSet('paso', 'listo');

        $c->call('deshacer', ProductImportBatch::sole()->id)
            ->assertSet('paso', 'subir')
            ->assertDontSee('Importación guardada');
    }

    public function test_analizar_500_filas_no_hace_una_consulta_por_fila(): void
    {
        Unit::create(['name' => 'Caja', 'symbol' => 'cj']);
        $filas = [];
        for ($i = 1; $i <= 500; $i++) {
            $filas[] = $this->crear("Producto {$i}", ['categoria' => 'Cat '.($i % 5), 'unidad' => $i % 2 ? 'unidades' : 'caja']);
        }
        $filas[] = $this->crear('Sin unidad', ['unidad' => null]);
        $entrada = array_map(fn ($f) => ImportRow::make($f), $filas);

        DB::enableQueryLog();
        $salida = app(ProductImportService::class)->analyze($entrada);
        $consultas = count(DB::getQueryLog());

        $this->assertNotSame(ImportRow::ERROR, $salida[0]["estado"]);
        // Antes: mas de 1000 consultas (unidad + categoria por fila). Ahora: existentes, ubicaciones,
        // por defecto, 2 unidades y 5 categorias, cada una con unas pocas. Umbral holgado.
        $this->assertLessThan(60, $consultas, "Consultas: {$consultas}");
    }

    public function test_con_mas_de_200_filas_arranca_mostrando_solo_problemas(): void
    {
        $filas = array_map(fn ($i) => ['nombre' => "P{$i}", 'categoria' => 'C', 'precio_compra' => 1, 'precio_venta' => 2, 'stock' => 1, 'stock_minimo' => 1], range(1, 201));
        $json = UploadedFile::fake()->createWithContent('inv.json', json_encode(['productos_nuevos' => $filas]));

        Livewire::test(ProductImport::class)
            ->set('archivo', $json)
            ->call('analizar')
            ->assertSet('soloProblemas', true)
            ->assertSee('Mostrando solo filas con problemas (201 en total)');
    }
}
