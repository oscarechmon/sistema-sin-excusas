<?php

declare(strict_types=1);

namespace Modules\Dashboard\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Attendances\Models\Attendance;
use Modules\Catalog\Models\Product;
use Modules\Contacts\Models\Customer;
use Modules\Inventory\Models\Stock;
use Modules\Sales\Models\Sale;
use Modules\Sales\Models\SaleItem;

/**
 * Agrega las métricas del dashboard a partir de las ventas, el inventario y
 * las sesiones (atenciones) reales. Productos, servicios y paquetes se cuentan
 * por separado: «productos vendidos» son solo bienes físicos.
 * Cada consulta está acotada y agrupada en la base de datos (no en PHP) para
 * mantener el rendimiento con grandes volúmenes.
 *
 * Los periodos se filtran por rango (desde ≤ fecha < hasta) y no con
 * DATE()/YEAR()/MONTH() sobre la columna: así la base usa el índice
 * (status, sold_at) en vez de recorrer todas las ventas.
 *
 * El resultado se reutiliza un minuto (lo comparten todos los usuarios) y
 * cada venta o atención nueva, anulada o eliminada lo descarta: así lo vendido
 * y lo atendido se ve al instante y las demás visitas no recalculan nada.
 */
class DashboardService
{
    private const CACHE_KEY = 'dashboard.metrics';

    private const CACHE_SECONDS = 60;

