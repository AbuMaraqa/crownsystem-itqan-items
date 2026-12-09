<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Entities\ReferenceNumberFormat;
use Modules\Core\Enums\NumberingReset;
use Modules\Core\Support\DocumentTypes;

/**
 * صفحة «إعدادات الترقيم»: صف اعدادات لكل نوع مستند في السجل (DocumentTypes)، ومثال على شكل
 * رقمه. الارقام الصادرة لا تتغير؛ الاعدادات الجديدة تسري على المستندات القادمة.
 */
class NumberingSettingService
{
    public function __construct(private readonly ReferenceNumberService $numbers) {}

    /**
     * @return list<array{type: string, label: string, default_prefix: string, has_branch: bool, prefix: string, digits: int, reset: string, per_branch: bool, example: string}>
     */
    public function rows(): array
    {
        return array_map(function (string $type): array {
            $format = $this->numbers->format($type);

            return [
                'type' => $type,
                'label' => DocumentTypes::label($type),
                'default_prefix' => DocumentTypes::defaultPrefix($type),
                'has_branch' => DocumentTypes::get($type)['branch'],
                'prefix' => $format['prefix'],
                'digits' => $format['digits'],
                'reset' => $format['reset']->value,
                'per_branch' => $format['per_branch'],
                'example' => $this->numbers->example($format, now()),
            ];
        }, DocumentTypes::keys());
    }

    /**
     * @param  array<int, array{type: string, prefix?: string|null, digits: int|string, reset: string, per_branch?: bool|int|string|null}>  $rows
     */
    public function save(array $rows, int $userId): void
    {
        DB::transaction(function () use ($rows, $userId): void {
            foreach ($rows as $row) {
                $hasBranch = DocumentTypes::get($row['type'])['branch'];

                ReferenceNumberFormat::query()->updateOrCreate(
                    ['document_type' => $row['type']],
                    [
                        'prefix' => strtoupper(trim((string) ($row['prefix'] ?? ''))),
                        'digits' => (int) $row['digits'],
                        'reset' => NumberingReset::from($row['reset']),
                        'per_branch' => $hasBranch && filter_var($row['per_branch'] ?? false, FILTER_VALIDATE_BOOL),
                        'updated_by' => $userId,
                    ],
                );
            }
        });
    }
}
