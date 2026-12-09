<?php

namespace Tests\Feature\Import;

use App\Services\Import\ImportException;
use App\Services\Import\ImportRow;
use App\Services\Import\ImportTemplate;
use App\Services\Import\Readers\SpreadsheetReader;
use Tests\TestCase;

class SpreadsheetReaderTest extends TestCase
{
    private function csv(string $contenido): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'imp').'.csv';
        file_put_contents($ruta, $contenido);

        return $ruta;
    }

    public function test_lee_csv_con_encabezados_en_cualquier_orden_y_con_tildes(): void
    {
        $ruta = $this->csv("Nombre,Categoría,Precio Venta,Precio Compra,Stock,Unidad\nCinto,Cintos,140,75,10,unidades\n,,,,,\n");

        $filas = app(SpreadsheetReader::class)->read($ruta);

        $this->assertCount(1, $filas, 'Las filas vacías se ignoran.');
        $this->assertSame('Cinto', $filas[0]['nombre']);
        $this->assertSame('140', (string) $filas[0]['precio_venta']);
        $this->assertSame(ImportRow::CREAR, $filas[0]['accion']);
        $this->assertSame('fila 2', $filas[0]['ref']);
    }

    public function test_fila_de_aumento(): void
    {
        $ruta = $this->csv("accion,nombre,aumentar_stock\naumentar,Cintos cincelados,60\n");

        [$f] = app(SpreadsheetReader::class)->read($ruta);

        $this->assertSame(ImportRow::AUMENTAR, $f['accion']);
        $this->assertSame('60', (string) $f['incremento']);
    }

    public function test_sin_columna_nombre_es_error_claro(): void
    {
        $this->expectException(ImportException::class);
        app(SpreadsheetReader::class)->read($this->csv("articulo,precio\nX,1\n"));
    }

    public function test_la_plantilla_se_puede_volver_a_leer(): void
    {
        $ruta = app(ImportTemplate::class)->crear();

        $filas = app(SpreadsheetReader::class)->read($ruta);

        $this->assertNotEmpty($filas);
        $this->assertSame('Billetera de cuero (ejemplo)', $filas[0]['nombre']);
        $this->assertSame(ImportRow::AUMENTAR, $filas[1]['accion']);
        $this->assertSame('60', (string) $filas[1]['incremento']);
    }
}
