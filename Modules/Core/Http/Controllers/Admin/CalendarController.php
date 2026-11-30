<?php

namespace Modules\Core\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Services\CalendarService;

/**
 * صفحة تقويم النظام، واحداث المدى الظاهر فيه (تقرأها الصفحة وودجت الرئيسية).
 */
class CalendarController extends Controller
{
    /** اطول مدى يُطلب مرة واحدة: عرض الشهر ستة اسابيع، فيكفي هذا لاي عرض. */
    private const MAX_DAYS = 100;

    public function __construct(private readonly CalendarService $calendar) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Core/Calendar/Index', [
            'calendar' => $this->calendar->payloadFor($request->user()),
        ]);
    }

    public function events(Request $request): JsonResponse
    {
        $range = $request->validate([
            'start' => ['required', 'date'],
            'end' => ['required', 'date', 'after_or_equal:start'],
        ]);

        $from = Carbon::parse($range['start']);
        $to = Carbon::parse($range['end']);

        if ($from->diffInDays($to) > self::MAX_DAYS) {
            throw ValidationException::withMessages(['end' => __('The date range is too long.')]);
        }

        return response()->json(['data' => $this->calendar->eventsFor($request->user(), $from, $to)]);
    }
}
