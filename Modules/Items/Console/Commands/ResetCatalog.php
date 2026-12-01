<?php

namespace Modules\Items\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Items\Entities\Category;
use Modules\Items\Entities\CategoryFinish;
use Modules\Items\Entities\Product;
use RuntimeException;

/**
 * تفريغ كتالوج الاصناف قبل استيراد اتقان الجديد (يوم الانتقال، بموافقة صاحب النظام): الاصناف والتصنيفات
 * ومجموعات السعر، والمستندات التجريبية التي تستعملها (عروض، طلبيات، فواتير، مرتجعات، سندات مخزن، انتاج)
 * ودفتر المخزون، وقيود تلك المستندات. الجداول تُستنتج من المفاتيح الاجنبية؛ والمستخدمون والحسابات
 * والاعدادات محمية، ويتوقف الامر ان وصلها التفريغ.
 *
 * بلا --execute يعرض ما سيُحذف فقط. ومع --execute: تُحذف ايضاً القيود العكسية لقيود المستندات (الغاء او اعادة فتح
 * مستند تجريبي)، والا بقيت مرحّلة بلا اصل؛ ويجري كل الحذف في معاملة واحدة (DELETE لا TRUNCATE، لان TRUNCATE في
 * MySQL يُنهي المعاملة ضمنياً) فإن فشل شيء لا يُحذف شيء؛ ويُعاد بناء ملخص الارصدة من السطور الباقية داخل المعاملة
 * نفسها. في الانتاج يطلب تأكيداً (--force يتخطاه).
 */
class ResetCatalog extends Command
{
    use ConfirmableTrait;

    protected $signature = 'items:reset-catalog
        {--execute : Delete for real (without it, only report)}
        {--force : Do not ask for confirmation in production}';

    protected $description = 'Empty the items catalogue and the trial documents that use it, before the new Itqan import.';

    /** مصادر قيود المستندات التي تُحذف مع مستنداتها. */
    public const DOCUMENT_JOURNAL_SOURCES = [
        'SalesInvoice', 'SalesReturn', 'PurchaseInvoice', 'PurchaseReturn', 'GoodsReceipt', 'DeliveryNote',
        'StockTransfer', 'StockAdjustment', 'ProductionOrder', 'InvoiceAdjustment',
    ];

    /** جداول لا تُفرَّغ ابداً؛ وصول التفريغ اليها يوقف الامر. */
    private const PROTECTED = [
        'users', 'roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions',
        'settings', 'currencies', 'legacy_links', 'media', 'activity_log', 'notifications',
    ];

    public function handle(): int
    {
        $tables = $this->tablesToEmpty();
        $blocked = array_values(array_filter($tables, fn (string $table): bool => $this->isProtected($table)));

        if ($blocked !== []) {
            $this->error('Refusing: the reset would reach protected tables: '.implode(', ', $blocked));

            return self::FAILURE;
        }

        $journals = $this->documentJournalIds();
        $reversals = $this->reversalIds($journals);
        $rows = [];

        foreach ($tables as $table) {
            $rows[] = [$table, DB::table($table)->count()];
        }

        $this->table(['Table', 'Rows'], $rows);
        $this->line('Journal entries of the documents: '.count($journals).', and their reversal entries: '.count($reversals));
        $this->line('Itqan links to items, categories and price groups: '.$this->catalogueLinks()->count());

        if (! $this->option('execute')) {
            $this->warn('Report only. Run with --execute to delete.');

            return self::SUCCESS;
        }

        $this->warn('Take a database backup first: this deletion cannot be undone.');

        if (! $this->confirmToProceed('Emptying the items catalogue, its documents and their journal entries. Take a database backup first.')) {
            return self::FAILURE;
        }

        // معاملة واحدة: القيود (العكسية قبل اصولها) ثم الكتالوج ثم الارصدة؛ اي فشل يعيد كل شيء كما كان.
        DB::transaction(function () use ($journals, $reversals, $tables): void {
            $this->deleteJournals($reversals);
            $this->deleteJournals($journals);
            $this->catalogueLinks()->delete();
            DB::table('media')->where('model_type', (new Product)->getMorphClass())->delete();
            $this->emptyTables($tables);
            $this->deleteImportedFinishes();

            // السطور حُذفت مباشرة فلم تُحدَّث accounting_account_balances؛ يُعاد بناؤها من السطور الباقية.
            if ($this->call('accounting:rebuild-balances') !== self::SUCCESS) {
                throw new RuntimeException('Rebuilding the account balances failed; nothing was deleted.');
            }
        });

        $this->info('Catalogue emptied: '.count($tables).' tables, '.count($journals).' journal entries and '.count($reversals).' reversal entries.');

        return self::SUCCESS;
    }

    /**
     * الوان الاستيراد السابق مع قيم سمة «اللون» المرآة لها؛ يبقى «بلا لون» النظامي، والاستيراد ينشئ الوانه من جديد.
     */
    private function deleteImportedFinishes(): void
    {
        $finishes = config('items.table_prefix').'finishes';

        if (! Schema::hasTable($finishes)) {
            return;
        }

        $valueIds = DB::table($finishes)->where('is_system', false)->whereNotNull('attribute_value_id')->pluck('attribute_value_id')->all();
        DB::table($finishes)->where('is_system', false)->delete();

        foreach (array_chunk($valueIds, 1000) as $chunk) {
            DB::table(config('items.table_prefix').'attribute_values')->whereIn('id', $chunk)->delete();
        }
    }

