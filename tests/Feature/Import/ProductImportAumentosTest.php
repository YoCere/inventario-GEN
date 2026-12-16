<?php

namespace Tests\Feature\Import;

use App\Models\Location;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Import\ImportRow;
use App\Services\Import\ProductImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductImportAumentosTest extends TestCase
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

    public function test_aumento_con_dos_productos_del_mismo_nombre_es_error(): void
    {
        $this->svc()->apply($this->filas([
            $this->crear('Billetera', ['precio_venta' => 130]),
            $this->crear('Billetera', ['precio_venta' => 160]),
        ]), $this->user, 'a');

        [$f] = $this->filas([['accion' => ImportRow::AUMENTAR, 'nombre' => 'billetera', 'incremento' => 60]]);

        $this->assertSame(ImportRow::ERROR, $f['estado']);
        foreach (Product::pluck('sku') as $sku) {
            $this->assertTrue(collect($f['mensajes'])->contains(fn ($m) => str_contains($m, $sku)), 'Tiene que decir cuáles son.');
        }
    }

    public function test_alta_de_un_nombre_repetido_en_el_sistema_sigue_siendo_existe(): void
    {
        $this->svc()->apply($this->filas([$this->crear('Billetera'), $this->crear('Billetera')]), $this->user, 'a');

        [$f] = $this->filas([$this->crear('Billetera')]);

        $this->assertSame(ImportRow::EXISTE, $f['estado']);
        $this->assertSame(Product::orderBy('id')->value('id'), $f['product_id']);
    }

    public function test_aumento_sobre_un_producto_del_mismo_archivo_en_cualquier_orden(): void
    {
        foreach ([false, true] as $aumentoPrimero) {
            $nombre = $aumentoPrimero ? 'Cinto B' : 'Cinto A';
            $filas = [$this->crear($nombre, ['stock' => 10]), ['accion' => ImportRow::AUMENTAR, 'nombre' => $nombre, 'incremento' => 5]];

            $lote = $this->svc()->apply($this->filas($aumentoPrimero ? array_reverse($filas) : $filas), $this->user, 'x');

            $this->assertSame(15, (int) Product::where('name', $nombre)->sole()->quantity);
            $this->assertSame(1, $lote->summary['aumentos']);
            $this->assertSame([], $lote->effects['aumentos'], 'Va en el registro del producto creado.');
            $this->assertSame(15, $lote->effects['creados'][0]['quantity']);

            $this->svc()->undo($lote, $this->user);
            $this->assertSame(0, Product::where('name', $nombre)->count(), 'El lote se tiene que poder deshacer.');
        }
    }

    public function test_aumento_de_un_alta_desmarcada_o_repetida_es_error(): void
    {
        $aumento = ['accion' => ImportRow::AUMENTAR, 'nombre' => 'Cinto', 'incremento' => 5];

        $desmarcada = $this->filas([$this->crear('Cinto', ['incluir' => false]), $aumento]);
        $repetida = $this->filas([$this->crear('Cinto'), $this->crear('Cinto'), $aumento]);
        $conError = $this->filas([$this->crear('Cinto', ['precio_venta' => 'abc']), $aumento]);

        $this->assertSame(ImportRow::ERROR, $desmarcada[1]['estado']);
        $this->assertSame(ImportRow::ERROR, $repetida[2]['estado']);
        $this->assertSame(ImportRow::ERROR, $conError[1]['estado']);
    }

    public function test_los_mensajes_de_un_aumento_sobre_altas_del_archivo_explican_el_motivo(): void
    {
        $aumento = ['accion' => ImportRow::AUMENTAR, 'nombre' => 'Cinto', 'incremento' => 5];

        $repetida = $this->filas([$this->crear('Cinto'), $this->crear('Cinto'), $aumento]);
        $desmarcada = $this->filas([$this->crear('Cinto', ['incluir' => false]), $aumento]);
        $conError = $this->filas([$this->crear('Cinto', ['precio_venta' => 'abc']), $aumento]);

        $this->assertStringContainsString('El archivo crea varios productos con ese nombre', implode(' ', $repetida[2]['mensajes']));
        $this->assertStringContainsString('está desmarcada o tiene errores', implode(' ', $desmarcada[1]['mensajes']));
        $this->assertStringContainsString('está desmarcada o tiene errores', implode(' ', $conError[1]['mensajes']));
    }

    public function test_analyze_conserva_el_orden_y_el_aumento_queda_como_aumento(): void
    {
        $filas = $this->filas([
            ['accion' => ImportRow::AUMENTAR, 'nombre' => 'Cinto', 'incremento' => 5],
            $this->crear('Otro'),
            $this->crear('Cinto'),
        ]);

        $this->assertSame(['Cinto', 'Otro', 'Cinto'], array_column($filas, 'nombre'));
        $this->assertSame(ImportRow::AUMENTO, $filas[0]['estado']);
        $this->assertNull($filas[0]['product_id']);
        $this->assertSame($filas, $this->svc()->analyze($filas), 'Re-analizar da lo mismo.');
    }

    public function test_un_producto_que_ya_existe_tiene_prioridad_sobre_el_alta_del_archivo(): void
    {
        $this->svc()->apply($this->filas([$this->crear('Cinto', ['stock' => 1])]), $this->user, 'a');

        $filas = $this->filas([$this->crear('Cinto'), ['accion' => ImportRow::AUMENTAR, 'nombre' => 'Cinto', 'incremento' => 5]]);

        $this->assertSame(ImportRow::EXISTE, $filas[0]['estado']);
        $this->assertSame(ImportRow::AUMENTO, $filas[1]['estado']);
        $this->assertSame(Product::sole()->id, $filas[1]['product_id']);
        $lote = $this->svc()->apply($filas, $this->user, 'b');
        $this->assertSame(6, (int) Product::sole()->quantity);
        $this->assertCount(1, $lote->effects['aumentos']);
    }

    public function test_el_aumento_sobre_un_alta_nueva_aplica_precios_y_se_deshace(): void
    {
        $lote = $this->svc()->apply($this->filas([
            $this->crear('Cinto', ['stock' => 10, 'precio_venta' => 100]),
            ['accion' => ImportRow::AUMENTAR, 'nombre' => 'Cinto', 'incremento' => 5, 'precio_venta' => 120, 'precio_compra' => 60],
        ]), $this->user, 'x');

        $p = Product::with('stocks')->sole();
        $this->assertSame(15, (int) $p->quantity);
        $this->assertSame(15, (int) $p->stocks->sum('quantity'));
        $this->assertSame(12000, (int) $p->selling_price);
        $this->assertSame(6000, (int) $p->purchase_price);

        $this->svc()->undo($lote, $this->user);
        $this->assertSame(0, Product::count());
    }

    public function test_apply_revalida_si_el_alta_se_desmarca_despues_del_analisis(): void
    {
        $filas = $this->filas([$this->crear('Cinto'), ['accion' => ImportRow::AUMENTAR, 'nombre' => 'Cinto', 'incremento' => 5]]);
        $filas[0]['incluir'] = false;

        $this->expectException(\App\Services\Import\ImportException::class);
        $this->svc()->apply($filas, $this->user, 'x');
    }

    public function test_desmarcar_un_aumento_repetido_destraba_el_otro(): void
    {
        $this->svc()->apply($this->filas([$this->crear('Cintos', ['stock' => 1])]), $this->user, 'a');
        $aumento = fn (int $n) => ['accion' => ImportRow::AUMENTAR, 'nombre' => 'Cintos', 'incremento' => $n];
        $filas = $this->filas([$aumento(5), $aumento(8)]);
        $this->assertSame(ImportRow::ERROR, $filas[1]['estado']);

        $filas[0]['incluir'] = false;
        $filas = $this->svc()->analyze($filas);

        $this->assertSame(ImportRow::AUMENTO, $filas[1]['estado']);
        $this->svc()->apply($filas, $this->user, 'b');
        $this->assertSame(9, (int) Product::sole()->quantity);
    }

    public function test_aumento_repetido_sobre_un_alta_del_archivo_tambien_se_detecta_y_se_destraba(): void
    {
        $aumento = fn (int $n) => ['accion' => ImportRow::AUMENTAR, 'nombre' => 'Cinto', 'incremento' => $n];
        $filas = $this->filas([$this->crear('Cinto', ['stock' => 1]), $aumento(5), $aumento(8)]);
        $this->assertSame(ImportRow::AUMENTO, $filas[1]['estado']);
        $this->assertSame(ImportRow::ERROR, $filas[2]['estado']);

        $filas[1]['incluir'] = false;
        $filas = $this->svc()->analyze($filas);
        $this->assertSame(ImportRow::AUMENTO, $filas[2]['estado']);
        $this->svc()->apply($filas, $this->user, 'b');
        $this->assertSame(9, (int) Product::sole()->quantity);
    }

    public function test_un_aumento_en_error_no_cuenta_como_el_primero(): void
    {
        $this->svc()->apply($this->filas([$this->crear('Cintos', ['stock' => 1])]), $this->user, 'a');
        $filas = $this->filas([
            ['accion' => ImportRow::AUMENTAR, 'nombre' => 'Cintos', 'incremento' => 'abc'],
            ['accion' => ImportRow::AUMENTAR, 'nombre' => 'Cintos', 'incremento' => 8],
        ]);

        $this->assertSame(ImportRow::ERROR, $filas[0]['estado']);
        $this->assertSame(ImportRow::AUMENTO, $filas[1]['estado']);
    }
}
