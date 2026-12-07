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
     * اسم الصنف غير مكرر بين الأصناف، كما في النظام القديم؛ أصناف الألوان تُسمّى من صنفها ولونها
     * فلا تُفحص. الاسم الذي لم يتغير لا يُفحص، فما ورد مكرراً من النظام القديم يبقى قابلاً للتعديل.
     */
    public static function duplicateNameError(mixed $name, ?Product $product): ?string
    {
        if (blank($name) || ($product && $product->name === $name)) {
            return null;
        }

        $duplicate = Product::query()
            ->whereNull('parent_id')
            ->when($product, fn (Builder $query) => $query->whereKeyNot($product->id))
            ->whereHas('translations', fn (Builder $query) => $query->where('locale', app()->getLocale())->where('name', $name))
            ->exists();

        return $duplicate ? __('Another item has this name.') : null;
    }
}
