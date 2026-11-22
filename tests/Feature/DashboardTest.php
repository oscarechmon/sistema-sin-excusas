<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Attendances\Models\Attendance;
use Modules\Catalog\Models\Product;
use Modules\Contacts\Models\Customer;
use Modules\Inventory\Services\StockService;
use Modules\Packages\Models\CustomerPackage;
use Modules\Packages\Models\Package;
use Modules\Sales\Models\Sale;
use Modules\Sales\Services\SaleService;
use Modules\Staff\Models\Employee;
use Tests\TestCase;

/**
 * Cifras del dashboard: solo ventas completadas y vigentes, cada una en su día,
 * mes y año. El resultado se reutiliza un minuto, pero una venta nueva lo
 * deja al día.
 */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private array $env;

    protected function setUp(): void
    {
        parent::setUp();

        $this->env = $this->seedErp();
        $this->actingAsRole('Administrador', $this->env['company'], $this->env['branch']);
    }

    private function product(string $name, float $price, float $cost): Product
    {
        $product = Product::factory()->create(['name' => $name, 'price' => $price, 'cost' => $cost, 'is_active' => true]);
        app(StockService::class)->entry($product->id, $this->env['warehouse']->id, 100, $cost);

        return $product;
    }

    private function sell(Product $product, int $quantity, ?Carbon $soldAt = null): Sale
    {
        $sale = app(SaleService::class)->checkout([
            'doc_type' => 'ticket',
            'warehouse_id' => $this->env['warehouse']->id,
            'items' => [['product_id' => $product->id, 'quantity' => $quantity]],
            'payments' => [['method' => 'efectivo', 'amount' => (float) $product->price * $quantity]],
        ]);

        if ($soldAt) {
            $sale->forceFill(['sold_at' => $soldAt])->saveQuietly();
        }

        return $sale;
    }

    public function test_las_cifras_cuentan_solo_lo_vendido_en_cada_periodo(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00'));
        $crema = $this->product('Crema', 50, 20);

        $this->sell($crema, 2);                                              // hoy: 100
        $this->sell($crema, 1, Carbon::parse('2026-10-15 00:00:00'));        // hoy, primer segundo: 50
        $this->sell($crema, 1, Carbon::parse('2026-10-14 23:59:59'));        // ayer, este mes: 50
        $this->sell($crema, 1, Carbon::parse('2026-09-30 23:59:59'));        // mes pasado, este año: 50
        $this->sell($crema, 1, Carbon::parse('2025-12-31 23:00:00'));        // año pasado: 50
        app(SaleService::class)->cancel($this->sell($crema, 3));             // anulada: no cuenta
        $this->sell($crema, 4)->delete();                                    // eliminada: no cuenta

        $m = $this->getJson('/api/v1/dashboard/metrics')->assertOk()->json('data');

        $this->assertEquals(150, $m['sales_today']);
        $this->assertSame(2, $m['sales_count_today']);
        $this->assertEquals(200, $m['sales_month']);
        $this->assertEquals(250, $m['sales_year']);
        $this->assertEquals(4, $m['products_sold'], 'Unidades vendidas en el mes.');
        $this->assertEquals(90, $m['profit_today'], '3 unidades × (50 − 20).');
        $this->assertEquals(120, $m['profit_month']);
        $this->assertEquals(150, collect($m['sales_by_day'])->firstWhere('date', '15/10')['total']);
        $this->assertEquals(6, $m['top_products'][0]['qty'], 'El historial completo, sin anuladas ni eliminadas.');

        Carbon::setTestNow();
    }

    public function test_servicios_paquetes_y_sesiones_se_cuentan_aparte_de_los_productos(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00'));
        $crema = $this->product('Crema', 50, 20);
        $facial = Product::factory()->service()->create(['name' => 'Limpieza facial', 'price' => 80, 'is_active' => true]);
        $masaje = Product::factory()->service()->create(['name' => 'Masaje', 'price' => 60, 'is_active' => true]);
        $customer = Customer::factory()->create();
        $employee = Employee::create(['name' => 'Rosa Quispe', 'position' => 'Cosmiatra', 'is_active' => true]);

        $packageId = $this->postJson('/api/v1/packages', [
            'name' => '4 sesiones', 'price' => 400, 'total_sessions' => 4, 'validity_days' => 90, 'service_ids' => [$facial->id],
        ])->assertCreated()->json('data.id');
        $package = Package::findOrFail($packageId);

        $this->sell($crema, 2);
        app(SaleService::class)->checkout([
            'doc_type' => 'ticket',
            'customer_id' => $customer->id,
            'items' => [['product_id' => $facial->id, 'quantity' => 1], ['product_id' => $package->product_id, 'quantity' => 1]],
            'payments' => [['method' => 'efectivo', 'amount' => 480]],
        ]);
        $owned = CustomerPackage::where('customer_id', $customer->id)->sole();

        $attend = fn (Product $service, string $date, ?int $packageId = null) => Attendance::create([
            'customer_id' => $customer->id, 'service_id' => $service->id, 'employee_id' => $employee->id,
            'customer_package_id' => $packageId, 'attended_at' => $date,
        ]);
        $attend($facial, '2026-10-15', $owned->id);   // hoy, de paquete
        $attend($facial, '2026-10-15');               // hoy, suelta
        $attend($masaje, '2026-10-02');               // este mes
        $attend($facial, '2026-09-30');               // mes pasado

        $m = $this->getJson('/api/v1/dashboard/metrics')->assertOk()->json('data');

        $this->assertEquals(2, $m['products_sold'], 'Solo bienes físicos.');
        $this->assertEquals(1, $m['services_sold']);
        $this->assertEquals(80, $m['services_amount_month']);
        $this->assertEquals(1, $m['packages_sold']);
        $this->assertEquals(400, $m['packages_amount_month']);
        $this->assertSame(2, $m['sessions_today']);
        $this->assertSame(3, $m['sessions_month']);
        $this->assertSame(1, $m['sessions_month_package']);
        $this->assertSame(2, collect($m['sessions_by_day'])->firstWhere('date', '15/10')['total']);
        $this->assertSame(1, collect($m['sessions_by_day'])->firstWhere('date', '02/10')['total']);
        $this->assertSame(['Crema'], array_column($m['top_products'], 'name'), 'Los servicios no son «productos más vendidos».');
        $this->assertSame(['name' => 'Limpieza facial', 'sessions' => 3, 'sessions_month' => 2], $m['top_services'][0]);
        $this->assertSame(['name' => 'Masaje', 'sessions' => 1, 'sessions_month' => 1], $m['top_services'][1]);

        // Una sesión nueva se ve al instante, sin esperar el minuto del caché.
        $attend($masaje, '2026-10-15');
        $this->getJson('/api/v1/dashboard/metrics')->assertOk()->assertJsonPath('data.sessions_today', 3);

        Carbon::setTestNow();
    }

    public function test_una_venta_nueva_se_ve_al_instante(): void
    {
        $crema = $this->product('Crema', 50, 20);
        $gel = $this->product('Gel', 30, 10);
        $this->sell($crema, 2);

        $this->getJson('/api/v1/dashboard/metrics')->assertOk()->assertJsonPath('data.top_products.0.name', 'Crema');

        $this->sell($gel, 5);

        $this->getJson('/api/v1/dashboard/metrics')->assertOk()
            ->assertJsonPath('data.sales_today', 250)
            ->assertJsonPath('data.top_products.0.name', 'Gel')
            ->assertJsonPath('data.top_products.0.qty', 5);
    }
}
