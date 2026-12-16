<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Services\Finance\TaxBoard;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Taxes: this year's estimate against what is withheld and paid, and the
 * years ahead.
 */
class TaxController extends Controller
{
    public function index(Request $request, TaxBoard $board): Response
    {
        return Inertia::render('Taxes', $board->for($request->user()));
    }
}
