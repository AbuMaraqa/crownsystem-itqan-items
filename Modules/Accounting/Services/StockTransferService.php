<?php

namespace Modules\Accounting\Services;

use DomainException;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Entities\StockMovement;
use Modules\Accounting\Entities\StockTransfer;
use Modules\Accounting\Entities\StockTransferItem;
use Modules\Accounting\Entities\Warehouse;
use Modules\Accounting\Enums\InventoryDocumentStatus;
use Modules\Accounting\Enums\StockMovementType;
use Modules\Accounting\Services\Concerns\PostsInventoryJournal;
use Modules\Accounting\Support\GridLine;
use Modules\Accounting\Support\Quantity;
use Modules\Accounting\Support\StockKey;
use Modules\Core\Services\ReferenceNumberService;
use Modules\Items\Entities\Product;
use Modules\Items\Support\PriceGroupSearch;

/**
 * التحويل المخزني: يخرج الصنف من مخزن/موقع بطبقات تكلفته ويدخل الآخر بنفس الطبقات.
 * بين مخزنين يُقيَّد من حساب مخزون المستلم الى حساب مخزون المرسل؛ داخل نفس المخزن
 * (نقل بين المواقع) لا قيد لان القيمة لم تتغير.
 *
 * سطر مجموعة السعر (category_finish_id بلا صنف) ينقل كيلو (التصنيف × اللون) بطبقات كلفته بين
 * مخزنين، بلا مواقع؛ ألوانها سطور اصناف بالعدد بلا قيمة. نقل ألوان مجموعة لها كيلو في المخزن
 * المرسل يتطلب سطر كيلو المجموعة صراحة؛ الشاشة تقترحه بالوزن المحسوب للقطع (groupLine).
 */
class StockTransferService
{
    use PostsInventoryJournal;

    private const RELATIONS = ['fromWarehouse', 'toWarehouse', 'items.product', 'items.categoryFinish', 'items.fromLocation', 'items.toLocation', 'journalEntry'];

    public function create(array $data): StockTransfer
    {
        return DB::transaction(function () use ($data) {
            $header = $this->normalizeHeader($data);
            $items = $this->normalizeItems($data['items'] ?? [], $header);
            $header['reference_no'] = app(ReferenceNumberService::class)->generate('stock_transfer', $header['transfer_date'], ['prefix' => 'TRF']);
            $header['status'] = InventoryDocumentStatus::DRAFT->value();
            $header['created_by'] = $data['created_by'] ?? auth()->id();

            $transfer = StockTransfer::create(array_merge($header, $this->totals($items)));
            $this->syncItems($transfer, $items);

            return $transfer->refresh()->load(self::RELATIONS);
        });
    }

    public function update(StockTransfer $transfer, array $data): StockTransfer
    {
        if (! $transfer->canBeEdited()) {
            throw new DomainException(__('Only draft documents can be updated.'));
        }

        return DB::transaction(function () use ($transfer, $data) {
            $header = $this->normalizeHeader($data);
            $items = $this->normalizeItems($data['items'] ?? [], $header);
            $transfer->update(array_merge($header, $this->totals($items)));
            $this->syncItems($transfer, $items);

            return $transfer->refresh()->load(self::RELATIONS);
        });
    }

    public function delete(StockTransfer $transfer): void
    {
        if (! $transfer->canBeEdited()) {
            throw new DomainException(__('Only draft documents can be deleted.'));
        }

        DB::transaction(function () use ($transfer) {
            $transfer->items()->delete();
            $transfer->delete();
        });
    }

