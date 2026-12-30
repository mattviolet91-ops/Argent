<?php

use App\Http\Controllers;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Middleware\MoneyGate;
use Illuminate\Support\Facades\Route;

// Page de l'app sans réseau, gardée par le téléphone : aucune donnée dedans.
Route::get('/hors-ligne', [Controllers\OfflineController::class, 'shell'])->name('offline');

Route::middleware('guest')->group(function () {
    Route::get('/connexion', [LoginController::class, 'create'])->name('login');
    Route::post('/connexion', [LoginController::class, 'store'])->middleware('throttle:20,1');
});

Route::middleware('auth')->group(function () {
    Route::post('/deconnexion', [LoginController::class, 'destroy'])->name('logout');

    // Code Argent : création, déverrouillage, verrouillage, code oublié.
    Route::middleware(MoneyGate::class.':lock')->group(function () {
        Route::get('/code', [Controllers\LockController::class, 'setup'])->name('setup');
        Route::post('/code', [Controllers\LockController::class, 'storeSetup'])->middleware('throttle:10,1')->name('setup.store');
        Route::get('/verrou', [Controllers\LockController::class, 'unlockForm'])->name('unlock');
        Route::post('/verrou', [Controllers\LockController::class, 'unlock'])->middleware('throttle:20,1')->name('unlock.store');
        Route::post('/verrou/faceid/options', [Controllers\LockController::class, 'faceIdOptions'])->middleware('throttle:20,1')->name('unlock.faceid.options');
        Route::post('/verrou/faceid', [Controllers\LockController::class, 'faceIdUnlock'])->middleware('throttle:20,1')->name('unlock.faceid');
        Route::post('/verrouiller', [Controllers\LockController::class, 'lock'])->name('lock');
        Route::get('/code-oublie', [Controllers\LockController::class, 'forgot'])->name('forgot');
        Route::post('/code-oublie', [Controllers\LockController::class, 'reset'])->middleware('throttle:5,1')->name('forgot.store');
    });

    Route::middleware(MoneyGate::class)->group(function () {
        Route::get('/', Controllers\DashboardController::class)->name('dashboard');

        Route::get('/mouvements', [Controllers\TransactionController::class, 'index'])->name('transactions.index');
        Route::post('/mouvements', [Controllers\TransactionController::class, 'store'])->name('transactions.store');
        Route::get('/classer', [Controllers\ClassifyController::class, 'index'])->name('transactions.classify');
        Route::post('/classer', [Controllers\ClassifyController::class, 'store'])->name('transactions.classify.store');
        Route::get('/mouvements/{transaction}/modifier', [Controllers\TransactionController::class, 'edit'])->whereNumber('transaction')->name('transactions.edit');
        Route::put('/mouvements/{transaction}', [Controllers\TransactionController::class, 'update'])->whereNumber('transaction')->name('transactions.update');
        Route::delete('/mouvements/{transaction}', [Controllers\TransactionController::class, 'destroy'])->whereNumber('transaction')->name('transactions.destroy');

        Route::get('/comptes', [Controllers\AccountController::class, 'index'])->name('accounts.index');
        Route::post('/comptes', [Controllers\AccountController::class, 'store'])->name('accounts.store');
        Route::get('/comptes/releve', [Controllers\AccountController::class, 'statement'])->middleware('throttle:20,1')->name('accounts.statement');
        Route::get('/comptes/{account}', [Controllers\AccountController::class, 'show'])->whereNumber('account')->name('accounts.show');
        Route::put('/comptes/{account}', [Controllers\AccountController::class, 'update'])->whereNumber('account')->name('accounts.update');
        Route::delete('/comptes/{account}', [Controllers\AccountController::class, 'destroy'])->whereNumber('account')->name('accounts.destroy');

        Route::get('/banques', [Controllers\BankController::class, 'index'])->name('banks.index');
        Route::post('/banques/actualiser', [Controllers\BankController::class, 'refresh'])->middleware('throttle:12,1')->name('banks.refresh');
        Route::post('/banques/especes', [Controllers\BankController::class, 'cash'])->name('banks.cash');
        Route::post('/banques/{provider}/cle', [Controllers\BankController::class, 'key'])->whereIn('provider', ['qonto', 'mypos'])->middleware('throttle:10,1')->name('banks.key');
        Route::delete('/banques/{provider}/cle', [Controllers\BankController::class, 'forget'])->whereIn('provider', ['qonto', 'mypos'])->name('banks.forget');
        Route::post('/banques/comptes/{link}', [Controllers\BankController::class, 'connect'])->whereNumber('link')->middleware('throttle:12,1')->name('banks.connect');
        Route::put('/banques/comptes/{link}/solde', [Controllers\BankController::class, 'balance'])->whereNumber('link')->name('banks.balance');
        Route::delete('/banques/comptes/{link}', [Controllers\BankController::class, 'unlink'])->whereNumber('link')->name('banks.unlink');

        Route::get('/budgets', [Controllers\CategoryController::class, 'index'])->name('categories.index');
        Route::post('/categories', [Controllers\CategoryController::class, 'store'])->name('categories.store');
        Route::put('/categories/{category}', [Controllers\CategoryController::class, 'update'])->whereNumber('category')->name('categories.update');
        Route::delete('/categories/{category}', [Controllers\CategoryController::class, 'destroy'])->whereNumber('category')->name('categories.destroy');

        Route::get('/objectifs', [Controllers\GoalController::class, 'index'])->name('goals.index');
        Route::post('/objectifs', [Controllers\GoalController::class, 'store'])->name('goals.store');
        Route::put('/objectifs/{goal}', [Controllers\GoalController::class, 'update'])->whereNumber('goal')->name('goals.update');
        Route::get('/objectifs/{goal}', [Controllers\GoalController::class, 'show'])->whereNumber('goal')->name('goals.show');
        Route::post('/objectifs/{goal}/versement', [Controllers\GoalController::class, 'contribute'])->whereNumber('goal')->name('goals.contribute');
        Route::post('/objectifs/{goal}/depot', [Controllers\GoalController::class, 'deposit'])->whereNumber('goal')->name('goals.deposit');
        Route::post('/objectifs/{goal}/retrait', [Controllers\GoalController::class, 'withdraw'])->whereNumber('goal')->name('goals.withdraw');
        Route::post('/objectifs/{goal}/automatique', [Controllers\GoalController::class, 'automatic'])->whereNumber('goal')->name('goals.automatic');
        Route::post('/objectifs/{goal}/compte', [Controllers\GoalController::class, 'useAccount'])->whereNumber('goal')->name('goals.account');
        Route::delete('/objectifs/{goal}', [Controllers\GoalController::class, 'destroy'])->whereNumber('goal')->name('goals.destroy');

        Route::get('/fixes', [Controllers\RecurringController::class, 'index'])->name('recurrings.index');
        Route::post('/fixes', [Controllers\RecurringController::class, 'store'])->name('recurrings.store');
        Route::put('/fixes/{recurring}', [Controllers\RecurringController::class, 'update'])->whereNumber('recurring')->name('recurrings.update');
        Route::delete('/fixes/{recurring}', [Controllers\RecurringController::class, 'destroy'])->whereNumber('recurring')->name('recurrings.destroy');

        Route::post('/fixes/abonnements', [Controllers\RecurringController::class, 'adopt'])->name('recurrings.adopt');
        Route::post('/fixes/abonnements/ignorer', [Controllers\RecurringController::class, 'dismiss'])->name('recurrings.dismiss');

        Route::get('/ou-va-l-argent', Controllers\SpendingController::class)->name('spending');
        Route::get('/tendances', Controllers\TrendController::class)->name('trends');
        Route::get('/calendrier', Controllers\CalendarController::class)->name('calendar');

        Route::get('/garanties', [Controllers\PurchaseController::class, 'index'])->name('purchases.index');
        Route::post('/garanties', [Controllers\PurchaseController::class, 'store'])->middleware('throttle:30,1')->name('purchases.store');
        Route::get('/garanties/{purchase}', [Controllers\PurchaseController::class, 'show'])->whereNumber('purchase')->name('purchases.show');
        Route::put('/garanties/{purchase}', [Controllers\PurchaseController::class, 'update'])->whereNumber('purchase')->middleware('throttle:30,1')->name('purchases.update');
        Route::delete('/garanties/{purchase}', [Controllers\PurchaseController::class, 'destroy'])->whereNumber('purchase')->name('purchases.destroy');
        Route::get('/garanties/{purchase}/facture', [Controllers\PurchaseController::class, 'file'])->whereNumber('purchase')->name('purchases.file');

        Route::get('/prets', [Controllers\LoanController::class, 'index'])->name('loans.index');
        Route::post('/prets', [Controllers\LoanController::class, 'store'])->name('loans.store');
        Route::get('/prets/{person}', [Controllers\LoanController::class, 'show'])->whereNumber('person')->name('loans.show');
        Route::put('/prets/{person}', [Controllers\LoanController::class, 'update'])->whereNumber('person')->name('loans.update');
        Route::delete('/prets/{person}', [Controllers\LoanController::class, 'destroy'])->whereNumber('person')->name('loans.destroy');
        Route::post('/prets/{person}/lignes', [Controllers\LoanController::class, 'entry'])->whereNumber('person')->name('loans.entry');
        Route::delete('/prets/lignes/{entry}', [Controllers\LoanController::class, 'destroyEntry'])->whereNumber('entry')->name('loans.entry.destroy');

        Route::post('/mouvements/{transaction}/justificatifs', [Controllers\AttachmentController::class, 'store'])->whereNumber('transaction')->middleware('throttle:30,1')->name('attachments.store');
        Route::get('/justificatifs/{attachment}', [Controllers\AttachmentController::class, 'show'])->whereNumber('attachment')->name('attachments.show');
        Route::delete('/justificatifs/{attachment}', [Controllers\AttachmentController::class, 'destroy'])->whereNumber('attachment')->name('attachments.destroy');

        Route::get('/projets', [Controllers\TagController::class, 'index'])->name('tags.index');
        Route::post('/projets', [Controllers\TagController::class, 'store'])->name('tags.store');
        Route::get('/projets/{tag}', [Controllers\TagController::class, 'show'])->whereNumber('tag')->name('tags.show');
        Route::put('/projets/{tag}', [Controllers\TagController::class, 'update'])->whereNumber('tag')->name('tags.update');
        Route::delete('/projets/{tag}', [Controllers\TagController::class, 'destroy'])->whereNumber('tag')->name('tags.destroy');

        Route::get('/notes-de-frais', [Controllers\ClaimController::class, 'index'])->name('claims.index');
        Route::post('/notes-de-frais/remboursement', [Controllers\ClaimController::class, 'settle'])->name('claims.settle');
        Route::post('/notes-de-frais/{transaction}/a-rembourser', [Controllers\ClaimController::class, 'reopen'])->whereNumber('transaction')->name('claims.reopen');

        Route::get('/conseiller', Controllers\AdvisorController::class)->name('advisor');
        Route::get('/conseiller/questions', [Controllers\AdvisorController::class, 'profile'])->name('advisor.profile');
        Route::post('/conseiller/questions', [Controllers\AdvisorController::class, 'saveProfile'])->name('advisor.profile.store');
        Route::post('/conseiller/reponse', [Controllers\AdvisorController::class, 'answer'])->name('advisor.answer');
        Route::post('/conseiller/suivi', [Controllers\AdvisorController::class, 'follow'])->name('advisor.follow');
        Route::post('/conseiller/moyennes', [Controllers\AdvisorController::class, 'countAgain'])->name('advisor.count');
        Route::get('/puis-je', Controllers\AffordController::class)->name('afford');
        Route::get('/patrimoine', Controllers\WealthController::class)->name('wealth');

        Route::get('/credits', [Controllers\CreditController::class, 'index'])->name('credits.index');
        Route::post('/credits', [Controllers\CreditController::class, 'store'])->name('credits.store');
        Route::get('/credits/{credit}', [Controllers\CreditController::class, 'show'])->whereNumber('credit')->name('credits.show');
        Route::put('/credits/{credit}', [Controllers\CreditController::class, 'update'])->whereNumber('credit')->name('credits.update');
        Route::delete('/credits/{credit}', [Controllers\CreditController::class, 'destroy'])->whereNumber('credit')->name('credits.destroy');
        Route::post('/credits/{credit}/fixes', [Controllers\CreditController::class, 'recurring'])->whereNumber('credit')->name('credits.recurring');

        Route::post('/hors-ligne/activer', [Controllers\OfflineController::class, 'activate'])->middleware('throttle:10,1')->name('offline.activate');
        Route::post('/hors-ligne/desactiver', [Controllers\OfflineController::class, 'deactivate'])->name('offline.deactivate');
        Route::get('/hors-ligne/donnees', [Controllers\OfflineController::class, 'data'])->middleware('throttle:60,1')->name('offline.data');
        Route::post('/hors-ligne/envoyer', [Controllers\OfflineController::class, 'sync'])->middleware('throttle:30,1')->name('offline.sync');

        Route::post('/widgets', [Controllers\WidgetController::class, 'store'])->middleware('throttle:10,1')->name('settings.widgets.store');
        Route::get('/widgets/{widget}/installer', [Controllers\WidgetController::class, 'install'])->whereNumber('widget')->name('settings.widgets.install');
        Route::post('/widgets/installe', [Controllers\WidgetController::class, 'done'])->name('settings.widgets.done');
        Route::put('/widgets/{widget}', [Controllers\WidgetController::class, 'update'])->whereNumber('widget')->name('settings.widgets.update');
        Route::delete('/widgets/{widget}', [Controllers\WidgetController::class, 'destroy'])->whereNumber('widget')->name('settings.widgets.destroy');

        Route::get('/releve', [Controllers\ImportController::class, 'create'])->name('import.create');
        Route::post('/releve/apercu', [Controllers\ImportController::class, 'preview'])->middleware('throttle:20,1')->name('import.preview');
        Route::get('/releve/apercu', [Controllers\ImportController::class, 'show'])->name('import.show');
        Route::post('/releve', [Controllers\ImportController::class, 'store'])->name('import.store');
        Route::delete('/releve', [Controllers\ImportController::class, 'undo'])->name('import.undo');

        Route::get('/bilans', [Controllers\ReportController::class, 'index'])->name('reports.index');
        Route::get('/bilans/pdf', [Controllers\ReportController::class, 'pdf'])->middleware('throttle:20,1')->name('reports.pdf');
        Route::get('/bilans/{report}', [Controllers\ReportController::class, 'show'])->whereNumber('report')->name('reports.show');

        Route::get('/reglages', [Controllers\SettingsController::class, 'edit'])->name('settings');
        Route::put('/reglages', [Controllers\SettingsController::class, 'update'])->name('settings.update');
        Route::delete('/reglages/donnees', [Controllers\SettingsController::class, 'reset'])->middleware('throttle:10,1')->name('settings.reset');
        Route::put('/reglages/devis', [Controllers\SettingsController::class, 'updateDevis'])->middleware('throttle:10,1')->name('settings.devis');
        Route::put('/reglages/code', [Controllers\SettingsController::class, 'updateCode'])->middleware('throttle:10,1')->name('settings.code');
        Route::put('/reglages/mot-de-passe', [Controllers\SettingsController::class, 'updatePassword'])->middleware('throttle:10,1')->name('settings.password');
        Route::post('/mise-a-jour', [Controllers\SettingsController::class, 'sync'])->middleware('throttle:10,1')->name('sync');
        Route::get('/export', [Controllers\SettingsController::class, 'export'])->middleware('throttle:10,1')->name('export');
        Route::get('/sauvegardes/{name}', [Controllers\SettingsController::class, 'backup'])->where('name', 'argent-[\d-]+\.(sqlite|json)')->middleware('throttle:10,1')->name('backups.download');

        Route::post('/faceid/options', [Controllers\FaceIdController::class, 'options'])->middleware('throttle:10,1')->name('faceid.options');
        Route::post('/faceid', [Controllers\FaceIdController::class, 'store'])->middleware('throttle:10,1')->name('faceid.store');
        Route::delete('/faceid/{credential}', [Controllers\FaceIdController::class, 'destroy'])->whereNumber('credential')->name('faceid.destroy');

        Route::post('/notifications/abonnement', [Controllers\PushController::class, 'subscribe'])->middleware('throttle:20,1')->name('push.subscribe');
        Route::post('/notifications/desabonnement', [Controllers\PushController::class, 'unsubscribe'])->name('push.unsubscribe');
        Route::post('/notifications/test', [Controllers\PushController::class, 'test'])->middleware('throttle:5,1')->name('push.test');
    });
});
