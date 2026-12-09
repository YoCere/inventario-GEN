<?php

namespace App\Services\Import;

/**
 * Forma de una fila de importación. Es un array (no un objeto) para que viva
 * tal cual en una propiedad de Livewire y se pueda editar en la tabla.
 *
 * Entrada: accion, nombre, categoria, unidad, precio_compra, precio_venta (Bs),
 * stock, stock_minimo, incremento, ref (de dónde salió: "fila 3", "audio #12").
 * Salida de analyze(): estado, mensajes[], incluir, unit_id, product_id,
 * era_existe (estaba marcada «ya existe» y se desmarcó sola: si cambia el nombre se vuelve a incluir).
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
        $unidad = self::texto($f['unidad'] ?? null);

        return [
            'ref' => self::texto($f['ref'] ?? null),
            'accion' => $accion,
            'nombre' => self::texto($f['nombre'] ?? null),
            'categoria' => self::texto($f['categoria'] ?? null),
            'unidad' => $unidad !== '' ? $unidad : null,
            'precio_compra' => self::valor($f['precio_compra'] ?? null),
            'precio_venta' => self::valor($f['precio_venta'] ?? null),
            'stock' => self::valor($f['stock'] ?? null),
            'stock_minimo' => self::valor($f['stock_minimo'] ?? null),
            'incremento' => self::valor($f['incremento'] ?? null),
            'incluir' => (bool) ($f['incluir'] ?? true),
            'era_existe' => (bool) ($f['era_existe'] ?? false),
            'estado' => self::OK,
            'mensajes' => [],
            'unit_id' => null,
            'product_id' => null,
        ];
    }

    /** Texto limpio; lo que no es texto (arrays manipulados desde el navegador) cuenta como vacío. */
    private static function texto(mixed $v): string
    {
        return is_scalar($v) ? trim((string) $v) : '';
    }

    private static function valor(mixed $v): mixed
    {
        return is_scalar($v) ? $v : null;
    }
}
