<?php

namespace Modules\Accounting\Services;

use DomainException;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Entities\ProductLocation;
use Modules\Accounting\Entities\StockAdjustment;
use Modules\Accounting\Entities\StockAdjustmentItem;
use Modules\Accounting\Entities\StockBalance;
use Modules\Accounting\Entities\StockMovement;
use Modules\Accounting\Entities\Warehouse;
use Modules\Accounting\Enums\InventoryDocumentStatus;
use Modules\Accounting\Enums\StockAdjustmentType;
use Modules\Accounting\Enums\StockMovementType;
use Modules\Accounting\Services\Concerns\PostsInventoryJournal;
use Modules\Accounting\Support\GridLine;
use Modules\Accounting\Support\InventoryPermissions;
use Modules\Accounting\Support\StockKey;
use Modules\Core\Services\ReferenceNumberService;
use Modules\Items\Entities\Product;
use Modules\Items\Support\PriceGroupSearch;

/**
 * - رصيد افتتاحي: كميات موجبة بكلفتها؛ القيد من حـ/ المخزون الى حـ/ ارصدة افتتاحية.
 * - جرد: يُدخل العدد الفعلي، والفرق عن رصيد النظام لحظة الترحيل يُسجَّل زيادة او عجزاً.
 * - تسوية: كمية موجبة (زيادة) او سالبة (نقص، تلف...).
 * الزيادة والعجز يُقيَّدان على حساب «عجز وزيادة المخزون».
 *
 * سطر مجموعة السعر (category_finish_id بلا صنف) يحمل كيلو (التصنيف × اللون) وقيمته كما في
 * دفتر المخزون: الكمية والوزن كيلو، والكلفة للكيلو. ألوانها سطور اصناف بالعدد بلا قيمة. في
 * الرصيد الافتتاحي تُدخل كيلو المجموعة وكلفة الكيلو وعدد قطع كل لون، وفي الجرد يُوزن الكيلو
 * وتُعدّ القطع.
 */
class StockAdjustmentService
{
    use PostsInventoryJournal;

    private const RELATIONS = ['warehouse', 'items.product', 'items.categoryFinish', 'items.location', 'journalEntry'];

    public function create(array $data): StockAdjustment
    {
        return DB::transaction(function () use ($data) {
            $header = $this->normalizeHeader($data);
            $items = $this->normalizeItems($data['items'] ?? [], $header);
            $header['reference_no'] = app(ReferenceNumberService::class)->generate('stock_adjustment', $header['adjustment_date'], ['prefix' => 'ADJ']);
            $header['status'] = InventoryDocumentStatus::DRAFT->value();
            $header['created_by'] = $data['created_by'] ?? auth()->id();

            $adjustment = StockAdjustment::create(array_merge($header, $this->totals($items)));
            $this->syncItems($adjustment, $items);

            return $adjustment->refresh()->load(self::RELATIONS);
        });
    }

    /**
     * @param  bool  $keepCosts  من لا يرى قيمة المخزون: كل سطر موجود يحتفظ بكلفته المحفوظة ايّاً كان المرسل
     */
    public function update(StockAdjustment $adjustment, array $data, bool $keepCosts = false): StockAdjustment
    {
        if (! $adjustment->canBeEdited()) {
            throw new DomainException(__('Only draft documents can be updated.'));
        }

        return DB::transaction(function () use ($adjustment, $data, $keepCosts) {
            if ($keepCosts) {
                $data['items'] = $this->withStoredCosts($adjustment, array_values($data['items'] ?? []));
            }

            $header = $this->normalizeHeader(array_merge($data, ['type' => $adjustment->type->value]));
            $items = $this->normalizeItems($data['items'] ?? [], $header);
            $adjustment->update(array_merge($header, $this->totals($items)));
            $this->syncItems($adjustment, $items);

            return $adjustment->refresh()->load(self::RELATIONS);
        });
    }