    public function post(StockTransfer $transfer): StockTransfer
    {
        // الصنف يخرج من مخزن ويدخل آخر: رصيده الكلي لا يتغير، فتُقيَّم تنبيهاته مرة واحدة في النهاية.
        return DB::transaction(fn () => app(StockAlertService::class)->batch(function () use ($transfer) {
            $transfer = StockTransfer::query()->with(['items.product', 'fromWarehouse', 'toWarehouse'])->lockForUpdate()->findOrFail($transfer->id);

            if (! $transfer->isDraft()) {
                throw new DomainException(__('Only draft documents can be posted.'));
            }

            if ($transfer->items->isEmpty()) {
                throw new DomainException(__('The document must have at least one item.'));
            }

            // مسودة حُفظت قبل وصول كيلو المجموعة الى المرسل: القاعدة تُعاد هنا برصيد لحظة الترحيل.
            if ($transfer->from_warehouse_id !== $transfer->to_warehouse_id) {
                $this->assertGroupRowsForColours(
                    $this->colourQuantities($transfer->items->map(fn (StockTransferItem $item) => ['product_id' => $item->product_id, 'quantity' => (float) $item->quantity])->all()),
                    $transfer->items->filter(fn (StockTransferItem $item) => $item->isPriceGroupLine())->pluck('category_finish_id')->map(fn ($id) => (int) $id)->all(),
                    $transfer->from_warehouse_id,
                );
            }

            app(StockLevelService::class)->assertAvailable($transfer->from_warehouse_id, $transfer->items->map(fn (StockTransferItem $item) => [
                ...StockKey::from($item)->attributes(),
                'location_id' => $item->isPriceGroupLine() ? null : $item->from_location_id,
                'quantity' => (float) $item->quantity,
            ])->all());

            $ledger = app(StockLedgerService::class);
            $layout = app(WarehouseLayoutService::class);
            $date = $transfer->transfer_date->toDateString();
            $total = 0.0;

            foreach ($transfer->items as $item) {
                $isGroup = $item->isPriceGroupLine();
                $common = [
                    ...StockKey::from($item)->attributes(),
                    'quantity' => (float) $item->quantity,
                    'date' => $date,
                    'source' => $transfer,
                    'source_line_id' => $item->id,
                    'reference_no' => $transfer->reference_no,
                    'description' => __('Stock Transfer').' '.$transfer->reference_no,
                ];

                $movements = $ledger->issue(array_merge($common, [
                    'warehouse_id' => $transfer->from_warehouse_id,
                    'location_id' => $isGroup ? null : $item->from_location_id,
                    // كيلو المجموعة وزنه هو كميته.
                    'weight' => $isGroup ? (float) $item->quantity : ((float) $item->weight > 0 ? (float) $item->weight : null),
                    'type' => StockMovementType::TRANSFER_OUT,
                ]));

                $cost = round((float) $movements->sum(fn (StockMovement $movement) => -(float) $movement->total_cost), 4);
                $weight = round((float) $movements->sum(fn (StockMovement $movement) => -(float) $movement->weight), 4);
                $unitCost = round($cost / (float) $item->quantity, 6);

                $ledger->receive(array_merge($common, [
                    'warehouse_id' => $transfer->to_warehouse_id,
                    // كيلو المجموعة بلا رفوف؛ موقع الصنف الاساسي للاصناف فقط.
                    'location_id' => $isGroup ? null : ($item->to_location_id ?: $layout->primaryLocationId($item->product_id, $transfer->to_warehouse_id)),
                    'weight' => $weight,
                    'unit_cost' => $unitCost,
                    // النقل يحمل طبقات الخروج بسعرها وترتيبها فلا تتغير القيمة الكلية.
                    'total_cost' => $cost,
                    'layers_from' => $movements,
                    'type' => StockMovementType::TRANSFER_IN,
                ]));

                if (! $isGroup && $item->to_location_id) {
                    $layout->rememberLocation($item->product_id, $transfer->to_warehouse_id, (int) $item->to_location_id);
                }

                $item->update(['unit_cost' => $unitCost, 'total_cost' => $cost, 'weight' => $weight]);
                $total += $cost;
            }

            $entry = null;
            $total = round($total, 4);

            if ($transfer->from_warehouse_id !== $transfer->to_warehouse_id) {
                $accounts = app(InventoryAccounts::class);
                $fromAccount = $accounts->warehouseAccountId($transfer->fromWarehouse);
                $toAccount = $accounts->warehouseAccountId($transfer->toWarehouse);

                if ($fromAccount !== $toAccount) {
                    $entry = $this->postInventoryJournal($transfer, 'StockTransfer', $date, __('Stock Transfer').' '.$transfer->reference_no, [
                        ['account_id' => $toAccount, 'debit' => $total, 'credit' => 0],
                        ['account_id' => $fromAccount, 'debit' => 0, 'credit' => $total],
                    ]);
                }
            }

            $transfer->update([
                'status' => InventoryDocumentStatus::POSTED->value(),
                'total_cost' => $total,
                'total_weight' => $this->documentWeightOfLines($transfer->items()->get()),
                'journal_entry_id' => $entry?->id,
                'posted_at' => now(),
                'posted_by' => auth()->id(),
            ]);

            return $transfer->refresh()->load(self::RELATIONS);
        }));
    }

