<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una importación aplicada. `effects` guarda lo justo para deshacerla:
 * creados[{product_id, quantity}], aumentos[{product_id, antes{}, despues{}}],
 * categorias[ids creadas por este lote].
 */
class ProductImportBatch extends Model
{
    public const APLICADO = 'aplicado';
    public const DESHECHO = 'deshecho';

    protected $fillable = ['user_id', 'source_name', 'status', 'summary', 'effects', 'undone_at', 'undone_by'];

    protected $casts = [
        'summary' => 'array',
        'effects' => 'array',
        'undone_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function puedeDeshacerse(): bool
    {
        return $this->status === self::APLICADO;
    }
}
