<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\Finance\FollowedPlan;
use App\Models\Finance\OperationPlan;
use App\Services\Finance\PlanTracker;

/**
 * The Operation Plan being followed. How it is going is shown on the plans'
 * page, so there is no page here.
 */
class FollowedPlanController extends Controller
{
    public function store(Request $request, OperationPlan $plan, PlanTracker $tracker): RedirectResponse
    {
        abort_unless($plan->isOwnedBy($request->user()), 404);

        $tracker->follow($request->user(), $plan);

        return back(fallback: route('finance.plans'))->with('success', "Following {$plan->name} from today.");
    }

    public function destroy(Request $request): RedirectResponse
    {
        FollowedPlan::query()->onlyOwnedBy($request->user())->delete();

        return back(fallback: route('finance.plans'))->with('success', 'No longer following a plan. Your balances are kept.');
    }
}