    public function delete(StockAdjustment $adjustment): void
    {
        if (! $adjustment->canBeEdited()) {
            throw new DomainException(__('Only draft documents can be deleted.'));
        }

        DB::transaction(function () use ($adjustment) {
            $adjustment->items()->delete();
            $adjustment->delete();
        });
    }

    public function post(StockAdjustment $adjustment): StockAdjustment
    {
        return DB::transaction(function () use ($adjustment) {
            $adjustment = StockAdjustment::query()->with(['items.product', 'warehouse'])->lockForUpdate()->findOrFail($adjustment->id);

            if (! $adjustment->isDraft()) {
                throw new DomainException(__('Only draft documents can be posted.'));
            }

            if ($adjustment->items->isEmpty()) {
                throw new DomainException(__('The document must have at least one item.'));
            }

            $ledger = app(StockLedgerService::class);
            $layout = app(WarehouseLayoutService::class);
            $date = $adjustment->adjustment_date->toDateString();
            $increase = 0.0;
            $decrease = 0.0;

            if ($adjustment->type === StockAdjustmentType::COUNT) {
                $this->captureSystemQuantities($adjustment);
            }

            $outLines = $adjustment->items->filter(fn (StockAdjustmentItem $item) => (float) $item->quantity < 0);
            app(StockLevelService::class)->assertAvailable($adjustment->warehouse_id, $outLines->map(fn (StockAdjustmentItem $item) => [
                ...StockKey::from($item)->attributes(),
                'location_id' => $item->isPriceGroupLine() ? null : $item->location_id,
                'quantity' => abs((float) $item->quantity),
            ])->values()->all());

            foreach ($adjustment->items as $item) {
                $quantity = (float) $item->quantity;

                if (abs($quantity) < 0.00005) {
                    continue;
                }

                $isGroup = $item->isPriceGroupLine();
                $common = [
                    ...StockKey::from($item)->attributes(),
                    'warehouse_id' => $adjustment->warehouse_id,
                    'quantity' => abs($quantity),
                    'date' => $date,
                    'source' => $adjustment,
                    'source_line_id' => $item->id,
                    'reference_no' => $adjustment->reference_no,
                    'description' => $adjustment->type->getLabel().' '.$adjustment->reference_no,
                ];

                if ($quantity > 0) {
                    $unitCost = (float) $item->unit_cost > 0 ? (float) $item->unit_cost : $this->defaultCost(StockKey::from($item), $adjustment->type, (int) $adjustment->warehouse_id);

                    if ($isGroup && $unitCost <= 0) {
                        throw new DomainException(__('Enter the cost per kg of :group.', ['group' => $item->description]));
                    }

                    // كيلو المجموعة بلا رفوف؛ موقع الصنف الاساسي للاصناف فقط.
                    $locationId = $isGroup ? null : ($item->location_id ?: $layout->primaryLocationId($item->product_id, $adjustment->warehouse_id));

                    $movement = $ledger->receive(array_merge($common, [
                        'location_id' => $locationId,
                        'weight' => abs((float) $item->weight),
                        'unit_cost' => $unitCost,
                        'type' => $adjustment->type === StockAdjustmentType::OPENING ? StockMovementType::OPENING : StockMovementType::ADJUSTMENT_IN,
                    ]));

                    if (! $isGroup && $item->location_id) {
                        $layout->rememberLocation($item->product_id, $adjustment->warehouse_id, (int) $item->location_id);
                    }

                    // القيد بقيمة ما دخل الدفتر فعلاً: لون المقطع في مجموعة سعر يدخل بالعدد بقيمة صفر.
                    $cost = round((float) $movement->total_cost, 4);
                    $increase += $cost;
                    $item->update(['unit_cost' => (float) $movement->unit_cost, 'total_cost' => $cost]);

                    continue;
                }

                $movements = $ledger->issue(array_merge($common, [
                    'location_id' => $isGroup ? null : $item->location_id,
                    // كيلو المجموعة وزنه هو كميته.
                    'weight' => $isGroup ? abs($quantity) : null,
                    'type' => StockMovementType::ADJUSTMENT_OUT,
                ]));

                $cost = round((float) $movements->sum(fn (StockMovement $movement) => -(float) $movement->total_cost), 4);
                $decrease += $cost;
                $item->update([
                    'unit_cost' => round($cost / abs($quantity), 6),
                    'total_cost' => -$cost,
                    'weight' => -round((float) $movements->sum(fn (StockMovement $movement) => abs((float) $movement->weight)), 4),
                ]);
            }

            $accounts = app(InventoryAccounts::class);
            $inventoryAccount = $accounts->warehouseAccountId($adjustment->warehouse);
            $offsetAccount = $accounts->mapped($adjustment->type === StockAdjustmentType::OPENING ? InventoryAccounts::OPENING_KEY : InventoryAccounts::SHRINKAGE_KEY);
            $increase = round($increase, 4);
            $decrease = round($decrease, 4);
            $description = $adjustment->type->getLabel().' '.$adjustment->reference_no;

            $entry = $this->postInventoryJournal($adjustment, 'StockAdjustment', $date, $description, [
                ['account_id' => $inventoryAccount, 'debit' => $increase, 'credit' => $decrease],
                ['account_id' => $offsetAccount, 'debit' => $decrease, 'credit' => $increase],
            ]);

            $items = $adjustment->items()->get();

            $adjustment->update([
                'status' => InventoryDocumentStatus::POSTED->value(),
                'total_cost' => round($increase - $decrease, 4),
                'total_quantity' => round((float) $items->sum('quantity'), 4),
                'total_weight' => $this->documentWeightOfLines($items),
                'journal_entry_id' => $entry?->id,
                'posted_at' => now(),
                'posted_by' => auth()->id(),
            ]);

            return $adjustment->refresh()->load(self::RELATIONS);
        });
    }

