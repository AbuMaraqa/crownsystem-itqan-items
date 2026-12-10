<?php

namespace Modules\Accounting\Services;

use DomainException;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Entities\ProductionOrder;
use Modules\Accounting\Entities\ProductionOrderMaterial;
use Modules\Accounting\Entities\SalesOrder;
use Modules\Accounting\Enums\LaborRateBasis;
use Modules\Accounting\Enums\ProductionOrderStatus;
use Modules\Accounting\Enums\SalesOrderStatus;
use Modules\Accounting\Enums\StockMovementType;
use Modules\Accounting\Services\Concerns\PostsInventoryJournal;
use Modules\Accounting\Support\GridLine;
use Modules\Accounting\Support\ItemsGrid;
use Modules\Accounting\Support\ProductionCost;
use Modules\Accounting\Support\StockKey;
use Modules\Accounting\Support\WeightPieces;
use Modules\Core\Entities\User;
use Modules\Core\Services\ReferenceNumberService;
use Modules\Items\Entities\Product;
use Modules\Items\Enums\ServiceCostSource;
use Modules\Items\Enums\ServicePricingBasis;
use Modules\Items\Support\ProductSearch;

/**
 * قسم الإنتاج كاتقان: أمر إنتاج (لطلبية بيع او بدونها) باصناف مدخلة، وأجور وخدمات داخلية او
 * خارجية (المصاريف)، واصناف منتجة (تبويب «الإنتاج»). مجاميع التكلفة وتكلفة الوحدة وقيمة البيع
 * تُحسب عند كل حفظ (ProductionCost)، فلا يُدخلها المستخدم يدوياً.
 *
 * المراحل: مسودة ← قيد الإنتاج (وتنتقل الطلبية الى "قيد التحضير") ← مرحّل او ملغى.
 * الترحيل يُخرج الاصناف المدخلة من مخزن الأمر (الموزون بالكغم، وغيره بالكمية) ويُدخل الاصناف
 * المنتجة بنصيبها من التكلفة الكلية، مع قيده. اعادة الفتح تعكس الحركات والقيد للتصحيح.
 */
class ProductionOrderService
{
    use PostsInventoryJournal;

    private const RELATIONS = ['salesOrder', 'client', 'branch', 'warehouse', 'currency', 'materials.product', 'materials.pieces', 'labor.worker', 'services.product', 'services.serviceProvider', 'outputs.product'];

    public function create(array $data): ProductionOrder
    {
        return DB::transaction(function () use ($data) {
            $salesOrder = $this->salesOrder($data['sales_order_id'] ?? null);
            $data = $this->normalizeData($data, $salesOrder);
            $lines = $this->normalizeLines($data);
            unset($data['materials'], $data['labor'], $data['services'], $data['outputs']);

            $data['reference_no'] = app(ReferenceNumberService::class)->generate(
                'production_order',
                $data['order_date'],
                ['prefix' => 'PROD']
            );
            $data['status'] = ProductionOrderStatus::DRAFT->value();
            $data['created_by'] = $data['created_by'] ?? auth()->id();

            $order = ProductionOrder::create(array_merge($data, $this->totals($lines, $data)));
            $this->syncLines($order, $lines);

            return $order->refresh()->load(self::RELATIONS);
        });
    }

    /**
     * أمر إنتاج من طلبية بيع، ببنوده المقترحة منها (الاصناف وخدماتها).
     */
    public function createFromSalesOrder(SalesOrder $salesOrder, array $data = []): ProductionOrder
    {
        return $this->create(array_replace([
            'sales_order_id' => $salesOrder->id,
            'order_date' => now()->toDateString(),
            'due_date' => $salesOrder->expected_delivery_date?->toDateString(),
            'warehouse_id' => $salesOrder->warehouse_id,
        ], $this->linesFromSalesOrder($salesOrder), $data));
    }

    public function update(ProductionOrder $order, array $data): ProductionOrder
    {
        if (! $order->canBeEdited()) {
            throw new DomainException(__('Only open production orders can be updated.'));
        }

        return DB::transaction(function () use ($order, $data) {
            $salesOrder = $this->salesOrder($data['sales_order_id'] ?? null);
            $data = $this->normalizeData($data, $salesOrder);
            $lines = $this->normalizeLines($data);

            unset($data['materials'], $data['labor'], $data['services'], $data['outputs']);

            $order->update(array_merge($data, $this->totals($lines, $data)));
            $this->syncLines($order, $lines);

            return $order->refresh()->load(self::RELATIONS);
        });
    }

    /**
     * يحفظ تعديلات النموذج (ما دام الأمر مفتوحاً وأُرسلت) ثم ينفذ الاجراء عليه (بدء/ترحيل)، في
     * معاملة واحدة: رفض الاجراء لا يُبقي الحفظ نصف منجز. كـ SalesOrderService::saveThen.
     *
     * @template T
     *
     * @param  callable(ProductionOrder): T  $action
     * @return T
     */
    public function saveThen(ProductionOrder $order, ?array $data, callable $action): mixed
    {
        return DB::transaction(function () use ($order, $data, $action) {
            if ($data !== null && $order->canBeEdited()) {
                $order = $this->update($order, $data);
            }

            return $action($order);
        });
    }

    public function delete(ProductionOrder $order): void
    {
        if (! $order->canBeDeleted()) {
            throw new DomainException(__('Only draft production orders can be deleted.'));
        }

        DB::transaction(function () use ($order) {
            $order->materials()->delete();
            $order->labor()->delete();
            $order->services()->delete();
            $order->outputs()->delete();
            $order->delete();
        });
    }

