<?php

namespace App\Services;

use Carbon\Carbon;
use App\Models\Sale;
use App\Models\Product;
use App\Models\SaleItem;
use App\Enums\DatePeriod;
use Illuminate\Support\Facades\DB;
use App\Models\FinanceTransaction;
use Illuminate\Support\Facades\Cache;

class DashboardStatsService
{
    private const CACHE_VERSION_KEY = 'sales_cache_v';

    /**
     * Get Sales Statistics (Total Revenue, Net Profit, Count)
     */
    public function getSalesStats(Carbon $startDate, Carbon $endDate, string $periodKey): array
    {
        $cacheKey = "dashboard_v{$this->cacheVersion()}_sales_{$periodKey}_{$startDate->format('Ymd')}_{$endDate->format('Ymd')}";

        return Cache::remember($cacheKey, $this->ttlFor($endDate, 15), function () use ($startDate, $endDate) {
            // Optimize: Use aggregate queries instead of loading all models into memory
            $salesData = Sale::whereBetween('sale_date', [$startDate, $endDate])
                ->where('status', 'completed')
                ->selectRaw('COUNT(*) as count, SUM(total) as total_revenue')
                ->first();

            $totalRevenue = $salesData->total_revenue ?? 0;
            $count = $salesData->count ?? 0;

            // COGS = Sum of (Sales Item Quantity * Recorded Cost Price)
            // Using `cost_price` from sale_items ensures we use the HPP at the time of sale.
            $cogs = SaleItem::whereHas('sale', function ($query) use ($startDate, $endDate) {
                    $query->whereBetween('sale_date', [$startDate, $endDate])
                          ->where('status', 'completed');
                })
                ->sum(DB::raw('quantity * cost_price'));

            $grossProfit = $totalRevenue - $cogs;

            return [
                'total_revenue' => (float) $totalRevenue,
                'count' => (int) $count,
                'gross_profit' => (float) $grossProfit,
            ];
        });
    }

    /**
     * Get Cash Flow Statistics (Income, Expense, Net)
     */
    public function getCashFlowStats(Carbon $startDate, Carbon $endDate, string $periodKey): array
    {
        $cacheKey = "dashboard_v{$this->cacheVersion()}_cashflow_{$periodKey}_{$startDate->format('Ymd')}_{$endDate->format('Ymd')}";

        return Cache::remember($cacheKey, $this->ttlFor($endDate, 15), function () use ($startDate, $endDate) {
            // Optimize: Calculate Income and Expense directly in the DB using joins
            $totals = FinanceTransaction::join('finance_categories', 'finance_transactions.finance_category_id', '=', 'finance_categories.id')
                ->whereBetween('finance_transactions.transaction_date', [$startDate, $endDate])
                ->selectRaw('finance_categories.type, SUM(finance_transactions.amount) as total')
                ->groupBy('finance_categories.type')
                ->pluck('total', 'finance_categories.type');

            $income = (float) ($totals['income'] ?? 0);
            $expense = (float) ($totals['expense'] ?? 0);

            return [
                'income' => $income,
                'expense' => $expense,
                'net_cash_flow' => $income - $expense,
            ];
        });
    }

    /**
     * Get Low Stock Products
     */
    public function getLowStockProducts(int $limit = 5): array
    {
        // Cache for 5 minutes as stock levels change frequently.
        return Cache::remember("dashboard_low_stock_{$limit}", now()->addMinutes(5), function () use ($limit) {
            return Product::whereColumn('quantity', '<=', 'min_stock')
                ->where('is_active', true)
                ->orderBy('quantity', 'asc')
                ->limit($limit)
                ->get()
                ->toArray();
        });
    }

    /**
     * Total de productos activos en o bajo su stock mínimo.
     */
    public function getLowStockCount(): int
    {
        return Cache::remember('dashboard_low_stock_count', now()->addMinutes(5), function () {
            return Product::whereColumn('quantity', '<=', 'min_stock')
                ->where('is_active', true)
                ->count();
        });
    }

    /**
     * Versión de las claves de caché de cifras por rango. Una venta regularizada cae en
     * un rango pasado (cacheado 15–30 min); subir la versión invalida todo de una vez.
     */
    public static function bumpCacheVersion(): void
    {
        Cache::add(self::CACHE_VERSION_KEY, 0);
        Cache::increment(self::CACHE_VERSION_KEY);
    }

