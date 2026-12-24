<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\ReachPlanAgeRequest;
use App\Http\Requests\Finance\SafeRetirementAgeRequest;
use App\Http\Requests\Finance\SaveOperationPlanRequest;
use App\Models\Finance\OperationPlan;
use App\Services\Finance\OperationPlanBoard;
use App\Services\Finance\PlanTracker;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Operation Plans: ordinary CRUD, and the page that sets them side by side.
 */
class OperationPlanController extends Controller
{
    public function index(Request $request, OperationPlanBoard $board, PlanTracker $tracker): Response
    {
        return Inertia::render('OperationPlans', [
            ...$board->for($request->user()),
            'following' => $tracker->for($request->user()),
            'earliest_retirements' => Inertia::defer(fn (): array => $board->earliestRetirements($request->user()), 'earliest'),
            'markets' => Inertia::defer(fn (): array => $board->acrossMarkets($request->user()), 'markets'),
        ]);
    }

    public function store(SaveOperationPlanRequest $request): RedirectResponse
    {
        $plan = OperationPlan::query()->create([...$request->validated(), 'user_id' => $request->user()->id]);

        return back(fallback: route('finance.plans'))->with('success', "{$plan->name} added.");
    }

    public function update(SaveOperationPlanRequest $request, OperationPlan $plan): RedirectResponse
    {
        abort_unless($plan->isOwnedBy($request->user()), 404);

        $plan->update($request->validated());

        return back(fallback: route('finance.plans'))->with('success', "{$plan->name} updated.");
    }

    public function duplicate(Request $request, OperationPlan $plan): RedirectResponse
    {
        abort_unless($plan->isOwnedBy($request->user()), 404);

        if (! OperationPlan::hasRoomFor($request->user())) {
            return back(fallback: route('finance.plans'))->with('error', 'You have as many plans as can be compared. Remove one first.');
        }

        $copy = $plan->duplicate();

        return back(fallback: route('finance.plans'))->with('success', "{$copy->name} made from {$plan->name}.");
    }

    /**
     * What would make a plan last, retired at an age that is only tried.
     * Plain JSON, not an Inertia visit: nothing is kept, and nothing else on
     * the page changes.
     */
    public function target(ReachPlanAgeRequest $request, OperationPlan $plan, OperationPlanBoard $board): JsonResponse
    {
        abort_unless($plan->isOwnedBy($request->user()), 404);

        return response()->json($board->reaching($request->user(), $plan, $request->integer('retirement_age')));
    }

    /** The youngest age a plan lasts from in so many markets out of a hundred. Plain JSON, as target() is. */
    public function safeAge(SafeRetirementAgeRequest $request, OperationPlan $plan, OperationPlanBoard $board): JsonResponse
    {
        abort_unless($plan->isOwnedBy($request->user()), 404);

        return response()->json($board->earliestLastingIn($request->user(), $plan, $request->integer('percent')));
    }

    public function destroy(Request $request, OperationPlan $plan): RedirectResponse
    {
        abort_unless($plan->isOwnedBy($request->user()), 404);

        $plan->delete();

        return back(fallback: route('finance.plans'))->with('success', "{$plan->name} removed. Its strategies are kept.");
    }
}
