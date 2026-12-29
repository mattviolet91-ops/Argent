<?php

namespace App\Http\Controllers;

use App\Services\AdvisorProfile;
use App\Services\MoneyAdvisorService;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Le conseiller : bilan de santé financière, plan d'action, conseils chiffrés, et ses questions. */
class AdvisorController extends Controller
{
    public function __invoke(MoneyAdvisorService $advisor): View
    {
        return view('advisor', ['report' => $advisor->report()]);
    }

    /** « Faisons connaissance » : les questions d'un premier rendez-vous chez un conseiller. */
    public function profile(AdvisorProfile $profile, MoneyAdvisorService $advisor): View
    {
        return view('advisor-profile', [
            'answers' => $profile->answers(),
            'suggestedLowMonths' => $advisor->suggestedLowMonths(),
        ]);
    }

    public function saveProfile(Request $request, AdvisorProfile $profile): RedirectResponse
    {
        $rules = [
            'profile.low_months' => ['nullable', 'array'],
            'profile.low_months.*' => ['integer', 'between:1,12'],
            'profile.outside' => ['nullable', 'string', 'max:20'],
        ];
        foreach (AdvisorProfile::QUESTIONS as $key => [, , $options, $multiple]) {
            $rules['profile.'.$key] = $multiple ? ['nullable', 'array'] : ['nullable', Rule::in(array_map('strval', array_keys($options)))];
            if ($multiple) {
                $rules['profile.'.$key.'.*'] = [Rule::in(array_keys($options))];
            }
        }
        $data = (array) ($request->validate($rules, [], ['profile.outside' => 'épargne hors de l\'app'])['profile'] ?? []);
        $outside = Money::parse($data['outside'] ?? null);
        if (($data['outside'] ?? '') !== '' && ($outside === null || $outside < 0)) {
            return back()->withErrors(['profile.outside' => 'Montant invalide (ex. 5 000).'])->withInput();
        }
        $answers = array_filter([
            ...array_intersect_key($data, AdvisorProfile::QUESTIONS),
            'low_months' => array_values(array_unique(array_map('intval', $data['low_months'] ?? []))),
            'outside' => $outside ?? 0,
        ], fn ($value) => $value !== null && $value !== []);
        $profile->save($answers);

        return redirect()->route('advisor')->with('status', 'Merci ! Vos conseils sont maintenant adaptés à votre situation.');
    }
}
