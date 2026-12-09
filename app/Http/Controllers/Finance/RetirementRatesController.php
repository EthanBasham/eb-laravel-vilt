<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveRetirementRatesRequest;
use App\Models\Finance\Profile;

/**
 * The inflation and growth a retirement tab runs every strategy under: one
 * pair for Roth conversions, another for withdrawals, so changing one tab
 * does not move the other. Kept on the profile, beside the profile's own
 * inflation rate that a blank inflation falls back to. The route only admits
 * the tabs that have them.
 */
class RetirementRatesController extends Controller
{
    public function update(SaveRetirementRatesRequest $request, string $tab): RedirectResponse
    {
        $prefix = $tab === 'withdrawals' ? 'withdrawal' : 'conversion';

        Profile::saveFor($request->user(), [
            "{$prefix}_inflation_rate" => $request->validated('inflation_rate'),
            "{$prefix}_growth_rate" => $request->validated('growth_rate'),
        ]);

        return back(fallback: route('finance.retirement', $tab))->with('success', 'Rates saved.');
    }
}
