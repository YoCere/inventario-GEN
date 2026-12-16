<?php

namespace App\Services\Import;

use App\Models\ProductImportBatch;

/** Esta misma revisión ya se guardó (reintento tras un corte): no se aplicó nada de nuevo. */
class ImportYaGuardada extends ImportException
{
    public function __construct(public readonly ProductImportBatch $lote)
    {
        parent::__construct('Esta importación ya se había guardado.');
    }
}
