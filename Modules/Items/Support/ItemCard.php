<?php

namespace Modules\Items\Support;

use Illuminate\Database\Eloquent\Builder;
use Modules\Items\Entities\Product;

/**
 * ما تحتاجه بطاقة الصنف في شجرة الاصناف (لوحة Vue) فوق قواعد ItemCardRules المشتركة:
 * ما يظهر من الحقول (الحقل المخفي لا يُحفظ فتبقى قيمته)، وقاعدة تكرار الاسم، وقوائم الاختيار.
 */
final class ItemCard
{
    /**
     * الاسم غير مكرر الا للمقطع، كما في النظام القديم. الاسم الذي لم يتغير لا يُفحص، فما ورد
     * مكرراً من النظام القديم يبقى قابلاً للتعديل.
     */
    public static function duplicateNameError(mixed $name, ?Product $product, bool $isPiece): ?string
    {
        if ($isPiece || blank($name) || ($product && $product->name === $name)) {
            return null;
        }

        $duplicate = Product::query()
            ->whereNull('main_product_id')
            ->when($product, fn (Builder $query) => $query->whereKeyNot($product->id))
            ->whereHas('translations', fn (Builder $query) => $query->where('locale', app()->getLocale())->where('name', $name))
            ->exists();

        return $duplicate ? __('Another item has this name. Only pieces may repeat a name.') : null;
    }
}
