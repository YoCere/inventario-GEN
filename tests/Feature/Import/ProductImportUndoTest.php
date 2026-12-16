<?php

namespace Tests\Feature\Import;

use App\Models\BillOfMaterial;
use App\Models\BomComponent;
use App\Models\Category;
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductionConsumption;
use App\Models\ProductionOrder;
use App\Models\ProductImportBatch;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Import\ImportException;
use App\Services\Import\ImportRow;
use App\Services\Import\ProductImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductImportUndoTest extends TestCase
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

    private function aplicar(array $filas): ProductImportBatch
    {
        $s = app(ProductImportService::class);

        return $s->apply($s->analyze(array_map(fn ($f) => ImportRow::make($f), $filas)), $this->user, 'x');
    }

    private function crear(string $nombre, string $cat = 'Cintos'): array
    {
        return ['nombre' => $nombre, 'categoria' => $cat, 'precio_compra' => 50, 'precio_venta' => 100, 'stock' => 10, 'stock_minimo' => 1, 'unidad' => 'unidades'];
    }

    public function test_deshace_aumentos_aunque_mysql_reordene_las_claves_del_json(): void
    {
        $this->aplicar([$this->crear('Base')]);
        $lote = $this->aplicar([
            ['accion' => ImportRow::AUMENTAR, 'nombre' => 'Base', 'incremento' => 5, 'precio_venta' => 120],
        ]);

        // MySQL guarda las claves de un JSON ordenadas por largo: quantity, selling_price, purchase_price.
        $efectos = $lote->effects;
        foreach (['antes', 'despues'] as $k) {
            $v = $efectos['aumentos'][0][$k];
            $efectos['aumentos'][0][$k] = [
                'quantity' => $v['quantity'],
                'selling_price' => $v['selling_price'],
                'purchase_price' => $v['purchase_price'],
            ];
        }
        $lote->update(['effects' => $efectos]);

        app(ProductImportService::class)->undo($lote->fresh(), $this->user);

        $this->assertSame(10, (int) Product::sole()->quantity);
        $this->assertSame(10000, (int) Product::sole()->selling_price);
    }

    public function test_deshace_productos_categorias_y_aumentos(): void
    {
        $this->aplicar([$this->crear('Base', 'Viejas')]);
        $lote = $this->aplicar([
            $this->crear('Nuevo A'),
            ['accion' => ImportRow::AUMENTAR, 'nombre' => 'Base', 'incremento' => 5, 'precio_venta' => 120],
        ]);

        $avisos = app(ProductImportService::class)->undo($lote, $this->user);

        $this->assertSame(['Base'], Product::pluck('name')->all());
        $base = Product::sole();
        $this->assertSame(10, (int) $base->quantity);
        $this->assertSame(10000, (int) $base->selling_price);
        $this->assertSame(0, Category::where('name', 'Cintos')->sole()->products()->count(), 'La categoría queda (FK restrict) pero vacía.');
        $this->assertTrue(collect($avisos)->contains(fn ($a) => str_contains($a, 'Cintos') && str_contains($a, 'vacía')));
        $this->assertSame(ProductImportBatch::DESHECHO, $lote->fresh()->status);
    }

    public function test_no_deshace_si_un_producto_cambio_despues(): void
    {
        $lote = $this->aplicar([$this->crear('Nuevo A'), $this->crear('Nuevo B')]);
        $b = Product::where('name', 'Nuevo B')->sole();
        $b->stocks()->update(['quantity' => 7]);   // se vendió o ajustó
        $b->update(['quantity' => 7]);

        try {
            app(ProductImportService::class)->undo($lote, $this->user);
            $this->fail('Debió bloquear.');
        } catch (ImportException $e) {
            $this->assertTrue(collect($e->detalles)->contains(fn ($d) => str_contains($d, 'Nuevo B')));
        }

        $this->assertSame(2, Product::count(), 'Todo o nada: no se borró ninguno.');
        $this->assertSame(ProductImportBatch::APLICADO, $lote->fresh()->status);
    }

    public function test_no_se_deshace_dos_veces(): void
    {
        $lote = $this->aplicar([$this->crear('Nuevo A')]);
        app(ProductImportService::class)->undo($lote, $this->user);

        $this->expectException(ImportException::class);
        app(ProductImportService::class)->undo($lote->fresh(), $this->user);
    }

    /** @return array{0: ProductImportBatch, 1: Product, 2: Product} lote, Cuero, Cinto */
    private function loteCueroYCinto(): array
    {
        $lote = $this->aplicar([$this->crear('Cuero'), $this->crear('Cinto')]);

        return [$lote, Product::where('name', 'Cuero')->sole(), Product::where('name', 'Cinto')->sole()];
    }

    private function assertNoSeDeshace(ProductImportBatch $lote, string $palabra, array $nombres): void
    {
        try {
            app(ProductImportService::class)->undo($lote, $this->user);
            $this->fail('Debió bloquear.');
        } catch (ImportException $e) {
            $texto = implode(' | ', $e->detalles);
            foreach ($nombres as $n) {
                $this->assertStringContainsString("«{$n}»", $texto);
            }
            $this->assertStringContainsString($palabra, $texto);
        }
        $this->assertSame(2, Product::count());
        $this->assertSame(ProductImportBatch::APLICADO, $lote->fresh()->status);
    }

    public function test_no_deshace_productos_usados_en_una_receta(): void
    {
        [$lote, $cuero, $cinto] = $this->loteCueroYCinto();
        $bom = BillOfMaterial::create(['product_id' => $cinto->id]);
        BomComponent::create(['bom_id' => $bom->id, 'component_product_id' => $cuero->id, 'quantity_per_unit' => 1]);

        $this->assertNoSeDeshace($lote, 'receta', ['Cuero', 'Cinto']);
    }

    public function test_una_receta_borrada_no_bloquea(): void
    {
        [$lote, $cuero, $cinto] = $this->loteCueroYCinto();
        $bom = BillOfMaterial::create(['product_id' => $cinto->id]);
        BomComponent::create(['bom_id' => $bom->id, 'component_product_id' => $cuero->id, 'quantity_per_unit' => 1]);
        $bom->delete();

        app(ProductImportService::class)->undo($lote, $this->user);

        $this->assertSame(0, Product::count());
    }

    public function test_no_deshace_productos_usados_en_produccion(): void
    {
        [$lote, $cuero, $cinto] = $this->loteCueroYCinto();
        $bom = BillOfMaterial::create(['product_id' => $cinto->id]);
        $bom->delete(); // la receta ya no existe, pero la producción hecha sí
        $orden = ProductionOrder::create([
            'code' => 'OP-1', 'product_id' => $cinto->id, 'bom_id' => $bom->id, 'quantity' => 1,
            'production_date' => now()->toDateString(), 'location_id' => Location::value('id'),
        ]);
        ProductionConsumption::create(['production_order_id' => $orden->id, 'component_product_id' => $cuero->id, 'quantity' => 1]);

        $this->assertNoSeDeshace($lote, 'producción', ['Cuero', 'Cinto']);
    }

    public function test_no_deshace_productos_en_un_traspaso(): void
    {
        [$lote, $cuero, $cinto] = $this->loteCueroYCinto();
        $loc = Location::first();
        $otra = Location::create(['name' => 'Bodega', 'code' => 'BOD', 'warehouse_id' => $loc->warehouse_id]);
        $t = StockTransfer::create(['reference' => 'TR-1', 'from_location_id' => $loc->id, 'to_location_id' => $otra->id, 'created_by' => $this->user->id]);
        StockTransferItem::create(['transfer_id' => $t->id, 'product_id' => $cuero->id, 'quantity' => 1]);

        $this->assertNoSeDeshace($lote, 'traspaso', ['Cuero']);
    }

    private function traspaso(Product $p, string $estado): StockTransfer
    {
        $loc = Location::first();
        $otra = Location::firstOrCreate(['code' => 'BOD'], ['name' => 'Bodega', 'warehouse_id' => $loc->warehouse_id]);
        $t = StockTransfer::create(['reference' => 'TR-'.$estado, 'from_location_id' => $loc->id, 'to_location_id' => $otra->id, 'created_by' => $this->user->id, 'status' => $estado]);
        StockTransferItem::create(['transfer_id' => $t->id, 'product_id' => $p->id, 'quantity' => 1]);

        return $t;
    }

    private function mensajesDeBloqueo(ProductImportBatch $lote): string
    {
        try {
            app(ProductImportService::class)->undo($lote, $this->user);
        } catch (ImportException $e) {
            return implode(' | ', $e->detalles);
        }
        $this->fail('Debió bloquear.');
    }

    public function test_un_traspaso_cancelado_no_bloquea(): void
    {
        [$lote, $cuero] = $this->loteCueroYCinto();
        $this->traspaso($cuero, 'cancelled');

        app(ProductImportService::class)->undo($lote, $this->user);

        $this->assertSame(0, Product::count());
    }

    public function test_un_traspaso_en_borrador_bloquea_y_dice_que_se_cancele(): void
    {
        [$lote, $cuero] = $this->loteCueroYCinto();
        $this->traspaso($cuero, 'draft');

        $texto = $this->mensajesDeBloqueo($lote);

        $this->assertStringContainsString('«Cuero»', $texto);
        $this->assertStringContainsString('borrador', $texto);
        $this->assertStringContainsString('cancelalo', $texto);
        $this->assertSame(2, Product::count());
    }

    public function test_un_traspaso_completado_bloquea_y_dice_que_se_borre_a_mano(): void
    {
        [$lote, $cuero] = $this->loteCueroYCinto();
        $this->traspaso($cuero, 'completed');

        $texto = $this->mensajesDeBloqueo($lote);

        $this->assertStringContainsString('«Cuero»', $texto);
        $this->assertStringContainsString('traspaso', $texto);
        $this->assertStringContainsString('ya no se puede deshacer', $texto);
        $this->assertStringContainsString('borrá a mano', $texto);
    }

    public function test_produccion_dice_que_ya_no_se_puede_deshacer(): void
    {
        [$lote, $cuero, $cinto] = $this->loteCueroYCinto();
        $bom = BillOfMaterial::create(['product_id' => $cinto->id]);
        $bom->delete();
        $orden = ProductionOrder::create([
            'code' => 'OP-1', 'product_id' => $cinto->id, 'bom_id' => $bom->id, 'quantity' => 1,
            'production_date' => now()->toDateString(), 'location_id' => Location::value('id'),
        ]);
        ProductionConsumption::create(['production_order_id' => $orden->id, 'component_product_id' => $cuero->id, 'quantity' => 1]);

        $texto = $this->mensajesDeBloqueo($lote);

        $this->assertStringContainsString('producción', $texto);
        $this->assertStringContainsString('ya no se puede deshacer', $texto);
        $this->assertStringContainsString('borrá a mano', $texto);
    }

    public function test_receta_dice_que_se_saque_de_la_receta(): void
    {
        [$lote, $cuero, $cinto] = $this->loteCueroYCinto();
        $bom = BillOfMaterial::create(['product_id' => $cinto->id]);
        BomComponent::create(['bom_id' => $bom->id, 'component_product_id' => $cuero->id, 'quantity_per_unit' => 1]);

        $texto = $this->mensajesDeBloqueo($lote);

        $this->assertStringContainsString('receta', $texto);
        $this->assertStringContainsString('sacalo de la receta', $texto);
    }

    public function test_una_receta_cuyo_producto_dueno_esta_borrado_no_bloquea_a_sus_componentes(): void
    {
        $lote = $this->aplicar([$this->crear('Cuero')]);
        $cuero = Product::where('name', 'Cuero')->sole();
        $dueno = Product::create(['category_id' => $cuero->category_id, 'unit_id' => $cuero->unit_id, 'name' => 'Cinto viejo', 'sku' => 'VIEJO-1', 'slug' => 'cinto-viejo', 'purchase_price' => 100, 'selling_price' => 200, 'quantity' => 0, 'min_stock' => 0]);
        $bom = BillOfMaterial::create(['product_id' => $dueno->id]);
        BomComponent::create(['bom_id' => $bom->id, 'component_product_id' => $cuero->id, 'quantity_per_unit' => 1]);
        $dueno->delete(); // borrado lógico: la receta queda huérfana

        app(ProductImportService::class)->undo($lote, $this->user);

        $this->assertSame(0, Product::count());
    }

    public function test_deshacer_un_aumento_con_stock_en_varias_ubicaciones_es_un_bloqueo_claro(): void
    {
        $this->aplicar([$this->crear('Base')]);
        $lote = $this->aplicar([['accion' => ImportRow::AUMENTAR, 'nombre' => 'Base', 'incremento' => 5]]);
        $p = Product::sole();
        $loc = Location::first();
        $otra = Location::create(['name' => 'Bodega', 'code' => 'BOD', 'warehouse_id' => $loc->warehouse_id]);
        \App\Models\ProductStock::create(['product_id' => $p->id, 'location_id' => $otra->id, 'quantity' => 0]);

        $texto = $this->mensajesDeBloqueo($lote);

        $this->assertStringContainsString('«Base»', $texto);
        $this->assertStringContainsString('varias ubicaciones', $texto);
        $this->assertSame(15, (int) $p->fresh()->quantity);
        $this->assertSame(ProductImportBatch::APLICADO, $lote->fresh()->status);
    }

    /** Cuenta las consultas de un undo() que se bloquea (no cuentan los borrados). */
    private function consultasDeUndoBloqueado(int $n, string $prefijo): int
    {
        $filas = [];
        for ($i = 1; $i <= $n; $i++) {
            $filas[] = $this->crear("{$prefijo} {$i}");
        }
        $lote = $this->aplicar($filas);
        $p = Product::where('name', "{$prefijo} 1")->sole();
        $p->stocks()->update(['quantity' => 7]);
        $p->update(['quantity' => 7]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            app(ProductImportService::class)->undo($lote, $this->user);
            $this->fail('Debió bloquear.');
        } catch (ImportException) {
        }
        $total = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $total;
    }

    public function test_los_chequeos_de_undo_no_crecen_con_la_cantidad_de_productos(): void
    {
        $con5 = $this->consultasDeUndoBloqueado(5, 'A');
        $con50 = $this->consultasDeUndoBloqueado(50, 'B');

        $this->assertSame($con5, $con50, "Con 5 productos {$con5} consultas, con 50 {$con50}.");
        $this->assertLessThanOrEqual(25, $con50);
    }
}
