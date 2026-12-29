<?php

namespace App\Http\Controllers;

use App\Services\MoneyAdvisorService;
use Illuminate\View\View;

/** Le conseiller : bilan de santé financière, plan d'action et conseils chiffrés. */
class AdvisorController extends Controller
{
    public function __invoke(MoneyAdvisorService $advisor): View
    {
        return view('advisor', ['report' => $advisor->report()]);
    }
}
