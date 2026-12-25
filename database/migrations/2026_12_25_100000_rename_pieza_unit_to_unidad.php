<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * La forma de venta que trae el sistema se llamaba "Pieza", pero lo que la
 * gente dice es "se vende por unidad". Ajustes ya tenía "Unidad" como valor por
 * defecto y no coincidía con nada.
 *
 * Se RENOMBRA en vez de agregar una nueva: los productos existentes ya apuntan
 * a esa fila, y tener "Pieza" y "Unidad" a la vez serían dos nombres para lo
 * mismo. Solo cambia el nombre: el id (lo que guardan los productos) y el
 * símbolo `pza` (lo que usa la facturación) quedan iguales.
 *
 * Si la instancia ya tiene una "Unidad" propia no se toca nada: el nombre es
 * único y esa ya es la opción por defecto. Correrla dos veces no hace nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('units')->where('name', 'Unidad')->exists()) {
            return;
        }

        DB::table('units')->where('name', 'Pieza')->update(['name' => 'Unidad', 'updated_at' => now()]);
    }

    public function down(): void
    {
        if (DB::table('units')->where('name', 'Pieza')->exists()) {
            return;
        }

        DB::table('units')
            ->where('name', 'Unidad')
            ->where('symbol', 'pza')
            ->update(['name' => 'Pieza', 'updated_at' => now()]);
    }
};
