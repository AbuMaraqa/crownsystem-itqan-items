<?php

namespace Modules\Core\Support;

use InvalidArgumentException;

/**
 * سجل واحد لأنواع المستندات المرقّمة: المفتاح (رمز العدّاد في reference_sequences)، الاسم
 * (مفتاح ترجمة انجليزي)، البادئة الافتراضية، جدول الرقم وعموده (لتخطّي رقم قديم محجوز)،
 * هل للمستند فرع، وصلاحية انشائه (لمعاينة الرقم). الرقم نفسه من ReferenceNumberService فقط،
 * وإعداداته (البادئة والخانات والتصفير والعدّاد لكل فرع) من صفحة «إعدادات الترقيم».
 */
class DocumentTypes
{
    /**
     * @var array<string, array{label: string, prefix: string, module: string, table: string, column: string, branch: bool, permission: string|null}>
     */
    public const TYPES = [
        'sales_quotation' => ['label' => 'Sales Quotation', 'prefix' => 'SQUO', 'module' => 'accounting', 'table' => 'sales_quotations', 'column' => 'reference_no', 'branch' => true, 'permission' => 'Sales Quotation Create'],
        'sales_order' => ['label' => 'Sales Order', 'prefix' => 'SORD', 'module' => 'accounting', 'table' => 'sales_orders', 'column' => 'reference_no', 'branch' => true, 'permission' => 'Sales Order Create'],
        'sales_invoice' => ['label' => 'Sales Invoice', 'prefix' => 'SINV', 'module' => 'accounting', 'table' => 'sales_invoices', 'column' => 'reference_no', 'branch' => true, 'permission' => 'Sales Invoice Create'],
        'sales_return' => ['label' => 'Sales Return', 'prefix' => 'SRET', 'module' => 'accounting', 'table' => 'sales_returns', 'column' => 'reference_no', 'branch' => true, 'permission' => 'Sales Return Create'],
        'purchase_quotation' => ['label' => 'Purchase Quotation', 'prefix' => 'PQUO', 'module' => 'accounting', 'table' => 'purchase_quotations', 'column' => 'reference_no', 'branch' => true, 'permission' => 'Purchase Quotation Create'],
        'purchase_order' => ['label' => 'Purchase Order', 'prefix' => 'PORD', 'module' => 'accounting', 'table' => 'purchase_orders', 'column' => 'reference_no', 'branch' => true, 'permission' => 'Purchase Order Create'],
        'consolidated_purchase_order' => ['label' => 'Consolidated Purchase Order', 'prefix' => 'CPORD', 'module' => 'accounting', 'table' => 'consolidated_purchase_orders', 'column' => 'reference_no', 'branch' => true, 'permission' => 'Consolidated Purchase Order Create'],
        'purchase_invoice' => ['label' => 'Purchase Invoice', 'prefix' => 'PINV', 'module' => 'accounting', 'table' => 'purchase_invoices', 'column' => 'reference_no', 'branch' => true, 'permission' => 'Purchase Invoice Create'],
        'purchase_return' => ['label' => 'Purchase Return', 'prefix' => 'PRET', 'module' => 'accounting', 'table' => 'purchase_returns', 'column' => 'reference_no', 'branch' => true, 'permission' => 'Purchase Return Create'],
        'receipt_voucher' => ['label' => 'Receipt Voucher', 'prefix' => 'RCT', 'module' => 'accounting', 'table' => 'receipt_vouchers', 'column' => 'reference_no', 'branch' => true, 'permission' => 'Receipt Voucher Create'],
        'payment_voucher' => ['label' => 'Payment Voucher', 'prefix' => 'PMT', 'module' => 'accounting', 'table' => 'payment_vouchers', 'column' => 'reference_no', 'branch' => true, 'permission' => 'Payment Voucher Create'],
        'goods_receipt' => ['label' => 'Goods Receipt', 'prefix' => 'GRN', 'module' => 'accounting', 'table' => 'goods_receipts', 'column' => 'reference_no', 'branch' => false, 'permission' => 'Goods Receipt Create'],
        'delivery_note' => ['label' => 'Delivery Note', 'prefix' => 'DN', 'module' => 'accounting', 'table' => 'delivery_notes', 'column' => 'reference_no', 'branch' => false, 'permission' => 'Delivery Note Create'],
        'stock_adjustment' => ['label' => 'Stock Adjustment', 'prefix' => 'ADJ', 'module' => 'accounting', 'table' => 'stock_adjustments', 'column' => 'reference_no', 'branch' => false, 'permission' => 'Stock Adjustment Create'],
        'stock_transfer' => ['label' => 'Stock Transfer', 'prefix' => 'TRF', 'module' => 'accounting', 'table' => 'stock_transfers', 'column' => 'reference_no', 'branch' => false, 'permission' => 'Stock Transfer Create'],
        'production_order' => ['label' => 'Production Order', 'prefix' => 'PROD', 'module' => 'accounting', 'table' => 'production_orders', 'column' => 'reference_no', 'branch' => true, 'permission' => 'Production Order Create'],
        'period_closing_voucher' => ['label' => 'Period Closing Voucher', 'prefix' => 'PCV', 'module' => 'accounting', 'table' => 'period_closing_vouchers', 'column' => 'reference_no', 'branch' => false, 'permission' => null],
        'journal_entry' => ['label' => 'Journal Entry', 'prefix' => 'JE', 'module' => 'accounting', 'table' => 'journal_entries', 'column' => 'entry_number', 'branch' => false, 'permission' => 'Journal Entry Create'],
        // طلبات المتجر: الرقم نص في الـ API (OrderResource، ومثاله في التوثيق «ORD-…»)، فالبادئة مقبولة.
        'store_order' => ['label' => 'Order', 'prefix' => 'ORD', 'module' => 'items', 'table' => 'orders', 'column' => 'order_number', 'branch' => false, 'permission' => 'Order Create'],
    ];

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::TYPES);
    }

    public static function exists(string $type): bool
    {
        return isset(self::TYPES[$type]);
    }

    /**
     * @return array{label: string, prefix: string, module: string, table: string, column: string, branch: bool, permission: string|null}
     */
    public static function get(string $type): array
    {
        return self::TYPES[$type] ?? throw new InvalidArgumentException("Unknown document type [{$type}].");
    }

    public static function label(string $type): string
    {
        return __(self::get($type)['label']);
    }

    public static function defaultPrefix(string $type): string
    {
        return self::get($type)['prefix'];
    }

    /**
     * جدول المستند وعمود رقمه، بالبادئة من اعدادات وحدته.
     *
     * @return array{0: string, 1: string}
     */
    public static function column(string $type): array
    {
        $entry = self::get($type);

        return [config($entry['module'].'.table_prefix').$entry['table'], $entry['column']];
    }

    /**
     * صلاحيات الانشاء لكل الانواع (لمسار معاينة الرقم المشترك).
     *
     * @return list<string>
     */
    public static function createPermissions(): array
    {
        return array_values(array_unique(array_filter(array_column(self::TYPES, 'permission'))));
    }
}
