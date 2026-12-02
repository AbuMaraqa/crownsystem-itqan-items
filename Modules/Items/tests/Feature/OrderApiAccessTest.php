<?php

namespace Modules\Items\tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Entities\User;
use Modules\Items\Entities\Order;
use Modules\Items\Enums\OrderStatus;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * واجهة طلبات المتجر البرمجية (التطبيق): الزبون يرى ويزامن طلباته فقط، ولا يغيّر حالة اي طلب؛
 * صاحب «Order View List» يرى الكل، وصاحب «Order Update» يغيّر الحالة.
 */
class OrderApiAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $customerA;

    private User $customerB;

    private Order $orderA;

    private Order $orderB;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Permission::findOrCreate('Order View List', 'web');
        Permission::findOrCreate('Order Update', 'web');

        $this->customerA = User::factory()->create();
        $this->customerB = User::factory()->create();
        $this->orderA = $this->order($this->customerA);
        $this->orderB = $this->order($this->customerB);
    }

    private function order(User $customer): Order
    {
        return Order::query()->create([
            'user_id' => $customer->id,
            'order_number' => 'ORD-'.Str::random(10),
            'sub_total' => 10,
            'total' => 10,
            'status' => OrderStatus::PENDING,
            'delivery_address' => 'الخليل',
            'contact_phone' => '0599000000',
            'created_by' => $customer->id,
        ]);
    }

    private function staff(array $permissions): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo($permissions);

        return $user;
    }

    /**
     * @return list<int>
     */
    private function ids(array $rows): array
    {
        return collect($rows)->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
    }

    public function test_a_customer_lists_only_their_own_orders(): void
    {
        Sanctum::actingAs($this->customerA);

        $response = $this->getJson('/api/v1/items/orders')->assertOk();
        $this->assertSame([$this->orderA->id], $this->ids($response->json('data')));

        // التصفية بزبون آخر لا تكشف طلباته.
        $response = $this->getJson('/api/v1/items/orders?filter[user_id]='.$this->customerB->id)->assertOk();
        $this->assertSame([], $this->ids($response->json('data')));
    }

    public function test_a_customer_cannot_open_another_customers_order(): void
    {
        Sanctum::actingAs($this->customerA);

        $this->getJson('/api/v1/items/orders/'.$this->orderA->id)->assertOk()->assertJsonPath('data.id', $this->orderA->id);
        $this->getJson('/api/v1/items/orders/'.$this->orderB->id)->assertForbidden();
    }

    public function test_a_customer_syncs_only_their_own_orders(): void
    {
        Sanctum::actingAs($this->customerA);

        $response = $this->getJson('/api/v1/items/sync/orders')->assertOk();
        $this->assertSame([$this->orderA->id], $this->ids($response->json('data')));
    }

    public function test_a_customer_cannot_change_any_order_status(): void
    {
        Sanctum::actingAs($this->customerA);

        $this->patchJson('/api/v1/items/orders/'.$this->orderB->id.'/status', ['status' => OrderStatus::CONFIRMED->value])->assertForbidden();
        // ولا حالة طلبه هو (الالغاء من التطبيق غير موجود في هذه الواجهة).
        $this->patchJson('/api/v1/items/orders/'.$this->orderA->id.'/status', ['status' => OrderStatus::CANCELLED->value])->assertForbidden();

        $this->assertSame(OrderStatus::PENDING, $this->orderA->refresh()->status);
        $this->assertSame(OrderStatus::PENDING, $this->orderB->refresh()->status);
    }

    public function test_staff_with_the_list_permission_see_and_sync_every_order(): void
    {
        Sanctum::actingAs($this->staff(['Order View List']));

        $all = [$this->orderA->id, $this->orderB->id];
        $this->assertSame($all, $this->ids($this->getJson('/api/v1/items/orders')->assertOk()->json('data')));
        $this->assertSame($all, $this->ids($this->getJson('/api/v1/items/sync/orders')->assertOk()->json('data')));
        $this->getJson('/api/v1/items/orders/'.$this->orderB->id)->assertOk()->assertJsonPath('data.id', $this->orderB->id);

        // الرؤية وحدها لا تغيّر الحالة.
        $this->patchJson('/api/v1/items/orders/'.$this->orderB->id.'/status', ['status' => OrderStatus::CONFIRMED->value])->assertForbidden();
    }

    public function test_staff_with_the_update_permission_change_the_status(): void
    {
        Sanctum::actingAs($this->staff(['Order Update']));

        $this->patchJson('/api/v1/items/orders/'.$this->orderB->id.'/status', ['status' => OrderStatus::CONFIRMED->value])->assertOk();
        $this->assertSame(OrderStatus::CONFIRMED, $this->orderB->refresh()->status);

        // قواعد الانتقال باقية.
        $this->patchJson('/api/v1/items/orders/'.$this->orderB->id.'/status', ['status' => OrderStatus::DELIVERED->value])->assertUnprocessable();
    }
}
