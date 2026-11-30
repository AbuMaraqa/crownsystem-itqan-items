<?php

namespace Modules\Accounting\Entities;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Entities\User;
use Modules\Items\Entities\Product;

/**
 * قطعة (لون مقطع) داخل سطر مجموعة سعر في اصناف أمر الإنتاج، كقطع سطور الطلبيات.
 */
class ProductionOrderMaterialPiece extends Model
{
    protected $fillable = [
        'production_order_material_id',
        'product_id',
        'barcode',
        'description',
        'piece_count',
        'piece_length',
        'weight_per_meter',
        'total_weight',
        'sort_order',
        'created_by',
    ];

    protected $casts = [
        'piece_count' => 'decimal:4',
        'piece_length' => 'decimal:4',
        'weight_per_meter' => 'decimal:4',
        'total_weight' => 'decimal:4',
    ];

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);

        $this->setTable(config('accounting.table_prefix').'production_order_material_pieces');
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(ProductionOrderMaterial::class, 'production_order_material_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
