<?php

namespace Modules\Core\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Enums\NumberingReset;
use Modules\Core\Http\Requests\Admin\NumberingSettingRequest;
use Modules\Core\Services\NumberingSettingService;

/**
 * صفحة «إعدادات الترقيم»: لكل نوع مستند البادئة وعدد الخانات ومتى يعود العدّاد وعدّاد لكل فرع.
 */
class NumberingSettingController extends Controller
{
    public function __construct(private readonly NumberingSettingService $settings) {}

    public function index(): Response
    {
        return Inertia::render('Core/Settings/Numbering', [
            'types' => $this->settings->rows(),
            'resetOptions' => NumberingReset::options(),
        ]);
    }

    public function update(NumberingSettingRequest $request): RedirectResponse
    {
        $this->settings->save($request->validated('types'), $request->user()->id);

        return to_route('settings.numbering')->with('success', __('Saved Successfully'));
    }
}
