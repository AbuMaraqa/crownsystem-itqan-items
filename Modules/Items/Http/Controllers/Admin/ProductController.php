<?php

namespace Modules\Items\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Http\Controllers\Concerns\DeletesManyRecords;
use Modules\Core\Support\AdminFilter;
use Modules\Core\Support\AdminTable;
use Modules\Core\Support\RecordInfo;
use Modules\Items\Entities\Finish;
use Modules\Items\Entities\Product;
use Modules\Items\Enums\ProductActive;
use Modules\Items\Http\Requests\Admin\ProductRequest;
use Modules\Items\Repositories\Contracts\ProductRepositoryInterface;
use Modules\Items\Services\ItemsPdfService;
use Modules\Items\Services\ProductService;
use Modules\Items\Support\CategoryColours;
use Modules\Items\Support\ProductFormData;
use Modules\Items\Support\ProductSearch;
use Modules\Items\Support\TranslatedSort;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;

/**
 * بطاقة الصنف في لوحة Vue: قائمة الاصناف واضافة الصنف وتعديله. شجرة الاصناف (products.tree) يتولاها
 * ItemTreeController، ووحدات الصنف واسعاره واسعار الفروع لها متحكماتها.
 */
class ProductController extends Controller
{
    use DeletesManyRecords;

    /** الألوان الظاهرة في صف الصنف، والباقي يُختصر بعدد. */
    private const VISIBLE_COLOURS = 6;

