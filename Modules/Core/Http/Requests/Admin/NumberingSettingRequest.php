<?php

namespace Modules\Core\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\Core\Entities\ReferenceNumberFormat;
use Modules\Core\Enums\NumberingReset;
use Modules\Core\Support\DocumentTypes;

/**
 * صفحة «إعدادات الترقيم»: صف لكل نوع مستند. البادئة حروف لاتينية وارقام فقط (او فارغة)
 * ولا تتكرر بين نوعين، فلا يتشابه رقما مستندين مختلفين.
 */
class NumberingSettingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'types' => ['required', 'array'],
            'types.*.type' => ['required', 'string', 'distinct', Rule::in(DocumentTypes::keys())],
            'types.*.prefix' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9]*$/'],
            'types.*.digits' => ['required', 'integer', 'min:'.ReferenceNumberFormat::MIN_DIGITS, 'max:'.ReferenceNumberFormat::MAX_DIGITS],
            'types.*.reset' => ['required', Rule::enum(NumberingReset::class)],
            'types.*.per_branch' => ['boolean'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $seen = [];

            foreach ((array) $this->input('types', []) as $index => $row) {
                $prefix = strtoupper(trim((string) ($row['prefix'] ?? '')));

                if ($prefix === '') {
                    continue;
                }

                if (isset($seen[$prefix])) {
                    $validator->errors()->add("types.{$index}.prefix", __('This prefix is used by another document type.'));
                }

                $seen[$prefix] = true;
            }
        }];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'types.*.prefix.regex' => __('The prefix may contain only English letters and digits.'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'types.*.prefix' => __('Prefix'),
            'types.*.digits' => __('Number of digits'),
            'types.*.reset' => __('Restart numbering'),
        ];
    }
}
