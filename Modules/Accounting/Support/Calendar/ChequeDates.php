<?php

namespace Modules\Accounting\Support\Calendar;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;
use Modules\Accounting\Entities\Cheque;
use Modules\Accounting\Enums\ChequeDirection;
use Modules\Accounting\Enums\ChequeStatus;
use Modules\Core\Entities\User;
use Modules\Core\Support\ModelDateSource;

/** الشيكات قيد التحصيل في تاريخ استحقاقها، الواردة والصادرة كلٌّ بلونه. */
class ChequeDates extends ModelDateSource
{
    public function title(): string
    {
        return 'Cheques';
    }

    public function permission(): string
    {
        return 'Cheque View List';
    }

    public function types(): array
    {
        return [
            'cheque_incoming' => ['label' => __('Incoming cheque due'), 'color' => '#0891b2', 'tint' => '#ecfeff'],
            'cheque_outgoing' => ['label' => __('Outgoing cheque due'), 'color' => '#be123c', 'tint' => '#fff1f2'],
        ];
    }

    protected function model(): string
    {
        return Cheque::class;
    }

    /** عمود واحد، ونوع الحدث من اتجاه الشيك (events() ادناه). */
    protected function columns(): array
    {
        return ['cheque' => 'cheque_date'];
    }

    protected function query(): Builder
    {
        return parent::query()->where('status', ChequeStatus::UNDER_COLLECTION->value);
    }

    public function events(CarbonInterface $from, CarbonInterface $to, User $user): iterable
    {
        foreach ($this->query()->whereBetween('cheque_date', [$from->toDateString(), $to->toDateString()])->get() as $cheque) {
            yield [
                'type' => $cheque->direction === ChequeDirection::OUTGOING ? 'cheque_outgoing' : 'cheque_incoming',
                'date' => $cheque->cheque_date->toDateString(),
                'reference' => $this->reference($cheque),
                'party' => $this->party($cheque),
                'url' => $this->url($cheque, $user),
            ];
        }
    }

    protected function reference(Model $record): string
    {
        return (string) ($record->getAttribute('cheque_number') ?: '#'.$record->getKey());
    }

    /** للشيك قائمة فقط بلا صفحة تعديل. */
    protected function url(Model $record, User $user): ?string
    {
        return Route::has('accounting.cheques.index')
            ? route('accounting.cheques.index', ['filter' => ['search' => $this->reference($record)]])
            : null;
    }
}
