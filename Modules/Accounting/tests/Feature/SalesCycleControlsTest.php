<?php

namespace Modules\Accounting\tests\Feature;

use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Modules\Accounting\Entities\Account;
use Modules\Accounting\Entities\AccountingPeriod;
use Modules\Accounting\Entities\DeliveryNote;
use Modules\Accounting\Entities\FiscalYear;
use Modules\Accounting\Entities\JournalEntry;
use Modules\Accounting\Entities\SalesInvoice;
use Modules\Accounting\Entities\SalesOrder;
use Modules\Accounting\Entities\SalesReturn;
use Modules\Accounting\Entities\StockMovement;
use Modules\Accounting\Entities\Warehouse;
use Modules\Accounting\Enums\AccountingPaymentMethod;
use Modules\Accounting\Enums\AccountingPeriodStatus;
use Modules\Accounting\Enums\InventoryDocumentStatus;
use Modules\Accounting\Enums\JournalEntryStatus;
use Modules\Accounting\Enums\SalesInvoiceStatus;
use Modules\Accounting\Enums\SalesOrderStatus;
use Modules\Accounting\Enums\StockMovementType;
use Modules\Accounting\Services\AccountingReportService;
use Modules\Accounting\Services\DeliveryNoteService;
use Modules\Accounting\Services\InventoryAccounts;
use Modules\Accounting\Services\JournalEntryService;
use Modules\Accounting\Services\PartyAccounts;
use Modules\Accounting\Services\ReceiptVoucherService;
use Modules\Accounting\Services\SalesInvoiceService;
use Modules\Accounting\Services\SalesOrderService;
use Modules\Accounting\Services\SalesReturnService;
use Modules\Accounting\Services\StockAdjustmentService;
use Modules\Accounting\tests\Feature\Concerns\PriceGroupFixtures;
use Modules\Accounting\tests\Feature\Concerns\PriceGroupLedgerFixtures;
use Modules\Core\Entities\Currency;
use Modules\Core\Entities\User;
use Modules\Items\Entities\Product;
use Tests\TestCase;

/**
 * ضوابط دورة البيع (IFRS 15 / IAS 2): سند التسليم والفاتورة والمرتجع يُخرج كل منها البضاعة
 * وكلفتها مرة واحدة، ولا يُلغى ما بُني عليه غيره، والفاتورة تأخذ سطورها من طلبيتها، واعمار
 * الديون تساوي حساب العميل.
 */
class SalesCycleControlsTest extends TestCase
{
    use PriceGroupFixtures;
    use PriceGroupLedgerFixtures;
    use RefreshDatabase;

    private Warehouse $warehouse;

    private User $customer;

