<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Services\Finance\HouseholdBoard;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Household expenses: set up and itemised here, and one line on Income &
 * expenses. Saving goes through FlowController like any flow.
 */
class HouseholdController extends Controller
{
    public function index(Request $request, HouseholdBoard $board): Response
    {
        return Inertia::render('Household', $board->for($request->user()));
    }
}
