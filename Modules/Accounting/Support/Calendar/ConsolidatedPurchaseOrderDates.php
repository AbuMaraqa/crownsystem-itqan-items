<?php

namespace Modules\Accounting\Support\Calendar;

use Carbon\CarbonInterface;
use Modules\Accounting\Support\ConsolidatedPurchaseOrderCalendar;
use Modules\Core\Entities\User;
use Modules\Core\Interfaces\CalendarSource;

/** كل تواريخ طلبيات الشراء التجميعية (ConsolidatedPurchaseOrderCalendar) في تقويم النظام. */
class ConsolidatedPurchaseOrderDates implements CalendarSource
{
    public function title(): string
    {
        return 'Consolidated Purchase Orders';
    }

    public function permission(): string
    {
        return 'Consolidated Purchase Order View List';
    }

    public function types(): array
    {
        return ConsolidatedPurchaseOrderCalendar::types();
    }

    public function events(CarbonInterface $from, CarbonInterface $to, User $user): iterable
    {
        foreach (ConsolidatedPurchaseOrderCalendar::eventsBetween($from, $to) as $date => $dayEvents) {
            foreach ($dayEvents as $event) {
                yield [
                    'type' => $event['type'],
                    'date' => $date,
                    'reference' => $event['reference'],
                    'party' => $event['client'],
                    'url' => $event['url'],
                ];
            }
        }
    }
}
