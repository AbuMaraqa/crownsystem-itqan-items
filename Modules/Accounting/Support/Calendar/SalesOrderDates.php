<?php

namespace Modules\Accounting\Support\Calendar;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Accounting\Entities\SalesOrder;
use Modules\Accounting\Enums\SalesOrderStatus;
use Modules\Core\Entities\User;
use Modules\Core\Support\ModelDateSource;

/** طلبيات البيع غير الملغاة: موعد جاهزيتها للفوترة وتاريخ التسليم المتوقع. */
class SalesOrderDates extends ModelDateSource
{
    public function title(): string
    {
        return 'Sales Orders';
    }

    public function permission(): string
    {
        return 'Sales Order View List';
    }

    public function types(): array
    {
        return [
            'sales_order_ready' => ['label' => __('Sales order ready to invoice'), 'color' => '#16a34a', 'tint' => '#f0fdf4'],
            'sales_order_delivery' => ['label' => __('Sales order delivery'), 'color' => '#0d9488', 'tint' => '#f0fdfa'],
        ];
    }

    protected function model(): string
    {
        return SalesOrder::class;
    }

    protected function columns(): array
    {
        return ['sales_order_ready' => 'ready_by_date', 'sales_order_delivery' => 'expected_delivery_date'];
    }

    protected function query(): Builder
    {
        return parent::query()->where('status', '!=', SalesOrderStatus::CANCELLED->value);
    }

    protected function url(Model $record, User $user): ?string
    {
        return $this->documentUrl($user, 'accounting.sales-orders.edit', 'Sales Order Update', $record, 'accounting.sales-orders.index');
    }
}