    /**
     * بدء الإنتاج، وتنتقل الطلبية المصدر الى "قيد التحضير" ان كانت مسودة او مؤكدة.
     */
    public function start(ProductionOrder $order): ProductionOrder
    {
        return DB::transaction(function () use ($order) {
            $order = $this->locked($order);

            if (! $order->canStart()) {
                throw new DomainException(__('Only draft production orders can be started.'));
            }

            $order->update(['status' => ProductionOrderStatus::IN_PROGRESS->value(), 'started_at' => now()]);

            if ($order->salesOrder && in_array($order->salesOrder->status, [SalesOrderStatus::DRAFT, SalesOrderStatus::CONFIRMED], true)) {
                try {
                    app(SalesOrderService::class)->sendToPreparation($order->salesOrder);
                } catch (DomainException) {
                    // الطلبية بلا بنود لا تنتقل؛ الإنتاج يبدأ مع ذلك.
                }
            }

            return $order->refresh()->load(self::RELATIONS);
        });
    }

    /**
     * ترحيل الإنتاج (كزر «ترحيل» في اتقان): تخرج الاصناف المدخلة من مخزن الأمر بتكلفتها الفعلية،
     * وتدخل الاصناف المنتجة بنصيبها من التكلفة الكلية، ويُسجَّل القيد؛ ثم تُثبَّت التكلفة.
     */
    public function complete(ProductionOrder $order): ProductionOrder
    {
        return DB::transaction(function () use ($order) {
            $order = $this->locked($order);

            if (! $order->canComplete()) {
                throw new DomainException(__('Only open production orders can be completed.'));
            }

            if ((float) $order->total_cost <= 0) {
                throw new DomainException(__('Production order must have at least one cost line before completion.'));
            }

            if ((float) $order->produced_quantity <= 0) {
                throw new DomainException(__('Produced quantity must be greater than zero.'));
            }

            if (! $order->warehouse_id) {
                throw new DomainException(__('Choose the warehouse of the production order before posting.'));
            }

            if ($order->outputs->isEmpty()) {
                throw new DomainException(__('Add at least one produced item before posting.'));
            }

            // صنف منتج لا يدخل المخزن منه شيء بقيمة (كمية صفر، وصنف الوزن بلا وزن) يأخذ نصيباً من
            // التكلفة ولا يستلمه احد؛ المسودة تُحفظ به، والترحيل لا. صنف الوزن بوزنه وكمية صفر يُرحَّل.
            // القاعدة نفسها التي يستلم بها الترحيل (stockRows).
            $empty = $order->outputs->first(fn ($line) => $line->product
                && ! collect($this->stockRows($line->product, (float) $line->quantity, (float) $line->weight))->contains('valued', true));

            if ($empty) {
                throw new DomainException(__('Enter the quantity or weight of the produced item ":item" before posting.', ['item' => $empty->product?->name ?? $empty->description]));
            }

            app(StockAlertService::class)->batch(fn () => $this->postStock($order));

            $order->update([
                'status' => ProductionOrderStatus::COMPLETED->value(),
                'started_at' => $order->started_at ?? now(),
                'completed_at' => now(),
            ]);

            return $order->refresh()->load(self::RELATIONS);
        });
    }

    /**
     * اعادة الفتح للتصحيح: تُعكس حركات المخزون والقيد. يُمنع ان كانت الاصناف المنتجة قد صُرفت.
     */
    public function reopen(ProductionOrder $order): ProductionOrder
    {
        return DB::transaction(function () use ($order) {
            $order = $this->locked($order);

            if (! $order->canBeReopened()) {
                throw new DomainException(__('Only completed production orders can be reopened.'));
            }

            // تاريخ واحد لعكس المخزون والقيد: تاريخ الامر ان كان شهره مفتوحاً، والا اليوم.
            $date = app(JournalEntryService::class)->postableDate($order->order_date->toDateString());
            app(StockLedgerService::class)->reverse($order, $date);
            $this->voidInventoryJournal($order, __('Reopening of').' '.$order->reference_no, $date);

            $order->update(['status' => ProductionOrderStatus::IN_PROGRESS->value(), 'completed_at' => null, 'journal_entry_id' => null]);

            return $order->refresh()->load(self::RELATIONS);
        });
    }

