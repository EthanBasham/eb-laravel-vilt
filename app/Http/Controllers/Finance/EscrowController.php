<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveEscrowRequest;
use App\Models\Finance\Holding;

/**
 * A loan's escrow: what it has been, and from which month.
 */
class EscrowController extends Controller
{
    public function update(SaveEscrowRequest $request, Holding $holding): RedirectResponse
    {
        abort_unless($holding->isOwnedBy($request->user()), 404);
        abort_unless($holding->has_escrow, 404);

        $holding->saveEscrow($request->validated('entries'));

        return back(fallback: route('finance.fleet.show', $holding))->with('success', "Escrow of {$holding->name} updated.");
    }
}