    public function cancel(StockAdjustment $adjustment): StockAdjustment
    {
        return DB::transaction(function () use ($adjustment) {
            $adjustment = StockAdjustment::query()->with('journalEntry')->lockForUpdate()->findOrFail($adjustment->id);

            if (! $adjustment->isPosted()) {
                throw new DomainException(__('Only posted documents can be cancelled.'));
            }

            // تاريخ واحد لعكس المخزون والقيد: تاريخ المستند ان كان شهره مفتوحاً، والا اليوم.
            $date = app(JournalEntryService::class)->postableDate($adjustment->adjustment_date->toDateString());
            app(StockLedgerService::class)->reverse($adjustment, $date);
            $this->voidInventoryJournal($adjustment, __('Cancellation of').' '.$adjustment->reference_no, $date);

            $adjustment->update([
                'status' => InventoryDocumentStatus::CANCELLED->value(),
                'cancelled_at' => now(),
                'cancelled_by' => auth()->id(),
            ]);

            return $adjustment->refresh()->load(self::RELATIONS);
        });
    }

    /**
     * سطور ورقة الجرد: اصناف المخزن (او المختارة) مع رصيد النظام الحالي، وسطر كيلو لكل مجموعة
     * سعر لها رصيد في المخزن (او للمجموعة المحمّلة) قبل ألوانها: يُوزن الكيلو وتُعدّ القطع.
     *
     * @param  array<int, int>|null  $productIds
     * @return array<int, array<string, mixed>>
     */
    public function countSheet(Warehouse $warehouse, ?array $productIds = null, ?int $priceGroupId = null): array
    {
        $levels = app(StockLevelService::class);
        $ids = $productIds ?? ProductLocation::query()
            ->where('warehouse_id', $warehouse->id)
            ->pluck('product_id')
            ->merge(StockBalance::query()->where('warehouse_id', $warehouse->id)->whereNotNull('product_id')->where('quantity', '!=', 0)->pluck('product_id'))
            ->unique()
            ->values()
            ->all();

        $products = Product::query()
            ->with('translations')
            ->whereIn('id', $ids)
            ->when($priceGroupId, fn ($query) => $query->where('category_finish_id', $priceGroupId))
            ->catalogOrder()
            ->get();
        $onHand = $levels->levels($products->pluck('id')->all(), $warehouse->id);

        $rows = $products->map(fn (Product $product) => [
            'product_id' => $product->id,
            'category_finish_id' => null,
            'barcode' => $product->barcode,
            'description' => $product->name,
            'system_quantity' => $onHand[$product->id]['on_hand'] ?? 0,
            'counted_quantity' => null,
            'location_id' => null,
        ])->all();

        $groupIds = $priceGroupId
            ? [$priceGroupId]
            : StockBalance::query()
                ->where('warehouse_id', $warehouse->id)
                ->whereNotNull('category_finish_id')
                ->groupBy('category_finish_id')
                ->havingRaw('ABS(SUM(quantity)) > 0.00005')
                ->pluck('category_finish_id')
                ->map(fn ($id) => (int) $id)
                ->all();

        return $this->withGroupRows($rows, $products, $groupIds, $warehouse->id);
    }

