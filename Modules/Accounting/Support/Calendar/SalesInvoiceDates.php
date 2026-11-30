<?php

namespace Modules\Accounting\Support\Calendar;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Accounting\Entities\SalesInvoice;
use Modules\Accounting\Enums\SalesInvoiceStatus;
use Modules\Core\Entities\User;
use Modules\Core\Support\ModelDateSource;

/** فواتير البيع المرحّلة: تاريخ استحقاقها على العميل. */
class SalesInvoiceDates extends ModelDateSource
{
    public function title(): string
    {
        return 'Sales Invoices';
    }

    public function permission(): string
    {
        return 'Sales Invoice View List';
    }

    public function types(): array
    {
        return [
            'sales_invoice_due' => ['label' => __('Sales invoice due'), 'color' => '#65a30d', 'tint' => '#f7fee7'],
        ];
    }

    protected function model(): string
    {
        return SalesInvoice::class;
    }

    protected function columns(): array
    {
        return ['sales_invoice_due' => 'due_date'];
    }

    protected function query(): Builder
    {
        return parent::query()->where('status', SalesInvoiceStatus::POSTED->value);
    }

    protected function url(Model $record, User $user): ?string
    {
        return $this->documentUrl($user, 'accounting.sales-invoices.edit', 'Sales Invoice View List', $record);
    }
}
