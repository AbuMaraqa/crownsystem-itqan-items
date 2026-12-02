<?php

namespace Modules\Accounting\Console\Commands;

use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Entities\JournalLine;
use Modules\Accounting\Entities\StockAdjustment;
use Modules\Accounting\Entities\StockMovement;
use Modules\Accounting\Enums\InventoryDocumentStatus;
use Modules\Accounting\Enums\StockMovementType;
use Modules\Accounting\Services\InventoryAccounts;

/**
 * فحص للقراءة فقط: التسويات والارصدة الافتتاحية والجرد المرحّلة التي لا يساوي فيها مبلغ المخزون
 * في قيدها مجموع قيمة حركاتها في دفتر المخزون (قبل اصلاح كلفة لون المقطع كانت القيود تُكتب من
 * كلفة السطر لا من الحركة). لا يُرحّل ولا يعدّل شيئاً؛ التصحيح بقيد يدوي بعد المراجعة.
 *
 * مبلغ المخزون في القيد = صافي (مدين − دائن) سطور حساب مخزون المخزن كما يختاره الترحيل
 * (InventoryAccounts::warehouseAccountId). الفحص كله داخل معاملة تُلغى في النهاية، فلا يبقى
 * حساب ينشئه ذلك الاختيار لمخزن بلا حساب.
 */
class AuditAdjustmentJournals extends Command
{
    protected $signature = 'accounting:audit-adjustment-gl {--tolerance=0.01 : Allowed difference before a document is listed}';

    protected $description = 'List posted stock adjustments whose inventory journal amount differs from the value of their stock movements (read-only)';

    public function handle(InventoryAccounts $accounts): int
    {
        $tolerance = max((float) $this->option('tolerance'), 0.0);
        $rows = [];
        $failed = [];
        $checked = 0;

        DB::beginTransaction();

        try {
            StockAdjustment::query()
                ->with('warehouse')
                ->where('status', InventoryDocumentStatus::POSTED->value())
                ->orderBy('id')
                ->chunkById(200, function ($adjustments) use (&$rows, &$failed, &$checked, $tolerance, $accounts) {
                    foreach ($adjustments as $adjustment) {
                        $checked++;
                        $ledger = round((float) StockMovement::query()
                            ->where('sourceable_type', $adjustment->getMorphClass())
                            ->where('sourceable_id', $adjustment->id)
                            ->where('type', '!=', StockMovementType::REVERSAL->value)
                            ->sum('total_cost'), 4);

                        try {
                            $journal = $this->journalInventoryAmount($adjustment, $accounts);
                        } catch (DomainException $exception) {
                            // مخزن حسابه غير مضبوط: يُذكر مستنده ويستمر الفحص.
                            $failed[] = "{$adjustment->id} {$adjustment->reference_no} ({$adjustment->warehouse?->name}): {$exception->getMessage()}";

                            continue;
                        }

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
        } finally {
            DB::rollBack();
        }

        foreach ($failed as $message) {
            $this->error('Could not check '.$message);
        }

        if ($rows === [] && $failed === []) {
            $this->info("Checked {$checked} posted stock adjustments: every journal matches its ledger movements.");

            return self::SUCCESS;
        }

        if ($rows !== []) {
            $this->table(['ID', 'Reference', 'Type', 'Date', 'Journal entry', 'Journal inventory', 'Ledger value', 'Difference'], $rows);
        }

        $this->warn(count($rows)." of {$checked} posted stock adjustments differ, ".count($failed).' could not be checked. Nothing was posted or changed.');

        return self::FAILURE;
    }

    private function journalInventoryAmount(StockAdjustment $adjustment, InventoryAccounts $accounts): float
    {
        if (! $adjustment->journal_entry_id || ! $adjustment->warehouse) {
            return 0.0;
        }

        $lines = JournalLine::query()
            ->where('journal_entry_id', $adjustment->journal_entry_id)
            ->where('account_id', $accounts->warehouseAccountId($adjustment->warehouse))
            ->get(['debit_base', 'credit_base']);

        return round((float) $lines->sum('debit_base') - (float) $lines->sum('credit_base'), 4);
    }
}