    /**
     * كشف الجرد في الشاشة: اصناف المخزن، او ألوان مجموعة سعر واحدة (التصنيف × اللون، تُعدّ
     * بالقطعة) مع سطر كيلو المجموعة، دون الاصناف والمجموعات الموجودة في المستند.
     *
     * @param  array<int, int|string>  $exceptProductIds
     * @param  array<int, int|string>  $exceptGroupIds
     * @return list<array<string, mixed>>
     */
    public function countSheetLines(Warehouse $warehouse, ?int $priceGroupId = null, array $exceptProductIds = [], array $exceptGroupIds = []): array
    {
        $ids = $priceGroupId
            ? Product::query()->where('category_finish_id', $priceGroupId)->pluck('id')->all()
            : null;
        $except = array_map('intval', $exceptProductIds);
        $exceptGroups = array_map('intval', $exceptGroupIds);

        return array_values(array_map(
            fn (array $row) => array_merge($row, ['quantity' => null, 'unit_cost' => null]),
            array_filter($this->countSheet($warehouse, $ids, $priceGroupId), fn (array $row) => $row['product_id'] !== null
                ? ! in_array((int) $row['product_id'], $except, true)
                : ! in_array((int) $row['category_finish_id'], $exceptGroups, true)),
        ));
    }

    /**
     * سطر صنف يُضاف في الشاشة: في الجرد يبدأ العدد بواحد (مسح الباركود)، وفي غيره الكمية واحد؛
     * ومعه رصيد النظام في المخزن.
     *
     * @return array<string, mixed>
     */
    public function newLine(Product $product, StockAdjustmentType $type, ?int $warehouseId): array
    {
        $isCount = $type === StockAdjustmentType::COUNT;

        return [
            'product_id' => $product->id,
            'category_finish_id' => null,
            'barcode' => $product->barcode,
            'description' => $product->name,
            'location_id' => null,
            'quantity' => $isCount ? null : 1,
            'counted_quantity' => $isCount ? 1 : null,
            'system_quantity' => $warehouseId ? app(StockLedgerService::class)->onHand($product->id, $warehouseId) : 0,
            'unit_cost' => null,
        ];
    }

