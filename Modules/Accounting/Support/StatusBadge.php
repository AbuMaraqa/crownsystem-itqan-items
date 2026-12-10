<?php

namespace Modules\Accounting\Support;

use Modules\Core\Contracts\HasColor;
use Modules\Core\Contracts\HasLabel;

/**
 * شارة الحالة في لوحة Vue: النص واللون من التعداد نفسه (getLabel/getColor)، فلا تُكتب
 * خريطة الوان في الصفحات. اللون يُحوَّل الى نغمات مكوّن Badge.vue.
 */
final class StatusBadge
{
    private const TONES = [
        'gray' => 'neutral',
        'primary' => 'brand',
        'success' => 'success',
        'warning' => 'warning',
        'danger' => 'danger',
        'info' => 'info',
        // لونا حدَّي المخزون الادنيين من الاعدادات (DashboardTheme::stockColors).
        'stock-min-1' => 'stock-min-1',
        'stock-min-2' => 'stock-min-2',
    ];

    /**
     * @return array{label: string, tone: string}|null
     */
    public static function of(?HasLabel $status): ?array
    {
        if ($status === null) {
            return null;
        }

        return [
            'label' => (string) $status->getLabel(),
            'tone' => self::tone($status instanceof HasColor ? $status->getColor() : null),
        ];
    }

    /**
     * قائمة تغيير الحالة من جدول المستندات (StatusMenu.vue): كل خطوة من statusSteps() للنموذج
     * يملك المستخدم صلاحيتها = شارة الحالة الهدف + رابط مسارها `{routes}.{action}`.
     *
     * @param  array<string, HasLabel>  $steps  اسم المسار => الحالة الهدف
     * @param  array<string, string>  $permissions  اسم المسار => الصلاحية
     * @return list<array{label: string, tone: string, url: string}>
     */
    public static function steps(array $steps, string $routes, int $id, array $permissions): array
    {
        $user = auth()->user();

        return collect($steps)
            ->filter(fn (HasLabel $status, string $action) => $user?->can($permissions[$action] ?? '') ?? false)
            ->map(fn (HasLabel $status, string $action) => [...self::of($status), 'url' => route("{$routes}.{$action}", $id)])
            ->values()
            ->all();
    }

    public static function tone(string|array|null $color): string
    {
        return is_string($color) ? (self::TONES[$color] ?? 'neutral') : 'neutral';
    }
}