    private int $currencyId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
        $this->setUpLedger();
        $this->currencyId = (int) Currency::query()->where('code', 'ILS')->value('id');
        $this->warehouse = $this->makeWarehouse('المخزن الرئيسي', 'WH1');
        $this->customer = User::factory()->create(['name' => 'زبون']);
    }

    // ------------------------------------------------------------------ C1

    public function test_invoice_over_a_draft_delivery_note_issues_kg_and_cost_once(): void
    {
        ['white' => $white, 'whiteW45' => $w45] = $this->alpineGroups();
        $this->openGroup($this->warehouse, $white, 1000, 3, [[$w45, 50]]);
        // 10 قطع × 6.5 × 1.25 = 81.25 كغم محسوبة، والوزن الفعلي 80 كغم بسعر 20.
        $order = $this->groupOrder($white, $w45, 10, 80);
        $piece = $order->items->first()->pieces->first();

        $draft = app(DeliveryNoteService::class)->create([
            'sales_order_id' => $order->id,
            'items' => [['sales_order_item_id' => $piece->sales_order_item_id, 'sales_order_item_piece_id' => $piece->id, 'quantity' => 4]],
        ]);

        $this->postInvoiceFromOrder($order);

        // الفاتورة تُخرج كل القطع والكيلو الفعلي مرة واحدة بكلفته 80 × 3.
        $this->assertSame(40.0, $this->pieces($w45));
        $this->assertSame(920.0, $this->groupKg($white));
        $this->assertSame(240.0, $this->accountBalance($this->mappedAccount(InventoryAccounts::COGS_KEY)));

        // المسودة القديمة لا تُرحَّل بعد الفوترة، فلا يخرج الكيلو مرة ثانية.
        $this->assertRefused(fn () => app(DeliveryNoteService::class)->post($draft), __('This sales order is invoiced; its goods left with the invoice.'));
        $this->assertSame(920.0, $this->groupKg($white));
        $this->assertSame(240.0, $this->accountBalance($this->mappedAccount(InventoryAccounts::COGS_KEY)));
        $this->assertSame(InventoryDocumentStatus::DRAFT, $draft->refresh()->status);

        // ولا يُنشأ سند تسليم جديد على طلبية مفوترة.
        $this->assertRefused(fn () => app(DeliveryNoteService::class)->create([
            'sales_order_id' => $order->id,
            'items' => [['sales_order_item_id' => $piece->sales_order_item_id, 'sales_order_item_piece_id' => $piece->id, 'quantity' => 1]],
        ]), __('This sales order is invoiced; its goods left with the invoice.'));
    }

    // ------------------------------------------------------------------ C2

    public function test_delivery_note_of_an_invoiced_order_cannot_be_cancelled(): void
    {
        $product = $this->stockedProduct(10, 12);
        $order = $this->salesOrder([[$product, 6]]);
        $manual = $this->postNote($order, [$order->items->first()->id => 2]);
        $invoice = $this->postInvoiceFromOrder($order);
        $automatic = DeliveryNote::query()->where('sales_invoice_id', $invoice->id)->sole();

        foreach ([$manual, $automatic] as $note) {
            $this->assertRefused(fn () => app(DeliveryNoteService::class)->cancel($note), __('This delivery note belongs to an invoiced sales order. Cancel the invoice and its returns first.'));
            $this->assertSame(InventoryDocumentStatus::POSTED, $note->refresh()->status);
        }

        $this->assertSame(4.0, $this->pieces($product));
        $this->assertSame(72.0, $this->accountBalance($this->mappedAccount(InventoryAccounts::COGS_KEY)));

        // بعد الغاء الفاتورة يعود السند اليدوي قابلاً للالغاء.
        app(SalesInvoiceService::class)->cancel($invoice);
        app(DeliveryNoteService::class)->cancel($manual);
        $this->assertSame(10.0, $this->pieces($product));
        $this->assertSame(0.0, $this->accountBalance($this->mappedAccount(InventoryAccounts::COGS_KEY)));
    }

    // ------------------------------------------------------------------ C3

    public function test_return_takes_the_cost_of_the_posted_delivery_only(): void
    {
        $product = $this->stockedProduct(5, 10);
        $order = $this->salesOrder([[$product, 5]]);

        // سند بكلفة 10 يُلغى، ثم تُباع تلك البضاعة، وتسلّم الفاتورة من رصيد كلفته 30.
        app(DeliveryNoteService::class)->cancel($this->postNote($order, [$order->items->first()->id => 5]));
        $this->postManualInvoice([['product_id' => $product->id, 'quantity' => 5, 'unit_price' => 20]]);
        $this->stock($product, 5, 30);
        $invoice = $this->postInvoiceFromOrder($order);

        $return = $this->postReturn($invoice, [$invoice->items->first()->id => 1]);

        $movement = StockMovement::query()->where('sourceable_type', $return->getMorphClass())->where('sourceable_id', $return->id)->sole();
        $this->assertSame(30.0, (float) $movement->unit_cost);
        // 50 (البيع اليدوي) + 150 (الفاتورة) − 30 (المرتجع)؛ السند الملغى صفر.
        $this->assertSame(170.0, $this->accountBalance($this->mappedAccount(InventoryAccounts::COGS_KEY)));
        $this->assertSame(30.0, $this->accountBalance($this->inventoryAccount($this->warehouse)));
    }

    public function test_return_cost_follows_the_delivery_of_its_own_invoice_line(): void
    {
        $product = $this->stockedProduct(3, 10);
        $order = $this->salesOrder([[$product, 3], [$product, 3]]);
        [$first, $second] = $order->items->values()->all();

        // السطر الاول خرج بكلفة 10 بسند يدوي، والثاني مع الفاتورة بكلفة 30.
        $this->postNote($order, [$first->id => 3]);
        $this->stock($product, 3, 30);
        $invoice = $this->postInvoiceFromOrder($order);
        $lines = $invoice->items->keyBy('sales_order_item_id');

        $second = $this->postReturn($invoice, [$lines[$second->id]->id => 1]);
        $first = $this->postReturn($invoice, [$lines[$first->id]->id => 1]);

        $this->assertSame(30.0, $this->returnUnitCost($second));
        $this->assertSame(10.0, $this->returnUnitCost($first));
        $this->assertSame(80.0, $this->accountBalance($this->mappedAccount(InventoryAccounts::COGS_KEY)));
    }

    // ------------------------------------------------------------------ I1

    public function test_a_delivered_order_keeps_its_delivered_lines_and_fulfilment(): void
    {
        $product = $this->stockedProduct(20, 5);
        $other = $this->stockedProduct(20, 5);
        $service = app(SalesOrderService::class);
        $order = $service->confirm($service->create($this->orderData([
            ['product_id' => $product->id, 'quantity' => 5, 'unit_price' => 20],
            ['product_id' => $other->id, 'quantity' => 4, 'unit_price' => 20],
        ])));
        [$delivered, $open] = $order->items->values()->all();
        $this->postNote($order, [$delivered->id => 2]);

        $message = __('Delivered lines cannot be removed, changed to another item or reduced below the delivered quantity.');
        $this->assertRefused(fn () => $service->update($order, $this->orderData([$this->orderLine($open)])), $message);
        $this->assertRefused(fn () => $service->update($order, $this->orderData([$this->orderLine($delivered, 1), $this->orderLine($open)])), $message);
        $this->assertRefused(fn () => $service->update($order, $this->orderData([$this->orderLine($delivered, 5, $other->id), $this->orderLine($open)])), $message);
        $this->assertRefused(fn () => $service->update($order, $this->orderData([$this->orderLine($delivered), $this->orderLine($open)], ['fulfillment_type' => 'direct'])), __('This sales order has posted delivery notes. Cancel them first.'));
        $this->assertRefused(fn () => $service->cancel($order), __('This sales order has posted delivery notes. Cancel them first.'));

        $this->assertSame(SalesOrderStatus::CONFIRMED, $order->refresh()->status);
        $this->assertSame(2, $order->items()->count());

        // ما لم يُسلَّم يبقى قابلاً للتعديل، والمسلَّم يزيد.
        $updated = $service->update($order, $this->orderData([$this->orderLine($delivered, 7), $this->orderLine($open, 2)]));
        $this->assertSame([7.0, 2.0], $updated->items->sortBy('id')->map(fn ($item) => (float) $item->quantity)->values()->all());
    }

    // ------------------------------------------------------------------ I2

    public function test_an_order_invoice_takes_its_customer_and_lines_from_the_order(): void
    {
        $product = $this->stockedProduct(10, 5);
        $forged = $this->stockedProduct(10, 5);
        $order = $this->salesOrder([[$product, 6]]);
        $line = $order->items->first();
        $stranger = User::factory()->create();
        $service = app(SalesInvoiceService::class);

        $this->assertRefused(fn () => $service->create($this->invoiceData(['sales_order_id' => $order->id, 'client_id' => $stranger->id])), __('The customer of an order invoice is the customer of its sales order.'));
        $this->assertRefused(fn () => $service->create($this->invoiceData(['sales_order_id' => $order->id, 'items' => [
            ['sales_order_item_id' => $line->id, 'product_id' => $product->id, 'quantity' => 6, 'unit_price' => 20],
            ['product_id' => $forged->id, 'quantity' => 3, 'unit_price' => 20],
        ]])), __('The item does not belong to the sales order.'));

        // السطر من الطلبية: الصنف والكمية منها، والسعر مما أُدخل.
        $invoice = $service->create($this->invoiceData(['sales_order_id' => $order->id, 'items' => [
            ['sales_order_item_id' => $line->id, 'product_id' => $forged->id, 'quantity' => 100, 'unit_price' => 25],
        ]]));
        $saved = $invoice->items->sole();
        $this->assertSame($product->id, (int) $saved->product_id);
        $this->assertSame(6.0, (float) $saved->quantity);
        $this->assertSame(150.0, (float) $invoice->total_amount);

        $another = $this->salesOrder([[$product, 1]]);
        $form = ['items' => [['id' => $saved->id, 'sales_order_item_id' => $line->id, 'quantity' => 6, 'unit_price' => 25]]];
        $this->assertRefused(fn () => $service->update($invoice, $this->invoiceData($form + ['sales_order_id' => $another->id])), __('The sales order and the customer of an invoice cannot be changed.'));
        $this->assertRefused(fn () => $service->update($invoice, $this->invoiceData($form + ['sales_order_id' => $order->id, 'client_id' => $stranger->id])), __('The sales order and the customer of an invoice cannot be changed.'));

        $invoice->refresh();
        $this->assertSame($order->id, (int) $invoice->sales_order_id);
        $this->assertSame($this->customer->id, (int) $invoice->client_id);
        $this->assertSame(SalesOrderStatus::CONFIRMED, $another->refresh()->status);
    }

    // ------------------------------------------------------------------ I3

    public function test_a_draft_sales_order_cannot_be_invoiced(): void
    {
        $order = $this->salesOrder([[$this->stockedProduct(10, 5), 2]], SalesOrderStatus::DRAFT);

        $this->assertRefused(fn () => app(SalesInvoiceService::class)->createFromOrder($order), __('Confirm the sales order before invoicing it.'));
        $this->assertRefused(fn () => app(SalesInvoiceService::class)->create($this->invoiceData(['sales_order_id' => $order->id])), __('Confirm the sales order before invoicing it.'));
        $this->assertSame(0, SalesInvoice::query()->count());
        $this->assertSame(SalesOrderStatus::DRAFT, $order->refresh()->status);
    }

    // ------------------------------------------------------------------ I4

    public function test_an_order_invoice_is_dated_in_the_open_period_of_its_delivery(): void
    {
        $lastMonth = $this->openPeriodOf(now()->startOfMonth()->subDays(3));
        $product = $this->stockedProduct(10, 5, $lastMonth);
        $order = $this->salesOrder([[$product, 4]]);
        $this->postNote($order, [$order->items->first()->id => 4], $lastMonth);
        $service = app(SalesInvoiceService::class);

        $late = $service->createFromOrder($order, ['invoice_date' => now()->toDateString()]);
        $this->assertRefused(fn () => $service->post($late), __('Date the invoice in the period of its delivery (:date) so its revenue and cost fall in the same period.', ['date' => $lastMonth]));
        $this->assertSame(SalesInvoiceStatus::DRAFT, $late->refresh()->status);

        $service->update($late, $this->invoiceData(['invoice_date' => $lastMonth, 'items' => [['id' => $late->items->first()->id, 'sales_order_item_id' => $order->items->first()->id, 'unit_price' => 20]]]));
        $posted = $service->post($late->refresh());
        $this->assertSame(SalesInvoiceStatus::POSTED, $posted->status);
        $this->assertSame($lastMonth, JournalEntry::query()->findOrFail($posted->journal_entry_id)->entry_date->toDateString());
    }

    public function test_an_invoice_after_a_closed_delivery_period_is_allowed(): void
    {
        $lastMonth = $this->openPeriodOf(now()->startOfMonth()->subDays(3));
        $product = $this->stockedProduct(10, 5, $lastMonth);
        $order = $this->salesOrder([[$product, 4]]);
        $this->postNote($order, [$order->items->first()->id => 4], $lastMonth);
        AccountingPeriod::query()->containsDate($lastMonth)->update(['status' => AccountingPeriodStatus::CLOSED->value()]);

        $invoice = $this->postInvoiceFromOrder($order);

        $this->assertSame(SalesInvoiceStatus::POSTED, $invoice->status);
        $this->assertSame(-80.0, $this->accountBalance($this->revenueAccount()));
    }

    // ------------------------------------------------------------------ I5

    public function test_receivables_aging_reconciles_to_the_customer_ledger(): void
    {
        $product = $this->stockedProduct(10, 5);
        $this->postManualInvoice([['product_id' => $product->id, 'quantity' => 6, 'unit_price' => 20]]);
        $customerAccount = app(PartyAccounts::class)->customerAccountId($this->customer->id);

        // سند قبض غير مخصص 50، ورصيد افتتاحي بقيد يدوي 30.
        $vouchers = app(ReceiptVoucherService::class);
        $vouchers->post($vouchers->create([
            'client_id' => $this->customer->id,
            'account_id' => $this->accountByCode('1110'),
            'voucher_date' => now()->toDateString(),
            'currency_id' => $this->currencyId,
            'payment_method' => AccountingPaymentMethod::CASH->value(),
            'amount' => 50,
        ]));
        $journal = app(JournalEntryService::class);
        $journal->post($journal->createDraft(['entry_date' => now()->toDateString(), 'description' => 'رصيد افتتاحي'], [
            ['account_id' => $customerAccount, 'currency_id' => $this->currencyId, 'debit' => 30, 'credit' => 0],
            ['account_id' => $this->mappedAccount(InventoryAccounts::OPENING_KEY), 'currency_id' => $this->currencyId, 'debit' => 0, 'credit' => 30],
        ]));

        $aging = app(AccountingReportService::class)->aging('receivable');
        $row = $aging['rows']->firstWhere(fn (array $row) => (int) $row['client']?->id === $this->customer->id);

        $this->assertSame(100.0, $this->accountBalance($customerAccount));
        $this->assertSame(100.0, (float) $aging['totals']['total']);
        $this->assertSame(120.0, (float) $row['current']);
        $this->assertSame(-20.0, (float) $row['other']);
        $this->assertSame(100.0, (float) $row['total']);
    }

    // -------------------------------------------------------------- I7 / GL

    public function test_a_stale_delivery_note_cannot_be_changed_after_posting(): void
    {
        $product = $this->stockedProduct(10, 5);
        $order = $this->salesOrder([[$product, 4]]);
        $item = $order->items->first();
        $service = app(DeliveryNoteService::class);
        $stale = $service->create(['sales_order_id' => $order->id, 'items' => [['sales_order_item_id' => $item->id, 'quantity' => 2]]]);

        $service->post(DeliveryNote::query()->findOrFail($stale->id));

        $this->assertRefused(fn () => $service->update($stale, ['items' => [['sales_order_item_id' => $item->id, 'quantity' => 4]]]), __('Only draft documents can be updated.'));
        $this->assertRefused(fn () => $service->delete($stale), __('Only draft documents can be deleted.'));
        $this->assertSame(2.0, (float) DeliveryNote::query()->findOrFail($stale->id)->total_quantity);
        $this->assertSame(8.0, $this->pieces($product));
    }

    public function test_a_stale_invoice_or_return_cannot_be_deleted_after_posting(): void
    {
        $product = $this->stockedProduct(10, 5);
        $service = app(SalesInvoiceService::class);
        $stale = $service->create($this->invoiceData(['items' => [['product_id' => $product->id, 'quantity' => 2, 'unit_price' => 20]]]))->load('journalEntry');

        $invoice = $service->post(SalesInvoice::query()->findOrFail($stale->id));

        $this->assertRefused(fn () => $service->delete($stale), __('Only draft sales invoices can be deleted.'));
        $this->assertRefused(fn () => $service->update($stale, $this->invoiceData(['items' => [['product_id' => $product->id, 'quantity' => 9, 'unit_price' => 20]]])), __('Only draft sales invoices can be updated.'));
        $this->assertSame(JournalEntryStatus::POSTED, JournalEntry::query()->findOrFail($invoice->journal_entry_id)->status);
        $this->assertSame(40.0, $this->accountBalance(app(PartyAccounts::class)->customerAccountId($this->customer->id)));

        $returns = app(SalesReturnService::class);
        $staleReturn = $returns->create(['sales_invoice_id' => $invoice->id, 'items' => [['sales_invoice_item_id' => $invoice->items->first()->id, 'quantity' => 1]]])->load('journalEntry');
        $returns->post(SalesReturn::query()->findOrFail($staleReturn->id));

        $this->assertRefused(fn () => $returns->delete($staleReturn), __('Only draft sales returns can be deleted.'));
        $this->assertRefused(fn () => $returns->update($staleReturn, ['items' => [['sales_invoice_item_id' => $invoice->items->first()->id, 'quantity' => 2]]]), __('Only draft sales returns can be updated.'));
        $this->assertSame(20.0, $this->accountBalance(app(PartyAccounts::class)->customerAccountId($this->customer->id)));
    }

    public function test_a_stale_sales_order_cannot_be_deleted_or_edited_after_it_moves_on(): void
    {
        $product = $this->stockedProduct(10, 5);
        $service = app(SalesOrderService::class);
        $stale = $service->create($this->orderData([['product_id' => $product->id, 'quantity' => 2, 'unit_price' => 20]]));

        $service->confirm(SalesOrder::query()->findOrFail($stale->id));
        $this->assertRefused(fn () => $service->delete($stale), __('Only draft sales orders can be deleted.'));

        app(SalesInvoiceService::class)->createFromOrder(SalesOrder::query()->findOrFail($stale->id));
        $this->assertRefused(fn () => $service->update($stale, $this->orderData([['product_id' => $product->id, 'quantity' => 9, 'unit_price' => 20]])), __('Only editable sales orders can be updated.'));

        $this->assertNotNull(SalesOrder::query()->find($stale->id));
        $this->assertSame(2.0, (float) SalesOrder::query()->findOrFail($stale->id)->items()->sole()->quantity);
    }

    // ------------------------------------------------------------- M2 / M3

    public function test_cancelling_a_delivery_note_reverses_stock_and_journal_on_one_date(): void
    {
        $lastMonth = $this->openPeriodOf(now()->startOfMonth()->subDays(3));
        $product = $this->stockedProduct(10, 5, $lastMonth);
        $order = $this->salesOrder([[$product, 4]]);
        $note = $this->postNote($order, [$order->items->first()->id => 4], $lastMonth);

        app(DeliveryNoteService::class)->cancel($note);

        $reversal = StockMovement::query()->where('sourceable_type', $note->getMorphClass())->where('sourceable_id', $note->id)->where('type', StockMovementType::REVERSAL->value)->sole();
        $entry = JournalEntry::query()->where('reversal_of_entry_id', $note->refresh()->journal_entry_id)->sole();
        $this->assertSame($lastMonth, $reversal->movement_date->toDateString());
        $this->assertSame($lastMonth, $entry->entry_date->toDateString());
    }

    public function test_deleting_a_draft_invoice_returns_a_confirmed_order_to_confirmed(): void
    {
        $order = $this->salesOrder([[$this->stockedProduct(10, 5), 2]]);
        $invoice = app(SalesInvoiceService::class)->createFromOrder($order);
        $this->assertSame(SalesOrderStatus::INVOICED, $order->refresh()->status);

        app(SalesInvoiceService::class)->delete($invoice);

        $this->assertSame(SalesOrderStatus::CONFIRMED, $order->refresh()->status);
    }

    // ------------------------------------------------------------- helpers

    private function assertRefused(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail('Expected the action to be refused: '.$message);
        } catch (DomainException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }
    }

    private function product(): Product
    {
        $product = new Product([
            'slug' => 'scc-'.Str::random(8),
            'sku' => 'SKU-'.Str::random(8),
            'barcode' => 'SC-'.Str::random(5),
            'base_price' => 10,
            'pricing_type' => 'simple',
        ]);
        $product->save();
        $product->translateOrNew('ar')->name = 'مسكة '.$product->barcode;
        $product->save();

        return $product;
    }

    private function stockedProduct(float $quantity, float $unitCost, ?string $date = null): Product
    {
        $product = $this->product();
        $this->stock($product, $quantity, $unitCost, $date);

        return $product;
    }

    private function stock(Product $product, float $quantity, float $unitCost, ?string $date = null): void
    {
        $service = app(StockAdjustmentService::class);
        $service->post($service->create(array_filter([
            'type' => 'opening',
            'warehouse_id' => $this->warehouse->id,
            'adjustment_date' => $date,
            'items' => [['product_id' => $product->id, 'quantity' => $quantity, 'unit_cost' => $unitCost]],
        ])));
    }

    /**
     * @param  array<int, array{0: Product, 1: float}>  $lines  بسعر 20 للوحدة
     */
    private function salesOrder(array $lines, SalesOrderStatus $status = SalesOrderStatus::CONFIRMED): SalesOrder
    {
        $total = array_sum(array_map(fn (array $line) => $line[1] * 20, $lines));
        $order = SalesOrder::create([
            'reference_no' => 'SO-'.Str::random(6),
            'client_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'order_date' => now()->toDateString(),
            'currency_id' => $this->currencyId,
            'exchange_rate' => 1,
            'sub_total' => $total,
            'total_amount' => $total,
            'status' => $status->value(),
        ]);

        foreach ($lines as [$product, $quantity]) {
            $order->items()->create(['product_id' => $product->id, 'description' => $product->name, 'quantity' => $quantity, 'unit_price' => 20, 'line_total' => $quantity * 20]);
        }

        return $order->refresh()->load('items');
    }

    private function groupOrder($group, Product $piece, int $count, float $actual): SalesOrder
    {
        $order = $this->salesOrder([]);
        $weight = round($count * 6.5 * 1.25, 4);
        $line = $order->items()->create(['product_id' => null, 'category_finish_id' => $group->id, 'description' => 'الوبين — أبيض', 'quantity' => 1, 'unit_price' => 20, 'total_weight' => $weight, 'actual_weight' => $actual, 'line_total' => $actual * 20]);
        $line->pieces()->create(['product_id' => $piece->id, 'description' => $piece->name, 'piece_count' => $count, 'piece_length' => 6.5, 'weight_per_meter' => 1.25, 'total_weight' => $weight, 'sort_order' => 0]);
        $order->update(['sub_total' => $actual * 20, 'total_amount' => $actual * 20]);

        return $order->refresh()->load('items.pieces');
    }

    /**
     * @param  array<int, float>  $quantities  سطر الطلبية => الكمية
     */
    private function postNote(SalesOrder $order, array $quantities, ?string $date = null): DeliveryNote
    {
        $service = app(DeliveryNoteService::class);

        return $service->post($service->create([
            'sales_order_id' => $order->id,
            'delivery_date' => $date ?? now()->toDateString(),
            'items' => array_map(fn ($id, $quantity) => ['sales_order_item_id' => $id, 'quantity' => $quantity], array_keys($quantities), $quantities),
        ]));
    }

    private function postInvoiceFromOrder(SalesOrder $order): SalesInvoice
    {
        $service = app(SalesInvoiceService::class);

        return $service->post($service->createFromOrder($order));
    }

    private function postManualInvoice(array $items): SalesInvoice
    {
        $service = app(SalesInvoiceService::class);

        return $service->post($service->create($this->invoiceData(['items' => $items])));
    }

    /**
     * @param  array<int, float>  $quantities  سطر الفاتورة => الكمية
     */
    private function postReturn(SalesInvoice $invoice, array $quantities): SalesReturn
    {
        $service = app(SalesReturnService::class);

        return $service->post($service->create([
            'sales_invoice_id' => $invoice->id,
            'return_date' => now()->toDateString(),
            'warehouse_id' => $this->warehouse->id,
            'items' => array_map(fn ($id, $quantity) => ['sales_invoice_item_id' => $id, 'quantity' => $quantity], array_keys($quantities), $quantities),
        ]));
    }

    private function returnUnitCost(SalesReturn $return): float
    {
        return (float) StockMovement::query()->where('sourceable_type', $return->getMorphClass())->where('sourceable_id', $return->id)->sole()->unit_cost;
    }

    private function invoiceData(array $extra = []): array
    {
        return array_merge([
            'client_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'invoice_date' => now()->toDateString(),
            'currency_id' => $this->currencyId,
            'items' => [],
        ], $extra);
    }

    private function orderData(array $items, array $extra = []): array
    {
        return array_merge([
            'client_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id,
            'order_date' => now()->toDateString(),
            'currency_id' => $this->currencyId,
            'items' => $items,
        ], $extra);
    }

    private function orderLine($item, ?float $quantity = null, ?int $productId = null): array
    {
        return ['id' => $item->id, 'product_id' => $productId ?? $item->product_id, 'quantity' => $quantity ?? (float) $item->quantity, 'unit_price' => 20];
    }

    /**
     * فترة مفتوحة (وسنتها) تحتوي التاريخ؛ يعيد التاريخ نصاً.
     */
    private function openPeriodOf(Carbon $date): string
    {
        $year = FiscalYear::query()->where('starts_at', '<=', $date->toDateString())->where('ends_at', '>=', $date->toDateString())->first()
            ?? FiscalYear::create([
                'name' => 'FY '.$date->year,
                'starts_at' => $date->copy()->startOfYear()->toDateString(),
                'ends_at' => $date->copy()->endOfYear()->toDateString(),
                'status' => AccountingPeriodStatus::OPEN->value(),
            ]);

        if (! AccountingPeriod::query()->containsDate($date->toDateString())->exists()) {
            AccountingPeriod::create([
                'fiscal_year_id' => $year->id,
                'name' => $date->format('F Y'),
                'starts_at' => $date->copy()->startOfMonth()->toDateString(),
                'ends_at' => $date->copy()->endOfMonth()->toDateString(),
                'status' => AccountingPeriodStatus::OPEN->value(),
            ]);
        }

        return $date->toDateString();
    }

    private function accountByCode(string $code): int
    {
        app(InventoryAccounts::class)->ensureDefaults();

        return (int) Account::query()->where('code', $code)->value('id');
    }

    private function revenueAccount(): int
    {
        return $this->accountByCode('4100');
    }
}
