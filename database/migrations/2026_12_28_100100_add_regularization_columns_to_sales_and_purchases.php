<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Marca de regularización: motivo + nota. null = registro normal (hecho en el momento). */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['sales', 'purchases'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->foreignId('regularization_reason_id')->nullable()
                    ->constrained('regularization_reasons')->nullOnDelete();
                $table->string('regularization_note', 255)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['sales', 'purchases'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropConstrainedForeignId('regularization_reason_id');
                $table->dropColumn('regularization_note');
            });
        }
    }
};
