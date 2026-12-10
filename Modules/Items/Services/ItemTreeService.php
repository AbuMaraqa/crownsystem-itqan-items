<?php

namespace Modules\Items\Services;

use DomainException;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Items\Entities\Category;
use Modules\Items\Entities\CategoryFinish;
use Modules\Items\Entities\Product;
use Modules\Items\Entities\ProductBarcode;
use Modules\Items\Enums\CategoryStatus;
use Modules\Items\Support\ItemCode;
use Modules\Items\Support\Search\ItemsSearchIndex;

/**
 * عمليات شجرة الاصناف كما في النظام القديم: النقل والحذف. الشجرة: التصنيف ← ألوانه (لون
 * التصنيف) ← أصناف كل لون، وصنف اللون ابن صنفه (parent_id)، ولا صنف رئيسي. الصلاحيات في الصفحة
 * التي تستدعيها، وكل عملية في معاملة واحدة.
 */
class ItemTreeService
{
    /**
     * صنف اللون: ابن صنفه (parent_id)، يتبعه في تصنيفه ورقمه.
     */
    public function isColour(Product $product): bool
    {
        return filled($product->parent_id);
    }

    /**
     * للصنف أصناف ألوان تحته.
     */
    public function hasColours(Product $product): bool
    {
        return Product::query()->where('parent_id', $product->id)->exists();
    }

