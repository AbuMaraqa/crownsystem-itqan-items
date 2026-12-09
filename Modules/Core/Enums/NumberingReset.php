<?php

namespace Modules\Core\Enums;

use Modules\Core\Contracts\HasLabel;

/**
 * متى يعود عدّاد ترقيم المستند الى 1، حسب تاريخ المستند: كل سنة (الافتراضي)، كل شهر، او لا يعود.
 * الفترة جزء من الرقم (2026 او 202612)، فلا يتكرر رقم بين فترتين.
 */
enum NumberingReset: string implements HasLabel
{
    case YEARLY = 'yearly';
    case MONTHLY = 'monthly';
    case NEVER = 'never';

    public function getLabel(): string
    {
        return match ($this) {
            self::YEARLY => __('Every year'),
            self::MONTHLY => __('Every month'),
            self::NEVER => __('Never restart'),
        };
    }

    /**
     * صيغة الفترة في الرقم ومفتاح العدّاد ('' = بلا فترة).
     */
    public function periodFormat(): string
    {
        return match ($this) {
            self::YEARLY => 'Y',
            self::MONTHLY => 'Ym',
            self::NEVER => '',
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $reset): array => ['value' => $reset->value, 'label' => $reset->getLabel()], self::cases());
    }
}
