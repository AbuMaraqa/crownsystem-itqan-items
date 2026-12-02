<?php

namespace Modules\Accounting\tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Accounting\Entities\SalesOrder;
use Modules\Accounting\Enums\SalesOrderStatus;
use Modules\Accounting\tests\Feature\Concerns\SalesDocumentFixtures;
use Tests\TestCase;

/**
 * مرفقات طلبية البيع (HasAttachments و ValidatesAttachments): صور وملفات تُرفع مع النموذج كما
 * ترسله الصفحة (form_json بجانب الملفات)، تُعرض وتُحذف وتُرتب، وترفض الانواع غير المسموحة.
 */
class SalesOrderAttachmentsTest extends TestCase
{
    use RefreshDatabase;
    use SalesDocumentFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpSalesDocuments();
        Storage::fake('accounting');
    }

    public function test_images_and_files_are_saved_with_a_new_order(): void
    {
        $this->post(route('accounting.sales-orders.store'), $this->multipart($this->orderData([$this->weightLine(2, 20)]), [
            UploadedFile::fake()->image('صورة الموقع.JPG'),
            UploadedFile::fake()->create('مخطط المشروع.pdf', 30, 'application/pdf'),
            UploadedFile::fake()->create('plan.dwg', 30),
        ]))->assertSessionHasNoErrors()->assertSessionHas('success');

        $order = SalesOrder::query()->latest('id')->with('items')->firstOrFail();

        $this->assertCount(1, $order->items);
        $this->assertNull($order->expected_delivery_date);
        $this->assertCount(3, $order->getMedia('attachments'));
        $order->getMedia('attachments')->each(fn ($media) => Storage::disk('accounting')->assertExists($media->getPathRelativeToRoot()));

        $this->get(route('accounting.sales-orders.edit', $order->id))
            ->assertInertia(fn (Assert $page) => $page
                ->has('attachments', 3)
                ->where('attachments.0.name', 'صورة الموقع')
                ->where('attachments.0.is_image', true)
                ->where('attachments.1.name', 'مخطط المشروع')
                ->where('attachments.1.extension', 'pdf')
                ->where('attachments.1.is_image', false));
    }

    public function test_attachments_are_removed_reordered_and_added_on_update(): void
    {
        $order = $this->orderWithFiles('a.pdf', 'b.pdf', 'c.pdf');
        [$a, $b, $c] = $order->getMedia('attachments')->all();
        $form = $this->props($this->get(route('accounting.sales-orders.edit', $order->id)))['order'];

        $this->put(route('accounting.sales-orders.update', $order->id), [...$form, 'attachment_order' => [$c->id, $a->id, $b->id], 'removed_attachments' => [$b->id]])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame(['c', 'a'], $order->fresh()->getMedia('attachments')->pluck('name')->all());
        Storage::disk('accounting')->assertMissing($b->getPathRelativeToRoot());

        $this->post(route('accounting.sales-orders.update', $order->id), [...$this->multipart($form, [UploadedFile::fake()->create('d.xlsx', 5)]), '_method' => 'put'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame(['c', 'a', 'd'], $order->fresh()->getMedia('attachments')->pluck('name')->all());
    }

    public function test_another_orders_attachment_is_not_removed(): void
    {
        $other = $this->orderWithFiles('other.pdf');
        $order = $this->orderWithFiles('mine.pdf');
        $form = $this->props($this->get(route('accounting.sales-orders.edit', $order->id)))['order'];

        $this->put(route('accounting.sales-orders.update', $order->id), [...$form, 'removed_attachments' => [$other->getMedia('attachments')->first()->id]])
            ->assertSessionHas('success');

        $this->assertCount(1, $other->fresh()->getMedia('attachments'));
    }

    public function test_an_unsafe_or_large_file_is_refused_by_name(): void
    {
        $count = SalesOrder::query()->count();
        $files = fn (UploadedFile $file): array => $this->multipart($this->orderData([$this->weightLine(2, 20)]), [$file]);

        foreach (['page.html', 'shell.php', 'logo.svg', 'setup.exe'] as $name) {
            $this->post(route('accounting.sales-orders.store'), $files(UploadedFile::fake()->create($name, 1)))->assertSessionHasErrors('attachments.0');
            $this->assertStringContainsString($name, session('errors')->first('attachments.0'));
        }

        $this->post(route('accounting.sales-orders.store'), $files(UploadedFile::fake()->create('big.pdf', 20481)))->assertSessionHasErrors('attachments.0');
        $this->assertSame($count, SalesOrder::query()->count());
    }

    public function test_confirming_saves_the_chosen_files_first(): void
    {
        $order = $this->draftOrder();
        $form = $this->props($this->get(route('accounting.sales-orders.edit', $order->id)))['order'];
        $form['notes'] = 'مع مرفق';

        $this->post(route('accounting.sales-orders.confirm', $order->id), $this->multipart($form, [UploadedFile::fake()->create('signed.pdf', 5)]))->assertSessionHas('success');

        $order = $order->fresh();
        $this->assertSame(SalesOrderStatus::CONFIRMED, $order->status);
        $this->assertSame('مع مرفق', $order->notes);
        $this->assertCount(1, $order->getMedia('attachments'));
    }

    public function test_a_refused_action_keeps_the_removed_file(): void
    {
        $order = $this->orderWithFiles('keep.pdf');
        $media = $order->getMedia('attachments')->first();
        $form = $this->props($this->get(route('accounting.sales-orders.edit', $order->id)))['order'];
        $form['items'] = [];

        // طلبية بلا بنود لا تُؤكد: الحفظ وحذف المرفق يتراجعان معها.
        $this->post(route('accounting.sales-orders.confirm', $order->id), [...$form, 'removed_attachments' => [$media->id]])->assertSessionHas('error');

        $this->assertCount(1, $order->fresh()->getMedia('attachments'));
        Storage::disk('accounting')->assertExists($media->getPathRelativeToRoot());
    }

    /**
     * كما ترسله submitWithAttachments في الصفحة.
     *
     * @param  array<string, mixed>  $form
     * @param  list<UploadedFile>  $files
     * @return array<string, mixed>
     */
    private function multipart(array $form, array $files): array
    {
        return ['form_json' => json_encode($form), 'attachments' => $files];
    }

    private function orderWithFiles(string ...$names): SalesOrder
    {
        $order = $this->draftOrder();
        $order->syncAttachments(['files' => array_map(fn (string $name) => UploadedFile::fake()->create($name, 5), $names)]);

        return $order->fresh();
    }
}
