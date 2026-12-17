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
 * At a Glance: one page with a year's card and, below it, one month of that
 * year. Its address is always a month; a year alone opens on this month in
 * this year, January in any other.
 */
class GlanceController extends Controller
{
    public function index(): RedirectResponse
    {
        return to_route('finance.glance.month', ['year' => now()->year, 'month' => now()->month]);
    }

    /** A year: its month to open on, keeping the outlook compared with. */
    public function year(Request $request, int $year): RedirectResponse
    {
        abort_unless($year >= 1970 && $year <= 2200, 404);

        return to_route('finance.glance.month', [
            'year' => $year,
            'month' => $year === now()->year ? now()->month : 1,
            ...$request->only('outlook'),
        ]);
    }

    /**
     * A year and one of its months. `?outlook=` lays an outlook's figures
     * beside the year's plan; one that is not the user's is ignored rather
     * than refused. Each half is worked out only when asked for, so a month
     * tab's partial reload (`only: ['month_glance']`) leaves the year alone.
     */
    public function month(Request $request, int $year, int $month, YearGlanceBoard $years, MonthGlanceBoard $months): Response
    {
        abort_unless($year >= 1970 && $year <= 2200 && $month >= 1 && $month <= 12, 404);

        $user = $request->user();
        $compare = $request->integer('outlook')
            ? Outlook::query()->onlyOwnedBy($user)->with(['outlookFlows', 'outlookHoldings'])->find($request->integer('outlook'))
            : null;

        return Inertia::render('Glance', [
            'year_glance' => fn (): array => $years->for($user, $year, $compare),
            'month_glance' => fn (): array => $months->for($user, Carbon::create($year, $month)),
        ]);
    }
}
