<?php

namespace App\Services\Import\Readers;

use App\Services\Import\ImportException;
use App\Services\Import\ImportRow;
use App\Services\Import\ProductImportService;

/**
 * JSON que sale de transcribir audios de inventario:
 * productos_nuevos[] (nombre, categoria, precio_compra, precio_venta, stock,
 * stock_minimo, unidad_medida, numero_audio) y
 * actualizaciones_productos_existentes[] (nombre, incremento_stock,
 * nuevo_precio_compra, nuevo_precio_venta).
 */
class InventoryJsonReader
{
    /** @return list<array<string,mixed>> */
    public function read(string $ruta): array
    {
        $datos = json_decode((string) file_get_contents($ruta), true);
        if (! is_array($datos) || (! isset($datos['productos_nuevos']) && ! isset($datos['actualizaciones_productos_existentes']))) {
            throw new ImportException('El JSON no tiene el formato esperado (productos_nuevos / actualizaciones_productos_existentes).');
        }

        $total = (is_array($datos['productos_nuevos'] ?? null) ? count($datos['productos_nuevos']) : 0)
            + (is_array($datos['actualizaciones_productos_existentes'] ?? null) ? count($datos['actualizaciones_productos_existentes']) : 0);
        if ($total > ProductImportService::MAX_FILAS) {
            throw new ImportException('El archivo tiene más de '.ProductImportService::MAX_FILAS.' filas. Partilo en varios.');
        }

        $filas = [];
        foreach ($datos['productos_nuevos'] ?? [] as $i => $p) {
            $filas[] = ImportRow::make([
                'ref' => isset($p['numero_audio']) ? "audio #{$p['numero_audio']}" : 'producto '.($i + 1),
                'accion' => ImportRow::CREAR,
                'nombre' => $p['nombre'] ?? '',
                'categoria' => $p['categoria'] ?? '',
                'unidad' => $p['unidad_medida'] ?? null,
                'precio_compra' => $p['precio_compra'] ?? null,
                'precio_venta' => $p['precio_venta'] ?? null,
                'stock' => $p['stock'] ?? null,
                'stock_minimo' => $p['stock_minimo'] ?? null,
            ]);
        }
        foreach ($datos['actualizaciones_productos_existentes'] ?? [] as $i => $a) {
            $filas[] = ImportRow::make([
                'ref' => 'aumento '.($i + 1),
                'accion' => ImportRow::AUMENTAR,
                'nombre' => $a['nombre'] ?? '',
                'incremento' => $a['incremento_stock'] ?? null,
                'precio_compra' => $a['nuevo_precio_compra'] ?? null,
                'precio_venta' => $a['nuevo_precio_venta'] ?? null,
            ]);
        }

        return $filas;
    }
}
