<?php

namespace Modules\Accounting\Entities;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Items\Entities\CategoryFinish;
use Modules\Items\Entities\Product;

/**
 * صنف مستهلك في أمر الإنتاج، يُدخل بجدول الاصناف الموحد كسطور الطلبيات: صنف (بالكمية، او بالكيلو
 * لصنف وزن بلا مجموعة)، او سطر مجموعة سعر (التصنيف × اللون) بلا صنف وقطعه ألوان مقاطعه. الموزون
 * يُكلَّف بوزنه × تكلفة الكغم (weight = الفعلي، والا وزن القطع المحسوب)، وغيره بكميته.
 */
class ProductionOrderMaterial extends Model
{
    protected $fillable = [
        'production_order_id',
        'sales_order_item_id',
        'product_id',
        'category_finish_id',
        'description',
        'pricing_type',
        'quantity',
        'weight',
        'actual_weight',
        'total_weight',
        'unit_cost',
        'total_cost',
        'notes',
        'sort_order',
        'created_by',
    ];

    protected $casts = [
        'quantity' => 'decimal:4',
        'weight' => 'decimal:4',
        'actual_weight' => 'decimal:4',
        'total_weight' => 'decimal:4',
        'unit_cost' => 'decimal:4',
        'total_cost' => 'decimal:4',
    ];

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);

        $this->setTable(config('accounting.table_prefix').'production_order_materials');
    }

    public function productionOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function salesOrderItem(): BelongsTo
    {
        return $this->belongsTo(SalesOrderItem::class, 'sales_order_item_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function priceGroup(): BelongsTo
    {
        return $this->belongsTo(CategoryFinish::class, 'category_finish_id');
    }

    public function pieces(): HasMany
    {
        return $this->hasMany(ProductionOrderMaterialPiece::class, 'production_order_material_id')->orderBy('sort_order');
    }

    /**
     * سطر مجموعة سعر: بلا صنف، وكيلوه على المجموعة وعدد قطعه على ألوانها.
     */
    public function isPriceGroupLine(): bool
    {
        return $this->product_id === null && $this->category_finish_id !== null;
    }
}
