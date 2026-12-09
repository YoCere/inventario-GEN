<?php

namespace App\Services\Import;

use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/** Plantilla XLSX para cargar productos desde Excel. */
class ImportTemplate
{
    public const ENCABEZADOS = ['accion', 'nombre', 'categoria', 'unidad', 'precio_compra', 'precio_venta', 'stock', 'stock_minimo', 'aumentar_stock'];

    /** @return string ruta del archivo temporal */
    public function crear(): string
    {
        // Nombre propio (no tempnam): tempnam crea un archivo vacío que quedaría huérfano.
        $ruta = sys_get_temp_dir().DIRECTORY_SEPARATOR.'plantilla-'.Str::uuid().'.xlsx';
        $w = new Writer();
        $w->openToFile($ruta);
        $w->addRow(Row::fromValues(self::ENCABEZADOS));
        $w->addRow(Row::fromValues(['crear', 'Billetera de cuero (ejemplo)', 'Billeteras', 'unidad', 80, 130, 8, 2, '']));
        $w->addRow(Row::fromValues(['aumentar', 'Nombre exacto de un producto que ya existe (ejemplo)', '', '', '', 150, '', '', 60]));
        $w->close();

        return $ruta;
    }
}
