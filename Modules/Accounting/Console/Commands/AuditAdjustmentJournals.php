<?php

namespace Modules\Accounting\Console\Commands;

use Illuminate\Console\Command;
use Modules\Accounting\Entities\Account;
use Modules\Accounting\Entities\JournalLine;
use Modules\Accounting\Entities\StockAdjustment;
use Modules\Accounting\Entities\StockMovement;
use Modules\Accounting\Enums\AccountType;
use Modules\Accounting\Enums\InventoryDocumentStatus;
use Modules\Accounting\Enums\StockMovementType;

/**
 * فحص للقراءة فقط: التسويات والارصدة الافتتاحية والجرد المرحّلة التي لا يساوي فيها مبلغ المخزون
 * في قيدها مجموع قيمة حركاتها في دفتر المخزون (قبل اصلاح كلفة لون المقطع كانت القيود تُكتب من
 * كلفة السطر لا من الحركة). لا يُرحّل ولا يعدّل شيئاً؛ التصحيح بقيد يدوي بعد المراجعة.
 *
 * مبلغ المخزون في القيد = صافي (مدين − دائن) سطور حساب مخزون المخزن، او سطور حسابات الاصول
 * ان لم يكن للمخزن حساب.
 */
class AuditAdjustmentJournals extends Command
{
    protected $signature = 'accounting:audit-adjustment-gl {--tolerance=0.01 : Allowed difference before a document is listed}';

    protected $description = 'List posted stock adjustments whose inventory journal amount differs from the value of their stock movements (read-only)';

    public function handle(): int
    {
        $tolerance = max((float) $this->option('tolerance'), 0.0);
        $assetAccounts = Account::query()->where('type', AccountType::ASSET->value())->pluck('id')->all();
        $rows = [];
        $checked = 0;

        StockAdjustment::query()
            ->with('warehouse')
            ->where('status', InventoryDocumentStatus::POSTED->value())
            ->orderBy('id')
            ->chunkById(200, function ($adjustments) use (&$rows, &$checked, $tolerance, $assetAccounts) {
                foreach ($adjustments as $adjustment) {
                    $checked++;
                    $ledger = round((float) StockMovement::query()
                        ->where('sourceable_type', $adjustment->getMorphClass())
                        ->where('sourceable_id', $adjustment->id)
                        ->where('type', '!=', StockMovementType::REVERSAL->value)
                        ->sum('total_cost'), 4);
                    $journal = $this->journalInventoryAmount($adjustment, $assetAccounts);

                    if (abs($journal - $ledger) > $tolerance) {
                        $rows[] = [
                            $adjustment->id,
                            $adjustment->reference_no,
                            $adjustment->type->getLabel(),
                            $adjustment->adjustment_date?->toDateString(),
                            $adjustment->journal_entry_id ?? '-',
                            number_format($journal, 4, '.', ''),
                            number_format($ledger, 4, '.', ''),
                            number_format($journal - $ledger, 4, '.', ''),
                        ];
                    }
                }
            });

        if ($rows === []) {
            $this->info("Checked {$checked} posted stock adjustments: every journal matches its ledger movements.");

            return self::SUCCESS;
        }

        $this->table(['ID', 'Reference', 'Type', 'Date', 'Journal entry', 'Journal inventory', 'Ledger value', 'Difference'], $rows);
        $this->warn(count($rows)." of {$checked} posted stock adjustments differ. Nothing was posted or changed.");

        return self::FAILURE;
    }

    /**
     * @param  array<int, int>  $assetAccounts
     */
    private function journalInventoryAmount(StockAdjustment $adjustment, array $assetAccounts): float
    {
        if (! $adjustment->journal_entry_id) {
            return 0.0;
        }

        $accountId = $adjustment->warehouse?->inventory_account_id;
        $lines = JournalLine::query()
            ->where('journal_entry_id', $adjustment->journal_entry_id)
            ->when($accountId, fn ($query) => $query->where('account_id', $accountId), fn ($query) => $query->whereIn('account_id', $assetAccounts))
            ->get(['debit_base', 'credit_base']);

        return round((float) $lines->sum('debit_base') - (float) $lines->sum('credit_base'), 4);
    }
}
