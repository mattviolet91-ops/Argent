<?php

namespace App\Http\Controllers;

use App\Services\AdvisorMemory;
use App\Services\AdvisorProfile;
use App\Services\AdvisorQuestions;
use App\Services\MoneyAdvisorService;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Le conseiller : bilan de santé financière, plan d'action, conseils chiffrés, et ses questions. */
class AdvisorController extends Controller
{
    public function __invoke(MoneyAdvisorService $advisor, AdvisorQuestions $questions, AdvisorMemory $memory, AdvisorProfile $profile): View
    {
        $report = $advisor->report();
        if ($report['score'] !== null) {
            $memory->rememberScore($report['score']);
        }

        return view('advisor', [
            'report' => $report,
            'questions' => $questions->pending($report),
            'scores' => $memory->scores(),
            // Réponses qui ne tiennent pas en un bouton : dans le questionnaire complet.
            'moreToTell' => $profile->answered() && ! $profile->get('form'),
        ]);
    }

    /** Réponse à une question du conseiller (un bouton). */
    public function answer(Request $request, MoneyAdvisorService $advisor, AdvisorQuestions $questions): RedirectResponse
    {
        $data = $request->validate(['question' => ['required', 'string', 'max:60'], 'answer' => ['required', 'string', 'max:20']]);
        $message = $questions->answer($advisor->report(), $data['question'], $data['answer']);

        return redirect()->to(route('advisor').'#question')->with('status', $message ?? 'Cette question n\'est plus d\'actualité.');
    }

    /** Suivi d'un conseil : fait, plus tard, ou de nouveau affiché. */
    public function follow(Request $request, MoneyAdvisorService $advisor, AdvisorMemory $memory): RedirectResponse
    {
        $data = $request->validate(['advice' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/'], 'state' => ['required', Rule::in(['done', 'later', 'show'])]]);
        if ($data['state'] === 'show') {
            $memory->unfollow($data['advice']);

            return redirect()->to(route('advisor').'#conseils')->with('status', 'Le conseil est de nouveau affiché.');
        }
        $item = $advisor->report()['advice']->firstWhere('key', $data['advice']);
        if (! $item) {
            return redirect()->to(route('advisor').'#conseils');
        }
        $urgent = $item['level'] === 'danger';
        $memory->follow($data['advice'], $data['state'], $urgent);
        $delay = $urgent ? 'une semaine' : 'un mois';

        return redirect()->to(route('advisor').'#conseils')->with('status', $data['state'] === 'done'
            ? 'Bravo ! Je vérifie dans '.$delay.' que ça se voit dans vos chiffres.'
            : 'D\'accord, je vous en reparle dans '.$delay.'.');
    }

    /** Une opération mise à part compte de nouveau dans les moyennes. */
    public function countAgain(Request $request, AdvisorMemory $memory): RedirectResponse
    {
        $id = (int) $request->validate(['operation' => ['required', 'integer']])['operation'];
        $memory->remove('exceptional', $id);
        $memory->add('usual', [$id]);

        return redirect()->to(route('advisor').'#chiffres')->with('status', 'L\'opération compte de nouveau dans vos moyennes.');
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
            'form' => true, // questionnaire complet rempli au moins une fois
        ], fn ($value) => $value !== null && $value !== []);
        $profile->save($answers);

        return redirect()->route('advisor')->with('status', 'Merci ! Vos conseils sont maintenant adaptés à votre situation.');
    }
}
