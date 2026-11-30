<?php

namespace Modules\Core\Interfaces;

use Carbon\CarbonInterface;
use Modules\Core\Entities\User;

/**
 * مصدر تواريخ لتقويم النظام (Modules\Core\Services\CalendarService). كل وحدة تسجل مصادرها،
 * والمستخدم يرى المصدر فقط ان ملك صلاحيته.
 */
interface CalendarSource
{
    /** عنوان المصدر (مفتاح ترجمة انجليزي) تتجمع تحته انواعه في التقويم. */
    public function title(): string;

    /** الصلاحية التي يحتاجها المستخدم ليرى احداث المصدر. */
    public function permission(): string;

    /**
     * انواع الاحداث: المفتاح فريد في النظام كله، والالوان hex.
     *
     * @return array<string, array{label: string, color: string, tint: string}>
     */
    public function types(): array;

    /**
     * الاحداث الواقعة في المدى (الطرفان داخله).
     *
     * @return iterable<array{type: string, date: string, reference: string, party: ?string, url: ?string}>
     */
    public function events(CarbonInterface $from, CarbonInterface $to, User $user): iterable;
}