    /** ملصقات ملف PDF واحد. */
    private const MAX_LABELS = 1000;

    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly ProductService $productService,
    ) {}

    public function index(Request $request): Response
    {
        // مع البحث وبلا ترتيب يختاره المستخدم: الاقرب الى نص البحث اولاً.
        $byRelevance = ! $request->filled('sort');

        return Inertia::render('Items/Product/Index', [
            'table' => AdminTable::for($this->products->tableQuery())
                ->filters(
                    AllowedFilter::callback('search', function (Builder $query, mixed $value) use ($byRelevance): void {
                        $this->products->search($query, (string) $value);

                        if ($byRelevance) {
                            ProductSearch::orderByRelevance($query, (string) $value);
                        }
                    }),
                    AllowedFilter::callback('name', fn (Builder $query, mixed $value) => $this->products->search($query, (string) $value)),
                    AllowedFilter::callback('category_id', fn (Builder $query, mixed $value) => $this->products->inCategory($query, (int) $value)),
                    AllowedFilter::callback('finish_id', fn (Builder $query, mixed $value) => $this->products->withFinish($query, (int) $value)),
                    AllowedFilter::callback('pricing_type', function (Builder $query, mixed $value): void {
                        if (in_array($value, ['simple', 'weight'], true)) {
                            $query->where('pricing_type', $value);
                        }
                    }),
                    AllowedFilter::callback('is_active', fn (Builder $query, mixed $value) => $query->where('is_active', (int) $value)),
                    ...AdminFilter::numberRange('base_price'),
                    ...AdminFilter::dateRange('created_at'),
                )
                ->sorts(AllowedSort::custom('name', new TranslatedSort), 'sku', 'slug', 'is_active', 'base_price', 'id')
                // بلا ترتيب يختاره المستخدم: ترتيب بنية الاصناف (Product::scopeCatalogOrder).
                ->defaultSort('sku')
                ->withCreator()
                ->rows(fn (Product $product) => [
                    'id' => $product->id,
                    'image' => $product->image ?: null,
                    'sku' => $product->sku,
                    'barcode' => $product->barcode,
                    'name' => (string) $product->name,
                    'slug' => $product->slug,
                    'description' => $product->description ? strip_tags((string) $product->description) : null,
                    'categories' => $product->categories->pluck('name')->join(', '),
                    'is_active' => (int) $product->is_active === ProductActive::IS_ACTIVE->value,
                    'pricing_type' => $product->pricing_type,
                    'base_price' => $product->base_price,
                    'locales' => $product->translations->pluck('locale')->values(),
                    'colours' => $this->colourChips($product),
                ]),
            'categories' => fn () => $this->products->formOptions()['categories'],
            'finishes' => fn () => collect(Finish::options())->map(fn (string $name, int $id) => ['value' => $id, 'label' => $name])->values()->all(),
        ]);
    }

    public function add(ProductFormData $form): Response
    {
        return Inertia::render('Items/Product/Add', $form->create());
    }

    public function store(ProductRequest $request): RedirectResponse
    {
        try {
            $this->productService->create($request->forService(), app()->getLocale(), $request->user()->id);
        } catch (DomainException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        return to_route('products.index')->with('success', __('Product created successfully'));
    }

    public function edit(int $product, ProductFormData $form): Response
    {
        return Inertia::render('Items/Product/Edit', $form->edit($product));
    }

    /**
     * ألوان صنف الوزن واسعار الكيلو: `?categories[]=..&include[]=..` (مجموعات سعر محفوظة على متغيراته).
     */
    public function colours(Request $request): JsonResponse
    {
        $data = $request->validate([
            'categories' => ['nullable', 'array', 'max:50'],
            'categories.*' => ['integer'],
            'include' => ['nullable', 'array', 'max:500'],
            'include.*' => ['integer'],
        ]);

        return response()->json(CategoryColours::for($data['categories'] ?? [], $data['include'] ?? []));
    }

    public function update(ProductRequest $request, int $product): RedirectResponse
    {
        /** @var Product $model */
        $model = $this->products->findOrFail($product);

        try {
            $this->productService->update($model, $request->forService(), app()->getLocale(), $request->user()->id);
        } catch (DomainException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        return to_route('products.index')->with('success', __('Product updated successfully'));
    }

    public function active(Request $request, int $product): RedirectResponse
    {
        $active = (bool) $request->validate(['active' => ['required', 'boolean']])['active'];

        /** @var Product $model */
        $model = $this->products->findOrFail($product);

        $this->productService->setActive($model, $active);

        return back()->with('success', $active ? __('Product activated successfully') : __('Product deactivated successfully'));
    }

    public function destroy(int $product): RedirectResponse
    {
        /** @var Product $model */
        $model = $this->products->findOrFail($product);

        try {
            $this->productService->delete($model);
        } catch (DomainException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', __('Product deleted successfully'));
    }

    protected function bulkDeleteQuery(): Builder
    {
        return $this->products->tableQuery();
    }

    /**
     * @param  Product  $record
     */
    protected function deleteRecord(Model $record): bool
    {
        $this->productService->softDelete($record);

        return true;
    }

    public function info(int $product): JsonResponse
    {
        return response()->json(RecordInfo::of($this->products->findOrFail($product)));
    }

    /**
     * Pickers of the form: `?type=main|goods|any&exclude=id&q=term`.
     */
    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:main,goods,any'],
            'exclude' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:255'],
        ]);

        return response()->json($this->products->lookup($data['type'], (string) ($data['q'] ?? ''), isset($data['exclude']) ? (int) $data['exclude'] : null));
    }

    /**
     * The rows of the barcode dialog: the item and its variations, with a preview of each barcode.
     */
    public function barcodes(ItemsPdfService $pdf, int $product): JsonResponse
    {
        $model = $this->products->withVariations($product);

        return response()->json([
            'rows' => collect([$model, ...$model->variations])->map(fn (Product $row) => [
                'id' => $row->id,
                'name' => (string) $row->name,
                'code' => $row->label_code,
                'svg' => $pdf->generateBarcodeSvg($row->label_code, 'C128', 1, 40),
            ])->values(),
        ]);
    }

    public function barcodesPdf(Request $request, ItemsPdfService $pdf, int $product): mixed
    {
        $quantities = $request->validate([
            'quantities' => ['nullable', 'array'],
            'quantities.*' => ['integer', 'min:0', 'max:'.self::MAX_LABELS],
        ])['quantities'] ?? [];

        $model = $this->products->withVariations($product);
        $total = collect([$model, ...$model->variations])->sum(fn (Product $row) => (int) ($quantities[$row->id] ?? 1));

        abort_if($total < 1 || $total > self::MAX_LABELS, 422, __('Choose between 1 and :max labels.', ['max' => self::MAX_LABELS]));

        return $pdf->generateBarcodeLabels($model, collect($quantities)->mapWithKeys(fn ($quantity, $id) => ['quantity_'.$id => (int) $quantity])->all());
    }

    /**
     * The item's colours in its row: the first few as chips, the rest as a count.
     *
     * @return array{count: int, rows: list<array{name: string, swatch: ?string, active: bool}>, more: int}|null
     */
    private function colourChips(Product $product): ?array
    {
        if ($product->variations->isEmpty()) {
            return null;
        }

        $visible = $product->variations->take(self::VISIBLE_COLOURS);

        return [
            'count' => $product->variations->count(),
            'rows' => $visible->map(fn (Product $variation) => [
                'name' => (string) $variation->finish?->name,
                'swatch' => $variation->finish?->attributeValue?->color_code ?: null,
                'active' => (int) $variation->is_active === ProductActive::IS_ACTIVE->value,
            ])->values()->all(),
            'more' => $product->variations->count() - $visible->count(),
        ];
    }
}
