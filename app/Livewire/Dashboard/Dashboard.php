<?php

namespace App\Livewire\Dashboard;

use Carbon\Carbon;
use Livewire\Attributes\Url;
use Livewire\Component;
use App\Enums\DatePeriod;
use App\Models\AccountingPeriod;
use App\Models\Product;
use App\Models\Sale;
use App\Services\DashboardStatsService;
use App\Support\BusinessTime;

class Dashboard extends Component
{
    /** Períodos que ofrece el selector de Inicio, en el orden en que se muestran. */
    public const PERIOD_OPTIONS = [
        DatePeriod::TODAY,
        DatePeriod::LAST_7_DAYS,
        DatePeriod::THIS_MONTH,
        DatePeriod::LAST_MONTH,
        DatePeriod::THIS_YEAR,
        DatePeriod::CUSTOM,
    ];

    /** Rango personalizado más largo que se acepta (un año, bisiesto incluido). */
    public const MAX_CUSTOM_DAYS = 366;

    #[Url(as: 'periodo', except: 'today')]
    public string $dateFilter = DatePeriod::TODAY->value;

    #[Url(as: 'desde')]
    public ?string $customStartDate = null;

    #[Url(as: 'hasta')]
    public ?string $customEndDate = null;

    public array $stats = [];
    public array $lowStockProducts = [];
    public int $lowStockCount = 0;
    public array $recentSales = [];

    /** Barras del gráfico, por fecha de inicio de cada barra (Y-m-d local). */
    public array $chartBars = [];
    /** 'day' | 'week' | 'month' */
    public string $chartGrouping = 'day';
    /** Rango que reflejan las cifras, en texto ("1 al 25 de diciembre de 2026"). */
    public string $rangeLabel = '';
    public string $chartTitle = '';

    public function mount(DashboardStatsService $service)
    {
        // La URL se puede editar a mano: un período desconocido vuelve a "Hoy" y las
        // fechas sueltas solo valen junto a "Personalizado".
        if (! in_array(DatePeriod::tryFrom($this->dateFilter), self::PERIOD_OPTIONS, true)) {
            $this->dateFilter = DatePeriod::TODAY->value;
        }
        if ($this->dateFilter !== DatePeriod::CUSTOM->value) {
            $this->customStartDate = $this->customEndDate = null;
        }

        $this->loadStats($service);
    }

    public function setPeriod(string $period): void
    {
        $selected = DatePeriod::tryFrom($period);
        $selected = in_array($selected, self::PERIOD_OPTIONS, true) ? $selected : DatePeriod::TODAY;

        if ($selected === DatePeriod::CUSTOM) {
            // Arranca con el rango que se está viendo, para que las fechas no queden vacías.
            if (! $this->customStartDate || ! $this->customEndDate) {
                [$start, $end] = $this->resolveRange();
                $this->customStartDate = $start->toDateString();
                $this->customEndDate = $end->toDateString();
            }
        } else {
            $this->customStartDate = $this->customEndDate = null;
        }

        $this->dateFilter = $selected->value;
        $this->loadStats(app(DashboardStatsService::class));
    }

