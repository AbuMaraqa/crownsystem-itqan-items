<?php

namespace Modules\Items\Support;

use DomainException;
use Illuminate\Support\Facades\DB;
use Modules\Core\Support\SqlDialect;
use Modules\Items\Entities\Category;
use Modules\Items\Entities\CategoryFinish;
use Modules\Items\Entities\Finish;
use Modules\Items\Entities\Product;

/**
 * المصدر الوحيد لكل أرقام الكتالوج (الترقيم الموحّد الذي اعتمده المالك):
 *
 * - التصنيف الجذري خمس خانات (00451)، والتصنيف الفرعي رقم أبيه وبعده ثلاث خانات (00451001).
 * - الصنف (المقطع) رقم تصنيفه وبعده أربع خانات (004510001). الصنف بلا تصنيف مرقّم يُرقَّم
 *   تحت UNFILED (000000001) حتى يُحفظ في تصنيف.
 * - صنف اللون رقم صنفه ثم «-» ثم رقم لون التصنيف (004510001-10)، ولون التصنيف نفسه 00451-10.
 *   لون من تصنيف ليس من تصنيفات الصنف: رقم الصنف ثم رمز ذلك اللون كاملاً (004510001-00452-3).
 * - متغيّر الصنف العادي (بلا لون تصنيف) رقم صنفه ثم تسلسل (004510001-1).
 *
 * التصنيفات والأصناف تتقاسم مساحة أرقام واحدة، والرقم المحذوف لا يُعاد استخدامه.
 */
class ItemCode
{
    public const ROOT_DIGITS = 5;

    /** خانات التصنيف الفرعي بعد رقم أبيه. */
    public const CHILD_DIGITS = 3;

    /** خانات الصنف بعد رقم تصنيفه. */
    public const ITEM_DIGITS = 4;

    /** «رقم التصنيف» للأصناف التي لا تصنيف مرقّماً لها؛ لا يُعطى لتصنيف (الجذور تبدأ من 00001). */
    public const UNFILED = '00000';

    /** موضع «الرقم القديم» بين الباركودات الإضافية، بعد باركودات النظام القديم. */
    public const OLD_NUMBER_BARCODE_ORDER = 900;

    /**
     * الرقم التالي تحت رقم أب بعدد خانات معيّن، أو null إذا امتلأ التسلسل.
     */
    public static function nextChild(string $parentCode, int $digits = self::CHILD_DIGITS): ?string
    {
        $parentCode = trim($parentCode);

        if ($parentCode === '') {
            return null;
        }

        return self::sequence($parentCode, self::lastSequence($parentCode, $digits) + 1, $digits);
    }

    /**
     * رقم صنف جديد في تصنيف: رقم التصنيف وبعده أربع خانات، أو null إذا امتلأ.
     */
    public static function nextItem(string $categoryCode): ?string
    {
        return self::nextChild($categoryCode, self::ITEM_DIGITS);
    }

    /**
     * أكبر تسلسل مستخدم تحت رقم أب بعدد الخانات المعطى، في الأصناف والتصنيفات ولو محذوفة.
     */
    public static function lastSequence(string $parentCode, int $digits): int
    {
        $length = mb_strlen($parentCode) + $digits;
        $prefix = str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $parentCode).'%';

        $codes = Product::withTrashed()
            ->where('sku', 'like', $prefix)
            ->whereRaw(SqlDialect::charLength('sku').' = ?', [$length])
            ->pluck('sku')
            ->merge(Category::withTrashed()
                ->where('code', 'like', $prefix)
                ->whereRaw(SqlDialect::charLength('code').' = ?', [$length])
                ->pluck('code'));

