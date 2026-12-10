<?php

namespace Modules\Accounting\Enums;

use Modules\Core\Contracts\HasColor;
use Modules\Core\Contracts\HasLabel;

/**
 * حساب نقدية او بنك: وحده يقبله سند القبض والصرف، والبنك وحده يُحصَّل اليه الشيك.
 */
enum CashAccountKind: int implements HasColor, HasLabel
{
    case CASH = 1;
    case BANK = 2;

    public function getLabel(): string
    {
        return match ($this) {
            self::CASH => __('Cash account'),
            self::BANK => __('Bank account'),
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::CASH => 'success',
            self::BANK => 'info',
        };
    }

    /**
     * @return array<int, string>
     */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $case) => [$case->value => $case->getLabel()])
            ->all();
    }
}