    /**
     * حركات الترحيل وقيده. الاصناف المدخلة تُصرف اولاً فتُعرف تكلفتها الفعلية (FIFO)، ثم تُوزَّع
     * التكلفة الكلية (الاصناف + الأجور + الخدمات) على الاصناف المنتجة (ProductionCost::allocate).
     * بند صنف بلا صنف ولا مجموعة (وصف فقط) لا يتحرك، وتكلفته المكتوبة تُحمَّل مع الأجور والخدمات.
     */
    private function postStock(ProductionOrder $order): void
    {
        $ledger = app(StockLedgerService::class);
        $layout = app(WarehouseLayoutService::class);
        $warehouseId = (int) $order->warehouse_id;
        $date = $order->order_date->toDateString();
        $description = __('Production Order').' '.$order->reference_no;
        $common = ['warehouse_id' => $warehouseId, 'date' => $date, 'source' => $order, 'reference_no' => $order->reference_no, 'description' => $description];

        $order->loadMissing(['materials.product', 'materials.pieces', 'outputs.product']);
        $stockMaterials = $order->materials->filter(fn ($line) => $line->product || $line->isPriceGroupLine());
        $issues = $stockMaterials->mapWithKeys(fn ($line) => [$line->id => $this->materialRows($line)]);

        app(StockLevelService::class)->assertAvailable($warehouseId, $issues->flatten(1)->map(fn (array $row) => [
            'product_id' => $row['product_id'] ?? null,
            'category_finish_id' => $row['category_finish_id'] ?? null,
            'location_id' => null,
            'quantity' => $row['quantity'],
        ])->values()->all());

        $issuedCost = 0.0;

        foreach ($stockMaterials as $line) {
            $cost = 0.0;

            foreach ($issues[$line->id] as $row) {
                $movements = $ledger->issue(array_merge($common, [
                    'product_id' => $row['product_id'] ?? null,
                    'category_finish_id' => $row['category_finish_id'] ?? null,
                    'location_id' => null,
                    'quantity' => $row['quantity'],
                    'weight' => $row['weight'],
                    'type' => StockMovementType::PRODUCTION_OUT,
                    'source_line_id' => $line->id,
                ]));

                $cost += -(float) $movements->sum('total_cost');
            }

            $cost = round($cost, 4);
            $base = $line->pricing_type === 'weight' ? (float) $line->weight : (float) $line->quantity;
            $line->update(['unit_cost' => $base > 0 ? round($cost / $base, 4) : 0, 'total_cost' => $cost]);
            $issuedCost += $cost;
        }

        $issuedCost = round($issuedCost, 4);
        $otherMaterials = round((float) $order->materials->reject(fn ($line) => $line->product || $line->isPriceGroupLine())->sum('total_cost'), 4);
        $applied = round($otherMaterials + (float) $order->labor_cost + (float) $order->services_cost, 4);
        $total = round($issuedCost + $applied, 4);
        $shares = ProductionCost::allocate($order->outputs->map(fn ($line) => ['quantity' => $line->quantity, 'weight' => $line->weight])->all(), $total);
        $received = 0.0;

        foreach ($order->outputs->values() as $index => $line) {
            if (! $line->product) {
                throw new DomainException(__('Every produced item must be chosen from the items list.'));
            }

            $share = $shares[$index];

            foreach ($this->stockRows($line->product, (float) $line->quantity, (float) $line->weight) as $row) {
                $received += (float) $ledger->receive(array_merge($common, [
                    'product_id' => $row['product_id'] ?? null,
                    'category_finish_id' => $row['category_finish_id'] ?? null,
                    'location_id' => isset($row['product_id']) ? $layout->primaryLocationId($row['product_id'], $warehouseId) : null,
                    'quantity' => $row['quantity'],
                    'weight' => (float) $row['weight'],
                    'unit_cost' => $row['valued'] ? round($share / $row['quantity'], 6) : 0.0,
                    'total_cost' => $row['valued'] ? $share : 0.0,
                    'type' => StockMovementType::PRODUCTION_IN,
                    'source_line_id' => $line->id,
                ]))->total_cost;
            }

            $line->update(['unit_cost' => (float) $line->quantity > 0 ? round($share / (float) $line->quantity, 6) : 0, 'total_cost' => $share]);
        }

        // القيد يحمّل المخزون بالتكلفة الكلية؛ فإن لم يدخل الدفترَ مثلُها يُرفض الترحيل كله
        // حتى لا يفترق رصيد الحساب عن قيمة المخزون.
        if (abs(round($received, 4) - $total) > 0.01) {
            throw new DomainException(__('The stock value of the produced items does not match the production cost; nothing was posted.'));
        }

        $accounts = app(InventoryAccounts::class);
        $inventoryAccount = $accounts->warehouseAccountId($order->warehouse);
        $journal = [
            ['account_id' => $inventoryAccount, 'debit' => $total, 'credit' => 0],
            ['account_id' => $inventoryAccount, 'debit' => 0, 'credit' => $issuedCost],
        ];

        if ($applied > 0) {
            $journal[] = ['account_id' => $accounts->mapped(InventoryAccounts::PRODUCTION_APPLIED_KEY), 'debit' => 0, 'credit' => $applied];
        }

        $entry = $this->postInventoryJournal($order, 'ProductionOrder', $date, $description, $journal);
        $producedQuantity = (float) $order->produced_quantity;

        $order->update([
            'materials_cost' => round($issuedCost + $otherMaterials, 4),
            'total_cost' => $total,
            'unit_cost' => $producedQuantity > 0 ? round($total / $producedQuantity, 4) : $total,
            'journal_entry_id' => $entry?->id,
        ]);
    }

    /**
     * ما يُصرف لصنف مدخل، كسطور الفواتير (InvoiceStockService::stockLines):
     * - سطر مجموعة السعر: الكيلو (الفعلي، والا وزن القطع) على المجموعة بقيمته، وكل لون بعدد قطعه ونصيبه من الوزن بلا قيمة.
     * - صنف وزن بلا قطع: كميته كيلوغرامات؛ يُخزَّن بالكغم، او بالقطعة فتُحوَّل الكيلوغرامات الى قطع.
     * - غيره بكميته.
     *
     * @return list<array{product_id?: int, category_finish_id?: int, quantity: float, weight: float|null, valued: bool}>
     */
    private function materialRows(ProductionOrderMaterial $line): array
    {
        if ($line->isPriceGroupLine()) {
            $pieces = $line->pieces->filter(fn ($piece) => $piece->product_id && (float) $piece->piece_count > 0)->values();
            $kg = (float) $line->weight;
            $shares = WeightPieces::actualShares($pieces->map(fn ($piece) => (float) $piece->total_weight)->all(), $kg);
            $rows = $kg > 0 ? [['category_finish_id' => (int) $line->category_finish_id, 'quantity' => round($kg, 4), 'weight' => round($kg, 4), 'valued' => true]] : [];

            foreach ($pieces as $index => $piece) {
                $rows[] = ['product_id' => (int) $piece->product_id, 'quantity' => round((float) $piece->piece_count, 4), 'weight' => round((float) $shares[$index], 4), 'valued' => false];
            }

            return $rows;
        }

        $product = $line->product;

        if ($line->pricing_type !== 'weight') {
            return $this->stockRows($product, (float) $line->quantity, 0.0);
        }

        $kg = (float) $line->weight;
        $perPiece = (float) $product->length * (float) $product->weight_per_meter;

        if ($kg <= 0) {
            return [];
        }

        if (app(StockLedgerService::class)->storesByWeight($product) || $perPiece <= 0) {
            return [['product_id' => (int) $product->id, 'quantity' => round($kg, 4), 'weight' => round($kg, 4), 'valued' => true]];
        }

        return $this->stockRows($product, round($kg / $perPiece, 4), $kg);
    }