    /**
     * روابط اتقان التي تشير الى الكتالوج (اصناف، تصنيفات، مجموعات سعر) ايّاً كان جدولها المصدر؛ بقاؤها
     * يجعل الاستيراد التالي يظن ان التصنيف المحذوف موجود.
     */
    private function catalogueLinks(): Builder
    {
        return DB::table('legacy_links')->whereIn('target_type', [(new Product)->getMorphClass(), (new Category)->getMorphClass(), (new CategoryFinish)->getMorphClass()]);
    }

    /**
     * الاصناف والتصنيفات ومجموعات السعر ودفتر المخزون ورؤوس المستندات، وكل جدول يشير اليها (بالتتابع).
     *
     * @return list<string>
     */
    public function tablesToEmpty(): array
    {
        $items = config('items.table_prefix');
        $accounting = config('accounting.table_prefix');
        $seeds = array_values(array_filter([
            $items.'products', $items.'categories', $items.'category_finishes',
            $accounting.'sales_quotations', $accounting.'sales_orders', $accounting.'sales_invoices', $accounting.'sales_returns',
            $accounting.'purchase_quotations', $accounting.'purchase_orders', $accounting.'purchase_invoices', $accounting.'purchase_returns',
            $accounting.'consolidated_purchase_orders', $accounting.'goods_receipts', $accounting.'delivery_notes',
            $accounting.'stock_transfers', $accounting.'stock_adjustments', $accounting.'production_orders',
            $accounting.'stock_movements', $accounting.'stock_balances', $accounting.'stock_cost_layers', $accounting.'product_costs',
        ], fn (string $table): bool => Schema::hasTable($table)));

        $referencedBy = [];

        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            foreach (Schema::getForeignKeys($table) as $key) {
                $referencedBy[$key['foreign_table']][] = $table;
            }
        }

        $found = array_fill_keys($seeds, true);
        $queue = $seeds;

        while ($queue !== []) {
            $table = array_shift($queue);

            foreach (array_unique($referencedBy[$table] ?? []) as $child) {
                if (! isset($found[$child])) {
                    $found[$child] = true;
                    $queue[] = $child;
                }
            }
        }

        $tables = array_keys($found);
        sort($tables);

        return $tables;
    }

    private function isProtected(string $table): bool
    {
        $accounting = config('accounting.table_prefix');

        return in_array($table, self::PROTECTED, true)
            || in_array($table, [$accounting.'accounts', $accounting.'journal_entries', $accounting.'journal_lines', $accounting.'warehouses', $accounting.'account_mappings'], true);
    }

    /**
     * @return list<int>
     */
    private function documentJournalIds(): array
    {
        $entries = config('accounting.table_prefix').'journal_entries';

        if (! Schema::hasTable($entries) || ! Schema::hasColumn($entries, 'source_type')) {
            return [];
        }

        return DB::table($entries)->whereIn('source_type', self::DOCUMENT_JOURNAL_SOURCES)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * القيود العكسية لقيود المستندات (source_type = Reversal). مفتاحها reversal_of_entry_id يصير NULL عند حذف الاصل
     * (nullOnDelete)، فتبقى مرحّلة بلا اصل وتفسد الارصدة؛ لذا تُجمع قبل الحذف وتُحذف معها.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function reversalIds(array $ids): array
    {
        $entries = config('accounting.table_prefix').'journal_entries';

        if ($ids === [] || ! Schema::hasColumn($entries, 'reversal_of_entry_id')) {
            return [];
        }

        $found = [];
        $frontier = $ids;

        // بالتتابع احتياطاً (عكس العكس)، مع ان القيد العكسي لا يُلغى اليوم.
        while ($frontier !== []) {
            $next = [];

            foreach (array_chunk($frontier, 1000) as $chunk) {
                foreach (DB::table($entries)->whereIn('reversal_of_entry_id', $chunk)->pluck('id') as $id) {
                    $id = (int) $id;

                    if (! isset($found[$id]) && ! in_array($id, $ids, true)) {
                        $found[$id] = true;
                        $next[] = $id;
                    }
                }
            }

            $frontier = $next;
        }

        return array_keys($found);
    }

    /**
     * @param  list<int>  $ids
     */
    private function deleteJournals(array $ids): void
    {
        $prefix = config('accounting.table_prefix');

        foreach (array_chunk($ids, 1000) as $chunk) {
            DB::table($prefix.'journal_lines')->whereIn('journal_entry_id', $chunk)->delete();
            DB::table($prefix.'journal_entries')->whereIn('id', $chunk)->delete();
        }
    }

    /**
     * يُفرَّغ داخل معاملة الامر: في PostgreSQL بـ TRUNCATE (يدخل المعاملة)، وفي غيره بـ DELETE مع ايقاف فحص المفاتيح
     * الاجنبية، لان TRUNCATE في MySQL يُنهي المعاملة ضمنياً فلا يمكن التراجع عنه. الثمن: لا تعود الترقيمات من 1.
     *
     * @param  list<string>  $tables
     */
    private function emptyTables(array $tables): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('TRUNCATE TABLE '.implode(', ', array_map(fn (string $table): string => '"'.$table.'"', $tables)).' RESTART IDENTITY');

            return;
        }

        Schema::disableForeignKeyConstraints();

        try {
            foreach ($tables as $table) {
                DB::table($table)->delete();
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }
}
