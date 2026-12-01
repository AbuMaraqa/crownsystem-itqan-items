<?php

namespace Modules\Items\Support;

use Illuminate\Support\Facades\DB;
use Modules\Items\Entities\Addon;
use Modules\Items\Entities\Product;
use Modules\Items\Enums\ItemType;
use Modules\Items\Enums\ProductActive;
use Modules\Items\Repositories\Contracts\ProductRepositoryInterface;
use Modules\Items\Services\ProductAccessoryService;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * ما تعرضه بطاقة الصنف. صفحة تعديل الصنف ونافذة الصنف في شجرة الاصناف تأخذان البيانات نفسها
 * من هنا، فتبقى الشاشتان شاشة واحدة.
 */
class ProductFormData
{
    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly ProductAccessoryService $accessories,
    ) {}

    /**
     * صنف جديد: قوائم الاختيار فقط.
     *
     * @return array{options: array<string, mixed>}
     */
    public function create(): array
    {
        return ['options' => $this->products->formOptions()];
    }

    /**
     * صنف محفوظ: قيم النموذج، وتسميات ما يُبحث عنه في الخادم، وما يُعرض للقراءة.
     *
     * @return array<string, mixed>
     */
    public function edit(int $id): array
    {
        $model = $this->products->findForEdit($id);

        return [
            'options' => $this->products->formOptions($model),
            'product' => $this->formState($model),
            // تسميات ما اختير في الحقول التي تبحث في الخادم.
            'labels' => ProductSearch::labels(array_values(array_filter([
                ...$model->accessories()->pluck('accessory_product_id')->all(),
                ...$model->cuttingRecipesAsSource()->pluck('output_product_id')->all(),
                $model->synonym_product_id,
            ]))),
            'madeFrom' => $this->products->madeFrom($model),
            'stock' => ProductStockSummary::of($model),
            'stockLinks' => ProductStockSummary::links($model),
            'variantStock' => ProductStockSummary::variants($model),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formState(Product $product): array
    {
        $images = fn (Product $row, string $collection) => $row->getMedia($collection)
            ->map(fn (Media $media) => ['id' => $media->id, 'url' => $media->getUrl()])->values()->all();
        $overrides = $product->addons->isEmpty() ? collect() : DB::table(config('items.table_prefix').'addon_product_option')
            ->whereIn('addon_product_id', $product->addons->pluck('pivot.id'))
            ->get()
            ->groupBy('addon_product_id');

        return [
            'id' => $product->id,
            ...$this->rowState($product),
            'weight_per_meter' => $product->weight_per_meter,
            'length' => $product->length,
            'pricing_type' => $product->pricing_type ?: 'simple',
            ...ItemCardRules::itemModelFormState($product),
            'item_type' => $product->item_type ?: ItemType::GOODS->value,
            'service_kind' => $product->service_kind,
            'service_cost_source' => $product->service_cost_source,
            'revenue_account_id' => $product->revenue_account_id,
            'cost_account_id' => $product->cost_account_id,
            'site_area' => $product->site_area,
            'shelf' => $product->shelf,
            'synonym_product_id' => $product->synonym_product_id === null ? null : (int) $product->synonym_product_id,
            'supplier_ids' => $product->suppliers()->pluck('users.id')->map(fn ($id): int => (int) $id)->all(),
            'brand_id' => $product->brand_id,
            'unit_id' => $product->unit_id,
            'tags' => $product->tags->pluck('name')->filter()->values()->all(),
            'labels' => $product->labels->pluck('name')->filter()->values()->all(),
            'manufacturers' => $product->manufacturers->modelKeys(),
            'branches' => $product->branches->modelKeys(),
            'images' => $images($product, 'product'),
            'gallery_images' => $images($product, 'product_gallery'),
            'addons' => $product->addons->map(fn (Addon $addon) => [
                'addon_id' => $addon->id,
                'is_required' => (bool) $addon->pivot->is_required,
                'min_selection' => $addon->pivot->min_selection,
                'max_selection' => $addon->pivot->max_selection,
                'max_quantity_per_option' => $addon->pivot->max_quantity_per_option,
                'allowed_options' => $overrides->get($addon->pivot->id, collect())->map(fn (object $row) => [
                    'addon_option_id' => $row->addon_option_id,
                    'price' => $row->price,
                    'is_default' => (bool) $row->is_default,
                ])->values()->all(),
            ])->values()->all(),
            'accessories' => $this->accessories->state($product),
            'cutting_recipes' => $product->cuttingRecipesAsSource()->get()->map(fn ($recipe) => [
                'id' => $recipe->id,
                'output_product_id' => $recipe->output_product_id,
                'pieces_per_unit' => $recipe->pieces_per_unit,
            ])->values()->all(),
            'variations' => $product->variations->map(fn (Product $variation) => [
                'id' => $variation->id,
                ...$this->rowState($variation),
                'is_active' => (int) $variation->is_active === ProductActive::IS_ACTIVE->value,
                'category_finish_id' => $variation->category_finish_id === null ? null : (int) $variation->category_finish_id,
                'attribute_values' => $variation->attributeValues->modelKeys(),
                'images' => $images($variation, 'product'),
                'gallery_images' => $images($variation, 'product_gallery'),
            ])->values()->all(),
            // القيم المختارة لكل خاصية، من المتغيرات المحفوظة.
            'attributes' => (object) $product->variations->flatMap->attributeValues
                ->groupBy('attribute_id')
                ->map(fn ($values) => $values->pluck('id')->unique()->values()->all())
                ->all(),
        ];
    }

    /**
     * What an item and a variation share. Names follow the interface locale with its fallback.
     *
     * @return array<string, mixed>
     */
    private function rowState(Product $product): array
    {
        return [
            'name' => (string) $product->name,
            'slug' => $product->slug,
            'short_description' => $product->short_description,
            'description' => $product->description,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'base_price' => $product->base_price,
            'max_limit' => $product->max_limit,
            'min_limit_1' => $product->min_limit_1,
            'min_limit_2' => $product->min_limit_2,
            'category_id' => $product->categories->modelKeys(),
        ];
    }
}
