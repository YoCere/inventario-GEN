<?php

namespace Tests\Feature\Import;

use App\Services\Import\ImportException;
use App\Services\Import\ImportRow;
use App\Services\Import\ImportTemplate;
use App\Services\Import\Readers\SpreadsheetReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SpreadsheetReaderTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_csv_de_excel_con_punto_y_coma_y_coma_decimal(): void
    {
        $ruta = $this->csv("Nombre;Categoria;Precio Compra;Precio Venta;Stock
Cinto;Cintos;8,50;12,50;4
");

        [$f] = app(SpreadsheetReader::class)->read($ruta);

        $this->assertSame('Cinto', $f['nombre']);
        $this->assertSame('12,50', (string) $f['precio_venta']);
        $this->assertSame('4', (string) $f['stock']);
    }

    public function test_csv_en_windows_1252_se_lee_con_sus_tildes(): void
    {
        $ruta = $this->csv(mb_convert_encoding("Nombre;Categoría
Cañón;Cañonería
", 'Windows-1252', 'UTF-8'));

        [$f] = app(SpreadsheetReader::class)->read($ruta);

        $this->assertSame('Cañón', $f['nombre']);
        $this->assertSame('Cañonería', $f['categoria']);
    }

    public function test_corta_apenas_pasa_el_maximo_de_filas(): void
    {
        $contenido = "nombre,categoria
".implode("
", array_map(fn ($i) => "P{$i},C", range(1, 1001)))."
";

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('más de 1000 filas');
        app(SpreadsheetReader::class)->read($this->csv($contenido));
    }

    public function test_json_con_mas_del_maximo_de_filas_es_error(): void
    {
        $ruta = tempnam(sys_get_temp_dir(), 'imp').'.json';
        file_put_contents($ruta, json_encode(['productos_nuevos' => array_fill(0, 1001, ['nombre' => 'x'])]));

        $this->expectException(ImportException::class);
        app(\App\Services\Import\Readers\InventoryJsonReader::class)->read($ruta);
    }

    /** XLSX con la fila 1 de encabezados y una fila con el precio como fórmula (=10*2). */
    private function xlsxConFormula(bool $conValorCalculado): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
        $w = new \OpenSpout\Writer\XLSX\Writer();
        $w->openToFile($ruta);
        $w->addRow(\OpenSpout\Common\Entity\Row::fromValues(['nombre', 'categoria', 'precio_compra', 'precio_venta', 'stock']));
        $w->addRow(\OpenSpout\Common\Entity\Row::fromValues(['Cinto', 'Cintos', 5, '=10*2', 3]));
        $w->close();

        if ($conValorCalculado) {
            // El writer de OpenSpout no escribe el valor calculado; lo agregamos como lo hace Excel.
            $zip = new \ZipArchive();
            $zip->open($ruta);
            $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $this->assertStringContainsString('<f>10*2</f></c>', $xml);
            $zip->addFromString('xl/worksheets/sheet1.xml', str_replace('<f>10*2</f></c>', '<f>10*2</f><v>20</v></c>', $xml));
            $zip->close();
        }

        return $ruta;
    }

    public function test_formula_de_excel_se_lee_con_su_valor_calculado(): void
    {
        [$f] = app(SpreadsheetReader::class)->read($this->xlsxConFormula(true));

        $this->assertEquals(20, $f['precio_venta']);
        $this->assertNotSame('=10*2', $f['precio_venta']);
    }

    public function test_formula_sin_valor_calculado_da_error_de_fila_y_no_un_dato_inventado(): void
    {
        [$f] = app(SpreadsheetReader::class)->read($this->xlsxConFormula(false));
        $this->assertSame('=10*2', $f['precio_venta']);

        $filas = app(\App\Services\Import\ProductImportService::class)->analyze([$f]);

        $this->assertSame(ImportRow::ERROR, $filas[0]['estado']);
    }
}