    public function cancel(StockTransfer $transfer): StockTransfer
    {
        return DB::transaction(function () use ($transfer) {
            $transfer = StockTransfer::query()->with('journalEntry')->lockForUpdate()->findOrFail($transfer->id);

            if (! $transfer->isPosted()) {
                throw new DomainException(__('Only posted documents can be cancelled.'));
            }

            // تاريخ واحد لعكس المخزون والقيد: تاريخ المستند ان كان شهره مفتوحاً، والا اليوم.
            $date = app(JournalEntryService::class)->postableDate($transfer->transfer_date->toDateString());
            app(StockLedgerService::class)->reverse($transfer, $date);
            $this->voidInventoryJournal($transfer, __('Cancellation of').' '.$transfer->reference_no, $date);

            $transfer->update([
                'status' => InventoryDocumentStatus::CANCELLED->value(),
                'cancelled_at' => now(),
                'cancelled_by' => auth()->id(),
            ]);

            return $transfer->refresh()->load(self::RELATIONS);
        });
    }

    /**
     * سطر كيلو مجموعة سعر للشاشة: الكيلو المقترح = الوزن المحسوب لقطع ألوانها في التحويل (عدد ×
     * طول × وزن المتر)، ويُعدَّل اذا وُزن. null للمجموعة غير الموجودة.
     *
     * @param  array<int, array{product_id?: int|string|null, quantity?: float|int|string|null}>  $pieces
     * @return array<string, mixed>|null
     */
    public function groupLine(int $categoryFinishId, array $pieces = [], ?int $fromWarehouseId = null): ?array
    {
        $label = PriceGroupSearch::labels([$categoryFinishId])[$categoryFinishId] ?? null;

        if ($label === null) {
            return null;
        }

        $weight = $this->calculatedWeight($categoryFinishId, $pieces);

        return [
            'product_id' => null,
            'category_finish_id' => $categoryFinishId,
            'barcode' => null,
            'description' => $label,
            'quantity' => $weight > 0 ? $weight : null,
            'calculated_weight' => $weight,
            'available' => $fromWarehouseId ? app(StockLedgerService::class)->groupOnHand($categoryFinishId, $fromWarehouseId) : null,
        ];
    }

    /**
     * الوزن المحسوب لقطع ألوان مجموعة سعر: مجموع (العدد × وزن القطعة) لكل لون منها.
     *
     * @param  array<int, array{product_id?: int|string|null, quantity?: float|int|string|null}>  $pieces
     */
    public function calculatedWeight(int $categoryFinishId, array $pieces): float
    {
        $quantities = [];

        foreach ($pieces as $piece) {
            $productId = (int) ($piece['product_id'] ?? 0);

            if ($productId > 0) {
                $quantities[$productId] = ($quantities[$productId] ?? 0) + $this->decimal($piece['quantity'] ?? 0);
            }
        }

        if ($quantities === []) {
            return 0.0;
        }

        $products = Product::query()->whereIn('id', array_keys($quantities))->where('category_finish_id', $categoryFinishId)->get();

        return round((float) $products->sum(fn (Product $product) => $this->stockWeight($product, (float) $quantities[$product->id])), 4);
    }

