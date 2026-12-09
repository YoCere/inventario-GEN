<?php

namespace App\Services\Import\Readers;

use App\Services\Import\ImportException;
use App\Services\Import\ImportRow;
use Illuminate\Support\Str;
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
        'unidad' => 'unidad', 'unidad_de_medida' => 'unidad',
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
        $reader = $extension === 'xlsx' ? new XlsxReader() : new CsvReader();
        $reader->open($ruta);

        $mapa = null;
        $filas = [];
        try {
            foreach ($reader->getSheetIterator() as $hoja) {
                foreach ($hoja->getRowIterator() as $n => $row) {
                    $valores = array_map(fn ($v) => is_string($v) ? trim($v) : $v, $row->toArray());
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
                }
                break; // solo la primera hoja
            }
        } finally {
            $reader->close();
        }

        return $filas;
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
