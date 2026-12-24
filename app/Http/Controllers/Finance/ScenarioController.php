<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveScenarioRequest;
use App\Models\Finance\OperationPlan;
use App\Models\Finance\Scenario;

/**
 * Scenarios, and which Operation Plans each is on. They are listed on the
 * Operation Plans page, so there is no page here.
 */
class ScenarioController extends Controller
{
    public function store(SaveScenarioRequest $request): RedirectResponse
    {
        $scenario = Scenario::query()->create([...$request->scenarioAttributes(), 'user_id' => $request->user()->id]);

        return back(fallback: route('finance.plans'))->with('success', "{$scenario->name} added. Switch it on for the plans to try it on.");
    }

    public function update(SaveScenarioRequest $request, Scenario $scenario): RedirectResponse
    {
        abort_unless($scenario->isOwnedBy($request->user()), 404);

        $scenario->update($request->scenarioAttributes());

        // An edit of the plans it is on: see FollowedPlan::isEdited().
        if ($scenario->wasChanged()) {
            $scenario->operationPlans->each->touch();
        }

        return back(fallback: route('finance.plans'))->with('success', "{$scenario->name} updated.");
    }

    public function destroy(Request $request, Scenario $scenario): RedirectResponse
    {
        abort_unless($scenario->isOwnedBy($request->user()), 404);

        $scenario->operationPlans->each->touch();
        $scenario->delete();

        return back(fallback: route('finance.plans'))->with('success', "{$scenario->name} removed.");
    }

    public function attach(Request $request, OperationPlan $plan, Scenario $scenario): RedirectResponse
    {
        abort_unless($plan->isOwnedBy($request->user()) && $scenario->isOwnedBy($request->user()), 404);

        // A scenario more or less is an edit of the plan: see FollowedPlan::isEdited().
        if ($plan->scenarios()->syncWithoutDetaching([$scenario->id])['attached'] !== []) {
            $plan->touch();
        }

        return back(fallback: route('finance.plans'));
    }

    public function detach(Request $request, OperationPlan $plan, Scenario $scenario): RedirectResponse
    {
        abort_unless($plan->isOwnedBy($request->user()) && $scenario->isOwnedBy($request->user()), 404);

        if ($plan->scenarios()->detach($scenario) > 0) {
            $plan->touch();
        }

        return back(fallback: route('finance.plans'));
    }
}