    private function normalizeHeader(array $data): array
    {
        $from = (int) ($data['from_warehouse_id'] ?? 0);
        $to = (int) ($data['to_warehouse_id'] ?? 0);

        if (! $from || ! $to) {
            throw new DomainException(__('Please select the source and destination warehouses.'));
        }

        return [
            'from_warehouse_id' => $from,
            'to_warehouse_id' => $to,
            'branch_id' => $data['branch_id'] ?? Warehouse::query()->whereKey($from)->value('branch_id'),
            'transfer_date' => $data['transfer_date'] ?? now()->toDateString(),
            'notes' => $data['notes'] ?? null,
        ];
    }

    private function normalizeItems(array $items, array $header): array
    {
        $normalized = [];
        $products = Product::query()->with('translations')->whereIn('id', collect($items)->pluck('product_id')->filter())->get()->keyBy('id');
        $groupLabels = PriceGroupSearch::labels(collect($items)->map(fn ($item) => GridLine::groupId((array) $item))->filter()->all());
        $ledger = app(StockLedgerService::class);
        $sameWarehouse = $header['from_warehouse_id'] === $header['to_warehouse_id'];
        $colourGroups = $ledger->groupPieces($products->keys()->all());

        foreach (array_values($items) as $index => $item) {
            $this->assertOneOwner($item);
            $quantity = $this->decimal($item['quantity'] ?? 0);
            $groupId = GridLine::groupId($item);

            if ($groupId !== null) {
                $label = $groupLabels[$groupId] ?? throw new DomainException(__('The selected price group no longer exists.'));

                if ($sameWarehouse) {
                    throw new DomainException(__('The kg of :group moves only between two warehouses.', ['group' => $label]));
                }

                if ($quantity < 0) {
                    throw new DomainException(__('Enter the kg moved of :group.', ['group' => $label]));
                }

                if ($quantity == 0) {
                    continue;
                }

                if (collect($normalized)->contains(fn (array $row) => $row['category_finish_id'] === $groupId)) {
                    throw new DomainException(__(':group appears more than once in the transfer.', ['group' => $label]));
                }

                $normalized[] = [
                    'id' => $item['id'] ?? null,
                    'product_id' => null,
                    'category_finish_id' => $groupId,
                    'from_location_id' => null,
                    'to_location_id' => null,
                    'barcode' => null,
                    'description' => $label,
                    'quantity' => $quantity,
                    'piece_length' => 0,
                    'weight' => $quantity,
                    'unit_cost' => $ledger->groupAverageCost($groupId),
                    'total_cost' => 0,
                    'notes' => $item['notes'] ?? null,
                    'sort_order' => $index,
                    'created_by' => auth()->id(),
                    'colour_group' => null,
                ];

                continue;
            }

            $product = $products->get((int) ($item['product_id'] ?? 0));

            if (! $product || $quantity <= 0) {
                continue;
            }

            if ($product->isService()) {
                throw new DomainException(__(':item is a service and has no stock.', ['item' => $product->name]));
            }

            $fromLocation = filled($item['from_location_id'] ?? null) ? (int) $item['from_location_id'] : null;
            $toLocation = filled($item['to_location_id'] ?? null) ? (int) $item['to_location_id'] : null;

            if ($sameWarehouse && ($toLocation === null || $fromLocation === $toLocation)) {
                throw new DomainException(__('Within the same warehouse, choose a different destination location for :item.', ['item' => $product->name]));
            }

            $normalized[] = [
                'id' => $item['id'] ?? null,
                'product_id' => $product->id,
                'category_finish_id' => null,
                'from_location_id' => $fromLocation,
                'to_location_id' => $toLocation,
                'barcode' => $product->barcode,
                'description' => $product->name,
                'quantity' => $quantity,
                'piece_length' => (float) $product->length,
                'weight' => $this->stockWeight($product, $quantity),
                'unit_cost' => $ledger->averageCost($product->id),
                'total_cost' => 0,
                'notes' => $item['notes'] ?? null,
                'sort_order' => $index,
                'created_by' => auth()->id(),
                'colour_group' => $colourGroups[(int) $product->id] ?? null,
            ];
        }

        if ($normalized === []) {
            throw new DomainException(__('The document must have at least one item.'));
        }

        if (! $sameWarehouse) {
            $this->assertGroupRowsForColours(
                $this->colourQuantities($normalized),
                array_values(array_filter(array_column($normalized, 'category_finish_id'))),
                $header['from_warehouse_id'],
            );
        }

        return $normalized;
    }