    /**
     * كيف يتحرك صنف بعدده ووزنه (الاصناف المنتجة، وصنف بالكمية):
     * - لون مقطع في مجموعة سعر: عدده بلا قيمة، وكغمه على مجموعته بالقيمة.
     * - صنف وزن يُخزَّن بالكغم: بالكغم.
     * - غيره: بكميته ووزنه.
     *
     * @return list<array{product_id?: int, category_finish_id?: int, quantity: float, weight: float|null, valued: bool}>
     */
    private function stockRows(Product $product, float $quantity, float $weight): array
    {
        $ledger = app(StockLedgerService::class);

        if ($ledger->isGroupPiece(StockKey::product((int) $product->id))) {
            $kg = $weight > 0 ? $weight : $this->stockWeight($product, $quantity);

            if ($kg <= 0) {
                throw new DomainException(__('Enter the weight of ":item".', ['item' => $product->name]));
            }

            return array_values(array_filter([
                $quantity > 0 ? ['product_id' => (int) $product->id, 'quantity' => round($quantity, 4), 'weight' => round($kg, 4), 'valued' => false] : null,
                ['category_finish_id' => (int) $product->category_finish_id, 'quantity' => round($kg, 4), 'weight' => round($kg, 4), 'valued' => true],
            ]));
        }

        if ($ledger->storesByWeight($product)) {
            $kg = $weight > 0 ? $weight : $quantity;

            return $kg > 0 ? [['product_id' => (int) $product->id, 'quantity' => round($kg, 4), 'weight' => round($kg, 4), 'valued' => true]] : [];
        }

        return $quantity > 0 ? [['product_id' => (int) $product->id, 'quantity' => round($quantity, 4), 'weight' => $weight > 0 ? round($weight, 4) : null, 'valued' => true]] : [];
    }

    public function cancel(ProductionOrder $order): ProductionOrder
    {
        return DB::transaction(function () use ($order) {
            $order = $this->locked($order);

            if (! $order->canBeCancelled()) {
                throw new DomainException(__('Final production orders cannot be changed.'));
            }

            $order->update(['status' => ProductionOrderStatus::CANCELLED->value()]);

            return $order->refresh()->load(self::RELATIONS);
        });
    }

    /**
     * البنود المقترحة من طلبية البيع: اصنافها مواداً بتكلفة بطاقة الصنف (والموزون
     * بوزنه الفعلي ان أُدخل والا الكلي)، وخدماتها بمصدر تكلفتها وجهتها وتكلفتها.
     *
     * @return array{materials: array<int, array<string, mixed>>, services: array<int, array<string, mixed>>}
     */
    public function linesFromSalesOrder(SalesOrder $salesOrder): array
    {
        $salesOrder->loadMissing(['items.product.translations', 'items.pieces.product.translations']);

        $materials = [];
        $services = [];

        foreach ($salesOrder->items as $item) {
            $product = $item->product;

            if ($item->isService()) {
                $services[] = [
                    'sales_order_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'description' => $item->description ?: $product?->name,
                    'cost_source' => $item->cost_source ?: ServiceCostSource::INTERNAL->value,
                    'service_provider_id' => $item->service_provider_id,
                    'pricing_basis' => $item->pricing_basis ?: ServicePricingBasis::QUANTITY->value,
                    'quantity' => (float) $item->quantity,
                    'unit_cost' => (float) $item->unit_cost ?: $this->averageCost($product?->id),
                ];

                continue;
            }

            // سطر مجموعة السعر يبقى سطر مجموعة بقطعه، بوزنه الفعلي وتكلفة كيلو المجموعة.
            if ($item->isPriceGroupLine()) {
                $materials[] = [
                    'sales_order_item_id' => $item->id,
                    'product_id' => null,
                    'category_finish_id' => (int) $item->category_finish_id,
                    'description' => $item->description,
                    'pricing_type' => 'weight',
                    'quantity' => 1,
                    'actual_weight' => (float) $item->actual_weight > 0 ? (float) $item->actual_weight : null,
                    'unit_cost' => app(StockLedgerService::class)->groupAverageCost((int) $item->category_finish_id),
                    'pieces' => $item->pieces->filter(fn ($piece) => $piece->product_id)->map(fn ($piece) => [
                        'product_id' => (int) $piece->product_id,
                        'barcode' => $piece->barcode,
                        'description' => $piece->description,
                        'piece_count' => (float) $piece->piece_count,
                        'piece_length' => (float) $piece->piece_length,
                        'weight_per_meter' => (float) $piece->weight_per_meter,
                        'total_weight' => (float) $piece->total_weight,
                    ])->values()->all(),
                ];

                continue;
            }

            $isWeight = $product?->pricing_type === 'weight';
            $weight = (float) $item->actual_weight > 0 ? (float) $item->actual_weight : ((float) $item->total_weight > 0 ? (float) $item->total_weight : (float) $item->quantity);

            $materials[] = [
                'sales_order_item_id' => $item->id,
                'product_id' => $item->product_id,
                'description' => $item->description ?: $product?->name,
                'pricing_type' => $isWeight ? 'weight' : 'simple',
                'quantity' => (float) $item->quantity,
                'weight' => $isWeight ? $weight : 0,
                'unit_cost' => $this->materialUnitCost($product, $isWeight ? 'weight' : 'simple'),
            ];
        }

        return ['materials' => $materials, 'services' => $services];
    }