    /**
     * سطر كيلو مجموعة سعر يُضاف في الشاشة: الكيلو يُكتب (او يُوزن في الجرد)، ومعه رصيد كيلو
     * المجموعة في المخزن. متوسط كلفة الكيلو (اقتراحاً) يضيفه المتحكم لمن يرى قيمة المخزون.
     *
     * @return array<string, mixed>|null
     */
    public function newGroupLine(int $categoryFinishId, ?int $warehouseId): ?array
    {
        $label = PriceGroupSearch::labels([$categoryFinishId])[$categoryFinishId] ?? null;

        if ($label === null) {
            return null;
        }

        return [
            'product_id' => null,
            'category_finish_id' => $categoryFinishId,
            'barcode' => null,
            'description' => $label,
            'location_id' => null,
            'quantity' => null,
            'counted_quantity' => null,
            'system_quantity' => $warehouseId ? app(StockLedgerService::class)->groupOnHand($categoryFinishId, $warehouseId) : 0,
            'unit_cost' => null,
        ];
    }

    /**
     * سطر كيلو لكل مجموعة قبل اول لون منها في الكشف؛ مجموعة بلا لون في الكشف آخره.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  \Illuminate\Support\Collection<int, Product>  $products
     * @param  array<int, int>  $groupIds
     * @return array<int, array<string, mixed>>
     */
    private function withGroupRows(array $rows, $products, array $groupIds, int $warehouseId): array
    {
        $groupIds = array_values(array_unique(array_filter($groupIds)));

        if ($groupIds === []) {
            return $rows;
        }

        $ledger = app(StockLedgerService::class);
        $labels = PriceGroupSearch::labels($groupIds);
        $groupRow = fn (int $groupId) => [
            'product_id' => null,
            'category_finish_id' => $groupId,
            'barcode' => null,
            'description' => $labels[$groupId] ?? '#'.$groupId,
            'system_quantity' => $ledger->groupOnHand($groupId, $warehouseId),
            'counted_quantity' => null,
            'location_id' => null,
        ];
        $groupOf = $products->pluck('category_finish_id', 'id')->all();
        $placed = [];
        $result = [];

        foreach ($rows as $row) {
            $groupId = (int) ($groupOf[$row['product_id']] ?? 0);

            if ($groupId && in_array($groupId, $groupIds, true) && ! isset($placed[$groupId])) {
                $result[] = $groupRow($groupId);
                $placed[$groupId] = true;
            }

            $result[] = $row;
        }

        foreach ($groupIds as $groupId) {
            if (! isset($placed[$groupId]) && isset($labels[$groupId])) {
                $result[] = $groupRow($groupId);
            }
        }

        return $result;
    }

    /**
     * كلفة كل سطر موجود من السطر المحفوظ. يُعرف السطر برقمه، والا بصنفه (او مجموعته) وموقعه
     * وكميته، ثم بصنفه وموقعه، ثم بصنفه وحده؛ وكل سطر محفوظ لسطر واحد، والمطابقة الادق لكل السطور
     * قبل الاضعف، فلا تتبادل سطور الصنف المكرر كلفها. سطر جديد يبقى كما أُرسل.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function withStoredCosts(StockAdjustment $adjustment, array $items): array
    {
        $stored = $adjustment->items()->get()->keyBy('id')->all();
        $field = $adjustment->type === StockAdjustmentType::COUNT ? 'counted_quantity' : 'quantity';
        $sameOwner = fn (array $item, StockAdjustmentItem $line): bool => (int) ($item['product_id'] ?? 0) === (int) $line->product_id
            && (int) ($item['category_finish_id'] ?? 0) === (int) $line->category_finish_id;
        $sameLocation = fn (array $item, StockAdjustmentItem $line): bool => (int) ($item['location_id'] ?? 0) === (int) $line->location_id;
        $sameQuantity = fn (array $item, StockAdjustmentItem $line): bool => abs($this->decimal($item[$field] ?? 0) - (float) $line->{$field}) < 0.00005;
        $passes = [
            fn (array $item, StockAdjustmentItem $line): bool => (int) ($item['id'] ?? 0) === (int) $line->id && $sameOwner($item, $line),
            fn (array $item, StockAdjustmentItem $line): bool => $sameOwner($item, $line) && $sameLocation($item, $line) && $sameQuantity($item, $line),
            fn (array $item, StockAdjustmentItem $line): bool => $sameOwner($item, $line) && $sameLocation($item, $line),
            $sameOwner,
        ];
        $matched = [];

        foreach ($passes as $matches) {
            foreach ($items as $index => $item) {
                if (isset($matched[$index])) {
                    continue;
                }

                foreach ($stored as $id => $line) {
                    if ($matches($item, $line)) {
                        $items[$index]['unit_cost'] = (float) $line->unit_cost;
                        $matched[$index] = true;
                        unset($stored[$id]);

                        break;
                    }
                }
            }
        }

        return $items;
    }

    /**
     * رصيد النظام لسطر الجرد كما كان يوم الجرد، لا لحظة الترحيل.
     */
    private function systemQuantity(StockKey $key, int $warehouseId, ?int $locationId, string $date): float
    {
        return app(StockLedgerService::class)->onHandAt($key, $warehouseId, $key->isGroup() ? null : $locationId, $date);
    }

