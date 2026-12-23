<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveRealEstateMetricRequest;
use App\Http\Requests\Finance\SaveRealEstatePlanRequest;
use App\Models\Finance\RealEstatePlan;
use App\Services\Finance\RealEstateStrategizerBoard;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Real Estate Strategizer: its page, and the plan every strategy on it
 * is run on.
 */
class RealEstateController extends Controller
{
    public function index(Request $request, RealEstateStrategizerBoard $board): Response
    {
        return Inertia::render('RealEstateStrategizer', [
            ...$board->for($request->user()),
            // Every strategy several times over: worked out once the page is up.
            'stress_tests' => Inertia::defer(fn (): array => $board->stressTests($request->user())),
        ]);
    }

    public function updatePlan(SaveRealEstatePlanRequest $request): RedirectResponse
    {
        RealEstatePlan::saveFor($request->user(), $request->planAttributes());

        return back(fallback: route('finance.real-estate'))->with('success', 'Plan saved. Every strategy has been run on it again.');
    }

    public function updateMetric(SaveRealEstateMetricRequest $request): RedirectResponse
    {
        RealEstatePlan::saveFor($request->user(), $request->validated());

        return back(fallback: route('finance.real-estate'));
    }
}
