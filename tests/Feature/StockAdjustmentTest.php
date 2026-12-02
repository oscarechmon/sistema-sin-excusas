<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Catalog\Models\Product;
use Modules\Inventory\Models\InventoryMovement;
use Tests\TestCase;

/** Cambiar el stock a mano desde la lista de productos (sumar o corregir). */
class StockAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    private int $warehouseId;

    protected function setUp(): void
    {
        parent::setUp();
        $env = $this->seedErp();
        $this->actingAsRole('Logística', $env['company'], $env['branch']);
        $this->warehouseId = $env['warehouse']->id;
        $this->product = Product::factory()->create(['cost' => 10, 'price' => 20]);
    }

    public function test_add_sums_to_the_default_warehouse_of_a_product_never_bought(): void
    {
        $this->postJson('/api/v1/inventory/adjustments', ['product_id' => $this->product->id, 'mode' => 'add', 'quantity' => 12])
            ->assertCreated();
        $this->postJson('/api/v1/inventory/adjustments', ['product_id' => $this->product->id, 'mode' => 'add', 'quantity' => 3])
            ->assertCreated();

        $stock = $this->product->stocks()->where('warehouse_id', $this->warehouseId)->first();
        $this->assertEquals(15, (float) $stock->quantity);
        $this->assertEquals(10, (float) $stock->avg_cost);
        $this->assertDatabaseHas('inventory_movements', [
            'product_id' => $this->product->id,
            'type' => InventoryMovement::TYPE_IN,
            'balance' => 15,
        ]);
    }

    public function test_set_leaves_the_counted_quantity_and_values_it_at_product_cost(): void
    {
        $this->postJson('/api/v1/inventory/adjustments', ['product_id' => $this->product->id, 'quantity' => 7, 'notes' => 'Conteo'])
            ->assertCreated();

        $stock = $this->product->stocks()->where('warehouse_id', $this->warehouseId)->first();
        $this->assertEquals(7, (float) $stock->quantity);
        $this->assertEquals(10, (float) $stock->avg_cost);
        $this->assertEquals(7.0, $this->product->fresh()->current_stock);
    }

    public function test_rejects_adding_zero_and_services(): void
    {
        $this->postJson('/api/v1/inventory/adjustments', ['product_id' => $this->product->id, 'mode' => 'add', 'quantity' => 0])
            ->assertUnprocessable();

        $service = Product::factory()->create(['type' => Product::TYPE_SERVICE]);
        $this->postJson('/api/v1/inventory/adjustments', ['product_id' => $service->id, 'quantity' => 5])
            ->assertUnprocessable();
    }
}
