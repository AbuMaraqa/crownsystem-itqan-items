<?php

namespace Modules\Accounting\tests\Feature;

use Illuminate\Console\Command;
use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Entities\Account;
use Modules\Accounting\Entities\AccountBalance;
use Modules\Accounting\Entities\JournalEntry;
use Modules\Accounting\Entities\JournalLine;
use Modules\Accounting\Entities\SalesInvoice;
use Modules\Accounting\Entities\StockMovement;
use Modules\Accounting\Services\AccountingReportService;
use Modules\Accounting\Services\JournalEntryService;
use Modules\Accounting\Services\SalesInvoiceService;
use Modules\Accounting\tests\Feature\Concerns\SalesDocumentFixtures;
use Modules\Core\Entities\User;
use Modules\Items\Console\Commands\ResetCatalog;
use Modules\Items\Entities\Category;
use Modules\Items\Entities\Product;
use RuntimeException;
use Tests\TestCase;

/**
 * تفريغ الكتالوج يوم الانتقال: بلا --execute لا يُحذف شيء؛ ومعه تذهب الاصناف والتصنيفات والمستندات
 * التجريبية ودفتر المخزون وقيود المستندات، ويبقى المستخدمون والحسابات.
 */
class ResetCatalogTest extends TestCase
{
    use RefreshDatabase;
    use SalesDocumentFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpSalesDocuments();
    }

    public function test_the_report_deletes_nothing_and_execute_empties_the_catalogue_and_its_documents(): void
    {
        $this->postedInvoice();
        // رابط اتقان لتصنيف (كما يحفظه الاستيراد) يجب ان يذهب معه، والا ظن الاستيراد التالي ان التصنيف موجود.
        \Illuminate\Support\Facades\DB::table('legacy_links')->insert(['source' => 'itqan', 'source_table' => 'catalog-categories', 'source_key' => '00001', 'target_type' => Category::class, 'target_id' => 999, 'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\DB::table('legacy_links')->insert(['source' => 'itqan', 'source_table' => 'customers', 'source_key' => 'C1', 'target_type' => User::class, 'target_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
        \Modules\Items\Entities\Finish::create(['name' => 'لون من استيراد سابق', 'is_active' => true]);
        $users = User::query()->count();
        $accounts = Account::query()->count();
        $products = Product::query()->count();

        $this->assertGreaterThan(0, StockMovement::query()->count());
        $this->assertGreaterThan(0, JournalEntry::query()->where('source_type', 'SalesInvoice')->count());

        $this->artisan('items:reset-catalog')->assertSuccessful();
        $this->assertSame($products, Product::query()->count());

        $this->artisan('items:reset-catalog', ['--execute' => true])->assertSuccessful();

        $this->assertSame(0, Product::query()->count());
        $this->assertSame(0, Category::query()->count());
        $this->assertSame(0, SalesInvoice::query()->count());
        $this->assertSame(0, StockMovement::query()->count());
        $this->assertSame(0, JournalEntry::query()->where('source_type', 'SalesInvoice')->count());
        $this->assertSame($users, User::query()->count());
        $this->assertSame($accounts, Account::query()->count());
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('legacy_links')->where('target_type', Category::class)->count());
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('legacy_links')->where('target_type', User::class)->count());
        // الوان الاستيراد السابق تُحذف، ويبقى «بلا لون» النظامي.
        $this->assertSame(0, \Modules\Items\Entities\Finish::query()->where('is_system', false)->count());
        $this->assertSame(1, \Modules\Items\Entities\Finish::query()->where('is_system', true)->count());
    }

    public function test_execute_removes_document_entries_with_their_reversals_keeps_manual_journals_and_rebuilds_balances(): void
    {
        $this->postedInvoice();
        // فاتورة ملغاة: قيدها الاصلي يصير ملغى، ولها قيد عكسي مرحّل مصدره Reversal.
        app(SalesInvoiceService::class)->cancel($this->postedInvoice(2));
        $manual = $this->manualJournal();

        $documentIds = JournalEntry::query()->whereIn('source_type', ResetCatalog::DOCUMENT_JOURNAL_SOURCES)->pluck('id')->all();
        $reversalIds = JournalEntry::query()->where('source_type', 'Reversal')->whereIn('reversal_of_entry_id', $documentIds)->pluck('id')->all();
        $this->assertNotEmpty($documentIds);
        $this->assertNotEmpty($reversalIds);
        // قبل التفريغ: ملخص الارصدة يحمل اثر الفواتير، فيختلف عن ارصدة القيد اليدوي وحده.
        $this->assertNotEquals($this->balancesOf($manual->lines()->get()), $this->summaryBalances());

        $this->artisan('items:reset-catalog', ['--execute' => true, '--force' => true])
            ->expectsOutputToContain('Take a database backup first')
            ->assertSuccessful();

        $this->assertSame(0, JournalEntry::query()->withTrashed()->whereIn('id', [...$documentIds, ...$reversalIds])->count());
        $this->assertSame(0, JournalLine::query()->withTrashed()->whereIn('journal_entry_id', [...$documentIds, ...$reversalIds])->count());
        $this->assertSame(0, JournalEntry::query()->withTrashed()->where('source_type', 'Reversal')->count(), 'Orphan reversal entries survived');

        // القيد اليدوي باقٍ بسطوره، وهو وحده ما في الدفتر.
        $this->assertSame([$manual->id], JournalEntry::query()->pluck('id')->all());
        $this->assertSame(2, JournalLine::query()->where('journal_entry_id', $manual->id)->count());

        // ميزان المراجعة متوازن، وملخص الارصدة يطابق السطور الباقية.
        $reports = app(AccountingReportService::class);
        $this->assertTrue($reports->trialBalanceIsBalanced($reports->trialBalanceTotals($reports->trialBalance())));
        $this->assertSame($this->balancesOf(JournalLine::query()->get()), $this->summaryBalances());
        $this->assertSame(['1110' => 250.0, '3100' => -250.0], $this->summaryBalances());
    }

    public function test_without_execute_nothing_is_deleted(): void
    {
        $this->postedInvoice();
        app(SalesInvoiceService::class)->cancel($this->postedInvoice(2));
        $this->manualJournal();
        $before = $this->counts();

        $this->artisan('items:reset-catalog')
            ->expectsOutputToContain('Report only')
            ->assertSuccessful();

        $this->assertSame($before, $this->counts());
    }

    public function test_production_asks_for_confirmation_and_declining_deletes_nothing(): void
    {
        $this->postedInvoice();
        $before = $this->counts();
        $this->app['env'] = 'production';

        $this->artisan('items:reset-catalog', ['--execute' => true])
            ->expectsConfirmation('Are you sure you want to run this command?', 'no')
            ->assertFailed();

        $this->assertSame($before, $this->counts());
    }

    public function test_a_failure_part_way_rolls_back_everything(): void
    {
        $this->postedInvoice();
        app(SalesInvoiceService::class)->cancel($this->postedInvoice(2));
        $before = $this->counts();

        // آخر خطوة (اعادة بناء الارصدة) تفشل بعد حذف القيود وتفريغ الجداول: لا يبقى شيء محذوف.
        Artisan::registerCommand(new ClosureCommand('accounting:rebuild-balances', fn () => Command::FAILURE));

        try {
            $this->artisan('items:reset-catalog', ['--execute' => true, '--force' => true])->run();
            $this->fail('The reset should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Rebuilding the account balances failed', $exception->getMessage());
        }

        $this->assertSame($before, $this->counts());
    }

    private function manualJournal(): JournalEntry
    {
        $service = app(JournalEntryService::class);
        $account = fn (string $code): int => (int) Account::query()->where('code', $code)->value('id');

        return $service->post($service->createDraft(['entry_date' => now()->toDateString(), 'reference_no' => 'MANUAL-1'], [
            ['account_id' => $account('1110'), 'currency_id' => $this->currency->id, 'exchange_rate' => 1, 'debit' => 250, 'credit' => 0],
            ['account_id' => $account('3100'), 'currency_id' => $this->currency->id, 'exchange_rate' => 1, 'debit' => 0, 'credit' => 250],
        ]));
    }

    /**
     * @param  iterable<JournalLine>  $lines
     * @return array<string, float> رمز الحساب => مدين − دائن بالعملة الاساسية
     */
    private function balancesOf(iterable $lines): array
    {
        $codes = Account::query()->pluck('code', 'id');
        $balances = [];

        foreach ($lines as $line) {
            $code = (string) $codes[$line->account_id];
            $balances[$code] = round(($balances[$code] ?? 0) + (float) $line->debit_base - (float) $line->credit_base, 4);
        }

        ksort($balances);

        return array_filter($balances, fn (float $balance): bool => $balance != 0);
    }

    /**
     * @return array<string, float> ملخص accounting_account_balances لكل حساب
     */
    private function summaryBalances(): array
    {
        $codes = Account::query()->pluck('code', 'id');
        $balances = [];

        foreach (DB::table((new AccountBalance)->getTable())->whereNull('deleted_at')->get() as $row) {
            $code = (string) $codes[$row->account_id];
            $balances[$code] = round(($balances[$code] ?? 0) + (float) $row->balance_base, 4);
        }

        ksort($balances);

        return array_filter($balances, fn (float $balance): bool => $balance != 0);
    }

    /**
     * @return array<string, int>
     */
    private function counts(): array
    {
        return [
            'entries' => DB::table((new JournalEntry)->getTable())->count(),
            'lines' => DB::table((new JournalLine)->getTable())->count(),
            'balances' => DB::table((new AccountBalance)->getTable())->count(),
            'products' => DB::table((new Product)->getTable())->count(),
            'categories' => DB::table((new Category)->getTable())->count(),
            'invoices' => DB::table((new SalesInvoice)->getTable())->count(),
            'movements' => DB::table((new StockMovement)->getTable())->count(),
        ];
    }
}
