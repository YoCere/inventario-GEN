<?php

namespace App\Enums;

enum DatePeriod: string
{
    case TODAY = 'today';
    case YESTERDAY = 'yesterday';
    case LAST_7_DAYS = 'last_7_days';
    case THIS_WEEK = 'this_week';
    case THIS_MONTH = 'this_month';
    case LAST_MONTH = 'last_month';
    case THIS_YEAR = 'this_year';
    case CUSTOM = 'custom';

    public function label(): string
    {
        return match($this) {
            self::TODAY => 'Hoy',
            self::YESTERDAY => 'Ayer',
            self::LAST_7_DAYS => 'Últimos 7 días',
            self::THIS_WEEK => 'Esta semana',
            self::THIS_MONTH => 'Este mes',
            self::LAST_MONTH => 'Mes pasado',
            self::THIS_YEAR => 'Este año',
            self::CUSTOM => 'Personalizado',
        };
    }
}
