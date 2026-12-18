<?php

namespace App\Http\Controllers\Finance;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as FileResponse;
use App\Http\Controllers\Controller;
use App\Services\Finance\AccountProjectionCsv;
use App\Services\Finance\AccountProjectorBoard;
use App\Services\Finance\ProjectorBoard;
use App\Services\Finance\SocialSecurityProjectorBoard;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Projectors: one tool to a tab, each projecting a part of the fleet.
 * The Portfolio and Social Security projectors are always there; the account
 * projectors (IRAs, 401(k)s, 457(b)s, HSAs) only when the fleet holds what
 * they project.
 */
class ProjectorController extends Controller
{
    public function index(Request $request, ProjectorBoard $portfolio, AccountProjectorBoard $accounts, SocialSecurityProjectorBoard $socialSecurity, string $tool = 'portfolio'): Response|RedirectResponse
    {
        $user = $request->user();
        $tools = [['key' => 'portfolio', 'label' => 'Portfolio'], ...$accounts->toolsFor($user), ['key' => 'social-security', 'label' => 'Social Security']];

        if (! in_array($tool, array_column($tools, 'key'), true)) {
            return redirect()->route('finance.projectors');
        }

        if ($tool === 'portfolio') {
            return Inertia::render('PortfolioProjector', [...$portfolio->for($user, $request->query()), 'tools' => $tools]);
        }

        if ($tool === 'social-security') {
            return Inertia::render('SocialSecurityProjector', [...$socialSecurity->for($user, $request->query()), 'tools' => $tools]);
        }

        return Inertia::render('AccountProjector', [...$accounts->for($user, $tool, $request->query()), 'tools' => $tools]);
    }

    /** An account projector's year-by-year figures, for the inputs on the page, as a CSV. */
    public function export(Request $request, AccountProjectorBoard $accounts, AccountProjectionCsv $csv, string $tool): FileResponse
    {
        abort_unless($accounts->appliesTo($request->user(), $tool), 404);

        return response($csv->for($request->user(), $tool, $request->query()), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$tool.'-projection-'.now()->toDateString().'.csv"',
        ]);
    }
}
