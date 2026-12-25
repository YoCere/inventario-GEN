<?php

namespace Database\Seeders;

use App\Models\Unit;
use Illuminate\Database\Seeder;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;

class UnitSeeder extends Seeder
{
    public function run(): void
    {
        $units = [
            ['name' => 'Unidad',    'symbol' => 'pza'],
            ['name' => 'Caja',      'symbol' => 'cja'],
            ['name' => 'Kilogramo', 'symbol' => 'kg'],
            ['name' => 'Litro',     'symbol' => 'ltr'],
            ['name' => 'Metro',     'symbol' => 'm'],
            ['name' => 'Par',       'symbol' => 'par'],
            ['name' => 'Rollo',     'symbol' => 'roll'],
            ['name' => 'Bolsa',     'symbol' => 'bol'],
            ['name' => 'Docena',    'symbol' => 'doc'],
            ['name' => 'Pallet',    'symbol' => 'plt'],
        ];

        foreach ($units as $unit) {
            // Nombre y símbolo son únicos: si ya hay una con cualquiera de los
            // dos (renombrada por el dueño, o la "Pieza" de antes) se respeta.
            if (Unit::where('symbol', $unit['symbol'])->orWhere('name', $unit['name'])->exists()) {
                continue;
            }

            Unit::create($unit);
        }
    }
}
