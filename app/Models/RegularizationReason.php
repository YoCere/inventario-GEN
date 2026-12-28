<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class RegularizationReason extends Model
{
    /** Motivo que dispara el recordatorio de facturas de contingencia (Art. 29 RND 102100000011). */
    public const CONTINGENCY = 'Corte de luz o internet (contingencia)';

    protected $fillable = ['name', 'normalized', 'is_active', 'created_by'];

    protected $casts = ['is_active' => 'boolean'];

    public static function normalize(string $name): string
    {
        return mb_substr(trim(preg_replace('/\s+/', ' ', mb_strtolower(Str::ascii($name)))), 0, 80);
    }

    /** Reutiliza el motivo si ya existe escrito de otra forma ("NO se registró  a tiempo"). */
    public static function findOrCreateByName(string $name, ?int $userId = null): self
    {
        $name = trim(preg_replace('/\s+/', ' ', $name));

        $reason = static::firstOrCreate(
            ['normalized' => static::normalize($name)],
            ['name' => mb_substr($name, 0, 80), 'is_active' => true, 'created_by' => $userId],
        );

        if (! $reason->is_active) {
            $reason->update(['is_active' => true]);
        }

        return $reason;
    }

    public function isContingency(): bool
    {
        return $this->normalized === static::normalize(self::CONTINGENCY);
    }
}