    public function cached(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn (): array => $this->metrics());
    }

    /** Lo vendido cambió: la próxima visita vuelve a calcular. */
    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    public function metrics(): array
    {
        $today = [Carbon::today(), Carbon::tomorrow()];
        $month = [Carbon::today()->startOfMonth(), Carbon::today()->startOfMonth()->addMonth()];
        $year = [Carbon::today()->startOfYear(), Carbon::today()->startOfYear()->addYear()];

        return [
            'sales_today' => $this->salesTotal($today),
            'sales_month' => $this->salesTotal($month),
            'sales_year' => $this->salesTotal($year),
            'sales_count_today' => $this->completedBetween(Sale::query(), $today)->count(),
            'products_sold' => (float) $this->itemsOfType($month, Product::TYPE_PRODUCT)->sum('sale_items.quantity'),
            'services_sold' => (float) $this->itemsOfType($month, Product::TYPE_SERVICE)->sum('sale_items.quantity'),
            'services_amount_month' => round((float) $this->itemsOfType($month, Product::TYPE_SERVICE)->sum('sale_items.subtotal'), 2),
            'packages_sold' => (float) $this->itemsOfType($month, Product::TYPE_PACKAGE)->sum('sale_items.quantity'),
            'packages_amount_month' => round((float) $this->itemsOfType($month, Product::TYPE_PACKAGE)->sum('sale_items.subtotal'), 2),
            'sessions_today' => $this->sessionsBetween($today)->count(),
            'sessions_month' => $this->sessionsBetween($month)->count(),
            'sessions_month_package' => $this->sessionsBetween($month)->whereNotNull('customer_package_id')->count(),
            'new_customers' => Customer::where('created_at', '>=', $month[0])->where('created_at', '<', $month[1])->count(),
            'out_of_stock' => Stock::where('quantity', '<=', 0)->count(),
            'low_stock' => Stock::whereRaw('stocks.quantity <= (select stock_min from products where products.id = stocks.product_id)')
                ->where('quantity', '>', 0)->count(),
            'profit_today' => $this->profit($today),
            'profit_month' => $this->profit($month),
            'products_stock' => $this->productsStock(),
            'sales_by_day' => $this->salesByDay(),
            'sales_by_category' => $this->salesByCategory(),
            'sessions_by_day' => $this->sessionsByDay(),
            'top_products' => $this->topProducts(),
            'top_services' => $this->topServices(),
            'top_sellers' => $this->topSellers(),
            'recent_sales' => $this->recentSales(),
        ];
    }

    /**
     * Ventas completadas del periodo [desde, hasta).
     *
     * @param  array{0: Carbon, 1: Carbon}  $range
     */
    private function completedBetween(Builder $query, array $range): Builder
    {
        return $query->where('sales.status', 'completed')
            ->where('sales.sold_at', '>=', $range[0])
            ->where('sales.sold_at', '<', $range[1]);
    }

    /**
     * Ítems de las ventas completadas del periodo, unidos a su venta (un JOIN,
     * no una subconsulta por cada ítem).
     *
     * @param  array{0: Carbon, 1: Carbon}  $range
     */
    private function completedItemsBetween(array $range): Builder
    {
        return $this->completedBetween($this->itemsOfLiveSales(), $range);
    }

    /** Ítems unidos a su venta, sin las ventas eliminadas (el JOIN no aplica el SoftDeletes de Sale). */
    private function itemsOfLiveSales(): Builder
    {
        return SaleItem::query()
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->whereNull('sales.deleted_at');
    }

    /**
     * Ítems vendidos en el periodo de un solo tipo: producto (bien físico),
     * servicio o paquete de sesiones.
     *
     * @param  array{0: Carbon, 1: Carbon}  $range
     */
    private function itemsOfType(array $range, string $type): Builder
    {
        return $this->completedItemsBetween($range)
            ->join('products', 'products.id', '=', 'sale_items.product_id')
            ->where('products.type', $type);
    }

    /**
     * Sesiones realizadas (atenciones) del periodo [desde, hasta). La columna
     * es una fecha: se compara contra fechas, no contra fecha y hora.
     *
     * @param  array{0: Carbon, 1: Carbon}  $range
     */
    private function sessionsBetween(array $range): Builder
    {
        return Attendance::query()
            ->where('attendances.attended_at', '>=', $range[0]->toDateString())
            ->where('attendances.attended_at', '<', $range[1]->toDateString());
    }

    /** @param  array{0: Carbon, 1: Carbon}  $range */
    private function salesTotal(array $range): float
    {
        return round((float) $this->completedBetween(Sale::query(), $range)->sum('sales.total'), 2);
    }

    /**
     * Utilidad = suma de (precio - costo) * cantidad de los ítems de ventas completadas.
     *
     * @param  array{0: Carbon, 1: Carbon}  $range
     */
    private function profit(array $range): float
    {
        return round((float) $this->completedItemsBetween($range)
            ->sum(DB::raw('(sale_items.price - sale_items.cost) * sale_items.quantity')), 2);
    }

    /**
     * Stock actual de cada producto activo (para el carrusel del dashboard).
     * Suma las existencias de todos los almacenes en una sola consulta agregada.
     */
    private function productsStock(): array
    {
        return Product::query()
            ->leftJoin('stocks', 'stocks.product_id', '=', 'products.id')
            ->where('products.is_active', true)
            ->where('products.track_stock', true) // Los servicios no tienen stock que mostrar.
            ->whereNull('products.deleted_at')
            ->groupBy('products.id', 'products.name', 'products.stock_min', 'products.image_path')
            ->orderBy('products.name')
            ->limit(60)
            ->get([
                'products.name',
                'products.stock_min',
                'products.image_path',
                DB::raw('COALESCE(SUM(stocks.quantity), 0) as stock'),
            ])
            ->map(fn ($r) => [
                'name' => $r->name,
                'stock' => round((float) $r->stock, 2),
                'stock_min' => (float) $r->stock_min,
                'image_url' => $r->image_path ? Storage::url($r->image_path) : null,
            ])
            ->all();
    }

    /** Ventas de los últimos 14 días agrupadas por fecha. */
    private function salesByDay(): array
    {
        $from = Carbon::today()->subDays(13);

        $rows = $this->completedBetween(Sale::query(), [$from, Carbon::tomorrow()])
            ->groupBy('d')
            ->orderBy('d')
            ->get([DB::raw('DATE(sold_at) as d'), DB::raw('SUM(total) as total')])
            ->keyBy('d');

        // Rellena los días sin ventas con 0 para una serie continua.
        $series = [];
        for ($i = 0; $i < 14; $i++) {
            $date = $from->copy()->addDays($i)->toDateString();
            $series[] = [
                'date' => Carbon::parse($date)->format('d/m'),
                'total' => round((float) ($rows[$date]->total ?? 0), 2),
            ];
        }

        return $series;
    }

    private function salesByCategory(): array
    {
        return $this->itemsOfLiveSales()
            ->join('products', 'products.id', '=', 'sale_items.product_id')
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->where('sales.status', 'completed')
            ->groupBy('categories.id', 'categories.name')
            ->orderByDesc('total')
            ->limit(6)
            ->get([
                DB::raw('COALESCE(categories.name, "Sin categoría") as category'),
                DB::raw('SUM(sale_items.subtotal) as total'),
            ])
            ->map(fn ($r) => ['category' => $r->category, 'total' => round((float) $r->total, 2)])
            ->all();
    }

    /** Sesiones realizadas en los últimos 14 días, día por día. */
    private function sessionsByDay(): array
    {
        $from = Carbon::today()->subDays(13);

        $rows = $this->sessionsBetween([$from, Carbon::tomorrow()])
            ->groupBy('d')
            ->get([DB::raw('DATE(attended_at) as d'), DB::raw('COUNT(*) as total')])
            ->keyBy('d');

        $series = [];
        for ($i = 0; $i < 14; $i++) {
            $date = $from->copy()->addDays($i)->toDateString();
            $series[] = [
                'date' => Carbon::parse($date)->format('d/m'),
                'total' => (int) ($rows[$date]->total ?? 0),
            ];
        }

        return $series;
    }

    /** Solo bienes físicos: los servicios y paquetes tienen su propia lista. */
    private function topProducts(): array
    {
        return $this->itemsOfLiveSales()
            ->join('products', 'products.id', '=', 'sale_items.product_id')
            ->where('products.type', Product::TYPE_PRODUCT)
            ->where('sales.status', 'completed')
            ->groupBy('sale_items.product_id', 'sale_items.description')
            ->orderByDesc('qty')
            ->limit(5)
            ->get([
                'sale_items.description as name',
                DB::raw('SUM(sale_items.quantity) as qty'),
                DB::raw('SUM(sale_items.subtotal) as total'),
            ])
            ->map(fn ($r) => ['name' => $r->name, 'qty' => (float) $r->qty, 'total' => round((float) $r->total, 2)])
            ->all();
    }

    /**
     * Servicios con más sesiones realizadas (historial completo), con las del
     * mes aparte para ver el ritmo actual.
     */
    private function topServices(): array
    {
        $monthStart = Carbon::today()->startOfMonth()->toDateString();

        return Attendance::query()
            ->join('products', 'products.id', '=', 'attendances.service_id')
            ->groupBy('attendances.service_id', 'products.name')
            ->orderByDesc('sessions')
            ->limit(5)
            ->select('products.name')
            ->selectRaw('COUNT(*) as sessions')
            ->selectRaw('SUM(CASE WHEN attendances.attended_at >= ? THEN 1 ELSE 0 END) as sessions_month', [$monthStart])
            ->get()
            ->map(fn ($r) => ['name' => $r->name, 'sessions' => (int) $r->sessions, 'sessions_month' => (int) $r->sessions_month])
            ->all();
    }

    private function topSellers(): array
    {
        return Sale::query()
            ->join('users', 'users.id', '=', 'sales.user_id')
            ->where('sales.status', 'completed')
            ->groupBy('users.id', 'users.name')
            ->orderByDesc('total')
            ->limit(5)
            ->get(['users.name', DB::raw('SUM(sales.total) as total'), DB::raw('COUNT(*) as count')])
            ->map(fn ($r) => ['name' => $r->name, 'total' => round((float) $r->total, 2), 'count' => (int) $r->count])
            ->all();
    }

    private function recentSales(): array
    {
        return Sale::completed()
            ->with('customer:id,name')
            ->orderByDesc('sold_at')
            ->limit(6)
            ->get()
            ->map(fn (Sale $s) => [
                'full_number' => $s->full_number,
                'customer' => $s->customer?->name ?? 'Público general',
                'total' => (float) $s->total,
                'sold_at' => $s->sold_at?->toIso8601String(),
            ])
            ->all();
    }
}
