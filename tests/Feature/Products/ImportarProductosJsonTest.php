<?php

namespace Tests\Feature\Products;

use App\Models\Category;
use App\Models\Location;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ImportarProductosJsonTest extends TestCase
{
    use RefreshDatabase;

    private string $archivo;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $warehouse = Warehouse::create(['name' => 'Almacén', 'code' => 'ALM', 'is_default' => true]);
        Location::create(['name' => 'Tienda', 'code' => 'TDA', 'warehouse_id' => $warehouse->id, 'is_default' => true]);
        Unit::create(['name' => 'Unidad', 'symbol' => 'u']);
        Unit::create(['name' => 'Juego', 'symbol' => 'jgo']);
        $this->admin = User::factory()->create(['email' => 'dueña@tienda.test']);
        $this->archivo = tempnam(sys_get_temp_dir(), 'inv').'.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->archivo);
        parent::tearDown();
    }

    private function escribirJson(array $nuevos, array $aumentos = []): void
    {
        file_put_contents($this->archivo, json_encode([
            'productos_nuevos' => $nuevos,
            'actualizaciones_productos_existentes' => $aumentos,
        ]));
    }

    private function fila(int $audio, string $nombre, array $extra = []): array
    {
        return array_merge([
            'numero_audio' => $audio, 'nombre' => $nombre, 'categoria' => 'Cintos',
            'precio_compra' => 75, 'precio_venta' => 140, 'stock' => 10,
            'stock_minimo' => 2, 'unidad_medida' => 'unidades',
        ], $extra);
    }

    private function importar(bool $confirmar = true)
    {
        return $this->artisan('productos:importar-json', array_filter([
            'archivo' => $this->archivo,
            '--usuario' => $this->admin->email,
            '--confirmar' => $confirmar ?: null,
        ]));
    }

    public function test_simulacion_no_guarda_nada(): void
    {
        $this->escribirJson([$this->fila(1, 'Cintos repujados')]);

        $this->importar(false)->expectsOutputToContain('Simulado: 1 creados')->assertSuccessful();

        $this->assertSame(0, Product::count());
        $this->assertSame(0, Category::count());
        $this->assertSame(0, \App\Models\ProductImportBatch::count(), 'La simulación tampoco deja el lote.');
    }

    public function test_crea_producto_completo_con_stock_en_ubicacion_y_precios_en_centavos(): void
    {
        $this->escribirJson([$this->fila(1, 'Cintos repujados', ['precio_compra' => 50, 'precio_venta' => 110.5, 'stock' => 20])]);

        $this->importar()->assertSuccessful();

        $p = Product::with('stocks', 'category', 'unit')->sole();
        $this->assertSame(5000, (int) $p->purchase_price);
        $this->assertSame(11050, (int) $p->selling_price);
        $this->assertSame(20, (int) $p->quantity);
        $this->assertSame(20, (int) $p->stocks->sum('quantity'));
        $this->assertSame('Cintos', $p->category->name);
        $this->assertSame('Unidad', $p->unit->name);
        $this->assertNotEmpty($p->slug);
        $this->assertNotEmpty($p->sku);
    }

    public function test_reusa_categoria_existente_sin_importar_tildes_ni_mayusculas(): void
    {
        Category::create(['name' => 'Instrumentos de Cuerda', 'slug' => 'instrumentos-de-cuerda']);
        $this->escribirJson([$this->fila(1, 'Charango', ['categoria' => 'instrumentos de cuerda'])]);

        $this->importar()->assertSuccessful();

        $this->assertSame(1, Category::count());
    }

    public function test_casos_dudosos_se_resuelven_y_se_avisan(): void
    {
        $this->escribirJson([
            $this->fila(1, 'Billeteras de cuero para mujer', ['precio_venta' => 130]),
            $this->fila(2, 'Billeteras de cuero para mujer', ['precio_venta' => 160]),
            $this->fila(3, 'Fundas para tambor', ['unidad_medida' => null, 'stock_minimo' => null]),
            $this->fila(4, 'Juego de jergones', ['unidad_medida' => 'juegos']),
        ]);

        $this->importar()
            ->expectsOutputToContain('se repite en el archivo')
            ->expectsOutputToContain('Sin unidad')
            ->expectsOutputToContain('Sin stock mínimo')
            ->assertSuccessful();

        $this->assertSame(4, Product::count());
        $this->assertSame(2, Product::where('name', 'Billeteras de cuero para mujer')->count());
        $this->assertSame(1, (int) Product::where('name', 'Fundas para tambor')->value('min_stock'));
        $this->assertSame('Juego', Product::where('name', 'Juego de jergones')->first()->unit->name);
    }

    public function test_no_duplica_producto_que_ya_existe(): void
    {
        $this->escribirJson([$this->fila(1, 'Cintos repujados')]);
        $this->importar()->assertSuccessful();

        $this->escribirJson([$this->fila(1, 'CINTOS  repujados')]);
        $this->importar()->expectsOutputToContain('No hay nada nuevo')->assertSuccessful();

        $this->assertSame(1, Product::count());
        $this->assertSame(1, \App\Models\ProductImportBatch::count());
    }

    public function test_aumenta_stock_y_precios_de_producto_existente(): void
    {
        $this->escribirJson([$this->fila(1, 'Cintos espiga con tiento', ['stock' => 5])]);
        $this->importar()->assertSuccessful();

        $this->escribirJson([], [
            ['nombre' => 'Cintos espiga con tiento', 'incremento_stock' => 60, 'nuevo_precio_compra' => 90, 'nuevo_precio_venta' => 150],
            ['nombre' => 'Cintos cincelados', 'incremento_stock' => 60, 'nuevo_precio_compra' => 57, 'nuevo_precio_venta' => null],
        ]);
        $this->importar()
            ->expectsOutputToContain('Aumento «Cintos cincelados»: No existe un producto')
            ->assertSuccessful();

        $p = Product::with('stocks')->sole();
        $this->assertSame(65, (int) $p->quantity);
        $this->assertSame(65, (int) $p->stocks->sum('quantity'));
        $this->assertSame(9000, (int) $p->purchase_price);
        $this->assertSame(15000, (int) $p->selling_price);
    }

    public function test_un_error_deshace_todo(): void
    {
        $this->escribirJson([
            $this->fila(1, 'Bueno'),
            $this->fila(2, 'Malo', ['precio_venta' => 'ciento']),
        ]);

        $this->importar()->expectsOutputToContain('no se guardó nada')->assertFailed();

        $this->assertSame(0, Product::count());
    }

    public function test_exige_usuario_existente(): void
    {
        $this->escribirJson([$this->fila(1, 'X')]);

        $this->artisan('productos:importar-json', ['archivo' => $this->archivo, '--usuario' => 'nadie@x.test'])
            ->assertFailed();
    }

    public function test_aumento_con_error_imprime_el_motivo_real(): void
    {
        $this->escribirJson([$this->fila(1, 'Cintos A')]);
        $this->importar()->assertSuccessful();

        $this->escribirJson([], [['nombre' => 'Cintos A', 'incremento_stock' => 0]]);
        $this->importar()->expectsOutputToContain('mayor a 0')->assertSuccessful();
    }

    public function test_el_comando_aplica_un_aumento_sobre_un_producto_del_mismo_archivo(): void
    {
        $this->escribirJson(
            [$this->fila(1, 'Cintos repujados', ['stock' => 10])],
            [['numero_audio' => 2, 'nombre' => 'Cintos repujados', 'incremento_stock' => 5]],
        );

        $this->importar()->assertSuccessful();

        $this->assertSame(15, (int) Product::sole()->quantity);
    }
}
