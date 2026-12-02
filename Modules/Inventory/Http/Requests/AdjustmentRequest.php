<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Catalog\Models\Product;

/** Validación de un ajuste manual de inventario. */
class AdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Solo un bien físico lleva stock (un servicio o un paquete, no).
            'product_id' => ['required', Rule::exists('products', 'id')->where('type', Product::TYPE_PRODUCT)],
            // Sin almacén: el almacén por defecto.
            'warehouse_id' => ['nullable', 'exists:warehouses,id'],
            // «add» suma lo que llegó; «set» (por defecto) deja la cantidad contada.
            'mode' => ['nullable', Rule::in(['set', 'add'])],
            'quantity' => ['required', 'numeric', $this->input('mode') === 'add' ? 'gt:0' : 'min:0', 'max:999999'],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'product_id.required' => 'Selecciona un producto.',
            'product_id.exists' => 'Solo los productos llevan stock.',
            'quantity.required' => 'Indica la cantidad.',
            'quantity.gt' => 'Indica cuántas unidades llegaron.',
            'quantity.min' => 'La cantidad no puede ser negativa.',
        ];
    }
}
