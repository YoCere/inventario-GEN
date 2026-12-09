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
use App\Services\Import\ImportTemplate;
use App\Services\Import\ProductImportService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

/** Detalles de robustez de la carga masiva. */
class ProductImportRobustezTest extends TestCase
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
        $this->actingAs($this->admin);
    }

    private function svc(): ProductImportService
    {
        return app(ProductImportService::class);
    }

    private function nuevo(string $nombre, array $extra = []): array
    {
        return array_merge(['nombre' => $nombre, 'categoria' => 'Cintos', 'precio_compra' => 5, 'precio_venta' => 10,
            'stock' => 3, 'stock_minimo' => 1, 'unidad_medida' => 'unidades'], $extra);
    }

    private function archivoJson(array $nuevos): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('inv.json', json_encode(['productos_nuevos' => $nuevos]));
    }

    public function test_fila_manipulada_con_claves_faltantes_o_arrays_no_revienta(): void
    {
        $filas = $this->svc()->analyze([
            ['nombre' => ['x'], 'accion' => 'crear'],
            ['nombre' => 'Solo nombre'],
            [],
        ]);

        $this->assertCount(3, $filas);
        foreach ($filas as $f) {
            $this->assertSame(ImportRow::ERROR, $f['estado']);
        }
    }

    public function test_las_propiedades_de_estado_no_se_pueden_tocar_desde_el_cliente(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(ProductImport::class)->set('paso', 'listo');
    }

    public function test_si_todo_ya_existe_no_se_crea_lote(): void
    {
        $this->svc()->apply($this->svc()->analyze([ImportRow::make($this->nuevo('Cinto A') + ['unidad' => 'unidades'])]), $this->admin, 'a');
        $filas = $this->svc()->analyze([ImportRow::make($this->nuevo('cinto a') + ['unidad' => 'unidades'])]);

        try {
            $this->svc()->apply($filas, $this->admin, 'b');
            $this->fail('Debía avisar que no hay nada nuevo.');
        } catch (ImportException $e) {
            $this->assertSame('No hay nada nuevo para importar: todo ya existe o está desmarcado.', $e->getMessage());
        }
        $this->assertSame(1, ProductImportBatch::count());
    }

    public function test_confirmar_y_deshacer_respetan_el_candado_global(): void
    {
        $c = Livewire::test(ProductImport::class)->set('archivo', $this->archivoJson([$this->nuevo('Cinto A')]))->call('analizar');
        $lock = Cache::lock('import-productos', 30);
        $this->assertTrue($lock->get());

        $c->call('confirmar')->assertSee('Ya hay una importación en curso');
        $lote = $this->svc()->apply($this->svc()->analyze([ImportRow::make($this->nuevo('Otro') + ['unidad' => 'unidades'])]), $this->admin, 'x');
        Livewire::test(ProductImport::class)->call('deshacer', $lote->id)->assertSee('Ya hay una importación en curso');

        $lock->release();
        $this->assertSame(ProductImportBatch::APLICADO, $lote->fresh()->status);
    }

    public function test_la_plantilla_no_deja_archivos_huerfanos(): void
    {
        $antes = glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'plantilla*') ?: [];

        $ruta = (new ImportTemplate())->crear();
        $despues = glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'plantilla*') ?: [];
        @unlink($ruta);

        $nuevos = array_diff($despues, $antes);
        $this->assertSame([$ruta], array_values($nuevos), 'Solo el .xlsx, sin el temporal de tempnam.');
    }

    public function test_el_contador_para_crear_solo_cuenta_las_incluidas(): void
    {
        Livewire::test(ProductImport::class)
            ->set('archivo', $this->archivoJson([$this->nuevo('A'), $this->nuevo('B'), $this->nuevo('C')]))
            ->call('analizar')
            ->assertSee('3 para crear')
            ->set('filas.1.incluir', false)
            ->assertSee('2 para crear');
    }

    public function test_excluir_y_empezar_de_nuevo_exigen_permiso(): void
    {
        foreach (['excluirConErrores', 'empezarDeNuevo'] as $accion) {
            $this->actingAs($this->admin);
            $c = Livewire::test(ProductImport::class);
            $this->actingAs(User::factory()->create());

            $c->call($accion)->assertForbidden();
        }
    }

    public function test_fila_que_existia_y_se_renombra_vuelve_a_incluirse(): void
    {
        $this->svc()->apply($this->svc()->analyze([ImportRow::make($this->nuevo('Cinto A') + ['unidad' => 'unidades'])]), $this->admin, 'a');

        $filas = $this->svc()->analyze([
            ImportRow::make($this->nuevo('Cinto A') + ['unidad' => 'unidades']),
            ImportRow::make($this->nuevo('B') + ['unidad' => 'unidades', 'incluir' => false]),
        ]);
        $this->assertSame(ImportRow::EXISTE, $filas[0]['estado']);
        $this->assertFalse($filas[0]['incluir']);

        $filas[0]['nombre'] = 'Cinto A nuevo';
        $filas = $this->svc()->analyze($filas);

        $this->assertTrue($filas[0]['incluir'], 'Renombrada: ya no existe, se incluye.');
        $this->assertFalse($filas[1]['incluir'], 'Lo que la persona desmarcó a mano sigue desmarcado.');
    }
}
