<?php

namespace App\Support;

use App\Enums\AccountingPeriodStatus;
use App\Models\AccountingPeriod;
use App\Models\Setting;
use Illuminate\Support\Carbon;

/**
 * Hasta qué fecha atrás se puede regularizar (registrar tarde) una venta o compra.
 *
 * Fuente: RND 102100000011 (SIN). Con facturación activada, el Registro de Compras y
 * Ventas de un mes se cierra el día 10 del mes siguiente (Art. 43.V, 45.I, 46.I):
 * se permite el mes actual, y el anterior solo hasta el día 10 inclusive. Siempre,
 * además, la fecha debe caer en un período contable abierto.
 *
 * Solo lee: no usa AccountingPeriod::resolveOpenForDate porque ese cierra/crea
 * períodos (AutoCloser) y validar no puede tener efectos.
 */
class RegularizationWindow
{
    /** Último día del mes siguiente en que todavía se puede registrar ese mes. */
    public const CLOSING_DAY = 10;

    /** Primer día permitido por la regla del día 10, o null si no aplica (sin facturación). */
    public static function earliestDate(): ?Carbon
    {
        if (Setting::get('facturacion_activada', '0') !== '1') {
            return null;
        }

        $today = BusinessTime::today();

        return $today->day <= self::CLOSING_DAY
            ? $today->copy()->subMonthNoOverflow()->startOfMonth()
            : $today->copy()->startOfMonth();
    }

    /**
     * Valida la fecha (y hora) de la operación. Devuelve el mensaje de error o null si vale.
     */
    public static function check(Carbon $operation): ?string
    {
        if ($operation->greaterThan(BusinessTime::now())) {
            return 'La fecha de la operación no puede ser futura.';
        }

        $day = $operation->copy()->startOfDay();

        $earliest = static::earliestDate();
        if ($earliest && $day->lessThan($earliest)) {
            $month = $day->copy()->locale('es')->isoFormat('MMMM YYYY');

            return "El registro de {$month} ya cerró (día " . self::CLOSING_DAY . '). '
                . 'Consulta a tu contador: requiere rectificación (Art. 48 RND 102100000011).';
        }

        return static::periodError($day->toDateString());
    }

    private static function periodError(string $date): ?string
    {
        $covering = AccountingPeriod::query()
            ->whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date)
            ->orderByRaw('status = ? desc', [AccountingPeriodStatus::Open->value])
            ->first();

        if ($covering?->status === AccountingPeriodStatus::Open) {
            return null;
        }

        if ($covering) {
            return "El período contable {$covering->name} está cerrado. Pide al contador reabrirlo o elige otra fecha.";
        }

        // Sin período que la cubra pero con uno abierto vencido antes: es el mismo caso
        // que una venta normal de hoy, y el asiento lo resuelve igual (cierra/extiende).
        $expiredOpen = AccountingPeriod::query()
            ->where('status', AccountingPeriodStatus::Open->value)
            ->whereDate('end_date', '<', $date)
            ->exists();

        return $expiredOpen
            ? null
            : 'No hay un período contable abierto para el ' . Carbon::parse($date)->format('d/m/Y')
                . '. Pide al contador abrirlo o elige otra fecha.';
    }
}