    private function captureSystemQuantities(StockAdjustment $adjustment): void
    {
        $date = $adjustment->adjustment_date->toDateString();

        foreach ($adjustment->items as $item) {
            $isGroup = $item->isPriceGroupLine();
            $system = $this->systemQuantity(StockKey::from($item), (int) $adjustment->warehouse_id, $item->location_id ?: null, $date);
            $difference = round((float) $item->counted_quantity - $system, 4);

            $item->update([
                'system_quantity' => $system,
                'quantity' => $difference,
                'weight' => $isGroup ? $difference : $this->stockWeight($item->product, $difference),
            ]);
        }

        $adjustment->load('items.product');
    }

    /**
     * الكلفة المكتوبة في السطر. على زيادة التسوية والجرد لا تُقبل الا لصاحب صلاحية
     * «Stock Adjustment Cost Update»، والا تُترك فيدخل السطر بكلفته الافتراضية (defaultCost).
     *
     * @param  array<string, mixed>  $item
     */
    private function typedCost(array $item, StockAdjustmentType $type): float
    {
        $unitCost = $this->decimal($item['unit_cost'] ?? 0, 0, 6);

        if ($unitCost < 0) {
            throw new DomainException(__('Unit cost cannot be negative.'));
        }

        if ($type !== StockAdjustmentType::OPENING && ! auth()->user()?->can(InventoryPermissions::ADJUSTMENT_COST_PERMISSION)) {
            return 0.0;
        }

        return $unitCost;
    }

    /**
     * كلفة الزيادة بلا كلفة مكتوبة: في التسوية والجرد آخر كلفة FIFO للصنف في المخزن (IAS 2)، وفي
     * الرصيد الافتتاحي المتوسط المرجّح كما كان.
     */
    private function defaultCost(StockKey $key, StockAdjustmentType $type, int $warehouseId): float
    {
        $ledger = app(StockLedgerService::class);

        if ($type !== StockAdjustmentType::OPENING) {
            return $ledger->lastCost($key, $warehouseId);
        }

        return $key->isGroup() ? $ledger->groupAverageCost($key->id) : $ledger->averageCost($key->id);
    }

    private function normalizeHeader(array $data): array
    {
        $type = StockAdjustmentType::tryFrom((string) ($data['type'] ?? '')) ?? throw new DomainException(__('Invalid adjustment type.'));
        $warehouseId = (int) ($data['warehouse_id'] ?? 0);

        if (! $warehouseId) {
            throw new DomainException(__('Please select a warehouse.'));
        }

        return [
            'type' => $type->value,
            'warehouse_id' => $warehouseId,
            'branch_id' => $data['branch_id'] ?? Warehouse::query()->whereKey($warehouseId)->value('branch_id'),
            'adjustment_date' => $data['adjustment_date'] ?? now()->toDateString(),
            'reason' => $data['reason'] ?? null,
            'notes' => $data['notes'] ?? null,
        ];
    }

