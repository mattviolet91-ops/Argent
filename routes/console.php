<?php

use Illuminate\Support\Facades\Schedule;

// Lancé chaque minute par la tâche cron du serveur (voir docs/INSTALLATION.md).
Schedule::command('app:backup')->dailyAt('01:30');
// Dépenses et revenus fixes du jour.
Schedule::command('app:argent-jour')->dailyAt('06:10');
// Budgets dépassés et soldes bas (aussi vérifiés à chaque ajout de mouvement).
Schedule::command('app:argent-alertes')->dailyAt('08:30');
// Banques en direct (Qonto, myPOS) : opérations et soldes.
Schedule::command('app:argent-banques')->everyFifteenMinutes();
// Chaque lundi : mise à jour depuis l'app de devis, bilan de la semaine passée, notification.
Schedule::command('app:argent-semaine')->weeklyOn(1, '07:00');
