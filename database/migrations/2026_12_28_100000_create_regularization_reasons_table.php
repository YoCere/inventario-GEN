<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Catálogo de motivos de regularización (ventas y compras registradas tarde).
 * Los genéricos se siembran aquí porque producción no corre seeders.
 */
return new class extends Migration
{
    public const GENERIC = [
        'No se registró a tiempo',
        'Corte de luz o internet (contingencia)',
        'Venta o compra fuera del local',
        'Error de carga corregido',
        'Factura del proveedor llegó después',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('regularization_reasons')) {
            Schema::create('regularization_reasons', function (Blueprint $table) {
                $table->id();
                $table->string('name', 80);
                $table->string('normalized', 80)->unique();
                $table->boolean('is_active')->default(true);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        $now = now();
        // Misma normalización que RegularizationReason::normalize (no se usa el modelo
        // en migraciones para que un cambio futuro del modelo no las rompa).
        DB::table('regularization_reasons')->insertOrIgnore(array_map(fn (string $name) => [
            'name' => $name,
            'normalized' => trim(preg_replace('/\s+/', ' ', mb_strtolower(Str::ascii($name)))),
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ], self::GENERIC));
    }

    public function down(): void
    {
        Schema::dropIfExists('regularization_reasons');
    }
};
