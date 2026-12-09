<?php

namespace Tests\Feature\Import;

use App\Models\Category;
use App\Models\Product;
use App\Models\Unit;
use App\Services\Import\ImportRow;
use App\Services\Import\ProductImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductImportAnalyzeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Unit::create(['name' => 'Unidad', 'symbol' => 'u']);
        Unit::create(['name' => 'Juego', 'symbol' => 'jgo']);
    }

    private function analizar(array $filas): array
    {
        return app(ProductImportService::class)->analyze(array_map(fn ($f) => ImportRow::make($f), $filas));
    }

    private function crear(string $nombre, array $extra = []): array
    {
        return array_merge(['accion' => ImportRow::CREAR, 'nombre' => $nombre, 'categoria' => 'Cintos',
            'precio_compra' => 75, 'precio_venta' => 140, 'stock' => 10, 'stock_minimo' => 2, 'unidad' => 'unidades'], $extra);
    }

    public function test_fila_valida_queda_ok_y_categoria_nueva_avisa(): void
    {
        [$f] = $this->analizar([$this->crear('Cinto repujado')]);

        $this->assertSame(ImportRow::AVISO, $f['estado']);
        $this->assertContains('Categoría nueva: «Cintos».', $f['mensajes']);
        $this->assertTrue($f['incluir']);
    }

    public function test_categoria_existente_sin_tildes_queda_ok(): void
    {
        Category::create(['name' => 'Cíntos', 'slug' => 'cintos']);

        [$f] = $this->analizar([$this->crear('Cinto repujado', ['categoria' => 'cintos'])]);

        $this->assertSame(ImportRow::OK, $f['estado']);
    }

    public function test_errores_bloquean(): void
    {
        $filas = $this->analizar([
            $this->crear('Sin precio', ['precio_venta' => null]),
            $this->crear('Unidad rara', ['unidad' => 'toneladas']),
            $this->crear(''),
        ]);

        foreach ($filas as $f) {
            $this->assertSame(ImportRow::ERROR, $f['estado'], json_encode($f));
        }
    }

    public function test_existente_se_excluye_y_repetido_en_archivo_avisa(): void
    {
        Product::factory()->create(['name' => 'Cinto Repujado']);

        $filas = $this->analizar([
            $this->crear('cinto  repujado'),
            $this->crear('Billetera'),
            $this->crear('Billetera', ['precio_venta' => 160]),
        ]);

        $this->assertSame(ImportRow::EXISTE, $filas[0]['estado']);
        $this->assertFalse($filas[0]['incluir']);
        $this->assertSame(ImportRow::AVISO, $filas[2]['estado']);
        $this->assertTrue(collect($filas[2]['mensajes'])->contains(fn ($m) => str_contains($m, 'repite')));
    }

    public function test_sin_minimo_ni_unidad_usa_defectos_con_aviso(): void
    {
        [$f] = $this->analizar([$this->crear('Funda', ['stock_minimo' => null, 'unidad' => null, 'categoria' => 'X'])]);

        $this->assertSame(ImportRow::AVISO, $f['estado']);
        $this->assertSame(1, $f['stock_minimo']);
        $this->assertNotNull($f['unit_id']);
    }

    public function test_aumento_encuentra_el_producto_o_da_error(): void
    {
        $p = Product::factory()->create(['name' => 'Cintos cincelados', 'quantity' => 27]);

        $filas = $this->analizar([
            ['accion' => ImportRow::AUMENTAR, 'nombre' => 'cintos cincelados', 'incremento' => 60, 'precio_compra' => 57],
            ['accion' => ImportRow::AUMENTAR, 'nombre' => 'No existe', 'incremento' => 5],
        ]);

        $this->assertSame(ImportRow::AUMENTO, $filas[0]['estado']);
        $this->assertSame($p->id, $filas[0]['product_id']);
        $this->assertSame(ImportRow::ERROR, $filas[1]['estado']);
    }

    public function test_compra_mayor_que_venta_avisa(): void
    {
        [$f] = $this->analizar([$this->crear('Raro', ['precio_compra' => 200, 'precio_venta' => 100, 'categoria' => 'X'])]);

        $this->assertTrue(collect($f['mensajes'])->contains(fn ($m) => str_contains($m, 'mayor que el de venta')));
    }
}