        return (int) ($codes
            ->map(fn (string $code): string => mb_substr($code, -$digits))
            ->filter(fn (string $suffix): bool => ctype_digit($suffix))
            ->map(fn (string $suffix): int => (int) $suffix)
            ->max() ?? 0);
    }

    /**
     * رقم الأب وبعده التسلسل بعدد الخانات، أو null إذا تجاوز التسلسل الخانات.
     */
    public static function sequence(string $parentCode, int $sequence, int $digits): ?string
    {
        if ($sequence < 1 || $sequence >= 10 ** $digits) {
            return null;
        }

        return $parentCode.str_pad((string) $sequence, $digits, '0', STR_PAD_LEFT);
    }

    /**
     * رقم تصنيف جذري جديد بطول أرقام الجذور الشائع (00001)، بعد أكبر رقم
     * مستخدم بهذا الطول في التصنيفات أو الأصناف.
     */
    public static function nextRoot(): string
    {
        $categories = (new Category)->getTable();
        $products = (new Product)->getTable();

        $length = (int) (DB::table($categories)
            ->whereNull('parent_id')
            ->whereRaw(SqlDialect::regexp('code'), ['^[0-9]+$'])
            ->selectRaw(SqlDialect::charLength('code').' as code_length, COUNT(*) as total')
            ->groupBy('code_length')
            ->orderByDesc('total')
            ->orderByDesc('code_length')
            ->value('code_length') ?: self::ROOT_DIGITS);

        $pattern = '^[0-9]{'.$length.'}$';

        $last = max(
            (int) DB::table($categories)->whereRaw(SqlDialect::regexp('code'), [$pattern])->max(DB::raw(SqlDialect::castInteger('code'))),
            (int) DB::table($products)->whereRaw(SqlDialect::regexp('sku'), [$pattern])->max(DB::raw(SqlDialect::castInteger('sku'))),
        );

        return str_pad((string) ($last + 1), $length, '0', STR_PAD_LEFT);
    }

    /**
     * رقم تصنيف جديد تحت أبيه، أو جذري بلا أب. null إذا لم يكن للأب رقم.
     *
     * @throws DomainException امتلأت أرقام الأب
     */
    public static function forCategory(?int $parentId): ?string
    {
        if (! $parentId) {
            return self::nextRoot();
        }

        $parentCode = Category::withTrashed()->whereKey($parentId)->value('code');

        return filled($parentCode) ? self::childOrFail((string) $parentCode) : null;
    }

    /**
     * رقم صنف جديد في تصنيف بالمعرّف، وبلا تصنيف مرقّم تحت UNFILED.
     *
     * @throws DomainException امتلأت أرقام التصنيف
     */
    public static function forItem(?int $categoryId): string
    {
        $code = $categoryId ? Category::query()->whereKey($categoryId)->value('code') : null;

        return self::itemOrFail(filled($code) ? (string) $code : self::UNFILED);
    }

    /**
     * @throws DomainException امتلأت أرقام التصنيفات الفرعية
     */
    public static function childOrFail(string $parentCode): string
    {
        return self::nextChild($parentCode) ?? throw self::full($parentCode);
    }

    /**
     * @throws DomainException امتلأت أرقام الأصناف في التصنيف
     */
    public static function itemOrFail(string $categoryCode): string
    {
        return self::nextItem($categoryCode) ?? throw self::full($categoryCode);
    }

    /**
     * رسالة التصنيف الممتلئ، واحدة عند إضافة تصنيف أو صنف وعند النقل.
     */
    public static function full(string $code): DomainException
    {
        return new DomainException(__('Category :code is full: no free number is left under it.', ['code' => $code]));
    }

    /**
     * هل الرقم رقم شجرة صحيح تحت رقم التصنيف: رقم التصنيف ثم ثلاث خانات (الأرقام القديمة)
     * أو أربع (الأصناف الجديدة).
     */
    public static function isTreeNumber(string $sku, string $categoryCode): bool
    {
        $categoryCode = trim($categoryCode);

        if ($categoryCode === '' || ! str_starts_with($sku, $categoryCode)) {
            return false;
        }

        $suffix = substr($sku, strlen($categoryCode));

        return ctype_digit($suffix) && in_array(strlen($suffix), [self::CHILD_DIGITS, self::ITEM_DIGITS], true);
    }

    /**
     * رقم صنف بلا تصنيف (تحت UNFILED).
     */
    public static function isUnfiled(string $sku): bool
    {
        return strlen($sku) === strlen(self::UNFILED) + self::ITEM_DIGITS && self::isTreeNumber($sku, self::UNFILED);
    }

    /**
     * رقم اللون التالي بنمط النظام القديم: تسلسل بثلاث خانات (001، 002 ...) بعد أكبر رقم مستخدم،
     * ولو لون محذوف، فلا يُعاد رقم محذوف. الرمز الذي يكتبه المستخدم بغير أرقام لا يدخل الحساب.
     */
    public static function nextFinish(): string
    {
        $last = Finish::withTrashed()
            ->pluck('code')
            ->filter(fn (?string $code): bool => $code !== null && ctype_digit($code))
            ->map(fn (string $code): int => (int) $code)
            ->max() ?? 0;

        return str_pad((string) ($last + 1), self::CHILD_DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * رقم لون التصنيف التالي في تصنيفه. التصنيف يحفظ آخر رقم أعطاه (last_colour_number)، فلا
     * يعود رقم لون حُذف.
     */
    public static function nextColourNumber(int $categoryId): int
    {
        $categories = (new Category)->getTable();

        DB::table($categories)->where('id', $categoryId)->increment('last_colour_number');

        return (int) DB::table($categories)->where('id', $categoryId)->value('last_colour_number');
    }

    /**
     * يعطي رقماً لكل لون تصنيف بلا رقم (بترتيب إنشائه في تصنيفه)، ويرفع آخر رقم في تصنيفه.
     *
     * @param  array<int, int>|null  $groupIds  null: كل ألوان التصنيفات
     * @param  bool  $dryRun  يحسب الأرقام ولا يكتبها
     * @return array<int, int> لون التصنيف => رقمه الجديد
     */
    public static function numberColours(?array $groupIds = null, bool $dryRun = false): array
    {
        $groups = (new CategoryFinish)->getTable();
        $categories = (new Category)->getTable();
        $only = fn ($query) => $groupIds === null ? $query : $query->whereIn('id', $groupIds ?: [0]);
        $numbers = [];

        $categoryIds = $only(DB::table($groups)->whereNull('number'))->distinct()->orderBy('category_id')->pluck('category_id');

        foreach ($categoryIds as $categoryId) {
            $last = max(
                (int) DB::table($categories)->where('id', $categoryId)->value('last_colour_number'),
                (int) DB::table($groups)->where('category_id', $categoryId)->max('number'),
            );

            $ids = $only(DB::table($groups)->where('category_id', $categoryId)->whereNull('number'))->orderBy('id')->pluck('id');

            foreach ($ids as $id) {
                $numbers[(int) $id] = ++$last;

                if (! $dryRun) {
                    DB::table($groups)->where('id', $id)->update(['number' => $last]);
                }
            }

            if (! $dryRun) {
                DB::table($categories)->where('id', $categoryId)->update(['last_colour_number' => $last]);
            }
        }

        return $numbers;
    }

    /**
     * رقم صنف اللون: رقم صنفه ثم رقم لون التصنيف (004510001-10). لون من تصنيف ليس من تصنيفات
     * الصنف يحمل رمز ذلك اللون كاملاً (004510001-00452-3)، فلا يتكرر رقم لصنف واحد.
     */
    public static function colour(string $parentSku, int $number, string $groupCategoryCode, bool $ownCategory): string
    {
        return $ownCategory
            ? $parentSku.'-'.$number
            : $parentSku.'-'.trim($groupCategoryCode).'-'.$number;
    }

    /**
     * رقم صنف اللون من لون تصنيفه؛ لون التصنيف بلا رقم يأخذ رقمه أولاً. الرقم الذي يحمله
     * صنف آخر (ولو محذوفاً) يأخذ لاحقة (-2، -3 ...).
     *
     * @param  array<int, int>  $parentCategoryIds  تصنيفات الصنف الأب
     */
    public static function forColour(string $parentSku, CategoryFinish $group, array $parentCategoryIds, ?int $ignoreId = null): string
    {
        if ($group->number === null) {
            self::numberColours([(int) $group->id]);
            $group->number = (int) DB::table($group->getTable())->where('id', $group->id)->value('number');
        }

        $code = (string) Category::withTrashed()->whereKey($group->category_id)->value('code');
        $own = in_array((int) $group->category_id, array_map('intval', $parentCategoryIds), true);

        return self::unique(self::colour($parentSku, (int) $group->number, $code, $own), $ignoreId);
    }

    /**
     * رقم ابن صنف (لون أو متغيّر) عند إنشائه: لون تصنيف ⇐ forColour، وإلا التسلسل التالي.
     */
    public static function forChild(Product $parent, ?int $categoryFinishId, ?int $ignoreId = null): string
    {
        $group = $categoryFinishId ? CategoryFinish::query()->find($categoryFinishId) : null;

        if (! $group) {
            return self::nextVariant((string) $parent->sku);
        }

        $categoryIds = DB::table(config('items.table_prefix').'products_categories')->where('product_id', $parent->id)->pluck('category_id')->all();

        return self::forColour((string) $parent->sku, $group, $categoryIds, $ignoreId);
    }

    /**
     * رقم متغيّر صنف عادي (بلا لون تصنيف): رقم صنفه ثم التسلسل التالي (004510001-1).
     */
    public static function nextVariant(string $parentSku): string
    {
        $prefix = str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $parentSku.'-').'%';

        $last = Product::withTrashed()
            ->where('sku', 'like', $prefix)
            ->pluck('sku')
            ->map(fn (string $sku): string => substr($sku, strlen($parentSku) + 1))
            ->filter(fn (string $suffix): bool => ctype_digit($suffix))
            ->map(fn (string $suffix): int => (int) $suffix)
            ->max() ?? 0;

        return self::unique($parentSku.'-'.($last + 1));
    }

    /**
     * رقم الابن بعد تغيّر رقم أبيه: يُستبدل رقم الأب في أوله. null إذا لم يبدأ برقم الأب.
     */
    public static function rebase(string $childSku, string $oldParentSku, string $newParentSku): ?string
    {
        if ($oldParentSku === '' || ! str_starts_with($childSku, $oldParentSku.'-')) {
            return null;
        }

        return $newParentSku.substr($childSku, strlen($oldParentSku));
    }

    /**
     * الرقم نفسه إن لم يحمله صنف آخر (ولو محذوفاً)، وإلا بلاحقة (-2، -3 ...).
     *
     * @param  (callable(string): bool)|null  $taken  فحص بديل (ذاكرة الأمر الدفعي)
     */
    public static function unique(string $sku, ?int $ignoreId = null, ?callable $taken = null): string
    {
        $taken ??= fn (string $candidate): bool => Product::withTrashed()
            ->where('sku', $candidate)
            ->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();

        $candidate = $sku;

        for ($suffix = 2; $taken($candidate); $suffix++) {
            $candidate = $sku.'-'.$suffix;
        }

        return $candidate;
    }
}
