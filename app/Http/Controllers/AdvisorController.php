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
        ]);
    }

    /** Réponse à une question du conseiller : un bouton, des cases à cocher ou un montant. */
    public function answer(Request $request, MoneyAdvisorService $advisor, AdvisorQuestions $questions): RedirectResponse
    {
        $data = $request->validate([
            'question' => ['required', 'string', 'max:60'], 'answer' => ['required', 'string', 'max:20'],
            'choices' => ['nullable', 'array', 'max:20'], 'montant' => ['nullable', 'string', 'max:20'],
        ]);
        $before = $advisor->report();
        $message = $questions->answer($before, $data['question'], $data['answer'], $data);
        $page = redirect()->to(route('advisor').'#question');
        if ($message === null) {
            return $page->with('status', 'Cette question n\'est plus d\'actualité.');
        }

        // Ce que la réponse a changé : la note, et les conseils nouveaux ou devenus plus importants.
        $after = app(MoneyAdvisorService::class)->report();
        $levels = $before['advice']->pluck('level', 'key');
        $order = ['info' => 1, 'warning' => 2, 'danger' => 3];
        $new = $after['advice']->filter(fn ($item) => ($order[$levels[$item['key']] ?? ''] ?? 0) < $order[$item['level']])->pluck('key')->values()->all();
        if ($new !== []) {
            $message .= count($new) > 1 ? ' '.count($new).' conseils changent ci-dessous.' : ' Un conseil change ci-dessous.';
        }
        if ($before['score'] !== null && $after['score'] !== null && $before['score'] !== $after['score']) {
            $message .= ' Votre note passe de '.$before['score'].' à '.$after['score'].'.';
        }

        return $page->with('status', $message)->with('advisor_new', $new);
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
            'profile' => $profile,
            'answers' => $profile->answers(),
            'suggestedLowMonths' => $advisor->suggestedLowMonths(),
        ]);
    }

    public function saveProfile(Request $request, AdvisorProfile $profile): RedirectResponse
    {
        $rules = [
            'profile.low_months' => ['nullable', 'array'],
            'profile.low_months.*' => ['integer', 'between:1,12'],
        ];
        foreach (array_keys(AdvisorProfile::AMOUNTS) as $key) {
            $rules['profile.'.$key] = ['nullable', 'string', 'max:20'];
        }
        foreach (AdvisorProfile::QUESTIONS as $key => [, , $options, $multiple]) {
            $rules['profile.'.$key] = $multiple ? ['nullable', 'array'] : ['nullable', Rule::in(array_map('strval', array_keys($options)))];
            if ($multiple) {
                $rules['profile.'.$key.'.*'] = [Rule::in(array_keys($options))];
            }
        }
        $data = (array) ($request->validate($rules)['profile'] ?? []);
        $answers = array_intersect_key($data, AdvisorProfile::QUESTIONS);
        $answers['low_months'] = array_values(array_unique(array_map('intval', $data['low_months'] ?? [])));
        foreach (array_keys(AdvisorProfile::AMOUNTS) as $key) {
            $answers[$key] = Money::parse($data[$key] ?? null);
            if (($data[$key] ?? '') !== '' && ($answers[$key] === null || $answers[$key] < 0)) {
                return back()->withErrors(['profile.'.$key => 'Montant invalide (ex. 1 500).'])->withInput();
            }
        }
        // Rien coché : déjà répondu « aucun », ou pas encore répondu.
        foreach (['low_months', 'projects'] as $key) {
            if (($answers[$key] ?? []) === [] && $profile->get($key) !== []) {
                unset($answers[$key]);
            }
        }
        $profile->saveForm(array_filter($answers, fn ($value) => $value !== null));

        return redirect()->route('advisor')->with('status', 'Merci ! Vos conseils sont maintenant adaptés à votre situation.');
    }
}
