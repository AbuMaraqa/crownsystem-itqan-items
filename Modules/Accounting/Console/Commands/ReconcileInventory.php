<?php

namespace Modules\Accounting\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Entities\AccountMapping;
use Modules\Accounting\Entities\JournalEntry;
use Modules\Accounting\Entities\JournalLine;
use Modules\Accounting\Entities\StockBalance;
use Modules\Accounting\Entities\StockCostLayer;
use Modules\Accounting\Entities\Warehouse;
use Modules\Accounting\Enums\JournalEntryStatus;
use Modules\Accounting\Services\InventoryAccounts;
use Modules\Accounting\Services\StockLedgerService;

/**
 * مطابقة المخزون مع الاستاذ العام (تقرير فقط، لا يكتب شيئاً):
 * - لكل حساب مخزون: قيمة طبقات FIFO لمخازنه مقابل رصيد الحساب من القيود المرحّلة.
 * - لكل مخزن وصنف (او كيلو مجموعة سعر): باقي كميات الطبقات مقابل ارصدة المخزن. ألوان المقاطع
 *   في مجموعة سعر بلا طبقات (قيمتها على مجموعتها) فلا تدخل المقارنة.
 * يخرج برمز غير الصفر عند اي فرق، فيصلح للجدولة والتنبيه.
 */
class ReconcileInventory extends Command
{
    private const VALUE_TOLERANCE = 0.01;

    private const QUANTITY_TOLERANCE = 0.0001;

    private const MAX_ROWS = 50;

    protected $signature = 'inventory:reconcile';

    protected $description = 'Report-only: compare FIFO layer value with the GL inventory accounts and layer quantities with stock balances, per warehouse';

    public function handle(StockLedgerService $ledger): int
    {
        $valueRows = $this->valueMismatches();
        $quantityRows = $this->quantityMismatches($ledger);

        if ($valueRows === [] && $quantityRows === []) {
            $this->info('Inventory reconciles: layer values match the GL inventory accounts and layer quantities match the stock balances.');

            return self::SUCCESS;
        }

        if ($valueRows !== []) {
            $this->error('Layer value differs from the GL inventory account:');
            $this->table(['Account', 'Warehouses', 'Layer value', 'GL balance', 'Difference'], $valueRows);
        }

        if ($quantityRows !== []) {
            $this->error(sprintf('Layer quantity differs from the stock balance (%d rows, first %d shown):', count($quantityRows), min(count($quantityRows), self::MAX_ROWS)));
            $this->table(['Warehouse', 'Item', 'Price group', 'Layer quantity', 'Stock balance', 'Difference'], array_slice($quantityRows, 0, self::MAX_ROWS));
        }

        return self::FAILURE;
    }

    /**
     * @return list<array<int, string>>
     */
    private function valueMismatches(): array
    {
        $warehouses = Warehouse::query()->get(['id', 'code', 'inventory_account_id']);
        $fallback = AccountMapping::query()
            ->where('source_module', InventoryAccounts::SOURCE_MODULE)
            ->where('source_key', InventoryAccounts::INVENTORY_KEY)
            ->value('account_id');
        $layerValues = StockCostLayer::query()
            ->groupBy('warehouse_id')
            ->selectRaw('warehouse_id, SUM(remaining_value) as value')
            ->pluck('value', 'warehouse_id');
        $byAccount = $warehouses->groupBy(fn (Warehouse $warehouse) => (int) ($warehouse->inventory_account_id ?: $fallback));
        $rows = [];

        foreach ($byAccount as $accountId => $group) {
            $layers = round((float) $group->sum(fn (Warehouse $warehouse) => (float) ($layerValues[$warehouse->id] ?? 0)), 4);
            $gl = $accountId ? $this->glBalance((int) $accountId) : 0.0;
            $difference = round($layers - $gl, 4);

            if (abs($difference) > self::VALUE_TOLERANCE) {
                $rows[] = [
                    (string) ($accountId ?: '-'),
                    $group->pluck('code')->implode(', '),
                    $this->number($layers),
                    $this->number($gl),
                    $this->number($difference),
                ];
            }
        }

        return $rows;
    }

    /**
     * رصيد الحساب بالعملة الاساسية من القيود المرحّلة؛ القيد الملغى يُحسب مع قيده العكسي المرحّل.
     */
    private function glBalance(int $accountId): float
    {
        $lines = (new JournalLine)->getTable();
        $entries = (new JournalEntry)->getTable();

        $row = DB::table($lines)
            ->join($entries, $entries.'.id', '=', $lines.'.journal_entry_id')
            ->where($lines.'.account_id', $accountId)
            ->whereIn($entries.'.status', [JournalEntryStatus::POSTED->value(), JournalEntryStatus::VOIDED->value()])
            ->whereNull($entries.'.deleted_at')
            ->whereNull($lines.'.deleted_at')
            ->selectRaw('COALESCE(SUM('.$lines.'.debit_base), 0) as debit, COALESCE(SUM('.$lines.'.credit_base), 0) as credit')
            ->first();

        return round((float) $row->debit - (float) $row->credit, 4);
    }

    /**
     * @return list<array<int, string>>
     */
    private function quantityMismatches(StockLedgerService $ledger): array
    {
        $key = fn ($row) => $row->warehouse_id.'|'.(int) $row->product_id.'|'.(int) $row->category_finish_id;
        $layers = $this->sums(StockCostLayer::query(), 'remaining_quantity')->keyBy($key);
        $balances = $this->sums(StockBalance::query(), 'quantity')->keyBy($key);
        $candidates = [];

        foreach ($layers->keys()->merge($balances->keys())->unique() as $index) {
            $layer = round((float) ($layers[$index]->quantity ?? 0), 4);
            $balance = round((float) ($balances[$index]->quantity ?? 0), 4);

            if (abs($layer - $balance) > self::QUANTITY_TOLERANCE) {
                $row = $layers[$index] ?? $balances[$index];
                $candidates[] = [$row, $layer, $balance];
            }
        }

        $colours = $ledger->groupPieces(array_map(fn (array $candidate) => (int) $candidate[0]->product_id, $candidates));
        $codes = Warehouse::query()->pluck('code', 'id');
        $rows = [];

        foreach ($candidates as [$row, $layer, $balance]) {
            // لون مقطع في مجموعة سعر يتحرك بالعدد بلا طبقات.
            if ($row->product_id && isset($colours[(int) $row->product_id]) && $layer == 0.0) {
                continue;
            }

            $rows[] = [
                (string) ($codes[$row->warehouse_id] ?? $row->warehouse_id),
                (string) ($row->product_id ?: '-'),
                (string) ($row->category_finish_id ?: '-'),
                $this->number($layer),
                $this->number($balance),
                $this->number(round($layer - $balance, 4)),
            ];
        }

        return $rows;
    }

    private function sums($query, string $column): Collection
    {
        return $query
            ->groupBy('warehouse_id', 'product_id', 'category_finish_id')
            ->selectRaw('warehouse_id, product_id, category_finish_id, SUM('.$column.') as quantity')
            ->toBase()
            ->get();
    }

    private function number(float $value): string
    {
        return number_format($value, 4, '.', '');
    }
}
