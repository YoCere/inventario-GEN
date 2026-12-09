<?php

namespace Tests\Feature\Import;

use App\Models\Category;
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductImportBatch;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Import\ImportException;
use App\Services\Import\ImportRow;
use App\Services\Import\ProductImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductImportApplyTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $w = Warehouse::create(['name' => 'Almacén', 'code' => 'ALM', 'is_default' => true]);
        Location::create(['name' => 'Tienda', 'code' => 'TDA', 'warehouse_id' => $w->id, 'is_default' => true]);
        Unit::create(['name' => 'Unidad', 'symbol' => 'u']);
        $this->user = User::factory()->create();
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
            'precio_compra' => 50, 'precio_venta' => 110.5, 'stock' => 20, 'stock_minimo' => 2, 'unidad' => 'unidades'], $extra);
    }

    public function test_crea_productos_completos_y_registra_el_lote(): void
    {
        $batch = $this->svc()->apply($this->filas([$this->crear('Cinto A'), $this->crear('Cinto B')]), $this->user, 'inv.json');

        $this->assertSame(2, Product::count());
        $p = Product::with('stocks')->where('name', 'Cinto A')->sole();
        $this->assertSame(11050, (int) $p->selling_price);
        $this->assertSame(20, (int) $p->stocks->sum('quantity'));
        $this->assertSame(ProductImportBatch::APLICADO, $batch->status);
        $this->assertSame(2, $batch->summary['creados']);
        $this->assertSame(1, $batch->summary['categorias_nuevas']);
        $this->assertCount(2, $batch->effects['creados']);
        $this->assertSame([Category::first()->id], $batch->effects['categorias']);
    }

    public function test_aumento_suma_stock_y_cambia_solo_los_precios_dados(): void
    {
        $this->svc()->apply($this->filas([$this->crear('Cinto A', ['stock' => 27])]), $this->user, 'a');

        $batch = $this->svc()->apply($this->filas([
            ['accion' => ImportRow::AUMENTAR, 'nombre' => 'cinto a', 'incremento' => 60, 'precio_compra' => 57],
        ]), $this->user, 'b');

        $p = Product::with('stocks')->sole();
        $this->assertSame(87, (int) $p->quantity);
        $this->assertSame(87, (int) $p->stocks->sum('quantity'));
        $this->assertSame(5700, (int) $p->purchase_price);
        $this->assertSame(11050, (int) $p->selling_price);
        $this->assertSame(27, $batch->effects['aumentos'][0]['antes']['quantity']);
    }

    public function test_filas_excluidas_y_existentes_no_se_tocan(): void
    {
        $filas = $this->filas([$this->crear('Cinto A'), $this->crear('Cinto B')]);
        $filas[1]['incluir'] = false;

        $this->svc()->apply($filas, $this->user, 'x');

        $this->assertSame(['Cinto A'], Product::pluck('name')->all());
    }

    public function test_una_fila_incluida_con_error_no_guarda_nada(): void
    {
        $this->expectException(ImportException::class);

        try {
            $this->svc()->apply($this->filas([$this->crear('Bueno'), $this->crear('Malo', ['precio_venta' => 'ciento'])]), $this->user, 'x');
        } finally {
            $this->assertSame(0, Product::count());
            $this->assertSame(0, ProductImportBatch::count());
        }
    }

    public function test_revalida_dentro_de_la_transaccion(): void
    {
        $filas = $this->filas([$this->crear('Cinto A')]);   // analizado cuando no existía
        Product::factory()->create(['name' => 'Cinto A']);   // alguien lo creó entre la vista previa y el confirmar

        try {
            $this->svc()->apply($filas, $this->user, 'x');
            $this->fail('Debía avisar que no hay nada nuevo.');
        } catch (ImportException $e) {
            $this->assertStringContainsString('No hay nada nuevo', $e->getMessage());
        }

        $this->assertSame(1, Product::where('name', 'Cinto A')->count(), 'No se duplica.');
        $this->assertSame(0, ProductImportBatch::count(), 'Sin lote vacío.');
    }

    public function test_sin_nada_para_aplicar_avisa(): void
    {
        $this->expectException(ImportException::class);
        $filas = $this->filas([$this->crear('A')]);
        $filas[0]['incluir'] = false;

        $this->svc()->apply($filas, $this->user, 'x');
    }

    public function test_aumento_suma_sobre_la_cantidad_actual_aunque_cambie_tras_analizar(): void
    {
        $this->svc()->apply($this->filas([$this->crear('Cinto A', ['stock' => 27])]), $this->user, 'a');
        $filas = $this->filas([['accion' => ImportRow::AUMENTAR, 'nombre' => 'Cinto A', 'incremento' => 10]]);

        // Una venta concurrente baja el stock entre la vista previa y el confirmar.
        $p = Product::sole();
        $p->update(['quantity' => 20]);
        $p->stocks()->update(['quantity' => 20]);

        $this->svc()->apply($filas, $this->user, 'b');

        $this->assertSame(30, (int) Product::sole()->quantity);
        $this->assertSame(30, (int) Product::sole()->stocks()->sum('quantity'));
    }

    public function test_csv_con_coma_decimal_guarda_los_centavos_correctos(): void
    {
        $ruta = tempnam(sys_get_temp_dir(), 'imp').'.csv';
        file_put_contents($ruta, "Nombre;Categoria;Precio Compra;Precio Venta;Stock;Unidad
Cinto;Cintos;8,50;12,50;4;unidades
");
        $filas = $this->svc()->analyze(app(\App\Services\Import\Readers\SpreadsheetReader::class)->read($ruta));

        $this->assertSame(ImportRow::AVISO, $filas[0]['estado'], 'Sin stock mínimo: aviso, no error.');
        $this->svc()->apply($filas, $this->user, 'x.csv');

        $p = Product::sole();
        $this->assertSame(1250, (int) $p->selling_price);
        $this->assertSame(850, (int) $p->purchase_price);
    }

    public function test_dos_aumentos_del_mismo_producto_el_segundo_es_error(): void
    {
        $this->svc()->apply($this->filas([$this->crear('Cinto A')]), $this->user, 'a');

        $filas = $this->filas([
            ['accion' => ImportRow::AUMENTAR, 'nombre' => 'Cinto A', 'incremento' => 5],
            ['accion' => ImportRow::AUMENTAR, 'nombre' => 'cinto a', 'incremento' => 7],
        ]);

        $this->assertSame(ImportRow::AUMENTO, $filas[0]['estado']);
        $this->assertSame(ImportRow::ERROR, $filas[1]['estado']);
        $this->assertStringContainsString('Aumento repetido', implode(' ', $filas[1]['mensajes']));
    }
}
