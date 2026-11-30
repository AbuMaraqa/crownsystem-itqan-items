<?php

namespace Modules\Accounting\Support\Calendar;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Accounting\Entities\ProductionOrder;
use Modules\Accounting\Enums\ProductionOrderStatus;
use Modules\Core\Entities\User;
use Modules\Core\Support\ModelDateSource;

/** اوامر الانتاج غير الملغاة: تاريخ التسليم المطلوب. */
class ProductionOrderDates extends ModelDateSource
{
    public function title(): string
    {
        return 'Production Orders';
    }

    public function permission(): string
    {
        return 'Production Order View List';
    }

    public function types(): array
    {
        return [
            'production_order_due' => ['label' => __('Production due'), 'color' => '#c026d3', 'tint' => '#fdf4ff'],
        ];
    }

    protected function model(): string
    {
        return ProductionOrder::class;
    }

    protected function columns(): array
    {
        return ['production_order_due' => 'due_date'];
    }

    protected function query(): Builder
    {
        return parent::query()->where('status', '!=', ProductionOrderStatus::CANCELLED->value);
    }

    protected function url(Model $record, User $user): ?string
    {
        return $this->documentUrl($user, 'accounting.production-orders.edit', 'Production Order Update', $record, 'accounting.production-orders.index');
    }
}
