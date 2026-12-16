<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\Finance\Outlook;
use App\Services\Finance\YearGlanceBoard;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The glance pages: a year, and (to come) a month, at a glance.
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
}