    private function normalizeItems(array $items, array $header): array
    {
        $type = StockAdjustmentType::from($header['type']);
        $products = Product::query()->with('translations')->whereIn('id', collect($items)->pluck('product_id')->filter())->get()->keyBy('id');
        $groupLabels = PriceGroupSearch::labels(collect($items)->map(fn ($item) => GridLine::groupId((array) $item))->filter()->all());
        $ledger = app(StockLedgerService::class);
        $colours = $ledger->groupPieces($products->keys()->all());
        $normalized = [];
        $countedGroups = [];

        foreach (array_values($items) as $index => $item) {
            $this->assertOneOwner($item);
            $groupId = GridLine::groupId($item);

            if ($groupId !== null) {
                $row = $this->normalizeGroupItem($item, $groupId, $groupLabels[$groupId] ?? null, $type, $header['warehouse_id'], $index, $header['adjustment_date']);

                if ($row === null) {
                    continue;
                }

                if ($type === StockAdjustmentType::COUNT && isset($countedGroups[$groupId])) {
                    throw new DomainException(__(':group is counted more than once.', ['group' => $row['description']]));
                }

                $countedGroups[$groupId] = true;
                $normalized[] = $row;

                continue;
            }

            $product = $products->get((int) ($item['product_id'] ?? 0));

            if (! $product) {
                continue;
            }

            if ($product->isService()) {
                throw new DomainException(__(':item is a service and has no stock.', ['item' => $product->name]));
            }

            $locationId = filled($item['location_id'] ?? null) ? (int) $item['location_id'] : null;
            $counted = null;
            $system = null;

            if ($type === StockAdjustmentType::COUNT) {
                if (($item['counted_quantity'] ?? '') === '' || $item['counted_quantity'] === null) {
                    continue;
                }

                $counted = $this->decimal($item['counted_quantity']);

                if ($counted < 0) {
                    throw new DomainException(__('Counted quantity cannot be negative.'));
                }

                $system = $this->systemQuantity(StockKey::product((int) $product->id), (int) $header['warehouse_id'], $locationId, $header['adjustment_date']);
                $quantity = round($counted - $system, 4);
            } else {
                $quantity = $this->decimal($item['quantity'] ?? 0);

                if ($type === StockAdjustmentType::OPENING && $quantity < 0) {
                    throw new DomainException(__('Opening balance quantities must be positive.'));
                }

                if ($quantity == 0) {
                    continue;
                }
            }

            $unitCost = $this->typedCost($item, $type);
            $colourGroup = $colours[(int) $product->id] ?? null;

            if ($colourGroup !== null) {
                // لون المقطع في مجموعة سعر يتحرك بالعدد بلا قيمة؛ الكيلو وقيمته على مجموعته.
                $unitCost = 0.0;
            } else {
                if ($unitCost == 0) {
                    $unitCost = $this->defaultCost(StockKey::product((int) $product->id), $type, (int) $header['warehouse_id']);
                }

                // المخزون الداخل يُقيَّم بتكلفته (مبدأ التكلفة التاريخية): صنف لم يُشترَ بعد لا كلفة
                // له، فتُكتب تكلفة وحدته في السطر بدل ادخاله بقيمة صفر.
                if ($quantity > 0 && $unitCost == 0) {
                    throw new DomainException(__('Enter the unit cost of :item: it has no purchase cost yet.', ['item' => $product->name]));
                }
            }

            $normalized[] = [
                'id' => $item['id'] ?? null,
                'product_id' => $product->id,
                'category_finish_id' => null,
                'location_id' => $locationId,
                'system_quantity' => $system,
                'counted_quantity' => $counted,
                'barcode' => $product->barcode,
                'description' => $product->name,
                'quantity' => $quantity,
                'piece_length' => (float) $product->length,
                'weight' => $this->stockWeight($product, $quantity),
                'unit_cost' => $unitCost,
                'total_cost' => round($quantity * $unitCost, 4),
                'notes' => $item['notes'] ?? null,
                'sort_order' => $index,
                'created_by' => auth()->id(),
                'colour_group' => $colourGroup,
            ];
        }

        if ($normalized === []) {
            throw new DomainException(__('The document must have at least one item.'));
        }

        return $normalized;
    }

