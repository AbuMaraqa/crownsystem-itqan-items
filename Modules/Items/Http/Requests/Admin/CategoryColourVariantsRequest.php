<?php

namespace Modules\Items\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Items\Entities\CategoryFinish;

/**
 * زر «إنشاء الناقص» في جدول ألوان التصنيف: ألوان من هذا التصنيف يُنشأ متغيّرها لكل مقطع ليس له.
 */
class CategoryColourVariantsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the route's `can` middleware decides
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'group_ids' => ['required', 'array', 'max:500'],
            'group_ids.*' => ['integer', Rule::exists((new CategoryFinish)->getTable(), 'id')->where('category_id', (int) $this->route('category'))],
        ];
    }
}