    /** Rango elegido en el calendario: un solo viaje al servidor con las dos fechas. */
    public function applyCustomRange(string $start, string $end): void
    {
        $this->dateFilter = DatePeriod::CUSTOM->value;
        $this->customStartDate = $start;
        $this->customEndDate = $end;
        $this->loadStats(app(DashboardStatsService::class));
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['customStartDate', 'customEndDate'], true)
            && $this->dateFilter === DatePeriod::CUSTOM->value) {
            $this->loadStats(app(DashboardStatsService::class));
        }
    }

    public function loadStats(DashboardStatsService $service)
    {
        $this->resetErrorBag('customRange');
        if ($this->dateFilter === DatePeriod::CUSTOM->value && ($error = $this->customRangeError())) {
            $this->addError('customRange', $error);
        }

        [$startDate, $endDate] = $this->resolveRange();
        $this->rangeLabel = self::formatRange($startDate, $endDate);

        // La clave de cache lleva las fechas: con eso alcanza para distinguir rangos.
        $salesStats = $service->getSalesStats($startDate, $endDate, 'range');

        $this->stats = [
            'total_sales' => $salesStats['total_revenue'],
            'sales_count' => $salesStats['count'],
            'gross_profit' => $salesStats['gross_profit'],
        ];

        // Caja solo se consulta si el usuario puede verla.
        if (auth()->user()?->can('finance.view')) {
            $cashFlowStats = $service->getCashFlowStats($startDate, $endDate, 'range');
            $this->stats += [
                'income' => $cashFlowStats['income'],
                'expense' => $cashFlowStats['expense'],
                'net_cash_flow' => $cashFlowStats['net_cash_flow'],
            ];
        }

        $this->lowStockProducts = $service->getLowStockProducts(5);
        $this->lowStockCount = $service->getLowStockCount();
        $this->recentSales = $service->getRecentSales(4);

        // Un gráfico de una sola barra no dice nada: con un solo día ("Hoy", o un
        // personalizado de un día) se muestran los 7 días que terminan en ese día, como
        // siempre mostró Inicio. Con un rango más largo, el gráfico es ese rango.
        $singleDay = $startDate->isSameDay($endDate);
        [$chartStart, $chartEnd] = $singleDay
            ? [$endDate->copy()->subDays(6)->startOfDay(), $endDate]
            : [$startDate, $endDate];

        $trend = $service->getSalesTrendBuckets($chartStart, $chartEnd);
        $this->chartGrouping = $trend['grouping'];
        $this->chartBars = $this->buildBars($trend['grouping'], $trend['buckets']);
        $this->chartTitle = match (true) {
            $singleDay && $endDate->isSameDay(BusinessTime::now()) => 'Ventas de los últimos 7 días',
            $singleDay => 'Ventas de los 7 días hasta el ' . $endDate->copy()->locale('es')->isoFormat('D [de] MMMM'),
            $trend['grouping'] === 'week' => 'Ventas por semana',
            $trend['grouping'] === 'month' => 'Ventas por mes',
            default => 'Ventas por día',
        };
    }

    /** Ticket promedio en centavos, null si no hubo ventas. */
    public function getAverageTicketProperty(): ?float
    {
        $count = (int) ($this->stats['sales_count'] ?? 0);

        return $count > 0 ? ((float) $this->stats['total_sales']) / $count : null;
    }

    /** Cuántos Bs quedan de ganancia por cada Bs 100 vendidos. */
    public function getProfitPerHundredProperty(): ?int
    {
        $sales = (float) ($this->stats['total_sales'] ?? 0);

        return $sales > 0 ? (int) round(((float) $this->stats['gross_profit']) / $sales * 100) : null;
    }

    /**
     * Rango que se analiza, en hora local del negocio.
     *
     * Con app.timezone=UTC, now() ya cambió de día a las 20:00 locales: "Hoy" dejaba
     * fuera las ventas de la noche y las sumaba al día siguiente. Los períodos que
     * terminan en el futuro (este mes, este año) se cortan en hoy: así el texto y el
     * gráfico muestran lo transcurrido y no barras vacías por delante.
     *
     * Un personalizado inválido o incompleto cae a "Hoy" (el error se muestra aparte).
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    protected function resolveRange(): array
    {
        $period = DatePeriod::tryFrom($this->dateFilter);

        if ($period === DatePeriod::CUSTOM) {
            return $this->customRangeError() === null
                ? [BusinessTime::startOfDay($this->customStartDate), BusinessTime::endOfDay($this->customEndDate)]
                : BusinessTime::dayRange();
        }

        [$start, $end] = BusinessTime::periodRange($period?->value ?? '') ?? BusinessTime::dayRange();
        $endOfToday = BusinessTime::endOfDay();

        return [$start, $end->greaterThan($endOfToday) ? $endOfToday : $end];
    }

    /** Por qué el rango personalizado no sirve, o null si está bien. */
    protected function customRangeError(): ?string
    {
        if (! $this->customStartDate || ! $this->customEndDate) {
            return 'Faltan las fechas: elige «Desde» y «Hasta».';
        }

        if (! self::isDate($this->customStartDate) || ! self::isDate($this->customEndDate)) {
            return 'Alguna de las fechas no es válida.';
        }

        // Y-m-d se compara bien como texto.
        if ($this->customStartDate > $this->customEndDate) {
            return 'La fecha «Desde» no puede ser posterior a «Hasta».';
        }

        if ($this->customEndDate > BusinessTime::todayString()) {
            return 'No se pueden elegir fechas futuras: «Hasta» puede ser como máximo hoy.';
        }

        $lastAllowed = Carbon::createFromFormat('!Y-m-d', $this->customStartDate)->addDays(self::MAX_CUSTOM_DAYS - 1);
        if ($this->customEndDate > $lastAllowed->toDateString()) {
            return 'El rango puede ser de hasta ' . self::MAX_CUSTOM_DAYS . ' días (un año). Acorta las fechas.';
        }

        return null;
    }

    /** Fecha real en formato Y-m-d (rechaza 2026-02-30 y texto suelto). */
    private static function isDate(string $value): bool
    {
        $date = \DateTime::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    /** "25 de diciembre de 2026", "1 al 25 de diciembre de 2026", "28 de noviembre al 4 de diciembre de 2026"... */
    public static function formatRange(Carbon $start, Carbon $end): string
    {
        $start = $start->copy()->locale('es');
        $end = $end->copy()->locale('es');
        $full = 'D [de] MMMM [de] YYYY';

        return match (true) {
            $start->isSameDay($end) => $start->isoFormat($full),
            $start->isSameMonth($end) => $start->isoFormat('D') . ' al ' . $end->isoFormat($full),
            $start->isSameYear($end) => $start->isoFormat('D [de] MMMM') . ' al ' . $end->isoFormat($full),
            default => $start->isoFormat($full) . ' al ' . $end->isoFormat($full),
        };
    }

    public function render()
    {
        $user = auth()->user();
        $localNow = BusinessTime::now()->locale('es');
        $hour = (int) $localNow->format('G');

        $onboarding = null;
        if ($user?->hasRole('emprendedor')) {
            $hasProducts = Product::query()->exists();
            $hasSales = Sale::query()->exists();
            if (! ($hasProducts && $hasSales)) {
                $onboarding = ['products' => $hasProducts, 'sales' => $hasSales];
            }
        }

        return view('livewire.dashboard.dashboard', [
            'greeting' => $hour < 12 ? 'Buenos días' : ($hour < 19 ? 'Buenas tardes' : 'Buenas noches'),
            'firstName' => strtok((string) $user?->name, ' ') ?: '',
            'todayLabel' => $localNow->isoFormat('dddd D [de] MMMM'),
            'periodAlert' => $user?->isAdmin() ? AccountingPeriod::dashboardAlert() : null,
            'onboarding' => $onboarding,
        ]);
    }

    /**
     * Barras listas para la vista: etiqueta, monto, alto relativo y si incluyen hoy.
     *
     * Con más de 8 barras las etiquetas se ralean (una de cada N) para que entren a
     * 390 px de ancho; el detalle de cada barra queda en su title/aria-label.
     *
     * @param  array<string, array{start: string, end: string, total: float}>  $buckets
     */
    protected function buildBars(string $grouping, array $buckets): array
    {
        $count = count($buckets);
        $max = max(array_column($buckets, 'total') ?: [0]);
        $todayKey = BusinessTime::todayString();
        $labelEvery = $count > 8 ? (int) ceil($count / 7) : 1;
        $multiYear = $count > 0 && substr(array_key_first($buckets), 0, 4) !== substr(array_key_last($buckets), 0, 4);

        $bars = [];
        $i = 0;
        foreach ($buckets as $key => $bucket) {
            $start = Carbon::createFromFormat('!Y-m-d', $bucket['start'])->locale('es');
            $end = Carbon::createFromFormat('!Y-m-d', $bucket['end'])->locale('es');
            $isCurrent = $bucket['start'] <= $todayKey && $todayKey <= $bucket['end'];

            $label = match (true) {
                $grouping === 'month' => ucfirst(rtrim($start->isoFormat('MMM'), '.')) . ($multiYear ? ' ' . $start->format('y') : ''),
                $grouping === 'day' && $count <= 7 => $isCurrent ? 'Hoy' : ucfirst(rtrim($start->isoFormat('ddd'), '.')),
                default => rtrim($start->isoFormat('D MMM'), '.'),
            };

            $bars[$key] = [
                'label' => $label,
                'show_label' => $i % $labelEvery === 0,
                'title' => $grouping === 'day'
                    ? ucfirst($start->isoFormat('dddd D [de] MMMM'))
                    : ucfirst(self::formatRange($start, $end)),
                'total' => (float) $bucket['total'],
                'height' => $max > 0 ? max(2, (int) round(((float) $bucket['total']) / $max * 100)) : 2,
                'is_current' => $isCurrent,
            ];
            $i++;
        }

        return $bars;
    }
}
