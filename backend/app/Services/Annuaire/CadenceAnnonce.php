<?php

declare(strict_types=1);

namespace App\Services\Annuaire;

use Illuminate\Support\Facades\Cache;

/**
 * Quand a-t-on le droit de nous annoncer de nouveau ? L'annuaire le dit (`annonce_suivante_s`, 300 s en général)
 * et refuse au-delà de 12 annonces par minute (429 + Retry-After). Le planificateur passe chaque minute :
 * on n'annonce que si l'échéance est passée. Sans échéance connue (premier passage), on annonce tout de suite :
 * c'est l'annonce « au démarrage ».
 */
final class CadenceAnnonce
{
    private const CLE = 'babel.annonce.prochaine';

    public function due(): bool
    {
        $prochaine = Cache::get(self::CLE);

        return ! is_int($prochaine) || now()->timestamp >= $prochaine;
    }

    public function prochaineDans(int $secondes): void
    {
        Cache::forever(self::CLE, now()->addSeconds(max(1, $secondes))->timestamp);
    }
}
