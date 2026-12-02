<?php

namespace Modules\Accounting\Http\Requests\Admin\Inventory;

use Illuminate\Foundation\Http\FormRequest;

/**
 * التحويل المخزني من الشاشة: المخزنان والتاريخ وسطور الاصناف بكمياتها ومواقعها. القواعد
 * (رصيد المخزن المرسل، النقل داخل نفس المخزن) في StockTransferService.
 */
class StockTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $warehouses = 'exists:'.config('accounting.table_prefix').'warehouses,id';

        return [
            'from_warehouse_id' => ['required', 'integer', $warehouses],
            'to_warehouse_id' => ['required', 'integer', $warehouses],
            'transfer_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'items' => ['array'],
            // سطر صنف، او سطر كيلو مجموعة سعر (التصنيف × اللون) بلا صنف ولا مواقع.
            'items.*.product_id' => ['nullable', 'integer', 'required_without:items.*.category_finish_id'],
            'items.*.category_finish_id' => ['nullable', 'integer', 'exists:'.config('items.table_prefix').'category_finishes,id'],
            'items.*.quantity' => ['nullable', 'numeric', 'min:0'],
            'items.*.from_location_id' => ['nullable', 'integer'],
            'items.*.to_location_id' => ['nullable', 'integer'],
            'items.*.notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function document(): array
    {
        $data = $this->validated();
        $data['items'] = array_values(array_map(fn (array $item) => [
            'product_id' => $item['product_id'] ?? null,
            'category_finish_id' => $item['category_finish_id'] ?? null,
            'quantity' => $item['quantity'] ?? null,
            'from_location_id' => $item['from_location_id'] ?? null,
            'to_location_id' => $item['to_location_id'] ?? null,
            'notes' => $item['notes'] ?? null,
        ], $this->itemsInOrder($data)));

        return $data;
    }

    /**
     * سطور المستند بترتيب الشاشة: validated() يبني المصفوفة بترتيب القواعد، فسطر بلا product_id
     * (سطر كيلو مجموعة) يتأخر عن سطر صنف بعده لولا الترتيب بالمفتاح.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, array<string, mixed>>
     */
    private function itemsInOrder(array $data): array
    {
        $items = (array) ($data['items'] ?? []);
        ksort($items);

        return $items;
    }
}
