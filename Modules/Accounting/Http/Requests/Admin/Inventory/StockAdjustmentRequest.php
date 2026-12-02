<?php

namespace Modules\Accounting\Http\Requests\Admin\Inventory;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Accounting\Enums\StockAdjustmentType;

/**
 * رصيد افتتاحي / جرد / تسوية من الشاشة. الكمية في التسوية موجبة او سالبة، وفي الجرد العدد
 * الفعلي؛ الفرق والكلفة والقيد في StockAdjustmentService.
 */
class StockAdjustmentRequest extends FormRequest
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
        return [
            'type' => ['required', Rule::enum(StockAdjustmentType::class)],
            'warehouse_id' => ['required', 'integer', 'exists:'.config('accounting.table_prefix').'warehouses,id'],
            'adjustment_date' => ['required', 'date'],
            'reason' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'items' => ['array'],
            // رقم السطر المحفوظ: به تُعرف كلفته حين يحفظ من لا يرى قيمة المخزون.
            'items.*.id' => ['nullable', 'integer'],
            // سطر صنف، او سطر كيلو مجموعة سعر (التصنيف × اللون) بلا صنف؛ والخدمة ترفض السطر الذي فيه الاثنان.
            'items.*.product_id' => ['nullable', 'integer', 'required_without:items.*.category_finish_id'],
            'items.*.category_finish_id' => ['nullable', 'integer', 'exists:'.config('items.table_prefix').'category_finishes,id'],
            'items.*.location_id' => ['nullable', 'integer'],
            'items.*.quantity' => ['nullable', 'numeric'],
            'items.*.counted_quantity' => ['nullable', 'numeric', 'min:0'],
            'items.*.unit_cost' => ['nullable', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function document(): array
    {
        $data = $this->validated();

        // بلا كلفة تأخذ الخدمة متوسط الكلفة (الحقل يظهر لمن يرى قيمة المخزن فقط).
        $data['items'] = array_values(array_map(fn (array $item) => [
            'id' => $item['id'] ?? null,
            'product_id' => $item['product_id'] ?? null,
            'category_finish_id' => $item['category_finish_id'] ?? null,
            'location_id' => $item['location_id'] ?? null,
            'quantity' => $item['quantity'] ?? null,
            'counted_quantity' => $item['counted_quantity'] ?? null,
            'unit_cost' => $item['unit_cost'] ?? null,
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
