<?php

namespace Modules\Core\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Entities\ReferenceNumberFormat;
use Modules\Core\Entities\ReferenceSequence;
use Modules\Core\Enums\NumberingReset;
use Modules\Core\Support\DocumentTypes;

/**
 * المولّد الوحيد لأرقام المستندات (البادئة-السنة-التسلسل: SINV-2026-00001).
 *
 * - النوع من سجل DocumentTypes، وإعداداته من «إعدادات الترقيم» (ReferenceNumberFormat).
 * - الفترة من تاريخ المستند نفسه (سنة او شهر او بلا فترة)، والمعاينة بالقاعدة نفسها.
 * - العدّاد لكل فرع اختياري: مفتاحه scope_key = معرّف الفرع، ويظهر الفرع في الرقم (B3).
 * - العدّاد مقفول (lockForUpdate)، ورقم يحمله مستند قديم في جدول النوع يُتخطّى، فلا يتكرر رقم.
 */
class ReferenceNumberService
{
    /**
     * @param  array{branch_id?: int|string|null}  $options
     */
    public function generate(string $type, CarbonInterface|string|null $date = null, array $options = []): string
    {
        $format = $this->format($type);
        $periodKey = $this->periodKey($format['reset'], $this->resolveDate($date));
        $scopeKey = $this->scopeKey($format, $options);
        [$table, $column] = DocumentTypes::column($type);

        return DB::transaction(function () use ($type, $format, $periodKey, $scopeKey, $table, $column): string {
            ReferenceSequence::query()->insertOrIgnore([
                'sequence_code' => $type,
                'prefix' => $format['prefix'],
                'period_key' => $periodKey,
                'scope_key' => $scopeKey,
                'last_number' => 0,
                'padding' => $format['digits'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $sequence = ReferenceSequence::query()
                ->where('sequence_code', $type)
                ->where('period_key', $periodKey)
                ->where('scope_key', $scopeKey)
                ->lockForUpdate()
                ->firstOrFail();

            $number = (int) $sequence->last_number;
            $checkTaken = Schema::hasTable($table);

            do {
                $reference = $this->compose($format, $periodKey, $scopeKey, ++$number);
            } while ($checkTaken && DB::table($table)->where($column, $reference)->exists());

            $sequence->forceFill([
                'prefix' => $format['prefix'],
                'last_number' => $number,
                'padding' => $format['digits'],
            ])->save();

            return $reference;
        });
    }

    /**
     * الرقم الذي سيأخذه المستند اذا حُفظ بهذا التاريخ (والفرع)، بلا حجز.
     *
     * @param  array{branch_id?: int|string|null}  $options
     */
    public function preview(string $type, CarbonInterface|string|null $date = null, array $options = []): string
    {
        $format = $this->format($type);
        $periodKey = $this->periodKey($format['reset'], $this->resolveDate($date));
        $scopeKey = $this->scopeKey($format, $options);

        $lastNumber = ReferenceSequence::query()
            ->where('sequence_code', $type)
            ->where('period_key', $periodKey)
            ->where('scope_key', $scopeKey)
            ->value('last_number') ?: 0;

        return $this->compose($format, $periodKey, $scopeKey, ((int) $lastNumber) + 1);
    }

    /**
     * اعدادات ترقيم النوع: المحفوظة، والا الافتراضية من السجل.
     *
     * @return array{prefix: string, digits: int, reset: NumberingReset, per_branch: bool}
     */
    public function format(string $type): array
    {
        $entry = DocumentTypes::get($type);
        $saved = ReferenceNumberFormat::query()->where('document_type', $type)->first();

        if (! $saved) {
            return [
                'prefix' => $entry['prefix'],
                'digits' => ReferenceNumberFormat::DEFAULT_DIGITS,
                'reset' => NumberingReset::YEARLY,
                'per_branch' => false,
            ];
        }

        return [
            'prefix' => (string) $saved->prefix,
            'digits' => max(ReferenceNumberFormat::MIN_DIGITS, min(ReferenceNumberFormat::MAX_DIGITS, (int) $saved->digits)),
            'reset' => $saved->reset ?? NumberingReset::YEARLY,
            'per_branch' => (bool) $saved->per_branch && $entry['branch'],
        ];
    }

    /**
     * مثال على شكل الرقم الاول بالاعدادات المعطاة (لصفحة الاعدادات)، بالفرع 1 ان كان لكل فرع عدّاد.
     *
     * @param  array{prefix: string, digits: int, reset: NumberingReset, per_branch: bool}  $format
     */
    public function example(array $format, CarbonInterface $date): string
    {
        return $this->compose($format, $this->periodKey($format['reset'], $date), $format['per_branch'] ? '1' : '', 1);
    }

    private function resolveDate(CarbonInterface|string|null $date): CarbonInterface
    {
        if ($date instanceof CarbonInterface) {
            return $date;
        }

        return $date ? Carbon::parse($date) : now();
    }

    private function periodKey(NumberingReset $reset, CarbonInterface $date): string
    {
        $format = $reset->periodFormat();

        return $format === '' ? '' : $date->format($format);
    }

    /**
     * @param  array{prefix: string, digits: int, reset: NumberingReset, per_branch: bool}  $format
     * @param  array{branch_id?: int|string|null}  $options
     */
    private function scopeKey(array $format, array $options): string
    {
        $branchId = (int) ($options['branch_id'] ?? 0);

        return $format['per_branch'] && $branchId > 0 ? (string) $branchId : '';
    }

    /**
     * @param  array{prefix: string, digits: int, reset: NumberingReset, per_branch: bool}  $format
     */
    private function compose(array $format, string $periodKey, string $scopeKey, int $number): string
    {
        return collect([
            $format['prefix'],
            $scopeKey === '' ? '' : 'B'.$scopeKey,
            $periodKey,
            str_pad((string) $number, $format['digits'], '0', STR_PAD_LEFT),
        ])->filter(fn (string $part): bool => $part !== '')->implode('-');
    }
}
