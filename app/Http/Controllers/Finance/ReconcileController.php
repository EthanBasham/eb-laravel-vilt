<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use App\Http\Controllers\Controller;
use App\Services\Finance\ReconcileBoard;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Each account's balance against what its transactions say it should be.
 */
class ReconcileController extends Controller
{
    public function index(Request $request, ReconcileBoard $board): Response
    {
        $filters = $request->validate(['month' => ['nullable', 'date_format:Y-m', 'before_or_equal:'.now()->format('Y-m')]]);

        return Inertia::render('Reconcile', $board->for($request->user(), isset($filters['month']) ? Carbon::createFromFormat('!Y-m', $filters['month']) : now()));
    }
}
