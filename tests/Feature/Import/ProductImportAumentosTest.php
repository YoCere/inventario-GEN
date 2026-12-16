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
}