    /**
     * ملخص التكلفة من بنود النموذج قبل الحفظ، بنفس حساب الحفظ (ProductionCost)، ومعه
     * تكلفة كل بند. الأجر المقطوع كميته 1 دائماً.
     *
     * @param  array<string, mixed>  $data  materials, labor, services, produced_quantity, sales_order_id
     * @return array{summary: array<string, float|null>, materials_weight: float, lines: array{materials: list<float>, labor: list<float>, services: list<float>}}
     */
    public function costPreview(array $data): array
    {
        // صفوف جدول الاصناف: رؤوس التصنيفات لا تكلفة لها.
        $materials = array_values(array_filter((array) ($data['materials'] ?? []), fn ($line): bool => is_array($line) && ($line['row_type'] ?? 'item') !== 'category'));
        $labor = array_map(
            fn (array $line): array => ($line['rate_basis'] ?? null) === LaborRateBasis::FIXED->value ? array_replace($line, ['quantity' => 1]) : $line,
            array_values(array_filter((array) ($data['labor'] ?? []), 'is_array')),
        );
        $services = array_values(array_filter((array) ($data['services'] ?? []), 'is_array'));
        $outputs = array_values(array_filter((array) ($data['outputs'] ?? []), 'is_array'));
        $salesOrder = filled($data['sales_order_id'] ?? null) ? SalesOrder::query()->find($data['sales_order_id']) : null;
        $producedQuantity = ProductionCost::producedQuantity($outputs, $data['produced_quantity'] ?? 1);
        $summary = ProductionCost::summary($materials, $labor, $services, $producedQuantity, $this->salesAmount($salesOrder, $data));

        return [
            'summary' => $summary,
            'produced_quantity' => $producedQuantity,
            'materials_weight' => self::materialsWeight($materials),
            'lines' => [
                'materials' => array_map(fn (array $line): float => ProductionCost::materialTotal($line), $materials),
                'labor' => array_map(fn (array $line): float => ProductionCost::laborTotal($line), $labor),
                'services' => array_map(fn (array $line): float => ProductionCost::serviceTotal($line), $services),
                'outputs' => ProductionCost::allocate($outputs, $summary['total_cost']),
            ],
        ];
    }