    /**
     * أيّ من الأصناف المعطاة له أصناف ألوان، باستعلام واحد.
     *
     * @param  array<int, int>  $ids
     * @return array<int, true> مفهرساً بمعرّف الصنف
     */
    public function colouredIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return Product::query()
            ->whereIn('parent_id', $ids)
            ->distinct()
            ->pluck('parent_id')
            ->mapWithKeys(fn ($id): array => [(int) $id => true])
            ->all();
    }

    /* ---------- قائمة الزر الايمن ---------- */

    /**
     * العقدة بنوعها: root، او category، او group (لون التصنيف، ومعه تصنيفه)، او item (صنف)، او
     * colour (صنف لون). null اذا لم توجد.
     *
     * @param  string  $kind  root او category او group او product
     * @return array{type: string, category: Category|null, product: Product|null, group?: CategoryFinish}|null
     */
    public function node(string $kind, ?int $id): ?array
    {
        if ($kind === 'root') {
            return ['type' => 'root', 'category' => null, 'product' => null];
        }

        if ($kind === 'category') {
            $category = $id ? Category::query()->find($id) : null;

            return $category ? ['type' => 'category', 'category' => $category, 'product' => null] : null;
        }

        if ($kind === 'group') {
            $group = $id ? CategoryFinish::query()->with(['category.translations', 'finish'])->find($id) : null;

            return $group?->category ? ['type' => 'group', 'category' => $group->category, 'product' => null, 'group' => $group] : null;
        }

        $product = $kind === 'product' && $id ? Product::query()->find($id) : null;

        if (! $product) {
            return null;
        }

        return ['type' => $this->isColour($product) ? 'colour' : 'item', 'category' => null, 'product' => $product];
    }

    /**
     * اوامر القائمة بحسب نوع العقدة وصلاحيات المستخدم، كما في النظام القديم. الواجهة تعرضها،
     * وكل مسار عملية يفحص الصلاحية نفسها مرة اخرى.
     *
     * @param  array{type: string, category: Category|null, product: Product|null}  $node
     * @return list<array{key: string, label: string, confirm: string|null}>
     */
    public function nodeActions(array $node, ?Authorizable $user): array
    {
        $delete = ['delete', __('Delete'), __('Delete this item? An item with document lines is deactivated instead.')];
        $commands = match ($node['type']) {
            'root' => [['add_category', __('Add Category'), null], ['add_item', __('Add Item'), null]],
            'category' => [
                ['edit', __('Edit'), null],
                ['add_category', __('Add Category'), null],
                ['add_item', __('Add Item'), null],
                ...($this->categoryIsEmpty($node['category']) ? [['delete', __('Delete'), __('Delete this category?')]] : []),
                ['move', __('Move'), null],
                ['stock_report', __('Stock Balances'), null],
            ],
            // لون التصنيف وسعر كيلوه يُعدَّلان في صفحة التصنيف (جدول الألوان).
            'group' => [['edit', __('Edit'), null], ['stock_report', __('Stock Balances'), null]],
            // صنف اللون يتبع صنفه، وصنف له ألوان يبقى في تصنيفه (ألوانه من ألوان التصنيف).
            'colour' => [['edit', __('Edit'), null], $delete, ['movement', __('Item Movement'), null]],
            default => [
                ['edit', __('Edit'), null],
                $delete,
                ...($this->hasColours($node['product']) ? [] : [['move', __('Move'), null]]),
                ['movement', __('Item Movement'), null],
            ],
        };

        return collect($commands)
            ->filter(fn (array $command): bool => (bool) $user?->can($this->nodePermission($command[0], $node)))
            ->map(fn (array $command): array => ['key' => $command[0], 'label' => $command[1], 'confirm' => $command[2]])
            ->values()
            ->all();
    }

    /**
     * هل هذا الامر من اوامر العقدة لهذا المستخدم (النوع والصلاحية معاً).
     *
     * @param  array{type: string, category: Category|null, product: Product|null}  $node
     */
    public function allows(string $action, array $node, ?Authorizable $user): bool
    {
        return in_array($action, array_column($this->nodeActions($node, $user), 'key'), true);
    }

    /**
     * صلاحية امر القائمة على العقدة.
     *
     * @param  array{type: string, category: Category|null, product: Product|null}  $node
     */
    public function nodePermission(string $action, array $node): string
    {
        $isCategory = in_array($node['type'], ['category', 'group'], true);

        return match ($action) {
            'add_category' => 'Category Create',
            'add_item' => 'Product Create',
            'edit', 'move' => $isCategory ? 'Category Update' : 'Product Update',
            'delete' => $isCategory ? 'Category Delete' : 'Product Delete',
            'movement' => 'Stock Item Card View',
            'stock_report' => 'Stock View List',
        };
    }

    public function categoryIsEmpty(Category $category): bool
    {
        return ! $category->allChildren()->exists() && ! $category->products()->exists();
    }

    /**
     * نقل صنف الى تصنيف: رقم جديد تحته. صنف اللون يتبع صنفه، والصنف الذي له ألوان لا يُنقل:
     * كل لون في لون تصنيفه (التصنيف × اللون) وعليه كيلوه وسعره.
     */
    public function moveProduct(Product $product, Category $target): Product
    {
        if ($this->isColour($product) || $this->hasColours($product)) {
            throw new DomainException(__('Colour items, and items that have them, cannot be moved.'));
        }

        $this->assertTargetAcceptsChildren($target);

        return DB::transaction(function () use ($product, $target): Product {
            $product->sku = ItemCode::itemOrFail((string) $target->code);
            $product->save();
            $product->categories()->sync([$target->id]);

            app(ItemsSearchIndex::class)->refreshProducts([(int) $product->id]);

            return $product;
        });
    }

    /**
     * نقل فئة بما تحتها: رقم جديد لها ولكل ابنائها. $target = null: الى الجذر.
     */
    public function moveCategory(Category $category, ?Category $target): Category
    {
        if ($target) {
            $this->assertTargetAcceptsChildren($target);

            if ($this->isSameOrDescendant($target, $category)) {
                throw new DomainException(__('A category cannot be moved into itself or one of its subcategories.'));
            }
        }

        if ((int) $category->parent_id === (int) $target?->id) {
            throw new DomainException(__('The item is already in this category.'));
        }

        return DB::transaction(function () use ($category, $target): Category {
            $code = $target ? ItemCode::childOrFail((string) $target->code) : ItemCode::nextRoot();

            $category->parent_id = $target?->id;
            $changed = [];
            $this->recodeCategory($category, $code, $changed);

            app(ItemsSearchIndex::class)->refreshProducts($changed);

            return $category;
        });
    }

    /**
     * حذف صنف كما في النظام القديم: صنف له أصناف ألوان ممنوع، وله حركات ورصيد ممنوع، وله
     * حركات بلا رصيد يُعطَّل ويُفرَّغ باركوده، وبلا حركات يُحذف.
     *
     * @return string deleted او deactivated
     */
    public function removeProduct(Product $product): string
    {
        if ($this->hasColours($product)) {
            throw new DomainException(__('Remove the colour items of this item first.'));
        }

        if ($product->hasDocumentLines()) {
            if (abs((float) $product->stock_quantity) > 0 || abs((float) $product->stock_weight) > 0) {
                throw new DomainException(__('This item has movements and a stock balance, so it cannot be deleted.'));
            }

            DB::transaction(function () use ($product): void {
                $product->update(['is_active' => 0, 'barcode' => null]);
                ProductBarcode::query()->where('product_id', $product->id)->delete();
            });

            return 'deactivated';
        }

        $product->delete();

        return 'deleted';
    }

    /**
     * بطاقة الفئة في الشجرة: فئة جديدة تحت ابيها (رقمها من رقمه)، او تعديل الاسم فقط.
     */
    public function saveCategory(?Category $category, string $name, ?int $parentId = null): Category
    {
        return DB::transaction(function () use ($category, $name, $parentId): Category {
            $category ??= new Category([
                'slug' => 'cat-'.Str::lower(Str::random(10)),
                'status' => CategoryStatus::ACTIVE,
                'parent_id' => $parentId,
                'created_by' => auth()->id(),
            ]);

            $category->save();
            $category->translateOrNew(app()->getLocale())->name = $name;
            $category->save();

            return $category;
        });
    }

    public function removeCategory(Category $category): void
    {
        if ($category->allChildren()->exists()) {
            throw new DomainException(__('Remove the subcategories first.'));
        }

        if ($category->products()->exists()) {
            throw new DomainException(__('This category still has products linked to it.'));
        }

        $category->delete();
    }

    /**
     * رقم جديد للتصنيف ولكل ما تحته. أصناف الألوان تتبع رقم صنفها (Product::updated).
     *
     * @param  array<int, int>  $changed  الاصناف التي تغيّر رقمها، لتحديث فهرس البحث
     */
    private function recodeCategory(Category $category, string $code, array &$changed): void
    {
        $category->code = $code;
        $category->save();

        Category::query()
            ->where('parent_id', $category->id)
            ->orderBy('code')
            ->get()
            ->each(fn (Category $child) => $this->recodeCategory($child, ItemCode::childOrFail($code), $changed));

        Product::query()
            ->whereNull('parent_id')
            ->whereHas('categories', fn ($query) => $query->where((new Category)->getTable().'.id', $category->id))
            ->orderBy('sku')
            ->get()
            ->each(function (Product $product) use ($code, &$changed): void {
                $product->sku = ItemCode::itemOrFail($code);
                $product->save();
                $changed[] = (int) $product->id;
                array_push($changed, ...Product::withTrashed()->where('parent_id', $product->id)->pluck('id')->map(fn ($id): int => (int) $id)->all());
            });
    }

    private function assertTargetAcceptsChildren(Category $target): void
    {
        if (blank($target->code)) {
            throw new DomainException(__('The destination category has no number.'));
        }
    }

    private function isSameOrDescendant(Category $candidate, Category $ancestor): bool
    {
        $seen = [];

        for ($cursor = $candidate; $cursor && ! isset($seen[$cursor->id]); $cursor = $cursor->parent_id ? Category::query()->find($cursor->parent_id) : null) {
            if ((int) $cursor->id === (int) $ancestor->id) {
                return true;
            }

            $seen[$cursor->id] = true;
        }

        return false;
    }
}
