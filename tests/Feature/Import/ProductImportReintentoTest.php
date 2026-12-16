<?php

namespace Tests\Feature\Import;

use App\Livewire\Products\ProductImport;
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductImportBatch;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Import\ImportException;
use App\Services\Import\ImportRow;
use App\Services\Import\ImportYaGuardada;
use App\Services\Import\ProductImportService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

class ProductImportReintentoTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $w = Warehouse::create(['name' => 'Almacén', 'code' => 'ALM', 'is_default' => true]);
        Location::create(['name' => 'Tienda', 'code' => 'TDA', 'warehouse_id' => $w->id, 'is_default' => true]);
        Unit::create(['name' => 'Unidad', 'symbol' => 'u']);
        $this->user = User::factory()->create();
        $this->user->assignRole('admin');
        $this->actingAs($this->user);
    }

    private function svc(): ProductImportService
    {
        return app(ProductImportService::class);
    }

    private function filas(array $filas): array
    {
        return $this->svc()->analyze(array_map(fn ($f) => ImportRow::make($f), $filas));
    }

    private function crear(string $nombre, array $extra = []): array
    {
        return array_merge(['accion' => ImportRow::CREAR, 'nombre' => $nombre, 'categoria' => 'Cintos',
            'precio_compra' => 50, 'precio_venta' => 110.5, 'stock' => 10, 'stock_minimo' => 2, 'unidad' => 'unidades'], $extra);
    }

    private function aumento(string $nombre, int $n): array
    {
        return ['accion' => ImportRow::AUMENTAR, 'nombre' => $nombre, 'incremento' => $n];
    }

    public function test_confirmar_dos_veces_un_aumento_sobre_alta_nueva_no_suma_dos_veces(): void
    {
        $filas = $this->filas([$this->crear('Cinto'), $this->aumento('Cinto', 5)]);

        $this->svc()->apply($filas, $this->user, 'a', 'intento-1');
        try {
            $this->svc()->apply($filas, $this->user, 'a', 'intento-1');
            $this->fail('Debió avisar que ya estaba guardado.');
        } catch (ImportYaGuardada $e) {
            $this->assertSame(ProductImportBatch::sole()->id, $e->lote->id);
        }

        $this->assertSame(1, ProductImportBatch::count());
        $this->assertSame(15, (int) Product::sole()->quantity);
    }

    public function test_confirmar_dos_veces_un_aumento_sobre_producto_existente_no_suma_dos_veces(): void
    {
        $this->svc()->apply($this->filas([$this->crear('Cinto')]), $this->user, 'base');
        $filas = $this->filas([$this->aumento('Cinto', 5)]);

        $this->svc()->apply($filas, $this->user, 'a', 'intento-1');
        $this->assertThrows(fn () => $this->svc()->apply($filas, $this->user, 'a', 'intento-1'), ImportYaGuardada::class);

        $this->assertSame(2, ProductImportBatch::count());
        $this->assertSame(15, (int) Product::sole()->quantity);
    }

    public function test_otro_intento_si_se_aplica(): void
    {
        $this->svc()->apply($this->filas([$this->crear('Cinto')]), $this->user, 'base');
        $this->svc()->apply($this->filas([$this->aumento('Cinto', 5)]), $this->user, 'a', 'intento-1');
        $this->svc()->apply($this->filas([$this->aumento('Cinto', 5)]), $this->user, 'a', 'intento-2');

        $this->assertSame(20, (int) Product::sole()->quantity);
    }

    public function test_el_intento_queda_en_el_resumen_sin_romper_el_resto(): void
    {
        $lote = $this->svc()->apply($this->filas([$this->crear('Cinto')]), $this->user, 'a', 'intento-1');

        $this->assertSame('intento-1', $lote->fresh()->summary['intento']);
        $this->assertSame(1, $lote->fresh()->summary['creados']);
    }

    public function test_aumento_sobre_alta_que_ya_se_creo_sin_intento_es_error_y_no_cambia_nada(): void
    {
        $filas = $this->filas([$this->crear('Cinto'), $this->aumento('Cinto', 5)]);
        $this->svc()->apply($filas, $this->user, 'a');

        try {
            $this->svc()->apply($filas, $this->user, 'a');
            $this->fail('Debió fallar.');
        } catch (ImportException $e) {
            $this->assertNotInstanceOf(ImportYaGuardada::class, $e);
            $this->assertStringContainsString('"Cinto" se creó mientras revisabas', $e->getMessage());
            $this->assertStringContainsString('Volvé a revisar el archivo', $e->getMessage());
        }

        $this->assertSame(1, ProductImportBatch::count());
        $this->assertSame(15, (int) Product::sole()->quantity);
    }

    public function test_si_otra_persona_crea_el_producto_mientras_reviso_no_se_le_toca(): void
    {
        $filas = $this->filas([$this->crear('Cinto'), $this->aumento('Cinto', 5)]);
        // Otra persona lo crea con otros datos después de mi vista previa.
        $this->svc()->apply($this->filas([$this->crear('Cinto', ['stock' => 3, 'precio_venta' => 200])]), $this->user, 'otra');

        $this->assertThrows(fn () => $this->svc()->apply($filas, $this->user, 'mia', 'intento-1'), ImportException::class);

        $p = Product::sole();
        $this->assertSame(3, (int) $p->quantity);
        $this->assertSame(20000, (int) $p->selling_price);
        $this->assertSame(1, ProductImportBatch::count());
    }

    public function test_pantalla_confirmar_dos_veces_con_lo_mismo_guarda_una_sola_vez(): void
    {
        $archivo = UploadedFile::fake()->createWithContent('inv.json', json_encode([
            'productos_nuevos' => [
                ['numero_audio' => 1, 'nombre' => 'Cinto', 'categoria' => 'Cintos', 'precio_compra' => 75, 'precio_venta' => 140, 'stock' => 10, 'stock_minimo' => 2, 'unidad_medida' => 'unidades'],
            ],
            'actualizaciones_productos_existentes' => [
                ['numero_audio' => 2, 'nombre' => 'Cinto', 'incremento_stock' => 5],
            ],
        ]));

        $c = Livewire::test(ProductImport::class)
            ->set('archivo', $archivo)
            ->call('analizar')
            ->assertSet('paso', 'revisar')
            ->call('confirmar')
            ->assertSet('paso', 'listo');
        $loteId = ProductImportBatch::sole()->id;

        // Se cortó la conexión y se vuelve a apretar Confirmar con el mismo estado.
        $c->call('confirmar')
            ->assertSet('paso', 'listo')
            ->assertSet('loteId', $loteId)
            ->assertSet('errores', []);

        $this->assertSame(1, ProductImportBatch::count());
        $this->assertSame(15, (int) Product::sole()->quantity);
    }

    public function test_cada_analisis_y_cada_empezar_de_nuevo_genera_otro_intento(): void
    {
        $archivo = fn () => UploadedFile::fake()->createWithContent('inv.json', json_encode(['productos_nuevos' => [
            ['numero_audio' => 1, 'nombre' => 'Cinto', 'categoria' => 'Cintos', 'precio_compra' => 75, 'precio_venta' => 140, 'stock' => 10, 'stock_minimo' => 2, 'unidad_medida' => 'unidades'],
        ]]));

        $c = Livewire::test(ProductImport::class)->set('archivo', $archivo())->call('analizar');
        $uno = $c->get('intento');
        $this->assertNotSame('', $uno);
        $c->set('archivo', $archivo())->call('analizar');
        $dos = $c->get('intento');
        $this->assertNotSame($uno, $dos);
        $c->call('empezarDeNuevo');
        $this->assertNotSame($dos, $c->get('intento'));
    }
}