    private function cacheVersion(): int
    {
        return (int) Cache::get(self::CACHE_VERSION_KEY, 0);
    }

    /**
     * Rangos que incluyen hoy cambian con cada venta: cache corto.
     */
    private function ttlFor(Carbon $endDate, int $minutes): Carbon
    {
        return $endDate->isPast() ? now()->addMinutes($minutes) : now()->addMinute();
    }

    /**
     * Get Top Selling Products
     */
    public function getTopProducts(Carbon $startDate, Carbon $endDate, int $limit = 5): array
    {
         $cacheKey = "dashboard_v{$this->cacheVersion()}_top_products_{$startDate->format('Ymd')}_{$endDate->format('Ymd')}";

         return Cache::remember($cacheKey, now()->addMinutes(30), function () use ($startDate, $endDate, $limit) {
            return SaleItem::select('product_id', DB::raw('SUM(quantity) as total_qty'))
                ->whereHas('sale', function ($query) use ($startDate, $endDate) {
                    $query->whereBetween('sale_date', [$startDate, $endDate])
                          ->where('status', 'completed');
                })
                ->with('product:id,name,sku')
                ->groupBy('product_id')
                ->orderByDesc('total_qty')
                ->limit($limit)
                ->get()
                ->map(function ($item) {
                     return [
                         'product_name' => $item->product->name,
                         'sku' => $item->product->sku,
                         'total_sold' => $item->total_qty
                     ];
                })
                ->toArray();
         });
    }

    /**
     * Get Recent Sales
     */
    public function getRecentSales(int $limit = 5): array
    {
        return Cache::remember("dashboard_recent_sales_{$limit}", now()->addMinutes(1), function () use ($limit) {
            // created_at = momento real de registro (sale_date del POS no trae hora).
            return Sale::with('customer:id,name')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit($limit)
                ->get()
                ->toArray();
        });
    }

    /**
     * Get Sales Chart Data (Daily Trend)
     */
    public function getSalesTrend(Carbon $startDate, Carbon $endDate): array
    {
         $cacheKey = "dashboard_v{$this->cacheVersion()}_sales_trend_{$startDate->format('Ymd')}_{$endDate->format('Ymd')}";

         return Cache::remember($cacheKey, $this->ttlFor($endDate, 30), function () use ($startDate, $endDate) {
            $data = Sale::selectRaw('DATE(sale_date) as date, SUM(total) as total')
                ->whereBetween('sale_date', [$startDate, $endDate])
                ->where('status', 'completed')
                ->groupBy('date')
                ->orderBy('date')
                ->get()
                ->pluck('total', 'date')
                ->toArray();

            // Fill missing dates with 0
            $period = \Carbon\CarbonPeriod::create($startDate, $endDate);
            $chartData = [];

            foreach ($period as $date) {
                $formattedDate = $date->format('Y-m-d');
                $chartData[$formattedDate] = $data[$formattedDate] ?? 0;
            }

            return $chartData;
         });
    }

    /** Hasta cuántos días el gráfico va por día; hasta cuántos, por semana; más, por mes. */
    public const TREND_DAILY_MAX_DAYS = 31;
    public const TREND_WEEKLY_MAX_DAYS = 92;

    /**
     * Ventas del rango agrupadas para que el gráfico siga legible: por día hasta un mes,
     * por semana (lunes a domingo) hasta un trimestre y por mes en rangos más largos.
     * Las semanas y meses de los extremos se recortan al rango.
     *
     * Sale de la serie diaria (una sola consulta agrupada), no de una consulta por barra.
     *
     * @return array{grouping: 'day'|'week'|'month', buckets: array<string, array{start: string, end: string, total: float}>}
     */
    public function getSalesTrendBuckets(Carbon $startDate, Carbon $endDate): array
    {
        $days = (int) $startDate->copy()->startOfDay()->diffInDays($endDate->copy()->startOfDay()) + 1;
        $grouping = match (true) {
            $days <= self::TREND_DAILY_MAX_DAYS => 'day',
            $days <= self::TREND_WEEKLY_MAX_DAYS => 'week',
            default => 'month',
        };

        $rangeStart = $startDate->toDateString();
        $buckets = [];

        foreach ($this->getSalesTrend($startDate, $endDate) as $date => $total) {
            $day = Carbon::createFromFormat('!Y-m-d', $date);
            $key = match ($grouping) {
                'day' => $date,
                'week' => $day->copy()->startOfWeek(Carbon::MONDAY)->toDateString(),
                'month' => $day->copy()->startOfMonth()->toDateString(),
            };
            $key = max($key, $rangeStart);

            $buckets[$key] ??= ['start' => $key, 'end' => $date, 'total' => 0.0];
            $buckets[$key]['end'] = $date;
            $buckets[$key]['total'] += (float) $total;
        }

        return ['grouping' => $grouping, 'buckets' => $buckets];
    }

