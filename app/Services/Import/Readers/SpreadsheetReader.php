<?php

namespace App\Services\Import\Readers;

use App\Services\Import\ImportException;
use App\Services\Import\ImportRow;
use App\Services\Import\ProductImportService;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

/** XLSX o CSV con la fila 1 de encabezados (ver ImportTemplate). */
class SpreadsheetReader
{
    /** encabezado normalizado => campo de ImportRow */
    private const COLUMNAS = [
        'accion' => 'accion',
        'nombre' => 'nombre', 'producto' => 'nombre',
        'categoria' => 'categoria',
        'unidad' => 'unidad', 'unidad_de_medida' => 'unidad', 'se_vende_por' => 'unidad', 'forma_de_venta' => 'unidad',
        'precio_compra' => 'precio_compra', 'precio_de_compra' => 'precio_compra', 'costo' => 'precio_compra',
        'precio_venta' => 'precio_venta', 'precio_de_venta' => 'precio_venta',
        'stock' => 'stock', 'cantidad' => 'stock',
        'stock_minimo' => 'stock_minimo', 'minimo' => 'stock_minimo',
        'aumentar_stock' => 'incremento', 'incremento' => 'incremento',
    ];

    /** @return list<array<string,mixed>> */
    public function read(string $ruta, ?string $extension = null): array
    {
        $extension = strtolower($extension ?? pathinfo($ruta, PATHINFO_EXTENSION));
        $temporal = null;
        if ($extension === 'xlsx') {
            $reader = new XlsxReader();
        } else {
            [$opciones, $temporal] = $this->opcionesCsv($ruta);
            $reader = new CsvReader($opciones);
            $ruta = $temporal ?? $ruta;
        }
        $reader->open($ruta);

        $mapa = null;
        $filas = [];
        try {
            foreach ($reader->getSheetIterator() as $hoja) {
                foreach ($hoja->getRowIterator() as $n => $row) {
                    $valores = array_map(fn ($c) => $this->valorDeCelda($c), $row->getCells());
                    if ($mapa === null) {
                        $mapa = $this->mapear($valores);

                        continue;
                    }
                    if (array_filter($valores, fn ($v) => $v !== null && $v !== '') === []) {
                        continue;
                    }
                    $datos = ['ref' => "fila {$n}"];
                    foreach ($mapa as $i => $campo) {
                        $datos[$campo] = ($valores[$i] ?? '') === '' ? null : $valores[$i];
                    }
                    $datos['accion'] = Str::of((string) ($datos['accion'] ?? ''))->ascii()->lower()->startsWith('aument')
                        ? ImportRow::AUMENTAR : ImportRow::CREAR;
                    $filas[] = ImportRow::make($datos);
                    if (count($filas) > ProductImportService::MAX_FILAS) {
                        throw new ImportException('El archivo tiene más de '.ProductImportService::MAX_FILAS.' filas. Partilo en varios.');
                    }
                }
                break; // solo la primera hoja
            }
        } finally {
            $reader->close();
            if ($temporal !== null) {
                @unlink($temporal);
            }
        }

        return $filas;
    }

    /** Una fórmula vale lo que Excel calculó; sin cálculo (o con 0, ver abajo) queda el texto y la fila da error. */
    private function valorDeCelda(Cell $celda): mixed
    {
        $v = $celda->getValue();
        if ($celda instanceof FormulaCell) {
            // OpenSpout devuelve 0 (o "") cuando el archivo no trae el valor calculado, y no se
            // puede distinguir de un cálculo que dio 0: ante la duda queda el texto "=..." y la
            // fila da error en vez de guardar un cero inventado.
            $calculado = $celda->getComputedValue();
            $v = ($calculado === null || $calculado === '' || $calculado === 0 || $calculado === 0.0) ? $celda->getValue() : $calculado;
        }

        return match (true) {
            is_string($v) => trim($v),
            $v instanceof \DateTimeInterface => $v->format('Y-m-d'),
            default => $v,
        };
    }

    /**
     * Excel en español guarda CSV con «;» y en Windows-1252: detecta ambos.
     *
     * @return array{0: CsvOptions, 1: ?string} opciones y, si hubo que reconvertir, ruta del UTF-8 temporal
     */
    private function opcionesCsv(string $ruta): array
    {
        $opciones = new CsvOptions();
        $contenido = (string) file_get_contents($ruta);
        $temporal = null;

        if (! mb_check_encoding($contenido, 'UTF-8')) {
            $contenido = mb_convert_encoding($contenido, 'UTF-8', 'Windows-1252');
            $temporal = tempnam(sys_get_temp_dir(), 'imp');
            file_put_contents($temporal, $contenido);
        }

        $primera = strtok($contenido, chr(10)) ?: '';
        if (substr_count($primera, ';') > substr_count($primera, ',')) {
            $opciones->FIELD_DELIMITER = ';';
        }

        return [$opciones, $temporal];
    }

    /** @return array<int,string> índice de columna => campo */
    private function mapear(array $encabezados): array
    {
        $mapa = [];
        foreach ($encabezados as $i => $h) {
            $clave = Str::of((string) $h)->ascii()->lower()->squish()->replace(' ', '_')->toString();
            if (isset(self::COLUMNAS[$clave])) {
                $mapa[$i] = self::COLUMNAS[$clave];
            }
        }
        if (! in_array('nombre', $mapa, true)) {
            throw new ImportException('No encontré la columna «nombre». Usá la plantilla (botón «Descargar plantilla»).');
        }

        return $mapa;
    }
}