    /**
     * طلبيات البيع غير الملغاة التي يُنتج لها: الاحدث اولاً، بالمرجع او اسم الزبون.
     *
     * @return list<array{value: int, label: string}>
     */
    public function salesOrderOptions(?string $search = null): array
    {
        $search = trim((string) $search);

        return SalesOrder::query()
            ->with('client')
            ->where('status', '!=', SalesOrderStatus::CANCELLED->value())
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('reference_no', 'like', "%{$search}%")
                ->orWhereHas('client', fn ($query) => $query->where('name', 'like', "%{$search}%"))))
            ->latest('order_date')
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (SalesOrder $order): array => ['value' => (int) $order->id, 'label' => self::salesOrderLabel($order)])
            ->all();
    }

    public static function salesOrderLabel(SalesOrder $order): string
    {
        return trim($order->reference_no.($order->client ? ' - '.$order->client->name : ''));
    }

    /**
     * ما يأخذه الأمر من طلبية البيع المختارة: الزبون، المستودع وتاريخ
     * التسليم المقترحان، وبنودها المقترحة.
     *
     * @return array<string, mixed>|null
     */
    public function salesOrderDefaults(mixed $salesOrderId): ?array
    {
        $salesOrder = filled($salesOrderId)
            ? SalesOrder::query()->with('client')->whereKey($salesOrderId)->where('status', '!=', SalesOrderStatus::CANCELLED->value())->first()
            : null;

        if (! $salesOrder) {
            return null;
        }

        return [
            'sales_order' => ['value' => (int) $salesOrder->id, 'label' => self::salesOrderLabel($salesOrder)],
            'client_label' => $salesOrder->client?->name,
            'currency_id' => app(CurrencyExchangeRateService::class)->baseCurrencyId(),
            'warehouse_id' => $salesOrder->warehouse_id,
            'due_date' => $salesOrder->expected_delivery_date?->toDateString(),
            'sales_amount' => $this->salesAmount($salesOrder),
            ...$this->linesFromSalesOrder($salesOrder),
        ];
    }

    /**
     * ما يقترحه اختيار صنف في بند الاصناف: وصفه، نوع تسعيره، وتكلفة بطاقته.
     *
     * @return array{description: string|null, pricing_type: string, unit_cost: string}|null
     */
    public function materialDefaults(mixed $productId): ?array
    {
        $product = filled($productId) ? Product::query()->with('translations')->find($productId) : null;

        if (! $product) {
            return null;
        }

        return [
            'description' => $product->name,
            'pricing_type' => $product->pricing_type === 'weight' ? 'weight' : 'simple',
            'unit_cost' => number_format($this->materialUnitCost($product, $product->pricing_type === 'weight' ? 'weight' : 'simple'), 4, '.', ''),
        ];
    }

    /**
     * ما يقترحه اختيار خدمة: وصفها، تكلفتها، مصدر تكلفتها، واساس تسعيرها. الخدمة الموزونة
     * (كدهان الالمنيوم) تقترح كمية بوزن الاصناف الموزونة في الأمر.
     *
     * @param  array<int|string, array<string, mixed>>  $materials
     * @return array<string, string>|null
     */
    public function serviceDefaults(mixed $productId, array $materials = []): ?array
    {
        $product = filled($productId) ? Product::query()->with('translations')->find($productId) : null;

        if (! $product) {
            return null;
        }

        $defaults = [
            'description' => (string) $product->name,
            'unit_cost' => number_format($this->averageCost($product->id), 4, '.', ''),
            'cost_source' => ServiceCostSource::tryFrom((string) $product->service_cost_source)?->value ?? ServiceCostSource::INTERNAL->value,
            'pricing_basis' => $product->pricing_type === 'weight' ? ServicePricingBasis::WEIGHT->value : ServicePricingBasis::QUANTITY->value,
        ];

        if ($product->pricing_type === 'weight' && ($weight = self::materialsWeight($materials)) > 0) {
            $defaults['quantity'] = number_format($weight, 4, '.', '');
        }

        return $defaults;
    }

    /**
     * وزن الاصناف الموزونة في الأمر، يقترح كمية خدمة بالكيلوغرام (كدهان الالمنيوم).
     *
     * @param  iterable<int|string, array<string, mixed>>  $materials
     */
    public static function materialsWeight(iterable $materials): float
    {
        return round(collect($materials)
            ->filter(fn ($line): bool => is_array($line) && ($line['row_type'] ?? 'item') !== 'category')
            ->map(fn (array $line): array => ProductionCost::materialLine($line))
            ->filter(fn (array $line): bool => $line['pricing_type'] === 'weight')
            ->sum(fn (array $line): float => $line['weight']), 4);
    }

    /**
     * الجهات التي تنفذ خدمة خارجية: الموردون وشركات التوصيل والشحن.
     *
     * @return list<array{value: int, label: string}>
     */
    public function providerOptions(?string $search = null): array
    {
        $search = trim((string) $search);

        return User::query()
            ->whereHas('roles', fn ($query) => $query->whereIn('name', ['Supplier', 'Delivery Company', 'Shipping Company']))
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('name', 'like', "%{$search}%")
                ->orWhere('phone', 'like', "%{$search}%")))
            ->orderBy('name')
            ->limit(50)
            ->get(['id', 'name'])
            ->map(fn (User $user): array => ['value' => (int) $user->id, 'label' => (string) $user->name])
            ->all();
    }

    /**
     * العمال: كل المستخدمين بالاسم او الهاتف.
     *
     * @return list<array{value: int, label: string}>
     */
    public function workerOptions(?string $search = null): array
    {
        $search = trim((string) $search);

        return User::query()
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('name', 'like', "%{$search}%")
                ->orWhere('phone', 'like', "%{$search}%")))
            ->orderBy('name')
            ->limit(50)
            ->get(['id', 'name'])
            ->map(fn (User $user): array => ['value' => (int) $user->id, 'label' => (string) $user->name])
            ->all();
    }

    /**
     * قيمة البيع للمقارنة بالتكلفة: صافي الطلبية بعد الخصومات وقبل الضريبة.
     */
    /**
     * قيمة البيع التي يقابلها الأمر، بالعملة الاساسية كتكاليفه (تكلفة المخزون بها):
     * صافي الطلبية (بلا ضريبة) × سعر صرفها، ونصيب أسطر الطلبية التي يصنعها الأمر منها اذا
     * ربطت موادُّه او خدماته أسطراً، فأمران لطلبية واحدة لا يأخذ كلٌّ منهما قيمتها كلها.
     * أمر بلا سطر مربوط (ادخال يدوي) يأخذ قيمة الطلبية كلها.
     *
     * @param  array<string, mixed>  $lines  materials و services كما في النموذج
     */
    public function salesAmount(?SalesOrder $salesOrder, array $lines = []): float
    {
        if (! $salesOrder) {
            return 0.0;
        }

        $net = (float) $salesOrder->total_amount - (float) $salesOrder->tax_amount;
        $linked = collect([...(array) ($lines['materials'] ?? []), ...(array) ($lines['services'] ?? [])])
            ->filter(fn ($line): bool => is_array($line))
            ->pluck('sales_order_item_id')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique();

        if ($linked->isNotEmpty()) {
            $totals = $salesOrder->items()->pluck('line_total', 'id')->map(fn ($total): float => (float) $total);
            $all = $totals->sum();

            if ($all > 0) {
                $net *= $totals->only($linked->all())->sum() / $all;
            }
        }

        return round($net * ((float) $salesOrder->exchange_rate ?: 1.0), 4);
    }

    private function salesOrder(mixed $id): ?SalesOrder
    {
        if (blank($id)) {
            return null;
        }

        $salesOrder = SalesOrder::query()->find($id);

        if (! $salesOrder) {
            throw new DomainException(__('Sales order not found.'));
        }

        if ($salesOrder->status === SalesOrderStatus::CANCELLED) {
            throw new DomainException(__('Cancelled sales orders cannot be produced.'));
        }

        return $salesOrder;
    }

    private function locked(ProductionOrder $order): ProductionOrder
    {
        return ProductionOrder::query()->with('salesOrder')->lockForUpdate()->findOrFail($order->id);
    }

    /**
     * العميل يتبع طلبية البيع ان وُجدت، والعملة هي الاساسية دائماً.
     */
    private function normalizeData(array $data, ?SalesOrder $salesOrder): array
    {
        // الكمية المنتجة مجموع الاصناف المنتجة ان وُجدت، والا ما كُتب في الأمر.
        $outputs = array_values(array_filter((array) ($data['outputs'] ?? []), 'is_array'));
        $producedQuantity = ProductionCost::producedQuantity($outputs, $data['produced_quantity'] ?? 1);

        if ($producedQuantity <= 0) {
            throw new DomainException(__('Produced quantity must be greater than zero.'));
        }

        // التكاليف من المخزون بالعملة الاساسية، فالأمر بها دائماً وقيمة البيع تُحوَّل اليها.
        $currencyId = app(CurrencyExchangeRateService::class)->baseCurrencyId();

        if (! $currencyId) {
            throw new DomainException(__('Currency is required.'));
        }

        return [
            'sales_order_id' => $salesOrder?->id,
            'client_id' => $salesOrder?->client_id ?? (filled($data['client_id'] ?? null) ? (int) $data['client_id'] : null),
            'branch_id' => $salesOrder?->branch_id ?? (filled($data['branch_id'] ?? null) ? (int) $data['branch_id'] : null),
            'warehouse_id' => filled($data['warehouse_id'] ?? null) ? (int) $data['warehouse_id'] : null,
            'currency_id' => (int) $currencyId,
            'order_date' => $data['order_date'] ?? now()->toDateString(),
            'due_date' => filled($data['due_date'] ?? null) ? $data['due_date'] : null,
            'produced_quantity' => round($producedQuantity, 4),
            'sales_amount' => $this->salesAmount($salesOrder, $data),
            'notes' => $data['notes'] ?? null,
            'materials' => $data['materials'] ?? [],
            'labor' => $data['labor'] ?? [],
            'services' => $data['services'] ?? [],
            'outputs' => $outputs,
        ];
    }

    /**
     * @return array{materials: array<int, array<string, mixed>>, labor: array<int, array<string, mixed>>, services: array<int, array<string, mixed>>, outputs: array<int, array<string, mixed>>}
     */
    private function normalizeLines(array $data): array
    {
        return [
            'materials' => $this->normalizeMaterials($data['materials']),
            'labor' => $this->normalizeLabor($data['labor']),
            'services' => $this->normalizeServices($data['services']),
            'outputs' => $this->normalizeOutputs($data['outputs']),
        ];
    }

    /**
     * الاصناف المنتجة: صنف بضاعة (لا خدمة) بكميته، والموزون بوزنه. تكلفتها نصيبها من التكلفة
     * الكلية، تُقدَّر عند الحفظ وتُثبَّت بالتكلفة الفعلية عند الترحيل.
     */
    private function normalizeOutputs(array $lines): array
    {
        $lines = collect($lines)->filter(fn ($line): bool => is_array($line) && (filled($line['product_id'] ?? null) || filled($line['description'] ?? null)))->values();
        $products = Product::query()->with('translations')->whereIn('id', $lines->pluck('product_id')->filter()->all())->get()->keyBy('id');

        return $lines->map(function (array $line, int $index) use ($products): array {
            $product = filled($line['product_id'] ?? null) ? $products->get((int) $line['product_id']) : null;

            if (! $product) {
                throw new DomainException(__('Every produced item must be chosen from the items list.'));
            }

            if ($product->isService()) {
                throw new DomainException(__('":item" is a service; add it in the services list.', ['item' => ProductSearch::label($product->id)]));
            }

            $pricingType = $product->pricing_type === 'weight' ? 'weight' : 'simple';

            return [
                'product_id' => $product->id,
                'description' => filled($line['description'] ?? null) ? $line['description'] : $product->name,
                'pricing_type' => $pricingType,
                'quantity' => $this->nonNegative($line['quantity'] ?? 0),
                'weight' => $pricingType === 'weight' ? $this->nonNegative($line['weight'] ?? 0) : 0,
                'notes' => $line['notes'] ?? null,
                'sort_order' => $index,
            ];
        })->all();
    }

    private function normalizeMaterials(array $lines): array
    {
        // صفوف جدول الاصناف الموحد: رؤوس التصنيفات والصف الفارغ في آخره لا تُحفظ.
        $lines = collect($lines)
            ->filter(fn ($line): bool => is_array($line) && ($line['row_type'] ?? 'item') !== 'category' && (GridLine::hasOwner($line) || filled($line['description'] ?? null)))
            ->values();
        // كالطلبيات: القطع داخل سطر مجموعة سعر فقط، ولون المقطع لا يُدخل وحده.
        ItemsGrid::ensureWeightLines($lines->all());
        $products = Product::query()->with('translations')->whereIn('id', $lines->pluck('product_id')->filter()->all())->get()->keyBy('id');

        return $lines->map(function (array $line, int $index) use ($products): array {
            $product = filled($line['product_id'] ?? null) ? $products->get((int) $line['product_id']) : null;
            $groupId = GridLine::groupId($line);

            if (filled($line['product_id'] ?? null) && ! $product) {
                throw new DomainException(__('Item not found.'));
            }

            if ($product?->isService()) {
                throw new DomainException(__('":item" is a service; add it in the services list.', ['item' => ProductSearch::label($product->id)]));
            }

            $weight = WeightPieces::line($line, $product);
            $pricingType = GridLine::isWeight($line, $product) || (! $product && ! $groupId && ($line['pricing_type'] ?? 'simple') === 'weight') ? 'weight' : 'simple';
            $defaultCost = $groupId ? app(StockLedgerService::class)->groupAverageCost($groupId) : $this->materialUnitCost($product, $pricingType);
            $cost = ProductionCost::materialLine(array_merge($line, [
                'pricing_type' => $pricingType,
                'pieces' => $weight['pieces'],
                'unit_cost' => filled($line['unit_cost'] ?? null) || filled($line['unit_price'] ?? null) ? ($line['unit_cost'] ?? null) : $defaultCost,
            ]));
            $row = [
                'sales_order_item_id' => filled($line['sales_order_item_id'] ?? null) ? (int) $line['sales_order_item_id'] : null,
                'product_id' => $product?->id,
                'category_finish_id' => $groupId,
                'description' => GridLine::description($line, $product),
                'pricing_type' => $pricingType,
                'quantity' => $groupId ? round(array_sum(array_column($weight['pieces'], 'piece_count')), 4) : $this->nonNegative($line['quantity'] ?? 0),
                'weight' => $cost['weight'],
                'actual_weight' => $weight['actual_weight'],
                'total_weight' => $weight['total_weight'],
                'unit_cost' => $this->nonNegative($cost['unit_cost']),
                'notes' => $line['notes'] ?? null,
                'sort_order' => $index,
                'pieces' => $weight['pieces'],
            ];

            return array_merge($row, ['total_cost' => ProductionCost::materialTotal(array_merge($row, ['pieces' => []]))]);
        })->all();
    }

    private function normalizeLabor(array $lines): array
    {
        return collect($lines)
            ->filter(fn ($line): bool => is_array($line) && (filled($line['worker_id'] ?? null) || filled($line['worker_name'] ?? null) || filled($line['description'] ?? null)))
            ->values()
            ->map(function (array $line, int $index): array {
                $basis = LaborRateBasis::tryFrom((string) ($line['rate_basis'] ?? ''))?->value ?? LaborRateBasis::HOUR->value;
                $row = [
                    'worker_id' => filled($line['worker_id'] ?? null) ? (int) $line['worker_id'] : null,
                    'worker_name' => $line['worker_name'] ?? null,
                    'description' => $line['description'] ?? null,
                    'rate_basis' => $basis,
                    'quantity' => $basis === LaborRateBasis::FIXED->value ? 1.0 : $this->nonNegative($line['quantity'] ?? 0),
                    'rate' => $this->nonNegative($line['rate'] ?? 0),
                    'work_date' => filled($line['work_date'] ?? null) ? $line['work_date'] : null,
                    'notes' => $line['notes'] ?? null,
                    'sort_order' => $index,
                ];

                return array_merge($row, ['total_cost' => ProductionCost::laborTotal($row)]);
            })
            ->all();
    }

    private function normalizeServices(array $lines): array
    {
        $lines = collect($lines)->filter(fn ($line): bool => is_array($line) && (filled($line['product_id'] ?? null) || filled($line['description'] ?? null)))->values();
        $products = Product::query()->with('translations')->whereIn('id', $lines->pluck('product_id')->filter()->all())->get()->keyBy('id');

        return $lines->map(function (array $line, int $index) use ($products): array {
            $product = filled($line['product_id'] ?? null) ? $products->get((int) $line['product_id']) : null;

            if (filled($line['product_id'] ?? null) && ! $product?->isService()) {
                throw new DomainException(__('":item" is not a service; add it in the items list.', ['item' => ProductSearch::label($line['product_id'])]));
            }

            $source = ServiceCostSource::tryFrom((string) ($line['cost_source'] ?? ''))?->value
                ?? ServiceCostSource::tryFrom((string) $product?->service_cost_source)?->value
                ?? ServiceCostSource::INTERNAL->value;
            $isExternal = $source === ServiceCostSource::EXTERNAL->value;

            $row = [
                'sales_order_item_id' => filled($line['sales_order_item_id'] ?? null) ? (int) $line['sales_order_item_id'] : null,
                'product_id' => $product?->id,
                'description' => filled($line['description'] ?? null) ? $line['description'] : $product?->name,
                'cost_source' => $source,
                'service_provider_id' => $isExternal && filled($line['service_provider_id'] ?? null) ? (int) $line['service_provider_id'] : null,
                'provider_reference' => $isExternal ? ($line['provider_reference'] ?? null) : null,
                'pricing_basis' => ServicePricingBasis::tryFrom((string) ($line['pricing_basis'] ?? ''))?->value ?? ServicePricingBasis::QUANTITY->value,
                'quantity' => $this->nonNegative($line['quantity'] ?? 0),
                'unit_cost' => $this->nonNegative($line['unit_cost'] ?? null, $this->averageCost($product?->id)),
                'sent_date' => $isExternal && filled($line['sent_date'] ?? null) ? $line['sent_date'] : null,
                'received_date' => $isExternal && filled($line['received_date'] ?? null) ? $line['received_date'] : null,
                'notes' => $line['notes'] ?? null,
                'sort_order' => $index,
            ];

            return array_merge($row, ['total_cost' => ProductionCost::serviceTotal($row)]);
        })->all();
    }

    private function totals(array $lines, array $data): array
    {
        $summary = ProductionCost::summary($lines['materials'], $lines['labor'], $lines['services'], $data['produced_quantity'], $data['sales_amount']);

        return array_intersect_key($summary, array_flip(['materials_cost', 'labor_cost', 'services_cost', 'total_cost', 'unit_cost', 'sales_amount']));
    }

    /**
     * البنود لا يشير اليها شيء، فتُستبدل كلها عند كل حفظ.
     */
    private function syncLines(ProductionOrder $order, array $lines): void
    {
        $userId = auth()->id();

        $order->materials()->delete();
        $order->labor()->delete();
        $order->services()->delete();
        $order->outputs()->delete();

        $shares = ProductionCost::allocate($lines['outputs'], $order->total_cost);

        foreach (array_values($lines['outputs']) as $index => $line) {
            $quantity = (float) $line['quantity'];
            $order->outputs()->create(array_merge($line, [
                'total_cost' => $shares[$index],
                'unit_cost' => $quantity > 0 ? round($shares[$index] / $quantity, 6) : 0,
                'created_by' => $userId,
            ]));
        }

        foreach ($lines['materials'] as $line) {
            $pieces = $line['pieces'] ?? [];
            unset($line['pieces']);
            $material = $order->materials()->create(array_merge($line, ['created_by' => $userId]));

            foreach ($pieces as $piece) {
                unset($piece['id']);
                $material->pieces()->create(array_merge($piece, ['created_by' => $piece['created_by'] ?? $userId]));
            }
        }

        foreach ($lines['labor'] as $line) {
            $order->labor()->create(array_merge($line, ['created_by' => $userId]));
        }

        foreach ($lines['services'] as $line) {
            $order->services()->create(array_merge($line, ['created_by' => $userId]));
        }
    }

    /**
     * تكلفة المادة المقترحة: المتوسط المرجّح من المشتريات الفعلية (مبدأ التكلفة التاريخية)، لا رقم
     * يُكتب في بطاقة الصنف. ما لم يُشترَ بعد تكلفته صفر حتى تُكتب في السطر.
     */
    /**
     * تكلفة وحدة المادة: الموزونة بتكلفة الكغم (StockLedgerService::costPerKg) لان مبلغها الوزن × التكلفة،
     * وغيرها بمتوسط تكلفة الوحدة.
     */
    private function materialUnitCost(?Product $product, string $pricingType): float
    {
        if (! $product) {
            return 0.0;
        }

        return $pricingType === 'weight'
            ? app(StockLedgerService::class)->costPerKg($product)
            : $this->averageCost((int) $product->id);
    }

    private function averageCost(?int $productId): float
    {
        return $productId ? app(StockLedgerService::class)->averageCost($productId) : 0.0;
    }

    private function nonNegative(mixed $value, float $default = 0): float
    {
        $number = ($value === null || $value === '') ? $default : $value;

        if (is_string($number)) {
            $number = str_replace([',', ' '], '', $number);
        }

        if (! is_numeric($number)) {
            throw new DomainException(__('Invalid numeric value.'));
        }

        if ((float) $number < 0) {
            throw new DomainException(__('Cost values cannot be negative.'));
        }

        return round((float) $number, 4);
    }
}
