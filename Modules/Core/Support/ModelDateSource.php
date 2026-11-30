<?php

namespace Modules\Core\Support;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Modules\Core\Entities\User;
use Modules\Core\Interfaces\CalendarSource;

/**
 * مصدر تقويم من اعمدة تواريخ في موديل واحد: كل عمود نوع حدث. يكفي ان يحدد الابن الموديل
 * والاعمدة والرابط، ويضيّق query() (مثلاً يستبعد الملغى).
 */
abstract class ModelDateSource implements CalendarSource
{
    /**
     * @return class-string<Model>
     */
    abstract protected function model(): string;

    /**
     * نوع الحدث => عمود التاريخ؛ المفاتيح نفسها مفاتيح types().
     *
     * @return array<string, string>
     */
    abstract protected function columns(): array;

    abstract protected function url(Model $record, User $user): ?string;

    protected function query(): Builder
    {
        return $this->model()::query()->with('client:id,name');
    }

    protected function reference(Model $record): string
    {
        return (string) ($record->getAttribute('reference_no') ?: '#'.$record->getKey());
    }

    protected function party(Model $record): ?string
    {
        return $record->getRelationValue('client')?->name;
    }

    public function events(CarbonInterface $from, CarbonInterface $to, User $user): iterable
    {
        $range = [$from->toDateString(), $to->toDateString()];
        $columns = $this->columns();

        $records = $this->query()
            ->where(function (Builder $query) use ($columns, $range) {
                foreach ($columns as $column) {
                    $query->orWhereBetween($column, $range);
                }
            })
            ->get();

        foreach ($records as $record) {
            foreach ($columns as $type => $column) {
                $value = $record->getAttribute($column);
                $date = blank($value) ? null : Carbon::parse($value)->toDateString();

                if ($date === null || $date < $range[0] || $date > $range[1]) {
                    continue;
                }

                yield [
                    'type' => $type,
                    'date' => $date,
                    'reference' => $this->reference($record),
                    'party' => $this->party($record),
                    'url' => $this->url($record, $user),
                ];
            }
        }
    }

    /**
     * صفحة المستند لمن يملك صلاحية فتحها، والا القائمة مبحوثاً فيها عن المرجع.
     */
    protected function documentUrl(User $user, string $route, string $permission, Model $record, ?string $listRoute = null): ?string
    {
        if (Route::has($route) && $user->can($permission)) {
            return route($route, $record->getKey());
        }

        return $listRoute && Route::has($listRoute)
            ? route($listRoute, ['filter' => ['search' => $this->reference($record)]])
            : null;
    }
}