    /**
     * Get Cash Flow Chart Data (Income vs Expense)
     */
    public function getCashFlowTrend(Carbon $startDate, Carbon $endDate): array
    {
         $cacheKey = "dashboard_v{$this->cacheVersion()}_cashflow_trend_{$startDate->format('Ymd')}_{$endDate->format('Ymd')}";

         return Cache::remember($cacheKey, now()->addMinutes(30), function () use ($startDate, $endDate) {
            // Optimize: Group by date and type at the database level instead of memory
            $transactions = FinanceTransaction::join('finance_categories', 'finance_transactions.finance_category_id', '=', 'finance_categories.id')
                ->whereBetween('finance_transactions.transaction_date', [$startDate, $endDate])
                ->selectRaw('DATE(finance_transactions.transaction_date) as date, finance_categories.type, SUM(finance_transactions.amount) as total')
                ->groupBy('date', 'finance_categories.type')
                ->get();

            // Structure data
            $grouped = [];
            foreach ($transactions as $t) {
                $grouped[$t->date][$t->type] = $t->total;
            }

            // Fill missing dates
            $period = \Carbon\CarbonPeriod::create($startDate, $endDate);
            $incomeData = [];
            $expenseData = [];

            foreach ($period as $date) {
                $formattedDate = $date->format('Y-m-d');
                $incomeData[$formattedDate] = (float) ($grouped[$formattedDate]['income'] ?? 0);
                $expenseData[$formattedDate] = (float) ($grouped[$formattedDate]['expense'] ?? 0);
            }

            return [
                'income' => $incomeData,
                'expense' => $expenseData,
            ];
         });
    }

    /**
     * Get Top Customers by Revenue
     */
    public function getTopCustomers(Carbon $startDate, Carbon $endDate, int $limit = 5): array
    {
         $cacheKey = "dashboard_v{$this->cacheVersion()}_top_customers_{$startDate->format('Ymd')}_{$endDate->format('Ymd')}";

         return Cache::remember($cacheKey, now()->addMinutes(30), function () use ($startDate, $endDate, $limit) {
            return Sale::select('customer_id', DB::raw('SUM(total) as total_spent'))
                ->whereBetween('sale_date', [$startDate, $endDate])
                ->where('status', 'completed')
                ->whereNotNull('customer_id')
                ->with('customer:id,name,phone')
                ->groupBy('customer_id')
                ->orderByDesc('total_spent')
                ->limit($limit)
                ->get()
                ->map(function ($item) {
                     return [
                         'customer_name' => $item->customer->name ?? 'Desconocido',
                         'phone' => $item->customer->phone ?? '-',
                         'total_spent' => $item->total_spent
                     ];
                })
                ->toArray();
         });
    }

    /**
     * Get Expense Breakdown by Category
     */
    public function getExpenseBreakdown(Carbon $startDate, Carbon $endDate): array
    {
         $cacheKey = "dashboard_v{$this->cacheVersion()}_expense_breakdown_{$startDate->format('Ymd')}_{$endDate->format('Ymd')}";

         return Cache::remember($cacheKey, now()->addMinutes(30), function () use ($startDate, $endDate) {
            return FinanceTransaction::select('finance_category_id', DB::raw('SUM(amount) as total_amount'))
                ->whereBetween('transaction_date', [$startDate, $endDate])
                ->whereHas('category', function ($query) {
                    $query->where('type', 'expense');
                })
                ->with('category:id,name,type')
                ->groupBy('finance_category_id')
                ->orderByDesc('total_amount')
                ->get()
                ->map(function ($item) {
                     return [
                         'category_name' => $item->category->name ?? 'Sin categoría',
                         'total_amount' => $item->total_amount
                     ];
                })
                ->toArray();
         });
    }
}
