<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use App\Http\Controllers\Controller;
use App\Models\Finance\Outlook;
use App\Services\Finance\MonthGlanceBoard;
use App\Services\Finance\YearGlanceBoard;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The glance pages: a year, and a month, at a glance.
 */
class GlanceController extends Controller
{
    public function index(): RedirectResponse
    {
        return to_route('finance.glance.year', now()->year);
    }

    /**
     * One year. `?outlook=` lays an outlook's figures beside the plan; one
     * that is not the user's is ignored rather than refused.
     */
    public function year(Request $request, int $year, YearGlanceBoard $board): Response
    {
        abort_unless($year >= 1970 && $year <= 2200, 404);

        $compare = $request->integer('outlook')
            ? Outlook::query()->onlyOwnedBy($request->user())->with(['outlookFlows', 'outlookHoldings'])->find($request->integer('outlook'))
            : null;

        return Inertia::render('YearGlance', $board->for($request->user(), $year, $compare));
    }

    /** One month: income and expenses against what was recorded, the calendar, cash on hand. */
    public function month(Request $request, int $year, int $month, MonthGlanceBoard $board): Response
    {
        abort_unless($year >= 1970 && $year <= 2200 && $month >= 1 && $month <= 12, 404);

        return Inertia::render('MonthGlance', $board->for($request->user(), Carbon::create($year, $month)));
    }
}
