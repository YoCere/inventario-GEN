<?php

namespace App\Services\Import;

/**
 * Forma de una fila de importación. Es un array (no un objeto) para que viva
 * tal cual en una propiedad de Livewire y se pueda editar en la tabla.
 *
 * Entrada: accion, nombre, categoria, unidad, precio_compra, precio_venta (Bs),
 * stock, stock_minimo, incremento, ref (de dónde salió: "fila 3", "audio #12").
 * Salida de analyze(): estado, mensajes[], incluir, unit_id, product_id.
 */
final class ImportRow
{
    public const CREAR = 'crear';
    public const AUMENTAR = 'aumentar';

    public const OK = 'ok';
    public const AVISO = 'aviso';
    public const ERROR = 'error';
    public const EXISTE = 'existe';
    public const AUMENTO = 'aumento';

    /** @return array<string,mixed> */
    public static function make(array $f): array
    {
        $accion = ($f['accion'] ?? self::CREAR) === self::AUMENTAR ? self::AUMENTAR : self::CREAR;

        return [
            'ref' => (string) ($f['ref'] ?? ''),
            'accion' => $accion,
            'nombre' => trim((string) ($f['nombre'] ?? '')),
            'categoria' => trim((string) ($f['categoria'] ?? '')),
            'unidad' => isset($f['unidad']) && trim((string) $f['unidad']) !== '' ? trim((string) $f['unidad']) : null,
            'precio_compra' => $f['precio_compra'] ?? null,
            'precio_venta' => $f['precio_venta'] ?? null,
            'stock' => $f['stock'] ?? null,
            'stock_minimo' => $f['stock_minimo'] ?? null,
            'incremento' => $f['incremento'] ?? null,
            'incluir' => (bool) ($f['incluir'] ?? true),
            'estado' => self::OK,
            'mensajes' => [],
            'unit_id' => null,
            'product_id' => null,
        ];
    }
}
