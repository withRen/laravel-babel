<?php

use App\Services\Annuaire\CadenceAnnonce;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Réseau : s'annoncer à l'annuaire et suivre les pairs en tâche de fond (A9). Nécessite `php artisan schedule:work`
// (ou le cron `schedule:run`) et un worker de queue (`php artisan queue:work`).
// Le planificateur passe chaque minute mais n'annonce que quand l'échéance donnée par l'annuaire (`annonce_suivante_s`,
// 5 minutes en général) est passée : le premier passage annonce tout de suite, c'est l'annonce « au démarrage ».
Schedule::command('babel:annoncer')
    ->everyMinute()
    ->withoutOverlapping()
    ->when(fn () => filled(config('babel.annuaire_url')) && filled(config('babel.announce_secret')) && app(CadenceAnnonce::class)->due()); // pas d'annuaire : rien à annoncer

Schedule::command('babel:controler-pairs')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// M12 : relance la conversion des adresses importées d'une autre bibliothèque tant qu'il en reste.
Schedule::command('babel:convertir-import')->everyTenMinutes()->withoutOverlapping();

// Réseau : relever les textes bannis des pairs (B5). Ils arrivent « proposés » : l'administrateur décide (A7).
// La commande refuse de tourner sans BABEL_JETON_RESEAU, donc on ne la planifie que si le jeton existe.
Schedule::command('babel:relever-textes-bannis')
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->when(fn () => filled(config('babel.network_token')));

// Modération (A5, A7) : relit les adresses enregistrées et marque celles qui contiennent un texte banni appliqué.
Schedule::command('babel:verifier-bannis')
    ->hourly()
    ->withoutOverlapping();
