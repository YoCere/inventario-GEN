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

class ProductImportNumerosTest extends TestCase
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

    /** @return array<string, array{0: mixed, 1: int}> */
    public static function precios(): array
    {
        return [
            'miles' => ['1.500', 150000],
            'miles y decimales' => ['1.234,50', 123450],
            'formato ingles' => ['1,234.50', 123450],
            'coma decimal' => ['12,50', 1250],
            'punto decimal' => ['12.50', 1250],
            'menor a uno' => ['0.500', 50],
            'numero real' => [1.5, 150],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('precios')]
    public function test_lee_el_precio_como_se_escribe_en_bolivia(mixed $escrito, int $centavos): void
    {
        $this->svc()->apply($this->filas([$this->crear('X', ['precio_compra' => 0, 'precio_venta' => $escrito])]), $this->user, 'x');

        $this->assertSame($centavos, (int) Product::sole()->selling_price);
    }

    public function test_stock_minimo_e_incremento_con_miles(): void
    {
        $this->svc()->apply($this->filas([$this->crear('X', ['stock' => '1.000', 'stock_minimo' => '1.200'])]), $this->user, 'x');
        $this->svc()->apply($this->filas([['accion' => ImportRow::AUMENTAR, 'nombre' => 'X', 'incremento' => '2.000']]), $this->user, 'y');

        $p = Product::with('stocks')->sole();
        $this->assertSame(3000, (int) $p->quantity);
        $this->assertSame(3000, (int) $p->stocks->sum('quantity'));
        $this->assertSame(1200, (int) $p->min_stock);
    }

    public function test_avisa_como_leyo_el_numero(): void
    {
        [$f] = $this->filas([$this->crear('X', ['stock' => '1.000'])]);

        $this->assertTrue(collect($f['mensajes'])->contains(fn ($m) => str_contains($m, '«1.000» se leyó como 1000')));
    }

    public function test_mil_con_coma_es_ambiguo_y_da_error(): void
    {
        [$f] = $this->filas([$this->crear('X', ['stock' => '1,000'])]);

        $this->assertSame(ImportRow::ERROR, $f['estado']);
        $this->assertTrue(collect($f['mensajes'])->contains(fn ($m) => str_contains($m, 'sin separador')));
    }

    public function test_reanalizar_filas_ya_analizadas_da_lo_mismo(): void
    {
        $this->svc()->apply($this->filas([$this->crear('X')]), $this->user, 'x');
        $filas = $this->filas([
            $this->crear('Y', ['stock' => '1.000', 'stock_minimo' => '1.200', 'precio_venta' => '1.500']),
            ['accion' => ImportRow::AUMENTAR, 'nombre' => 'X', 'incremento' => '2.000', 'precio_venta' => '1.500'],
        ]);
        $otra = $this->svc()->analyze($filas);

        $this->assertSame($filas, $otra);
        $this->assertSame(ImportRow::AUMENTO, $otra[1]['estado']);
        $this->assertNotEmpty($otra[1]['mensajes']);
    }

    public function test_incremento_cero_con_formato_es_error(): void
    {
        $this->svc()->apply($this->filas([$this->crear('X')]), $this->user, 'x');
        [$f] = $this->filas([['accion' => ImportRow::AUMENTAR, 'nombre' => 'X', 'incremento' => '0,0']]);

        $this->assertSame(ImportRow::ERROR, $f['estado']);
    }

    public function test_compara_compra_contra_venta_con_miles(): void
    {
        [$f] = $this->filas([$this->crear('X', ['precio_compra' => '1.500', 'precio_venta' => '900'])]);

        $this->assertTrue(collect($f['mensajes'])->contains(fn ($m) => str_contains($m, 'compra es mayor')));
    }

    /** @return array<string, array{0: string, 1: int}> escrito => valor entero que se debe leer */
    public static function milesRaros(): array
    {
        return [
            'mas mil' => ['+1.000', 1000],
            'mas mil quinientos' => ['+1.500', 1500],
            'cero a la izquierda' => ['01.000', 1000],
            'espacio' => ['1 000', 1000],
            'espacio duro' => ["1\u{00A0}000", 1000],
            'espacio fino' => ["1\u{202F}000", 1000],
            'espacios de borde' => ["  1.000\u{00A0}", 1000],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('milesRaros')]
    public function test_lee_mas_espacios_y_ceros_en_precio_stock_minimo_e_incremento(string $escrito, int $valor): void
    {
        $this->svc()->apply($this->filas([$this->crear('P', ['precio_compra' => 0, 'precio_venta' => $escrito, 'stock' => $escrito, 'stock_minimo' => $escrito])]), $this->user, 'x');
        $p = Product::sole();
        $this->assertSame($valor * 100, (int) $p->selling_price);
        $this->assertSame($valor, (int) $p->quantity);
        $this->assertSame($valor, (int) $p->min_stock);

        $this->svc()->apply($this->filas([['accion' => ImportRow::AUMENTAR, 'nombre' => 'P', 'incremento' => $escrito]]), $this->user, 'y');
        $this->assertSame($valor * 2, (int) Product::sole()->quantity);
    }

    public function test_ambiguos_y_negativos_siguen_dando_error(): void
    {
        foreach (['+1,000', '01,000', '1 00', "1\u{00A0}00", '-1.000'] as $escrito) {
            foreach (['precio_venta', 'stock', 'stock_minimo'] as $campo) {
                [$f] = $this->filas([$this->crear('X', [$campo => $escrito])]);
                $this->assertSame(ImportRow::ERROR, $f['estado'], "{$campo} = {$escrito}");
            }
        }
        $this->svc()->apply($this->filas([$this->crear('X')]), $this->user, 'x');
        foreach (['+1,000', '1 00', '-1.000'] as $escrito) {
            [$f] = $this->filas([['accion' => ImportRow::AUMENTAR, 'nombre' => 'X', 'incremento' => $escrito]]);
            $this->assertSame(ImportRow::ERROR, $f['estado'], "incremento = {$escrito}");
        }
    }

    public function test_cero_y_menores_a_uno_no_se_rompen(): void
    {
        $this->svc()->apply($this->filas([$this->crear('X', ['precio_compra' => '0', 'precio_venta' => '0,5', 'stock' => '0', 'stock_minimo' => '00'])]), $this->user, 'x');
        $p = Product::sole();
        $this->assertSame(50, (int) $p->selling_price);
        $this->assertSame(0, (int) $p->quantity);
    }

    public function test_reanalizar_da_lo_mismo_con_formatos_raros(): void
    {
        $filas = $this->filas([$this->crear('Y', ['stock' => '+1.000', 'stock_minimo' => "1\u{00A0}200", 'precio_venta' => '01.500'])]);

        $this->assertSame($filas, $this->svc()->analyze($filas));
    }

    public function test_el_aviso_muestra_coma_decimal(): void
    {
        [$f] = $this->filas([$this->crear('X', ['precio_venta' => '1.234,50'])]);

        $this->assertTrue(collect($f['mensajes'])->contains(fn ($m) => str_contains($m, '«1.234,50» se leyó como 1234,50.')), implode('|', $f['mensajes']));
    }
}
