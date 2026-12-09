<?php

namespace Modules\Core\tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use InvalidArgumentException;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Modules\Core\Entities\ReferenceNumberFormat;
use Modules\Core\Entities\User;
use Modules\Core\Services\ReferenceNumberService;
use Modules\Core\Support\DocumentTypes;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * ترقيم المستندات الموحّد: مولّد واحد (ReferenceNumberService)، سجل انواع واحد (DocumentTypes)،
 * وصفحة «إعدادات الترقيم». الافتراضي البادئة-السنة-التسلسل ويعود العدّاد كل سنة حسب تاريخ المستند.
 */
class ReferenceNumberTest extends TestCase
{
    use RefreshDatabase;

    private ReferenceNumberService $numbers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->numbers = app(ReferenceNumberService::class);
        $this->withoutVite();
        $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class]);
    }

    public function test_the_default_is_prefix_year_sequence_and_resets_every_year_by_the_document_date(): void
    {
        $this->assertSame('SINV-2026-00001', $this->numbers->generate('sales_invoice', '2026-03-10'));
        $this->assertSame('SINV-2026-00002', $this->numbers->generate('sales_invoice', '2026-12-31'));
        $this->assertSame('SINV-2027-00001', $this->numbers->generate('sales_invoice', '2027-01-01'));

        // المعاينة بالقاعدة نفسها وبتاريخ المستند.
        $this->assertSame('SINV-2026-00003', $this->numbers->preview('sales_invoice', '2026-06-01'));
        $this->assertSame('SINV-2027-00002', $this->numbers->preview('sales_invoice', '2027-06-01'));

        // كل نوع بعدّاده وبادئته من السجل.
        $this->assertSame('JE-2026-00001', $this->numbers->generate('journal_entry', '2026-03-10'));
        $this->assertSame('ORD-2026-00001', $this->numbers->generate('store_order', '2026-03-10'));
    }

    public function test_saved_settings_change_prefix_digits_reset_and_branch_counter(): void
    {
        ReferenceNumberFormat::create(['document_type' => 'receipt_voucher', 'prefix' => 'R', 'digits' => 4, 'reset' => 'monthly', 'per_branch' => false]);
        $this->assertSame('R-202603-0001', $this->numbers->generate('receipt_voucher', '2026-03-10'));
        $this->assertSame('R-202604-0001', $this->numbers->generate('receipt_voucher', '2026-04-01'));

        ReferenceNumberFormat::query()->where('document_type', 'receipt_voucher')->update(['reset' => 'never', 'prefix' => '']);
        $this->assertSame('0001', $this->numbers->generate('receipt_voucher', '2026-03-10'));
        $this->assertSame('0002', $this->numbers->generate('receipt_voucher', '2027-03-10'));

        ReferenceNumberFormat::create(['document_type' => 'sales_invoice', 'prefix' => 'SINV', 'digits' => 5, 'reset' => 'yearly', 'per_branch' => true]);
        $this->assertSame('SINV-B3-2026-00001', $this->numbers->generate('sales_invoice', '2026-03-10', ['branch_id' => 3]));
        $this->assertSame('SINV-B4-2026-00001', $this->numbers->generate('sales_invoice', '2026-03-10', ['branch_id' => 4]));
        $this->assertSame('SINV-B3-2026-00002', $this->numbers->generate('sales_invoice', '2026-03-10', ['branch_id' => 3]));
        // مستند بلا فرع: العدّاد العام.
        $this->assertSame('SINV-2026-00001', $this->numbers->generate('sales_invoice', '2026-03-10'));
        $this->assertSame('SINV-B3-2026-00003', $this->numbers->preview('sales_invoice', '2026-05-01', ['branch_id' => 3]));

        // مستند بلا فرع في السجل لا يأخذ عدّاد الفرع ولو حُفظ له.
        ReferenceNumberFormat::create(['document_type' => 'goods_receipt', 'prefix' => 'GRN', 'digits' => 5, 'reset' => 'yearly', 'per_branch' => true]);
        $this->assertSame('GRN-2026-00001', $this->numbers->generate('goods_receipt', '2026-03-10', ['branch_id' => 3]));
    }

    public function test_a_number_held_by_an_old_document_is_skipped(): void
    {
        [$table, $column] = DocumentTypes::column('store_order');
        DB::table($table)->insert([
            $column => 'ORD-2026-00001', 'sub_total' => 0, 'total' => 0, 'delivery_address' => '-', 'contact_phone' => '-',
            'created_by' => User::factory()->create()->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame('ORD-2026-00002', $this->numbers->generate('store_order', '2026-03-10'));
    }

    public function test_an_unknown_type_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->numbers->generate('no_such_document');
    }

    public function test_the_settings_page_lists_every_type_and_saves(): void
    {
        $this->signIn(['Document Numbering View List', 'Document Numbering Update']);

        $this->get(route('settings.numbering'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Core/Settings/Numbering')
                ->has('types', count(DocumentTypes::keys()))
                ->where('types.0.type', 'sales_quotation')
                ->where('types.0.prefix', 'SQUO')
                ->where('types.0.digits', 5)
                ->where('types.0.reset', 'yearly')
                ->where('types.0.per_branch', false)
                ->where('types.0.example', 'SQUO-'.now()->format('Y').'-00001'));

        $rows = collect(DocumentTypes::keys())->map(fn (string $type): array => [
            'type' => $type, 'prefix' => DocumentTypes::defaultPrefix($type), 'digits' => 5, 'reset' => 'yearly', 'per_branch' => false,
        ])->all();
        $rows[2] = ['type' => 'sales_invoice', 'prefix' => 'INV', 'digits' => 6, 'reset' => 'monthly', 'per_branch' => true];

        $this->put(route('settings.numbering.update'), ['types' => $rows])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertSame('INV-B2-202603-000001', $this->numbers->generate('sales_invoice', '2026-03-10', ['branch_id' => 2]));
        $this->assertSame(count($rows), ReferenceNumberFormat::query()->count());
    }

    public function test_the_settings_page_validates_and_needs_its_permissions(): void
    {
        $this->signIn(['Document Numbering View List', 'Document Numbering Update']);

        $rows = collect(DocumentTypes::keys())->map(fn (string $type): array => [
            'type' => $type, 'prefix' => DocumentTypes::defaultPrefix($type), 'digits' => 5, 'reset' => 'yearly', 'per_branch' => false,
        ])->all();

        $bad = $rows;
        $bad[0]['prefix'] = 'S Q';
        $bad[1]['digits'] = 2;
        $bad[3]['reset'] = 'weekly';
        $bad[4]['prefix'] = 'SINV';
        $this->from(route('settings.numbering'))->put(route('settings.numbering.update'), ['types' => $bad])
            ->assertSessionHasErrors(['types.0.prefix', 'types.1.digits', 'types.3.reset', 'types.4.prefix']);
        $this->assertSame(0, ReferenceNumberFormat::query()->count());

        $this->signIn(['Document Numbering View List']);
        $this->put(route('settings.numbering.update'), ['types' => $rows])->assertForbidden();

        $this->signIn([]);
        $this->get(route('settings.numbering'))->assertForbidden();
    }

    public function test_the_preview_endpoint_follows_the_date_and_the_branch(): void
    {
        $this->signIn(['Sales Invoice Create']);
        ReferenceNumberFormat::create(['document_type' => 'sales_invoice', 'prefix' => 'SINV', 'digits' => 5, 'reset' => 'yearly', 'per_branch' => true]);

        $this->getJson(route('accounting.reference-numbers.preview', ['type' => 'sales_invoice', 'date' => '2027-02-01', 'branch_id' => 5]))
            ->assertOk()
            ->assertJsonPath('reference_no', 'SINV-B5-2027-00001');

        // نوع لا يملك المستخدم صلاحية انشائه مرفوض.
        $this->getJson(route('accounting.reference-numbers.preview', ['type' => 'purchase_invoice', 'date' => '2027-02-01']))->assertForbidden();
    }

    /**
     * @param  list<string>  $permissions
     */
    private function signIn(array $permissions): User
    {
        $user = User::factory()->create();

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        $this->actingAs($user);

        return $user;
    }
}