    /**
     * قطع ألوان مجموعة لها كيلو في المخزن المرسل لا تنتقل بلا كيلو مجموعتها، والا بقي الكيلو
     * وقيمته في المرسل ووصلت القطع بلا وزن. الرسالة تذكر الوزن المحسوب لتكتبه الشاشة. تُفحص عند
     * الحفظ وعند الترحيل (برصيد لحظتها).
     *
     * @param  array<int, array<int, float>>  $colours  [مجموعة => [صنف => عدد]]
     * @param  array<int, int>  $groupRowIds  مجموعات لها سطر كيلو في التحويل
     */
    private function assertGroupRowsForColours(array $colours, array $groupRowIds, int $fromWarehouseId): void
    {
        $missing = array_diff(array_keys($colours), $groupRowIds);
        $ledger = app(StockLedgerService::class);
        $messages = [];

        foreach ($missing as $groupId) {
            if ($ledger->groupOnHand((int) $groupId, $fromWarehouseId) <= 0) {
                continue;
            }

            $pieces = array_map(fn (int $productId, float $quantity) => ['product_id' => $productId, 'quantity' => $quantity], array_keys($colours[$groupId]), $colours[$groupId]);

            $messages[] = __('Add the kg moved of :group: its pieces weigh :weight kg by calculation.', [
                'group' => PriceGroupSearch::labels([(int) $groupId])[(int) $groupId] ?? '#'.$groupId,
                'weight' => Quantity::format($this->calculatedWeight((int) $groupId, $pieces), 4),
            ]);
        }

        if ($messages !== []) {
            throw new DomainException(implode("\n", $messages));
        }
    }

    /**
     * عدد قطع كل لون مقطع في سطور التحويل، مجمّعاً بمجموعة سعره: [مجموعة => [صنف => عدد]].
     *
     * @param  array<int, array<string, mixed>>  $lines  product_id و quantity
     * @return array<int, array<int, float>>
     */
    private function colourQuantities(array $lines): array
    {
        $groups = app(StockLedgerService::class)->groupPieces(array_column($lines, 'product_id'));
        $colours = [];

        foreach ($lines as $line) {
            $groupId = $groups[(int) ($line['product_id'] ?? 0)] ?? null;

            if ($groupId !== null) {
                $colours[$groupId][(int) $line['product_id']] = ($colours[$groupId][(int) $line['product_id']] ?? 0) + (float) $line['quantity'];
            }
        }

        return $colours;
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
            // تقدير قبل الترحيل: متوسط كلفة الصنف او كيلو المجموعة؛ الترحيل يأخذ كلفة الطبقات.
            'total_cost' => round(array_sum(array_map(fn (array $item) => $item['quantity'] * $item['unit_cost'], $items)), 4),
        ];
    }

    private function syncItems(StockTransfer $transfer, array $items): void
    {
        $transfer->items()->delete();

        foreach ($items as $item) {
            unset($item['id'], $item['colour_group']);
            $transfer->items()->create($item);
        }
    }
}
