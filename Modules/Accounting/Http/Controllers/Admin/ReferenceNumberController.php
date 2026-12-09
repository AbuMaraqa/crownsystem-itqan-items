<?php

namespace Modules\Accounting\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Core\Services\ReferenceNumberService;
use Modules\Core\Support\DocumentTypes;

/**
 * معاينة رقم المستند في نموذج الاضافة: بتاريخ المستند وفرعه، بالقاعدة نفسها التي يُحفظ بها
 * (ReferenceNumberService::preview). لمن يملك صلاحية انشاء ذلك النوع.
 */
class ReferenceNumberController extends Controller
{
    public function preview(Request $request, ReferenceNumberService $numbers): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'string', Rule::in(array_keys(array_filter(DocumentTypes::TYPES, fn (array $type): bool => $type['permission'] !== null)))],
            'date' => ['nullable', 'date'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        Gate::authorize((string) DocumentTypes::get($data['type'])['permission']);

        return response()->json([
            'reference_no' => $numbers->preview($data['type'], $data['date'] ?? null, ['branch_id' => $data['branch_id'] ?? null]),
        ]);
    }
}
