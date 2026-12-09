<?php

namespace App\Http\Controllers;

use App\Services\Import\ImportTemplate;

class ProductImportTemplateController extends Controller
{
    public function __invoke(ImportTemplate $plantilla)
    {
        return response()->download($plantilla->crear(), 'plantilla-productos.xlsx')->deleteFileAfterSend();
    }
}
