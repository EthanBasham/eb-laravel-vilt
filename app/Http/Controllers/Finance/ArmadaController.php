<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\AssignArmadaRequest;
use App\Http\Requests\Finance\SaveArmadaRequest;
use App\Models\Finance\Armada;
use App\Models\Finance\Flotilla;
use App\Models\Finance\Flow;
use App\Models\Finance\Holding;
use App\Services\Finance\ArmadaBoard;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Armadas: the fleet in named parts, each with the holdings, income and
 * expenses that belong together.
 */
class ArmadaController extends Controller
{
    public function index(Request $request, ArmadaBoard $board): Response
    {
        return Inertia::render('Armadas', $board->listFor($request->user()));
    }

    public function show(Request $request, Armada $armada, ArmadaBoard $board): Response
    {
        abort_unless($armada->isOwnedBy($request->user()), 404);

        return Inertia::render('Armada', $board->for($request->user(), $armada));
    }

    public function store(SaveArmadaRequest $request): RedirectResponse
    {
        $armada = new Armada(['user_id' => $request->user()->id]);
        $armada->revise($request->validated());

        // Straight into it: an armada is made in order to be filled.
        return to_route('finance.armadas.show', $armada)->with('success', "{$armada->name} launched. Add what belongs in it.");
    }

    public function update(SaveArmadaRequest $request, Armada $armada): RedirectResponse
    {
        abort_unless($armada->isOwnedBy($request->user()), 404);

        $armada->revise($request->validated());

        return back(fallback: route('finance.armadas'))->with('success', "{$armada->name} updated.");
    }

    /**
     * Moves holdings and standalone flows into an armada, or out of all of
     * them. Only top-level rows carry an armada: an account inside another,
     * an item inside an expense and a flow hung off a holding follow their
     * owner, so they are left alone here. A flotilla's holdings share its
     * armada, so moving one of them moves the flotilla and all of them.
     */
    public function assign(AssignArmadaRequest $request): RedirectResponse
    {
        $armadaId = $request->validated('armada_id');
        $holdingIds = $request->validated('holdings', []);
        $flotillaIds = Holding::query()->onlyOwnedBy($request->user())->whereIn('id', $holdingIds)
            ->whereNotNull('flotilla_id')->distinct()->pluck('flotilla_id');

        DB::transaction(function () use ($request, $armadaId, $holdingIds, $flotillaIds): void {
            Flotilla::query()->onlyOwnedBy($request->user())->whereKey($flotillaIds)->update(['armada_id' => $armadaId]);

            Holding::query()->onlyOwnedBy($request->user())->onlyTopLevel()
                ->where(fn ($query) => $query->whereIn('id', $holdingIds)->orWhereIn('flotilla_id', $flotillaIds))
                ->update(['armada_id' => $armadaId]);
        });

        Flow::query()->onlyOwnedBy($request->user())->onlyTopLevel()->whereNull('holding_id')
            ->whereIn('id', $request->validated('flows', []))
            ->update(['armada_id' => $armadaId]);

        return back(fallback: route('finance.armadas'));
    }

    public function destroy(Request $request, Armada $armada): RedirectResponse
    {
        abort_unless($armada->isOwnedBy($request->user()), 404);

        $armada->delete();

        return to_route('finance.armadas')->with('success', "{$armada->name} disbanded. Everything in it is still in your fleet, unassigned.");
    }
}
