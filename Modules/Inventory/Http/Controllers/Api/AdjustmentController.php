<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers\Api;

use App\Core\Http\Controllers\ApiController;
use Illuminate\Http\JsonResponse;
use Modules\Catalog\Models\Product;
use Modules\Inventory\Http\Requests\AdjustmentRequest;
use Modules\Inventory\Http\Resources\MovementResource;
use Modules\Inventory\Services\DefaultWarehouse;
use Modules\Inventory\Services\StockService;

/** Ajustes manuales de inventario (conteo físico, mermas, correcciones). */
class AdjustmentController extends ApiController
{
    public function __construct(
        private readonly StockService $stock,
        private readonly DefaultWarehouse $defaultWarehouse,
    ) {
    }

    /**
     * Cambia el stock a mano, de dos formas: «add» suma lo que llegó (entrada,
     * al costo del producto) y «set» deja la cantidad que se contó. Sin
     * almacén, se usa el almacén por defecto.
     */
    public function store(AdjustmentRequest $request): JsonResponse
    {
        $data = $request->validated();
        $productId = (int) $data['product_id'];
        $warehouseId = (int) ($data['warehouse_id'] ?? $this->defaultWarehouse->id());
        $quantity = (float) $data['quantity'];
        $notes = $data['notes'] ?? null;

        if (($data['mode'] ?? 'set') === 'add') {
            $cost = (float) Product::whereKey($productId)->value('cost');
            $movement = $this->stock->entry($productId, $warehouseId, $quantity, $cost, null, $notes ?? 'Ingreso manual de stock');

            return $this->created(new MovementResource($movement), 'Stock agregado correctamente.');
        }

        $movement = $this->stock->adjust($productId, $warehouseId, $quantity, $notes);

        return $this->created(new MovementResource($movement), 'Inventario ajustado correctamente.');
    }
}