    /**
     * سطر كيلو مجموعة سعر: الافتتاحي كيلو موجب بكلفة الكيلو المكتوبة او متوسط المجموعة، والجرد
     * الكيلو الموزون مقابل رصيد كيلو المجموعة في المخزن، والتسوية كيلو موجب او سالب. null = سطر
     * فارغ (كيلو فارغ او صفر) يُترك كسطر الصنف الفارغ.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>|null
     */
    private function normalizeGroupItem(array $item, int $groupId, ?string $label, StockAdjustmentType $type, int $warehouseId, int $index, string $date): ?array
    {
        if ($label === null) {
            throw new DomainException(__('The selected price group no longer exists.'));
        }

        $counted = null;
        $system = null;

        if ($type === StockAdjustmentType::COUNT) {
            if (($item['counted_quantity'] ?? '') === '' || $item['counted_quantity'] === null) {
                return null;
            }

            $counted = $this->decimal($item['counted_quantity']);

            if ($counted < 0) {
                throw new DomainException(__('Counted quantity cannot be negative.'));
            }

            $system = $this->systemQuantity(StockKey::group($groupId), $warehouseId, null, $date);
            $quantity = round($counted - $system, 4);
        } else {
            $quantity = $this->decimal($item['quantity'] ?? 0);

            if ($type === StockAdjustmentType::OPENING && $quantity < 0) {
                throw new DomainException(__('Opening balance quantities must be positive.'));
            }

            if ($quantity == 0) {
                return null;
            }
        }

        $unitCost = $this->typedCost($item, $type);

        if ($unitCost == 0) {
            $unitCost = $this->defaultCost(StockKey::group($groupId), $type, $warehouseId);
        }

        if ($quantity > 0 && $unitCost == 0) {
            throw new DomainException(__('Enter the cost per kg of :group.', ['group' => $label]));
        }

        return [
            'id' => $item['id'] ?? null,
            'product_id' => null,
            'category_finish_id' => $groupId,
            'location_id' => null,
            'system_quantity' => $system,
            'counted_quantity' => $counted,
            'barcode' => null,
            'description' => $label,
            'quantity' => $quantity,
            'piece_length' => 0,
            'weight' => $quantity,
            'unit_cost' => $unitCost,
            'total_cost' => round($quantity * $unitCost, 4),
            'notes' => $item['notes'] ?? null,
            'sort_order' => $index,
            'created_by' => auth()->id(),
            'colour_group' => null,
        ];
    }

    /**
     * السطر صنف او مجموعة سعر، لا كلاهما ولا ايّ منهما.
     *
     * @param  array<string, mixed>  $item
     */
    private function assertOneOwner(array $item): void
    {
        if (filled($item['product_id'] ?? null) && filled($item['category_finish_id'] ?? null)) {
            throw new DomainException(__('A line is either an item or a price group, not both.'));
        }

        if (! GridLine::hasOwner($item)) {
            throw new DomainException(__('Each line needs an item or a price group.'));
        }
    }

    private function totals(array $items): array
    {
        return [
            'total_quantity' => round(array_sum(array_column($items, 'quantity')), 4),
            'total_weight' => $this->documentWeight($items),
            'total_cost' => round(array_sum(array_column($items, 'total_cost')), 4),
        ];
    }

    private function syncItems(StockAdjustment $adjustment, array $items): void
    {
        $adjustment->items()->delete();

        foreach ($items as $item) {
            unset($item['id'], $item['colour_group']);
            $adjustment->items()->create($item);
        }
    }
}
