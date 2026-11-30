<?php

namespace Modules\Core\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Route;
use Modules\Core\Entities\User;
use Modules\Core\Interfaces\CalendarSource;

/**
 * تقويم النظام: سجل واحد لكل التواريخ التي تضيفها الوحدات (تسليم، استحقاق، شيكات...).
 * صفحة التقويم وودجت الرئيسية يقرآن منه، ولا يصل الى المستخدم مصدر لا يملك صلاحيته.
 */
class CalendarService
{
    public const PERMISSION = 'Calendar View List';

    /** @var list<CalendarSource> */
    private array $sources = [];

    public function add(CalendarSource ...$sources): static
    {
        array_push($this->sources, ...$sources);

        return $this;
    }

    /**
     * ما يحتاجه التقويم في الصفحة، او null ان لم يكن للمستخدم ما يراه.
     *
     * @return array{url: string, page: string, types: list<array{key: string, label: string, color: string, tint: string, group: string}>}|null
     */
    public function payloadFor(User $user): ?array
    {
        if (! $user->can(self::PERMISSION) || ! Route::has('calendar.events')) {
            return null;
        }

        $types = $this->typesFor($user);

        return $types === [] ? null : [
            'url' => route('calendar.events'),
            'page' => route('calendar.index'),
            'types' => $types,
        ];
    }

    /**
     * @return list<array{key: string, label: string, color: string, tint: string, group: string}>
     */
    public function typesFor(User $user): array
    {
        $types = [];

        foreach ($this->visibleTo($user) as $source) {
            foreach ($source->types() as $key => $type) {
                $types[] = ['key' => $key, ...$type, 'group' => __($source->title())];
            }
        }

        return $types;
    }

    /**
     * احداث المدى مرتبة باليوم ثم النوع ثم المرجع.
     *
     * @return list<array{id: string, type: string, date: string, title: string, reference: string, label: string, party: ?string, url: ?string}>
     */
    public function eventsFor(User $user, CarbonInterface $from, CarbonInterface $to): array
    {
        $events = [];

        foreach ($this->visibleTo($user) as $source) {
            $types = $source->types();

            foreach ($source->events($from->copy()->startOfDay(), $to->copy()->endOfDay(), $user) as $event) {
                $label = $types[$event['type']]['label'] ?? '';

                $events[] = [
                    'id' => $event['type'].'-'.$event['date'].'-'.$event['reference'],
                    'type' => $event['type'],
                    'date' => $event['date'],
                    'title' => $event['reference'].' — '.$label,
                    'reference' => $event['reference'],
                    'label' => $label,
                    'party' => $event['party'],
                    'url' => $event['url'],
                ];
            }
        }

        usort($events, fn (array $a, array $b) => [$a['date'], $a['type'], $a['reference']] <=> [$b['date'], $b['type'], $b['reference']]);

        return $events;
    }

    /**
     * @return list<CalendarSource>
     */
    private function visibleTo(User $user): array
    {
        return array_values(array_filter($this->sources, fn (CalendarSource $source) => $user->can($source->permission())));
    }
}
