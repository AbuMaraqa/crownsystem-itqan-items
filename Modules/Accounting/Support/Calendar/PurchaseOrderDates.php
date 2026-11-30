<?php

namespace Modules\Accounting\Support\Calendar;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Accounting\Entities\PurchaseOrder;
use Modules\Accounting\Enums\PurchaseOrderStatus;
use Modules\Core\Entities\User;
use Modules\Core\Support\ModelDateSource;

/** طلبيات الشراء غير الملغاة: تاريخ الاستلام المتوقع من المورد. */
class PurchaseOrderDates extends ModelDateSource
{
    public function title(): string
    {
        return 'Purchase Orders';
    }

    public function permission(): string
    {
        return 'Purchase Order View List';
    }

    public function types(): array
    {
        return [
            'purchase_order_delivery' => ['label' => __('Purchase order delivery'), 'color' => '#2563eb', 'tint' => '#eff6ff'],
        ];
    }

    protected function model(): string
    {
        return PurchaseOrder::class;
    }

    protected function columns(): array
    {
        return ['purchase_order_delivery' => 'expected_delivery_date'];
    }

    protected function query(): Builder
    {
        return parent::query()->where('status', '!=', PurchaseOrderStatus::CANCELLED->value);
    }

    protected function url(Model $record, User $user): ?string
    {
        return $this->documentUrl($user, 'accounting.purchase-orders.edit', 'Purchase Order View List', $record);
    }
}
