<?php

namespace App\Services\Import;

use RuntimeException;

/** No se aplicó nada. `filas` dice cuáles y por qué, para mostrarlas en pantalla. */
class ImportException extends RuntimeException
{
    /** @param list<string> $detalles */
    public function __construct(string $mensaje, public readonly array $detalles = [])
    {
        parent::__construct($mensaje);
    }
}
