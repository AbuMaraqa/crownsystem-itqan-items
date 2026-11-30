<?php

namespace Modules\Accounting\Support\Calendar;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Accounting\Entities\PurchaseInvoice;
use Modules\Accounting\Enums\PurchaseInvoiceStatus;
use Modules\Core\Entities\User;
use Modules\Core\Support\ModelDateSource;

/** فواتير الشراء المرحّلة: تاريخ استحقاقها للمورد. */
class PurchaseInvoiceDates extends ModelDateSource
{
    public function title(): string
    {
        return 'Purchase Invoices';
    }

    public function permission(): string
    {
        return 'Purchase Invoice View List';
    }

    public function types(): array
    {
        return [
            'purchase_invoice_due' => ['label' => __('Purchase invoice due'), 'color' => '#475569', 'tint' => '#f8fafc'],
        ];
    }

    protected function model(): string
    {
        return PurchaseInvoice::class;
    }

    protected function columns(): array
    {
        return ['purchase_invoice_due' => 'due_date'];
    }

    protected function query(): Builder
    {
        return parent::query()->where('status', PurchaseInvoiceStatus::POSTED->value);
    }

    protected function url(Model $record, User $user): ?string
    {
        return $this->documentUrl($user, 'accounting.purchase-invoices.edit', 'Purchase Invoice View List', $record);
    }
}
